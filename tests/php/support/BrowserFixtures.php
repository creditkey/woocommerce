<?php

declare(strict_types=1);

namespace CreditKeyTests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WP_Error;
use WP_REST_Request;

final class BrowserFixtures
{
    private const SELECTION = 'ck_harness_payment_selection';
    private const ADDRESS = [
        'first_name' => 'Synthetic', 'last_name' => 'Shopper', 'address_1' => '100 Main Street',
        'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
        'email' => 'shopper@example.invalid', 'phone' => '4155550100',
    ];

    public static function register(): void
    {
        require_once __DIR__ . '/ThirdPartyItemMeta.php';
        ThirdPartyItemMeta::register();
        add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
            require_once __DIR__ . '/TestCardGateway.php';
            $gateways[] = TestCardGateway::class;
            return $gateways;
        }, 99);
        add_filter('wc_order_is_editable', static function (bool $editable, \WC_Order $order): bool {
            return $editable || (bool) $order->get_meta('_ck_harness_order');
        }, 10, 2);
        if (get_option(self::SELECTION) === 'none') {
            add_filter('woocommerce_default_payment_method', '__return_empty_string');
        }
        add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
            $registry->register(new class extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
                protected $name = 'ck_test_card';

                public function initialize() {}

                public function get_payment_method_script_handles(): array
                {
                    $handle = 'ck-harness-card-blocks';
                    if (wp_script_is($handle, 'registered')) {
                        return [$handle];
                    }
                    wp_register_script($handle, false, ['wc-blocks-registry', 'wp-element'], null, true);
                    wp_add_inline_script($handle, <<<'JS'
const ckHarnessCard = wp.element.createElement('span', null, 'Test card');
wc.wcBlocksRegistry.registerPaymentMethod({
    name: 'ck_test_card', label: ckHarnessCard, content: ckHarnessCard, edit: ckHarnessCard,
    gatewayId: 'ck_test_card', paymentMethodId: 'ck_test_card', savedTokenComponent: ckHarnessCard,
    ariaLabel: 'Test card', canMakePayment: () => true,
    supports: {features: ['products', 'tokenization'], showSavedCards: true, showSaveOption: false},
});
JS);
                    return [$handle];
                }
            });
        });
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function routes(): void
    {
        foreach ([
            ['GET', '/environment', 'environment'], ['POST', '/selection', 'selection'],
            ['POST', '/shopper', 'shopper'], ['POST', '/order', 'createOrder'],
            ['GET', '/order/(?P<id>\d+)', 'readOrder'], ['POST', '/global-styles', 'globalStyles'],
        ] as [$method, $path, $callback]) {
            register_rest_route('ck-test/v1', $path, [
                'methods' => $method,
                'permission_callback' => 'ck_test_harness_authorized',
                'callback' => [self::class, $callback],
            ]);
        }
    }

    public static function environment(): array
    {
        return [
            'woocommerce' => WC()->version, 'wordpress' => get_bloginfo('version'),
            'order_storage' => OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'legacy',
            'block_theme' => wp_is_block_theme(),
        ];
    }

    public static function selection(WP_REST_Request $request): array|WP_Error
    {
        $mode = $request->get_param('mode');
        if (!in_array($mode, ['default', 'none'], true)) {
            return new WP_Error('ck_invalid_selection', 'Expected default or none.', ['status' => 400]);
        }
        update_option(self::SELECTION, $mode);
        return ['mode' => $mode];
    }

    public static function shopper(WP_REST_Request $request): array|WP_Error
    {
        $username = 'ck_shopper_' . str_replace('-', '', wp_generate_uuid4());
        $password = wp_generate_password();
        $id = wp_insert_user([
            'user_login' => $username, 'user_pass' => $password, 'role' => 'customer',
            'user_email' => $username . '@example.invalid',
        ]);
        if (is_wp_error($id)) {
            return $id;
        }
        if ($request->get_param('saved_card') === true) {
            $token = new \WC_Payment_Token_CC();
            $token->set_user_id($id);
            $token->set_gateway_id('ck_test_card');
            $token->set_token(wp_generate_uuid4());
            $token->set_card_type('visa');
            $token->set_last4('4242');
            $token->set_expiry_month('12');
            $token->set_expiry_year('2099');
            $token->set_default(true);
            $token->save();
        }
        return compact('id', 'username', 'password');
    }

    public static function createOrder(WP_REST_Request $request): array|WP_Error
    {
        $customerId = (int) $request->get_param('customer_id');
        $method = $request->get_param('payment_method');
        if (!get_userdata($customerId) || !in_array($method, ['', 'credit_key', 'ck_test_card'], true)) {
            return new WP_Error('ck_invalid_fixture_order', 'Expected a shopper and a harness payment method.', ['status' => 400]);
        }
        $product = new \WC_Product_Simple();
        $product->set_name('Synthetic order item');
        $product->set_regular_price('125.50');
        $product->save();
        $order = wc_create_order(['created_via' => 'admin', 'customer_id' => $customerId]);
        if (is_wp_error($order)) {
            return $order;
        }
        $order->set_payment_method($method);
        $order->set_address(self::ADDRESS, 'billing');
        $order->set_address(self::ADDRESS, 'shipping');
        $itemId = $order->add_product($product);
        if ($request->get_param('item_meta') === true) {
            ThirdPartyItemMeta::attach($order->get_item($itemId));
        }
        $order->update_meta_data('_ck_harness_order', 'yes');
        $order->calculate_totals();
        if ($request->get_param('paid') === true) {
            if ($method === 'credit_key') {
                $order->update_meta_data('ck_order_id', 'ck_harness_' . $order->get_id());
                $order->update_meta_data('ck_checkout_completed', 'yes');
                $order->save();
            }
            $order->payment_complete('ck_harness_' . $order->get_id());
        }
        return ['id' => $order->get_id(), 'pay_url' => $order->get_checkout_payment_url(), 'edit_url' => $order->get_edit_order_url()];
    }

    public static function readOrder(WP_REST_Request $request): array|WP_Error
    {
        $order = wc_get_order((int) $request['id']);
        if (!$order || !$order->get_meta('_ck_harness_order')) {
            return new WP_Error('ck_fixture_not_found', 'No harness order with that ID.', ['status' => 404]);
        }
        return [
            'status' => $order->get_status(), 'payment_method' => $order->get_payment_method(),
            'total' => wc_format_decimal($order->get_total(), 2),
            'items' => array_map(static function ($item): array {
                $meta = [];
                foreach (['tp_options', 'tp_config', 'tp_note', 'tp_blob'] as $key) {
                    if ($item->meta_exists($key)) {
                        $meta[$key] = $item->get_meta($key);
                    }
                }
                return ['quantity' => $item->get_quantity(), 'total' => wc_format_decimal($item->get_total(), 2), 'meta' => $meta];
            }, array_values($order->get_items())),
        ];
    }

    public static function globalStyles(WP_REST_Request $request): array|WP_Error
    {
        $mode = $request->get_param('mode');
        if (!in_array($mode, ['default', 'custom'], true) || !wp_is_block_theme()) {
            return new WP_Error('ck_invalid_styles', 'Expected default or custom with a block theme.', ['status' => 400]);
        }
        $postId = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
        if (!$postId) {
            return new WP_Error('ck_styles_not_created', 'Could not create the global styles post.', ['status' => 500]);
        }
        $theme = wp_set_object_terms($postId, get_stylesheet(), 'wp_theme');
        if (is_wp_error($theme)) {
            return $theme;
        }
        $settings = ['version' => 3, 'isGlobalStylesUserThemeJSON' => true];
        if ($mode === 'custom') {
            $settings['styles']['elements']['button'] = [
                'color' => ['background' => '#7a00df', 'text' => '#ffffff'],
                'border' => ['radius' => '0px'], 'typography' => ['fontSize' => '22px'],
                'spacing' => ['padding' => ['top' => '24px', 'bottom' => '24px', 'left' => '40px', 'right' => '40px']],
            ];
            $settings['styles']['blocks']['core/button'] = $settings['styles']['elements']['button'];
        }
        $result = wp_update_post(['ID' => $postId, 'post_content' => wp_slash(wp_json_encode($settings))], true);
        return is_wp_error($result) ? $result : ['mode' => $mode];
    }
}
