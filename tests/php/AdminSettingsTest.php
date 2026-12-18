<?php

declare(strict_types=1);

namespace CreditKeyTests;

use Automattic\WooCommerce\Utilities\OrderUtil;

final class AdminSettingsTest extends CkTestCase
{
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
