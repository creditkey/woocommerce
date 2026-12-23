<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Credit_Key;
use WC_Order;
use WC_Product;
use WC_Product_Simple;

require_once __DIR__ . '/GatewaySettings.php';

abstract class CkTestCase extends \WP_UnitTestCase
{
    private $initialQueryVars;
    private $initialUserId;
    private ?array $initialGateways = null;
    private array $initialGatewayChoices = [];

    public function set_up()
    {
        parent::set_up();
        global $wp;

        $this->initialQueryVars = $wp->query_vars;
        $this->initialUserId = get_current_user_id();
        CreditKeyFake::reset();
        $this->configureGateway();
    }

    public function tear_down()
    {
        global $wp;

        $wp->query_vars = $this->initialQueryVars;
        wp_set_current_user($this->initialUserId);
        remove_filter('woocommerce_is_checkout', '__return_true');
        remove_filter('woocommerce_is_checkout_pay_page', '__return_true');
        remove_filter('woocommerce_default_payment_method', '__return_empty_string');
        if ($this->initialGateways !== null) {
            foreach ($this->initialGateways as $key => $gateway) {
                $gateway->chosen = $this->initialGatewayChoices[$key];
            }
            WC()->payment_gateways()->payment_gateways = $this->initialGateways;
        }
        parent::tear_down();
    }

    protected function gateway(): WC_Credit_Key
    {
        return WC()->payment_gateways()->payment_gateways()['credit_key'];
    }

    protected function configureGateway(array $overrides = []): void
    {
        GatewaySettings::apply($overrides);
        $gateway = $this->gateway();
        $gateway->init_settings();
        foreach (['enabled', 'logging', 'min_checkout', 'min_product', 'min_cart', 'description'] as $setting) {
            $gateway->{$setting} = $gateway->get_option($setting);
        }
        $gateway->testmode = true;
        $gateway->api_url = 'https://staging.creditkey.com/app';
        $gateway->public_key = $gateway->get_option('test_public_key');
        $gateway->shared_secret = $gateway->get_option('test_shared_secret');
    }

    protected function createProduct(array $props = []): WC_Product
    {
        $product = new WC_Product_Simple();
        $product->set_props(array_replace([
            'name' => 'Harness product',
            'regular_price' => '100.00',
            'virtual' => false,
        ], $props));
        $product->save();
        return $product;
    }

    protected function createCustomer(array $props = []): int
    {
        return self::factory()->user->create(array_replace(['role' => 'customer'], $props));
    }

    protected function createCreditKeyOrder(array $props = []): WC_Order
    {
        $order = new WC_Order();
        $order->set_props(array_replace(['payment_method' => 'credit_key', 'status' => 'pending'], $props));
        $order->save();
        return $order;
    }

    protected function markPaid(WC_Order $order, string $ckOrderId = 'ck_123'): void
    {
        $order->update_meta_data('ck_order_id', $ckOrderId);
        $order->update_meta_data('ck_checkout_completed', 'yes');
        $order->save();
        $order->payment_complete($ckOrderId);
    }

    protected function markConfirmed(WC_Order $order): void
    {
        $order->update_meta_data('ck_is_confirmed', 'yes');
        $order->save();
    }

    protected function registerReturnedStatus(): void
    {
        register_post_status('wc-returned', ['label' => 'Returned', 'public' => true]);
        add_filter('wc_order_statuses', static function (array $statuses): array {
            return $statuses + ['wc-returned' => 'Returned'];
        });
    }

    protected function requiresWooCommerce(string $minVersion): void
    {
        if (version_compare(WC()->version, $minVersion, '<')) {
            self::markTestSkipped("Requires WooCommerce $minVersion or newer; installed " . WC()->version . '.');
        }
    }

    protected function enableTestCardGateway(bool $beforeCreditKey = true): void
    {
        $registry = WC()->payment_gateways();
        if ($this->initialGateways === null) {
            $this->initialGateways = $registry->payment_gateways;
            $this->initialGatewayChoices = array_map(static fn ($gateway) => $gateway->chosen, $this->initialGateways);
        }
        $gateways = array_values(array_filter($this->initialGateways, static fn ($gateway) => $gateway->id !== 'ck_test_card'));
        $gateways[] = new TestCardGateway();
        $registered = static fn () => $gateways;
        update_option('woocommerce_gateway_order', $beforeCreditKey
            ? ['ck_test_card' => 0, 'credit_key' => 1] : ['credit_key' => 0, 'ck_test_card' => 1]);
        add_filter('woocommerce_payment_gateways', $registered, PHP_INT_MAX);
        try {
            $registry->payment_gateways = [];
            $registry->init();
        } finally {
            remove_filter('woocommerce_payment_gateways', $registered, PHP_INT_MAX);
        }
    }

    protected function saveDefaultCard(int $customerId, string $gatewayId = 'ck_test_card'): \WC_Payment_Token_CC
    {
        $token = new \WC_Payment_Token_CC();
        $token->set_user_id($customerId);
        $token->set_gateway_id($gatewayId);
        $token->set_token(wp_generate_uuid4());
        $token->set_card_type('visa');
        $token->set_last4('4242');
        $token->set_expiry_month('12');
        $token->set_expiry_year('2099');
        $token->set_default(true);
        $token->save();
        return $token;
    }

    protected function startWithNoPaymentSelection(): void
    {
        $this->requiresWooCommerce('11.4.0');
        add_filter('woocommerce_default_payment_method', '__return_empty_string');
    }

    protected function creditKeyFinancialCalls(): array
    {
        return array_values(array_filter(CreditKeyFake::journal(), static function (array $request): bool {
            return $request['path'] !== '/ecomm/is_displayed_in_checkout';
        }));
    }

    protected function chosenGatewayId(array $gateways): string
    {
        foreach ($gateways as $gateway) {
            $gateway->chosen = false;
        }
        WC()->payment_gateways()->set_current_gateway($gateways);
        foreach ($gateways as $id => $gateway) {
            if ($gateway->chosen) {
                return $id;
            }
        }
        return '';
    }
}
