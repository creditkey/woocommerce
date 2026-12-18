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
}
