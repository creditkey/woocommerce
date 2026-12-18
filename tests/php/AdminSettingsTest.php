<?php

declare(strict_types=1);

namespace CreditKeyTests;

use Automattic\WooCommerce\Utilities\OrderUtil;

final class AdminSettingsTest extends CkTestCase
{

    public function test_awaiting_status_options_exclude_effective_paid_statuses(): void
    {
        register_post_status('wc-ck-settled', ['label' => 'Settled', 'public' => true]);
        add_filter('wc_order_statuses', static fn (array $statuses): array => $statuses + ['wc-ck-settled' => 'Settled']);
        add_filter('woocommerce_order_is_paid_statuses', static fn (array $statuses): array => array_merge($statuses, ['ck-settled']));

        $gateway = $this->gateway();
        $gateway->init_form_fields();

        self::assertArrayNotHasKey('ck-settled', $gateway->form_fields['awaiting_status']['options']);
    }
    public function test_classic_cart_defaults_to_right_but_preserves_centered_setting(): void
    {
        $class = new \ReflectionClass(\CreditKey\CreditKeyNotCheckoutPayment::class);
        $cart = $class->newInstanceWithoutConstructor();
        $settings = $class->getProperty('gateway_settings');
        $settings->setAccessible(true);
        foreach ([[], ['cart_alignment_desktop' => 'centered', 'cart_alignment_mobile' => 'left']] as $alignment) {
            $this->configureGateway(['cart_page' => 'yes'] + $alignment);
            $settings->setValue($cart, get_option(GatewaySettings::OPTION));
            ob_start();
            try {
                $cart->add_credit_key_button_to_cart();
                $banner = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $expected = $alignment ? "'center', 'left'" : "'right', 'right'";
            self::assertStringContainsString("get_cart_display(charges, $expected)", $banner);
        }
    }

    public function test_awaiting_status_options_exclude_paid_closed_and_failed(): void
    {
        $this->registerReturnedStatus();
        $field = $this->gateway()->get_form_fields()['awaiting_status'] ?? [];
        self::assertSame('pending', $field['default'] ?? null);
        self::assertArrayHasKey('pending', $field['options']);
        self::assertArrayHasKey('on-hold', $field['options']);
        foreach (['processing', 'completed', 'refunded', 'cancelled', 'failed', 'checkout-draft', 'returned'] as $excluded) {
            self::assertArrayNotHasKey($excluded, $field['options']);
        }
    }

    public function test_key_labels_distinguish_production_and_staging(): void
    {
        $fields = $this->gateway()->get_form_fields();
        foreach ([
            'public_key' => 'Production Public Key',
            'test_public_key' => 'Staging Public Key',
            'shared_secret' => 'Production Shared Secret',
            'test_shared_secret' => 'Staging Shared Secret',
        ] as $key => $title) {
            self::assertSame($title, $fields[$key]['title']);
        }
    }

    public function test_dashboard_script_loads_only_on_credit_key_settings(): void
    {
        $previousGet = $_GET;
        $handle = 'creditkey-dashboard-scripts';
        try {
            foreach ([
                ['yes', 'cod', 'woocommerce_page_wc-settings', false],
                ['yes', 'credit_key', 'index.php', false],
                ['no', 'credit_key', 'woocommerce_page_wc-settings', true],
            ] as [$enabled, $section, $screen, $enqueued]) {
                $this->configureGateway(['enabled' => $enabled]);
                $_GET = ['page' => 'wc-settings', 'section' => $section];
                $this->gateway()->dashboard_payment_scripts($screen);
                self::assertSame($enqueued, wp_script_is($handle, 'enqueued'));
                wp_dequeue_script($handle);
            }
        } finally {
            $_GET = $previousGet;
            wp_dequeue_script($handle);
            wp_deregister_script($handle);
        }
    }

    public function test_gateway_settings_render_and_save(): void
    {
        $gateway = $this->gateway();
        $settings = get_option(GatewaySettings::OPTION);
        $previousPost = $_POST;

        try {
            ob_start();
            try {
                $gateway->admin_options();
                $contents = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            foreach (array_keys($gateway->get_form_fields()) as $field) {
                self::assertStringContainsString('name="' . $gateway->get_field_key($field) . '"', $contents);
            }
            $_POST = [];
            foreach (array_keys($gateway->get_form_fields()) as $field) {
                $_POST[$gateway->get_field_key($field)] = $gateway->get_option($field);
            }
            $_POST[$gateway->get_field_key('min_checkout')] = '125.50';
            self::assertTrue($gateway->process_admin_options());
            self::assertSame('125.50', get_option(GatewaySettings::OPTION)['min_checkout']);
        } finally {
            $_POST = $previousPost;
            update_option(GatewaySettings::OPTION, $settings);
            $gateway->init_settings();
        }
    }

    public function test_admin_status_options_are_restricted_on_the_active_storage_screen(): void
    {
        global $pagenow, $post, $current_screen;

        $order = $this->createCreditKeyOrder();
        $this->markConfirmed($order);
        $previous = [$pagenow, $post, $current_screen, $_GET];
        require_once ABSPATH . 'wp-admin/includes/admin.php';

        try {
            if (OrderUtil::custom_orders_table_usage_is_enabled()) {
                $pagenow = 'admin.php';
                $_GET = ['page' => 'wc-orders', 'id' => (string) $order->get_id()];
                set_current_screen('woocommerce_page_wc-orders');
            } else {
                $pagenow = 'post.php';
                $post = get_post($order->get_id());
                set_current_screen('shop_order');
            }

            $statuses = wc_get_order_statuses();
            self::assertSame(['wc-completed', 'wc-cancelled', 'wc-refunded'], array_keys($statuses));
        } finally {
            [$pagenow, $post, $current_screen, $_GET] = $previous;
        }
    }
}
