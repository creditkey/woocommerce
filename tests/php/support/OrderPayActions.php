<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

trait OrderPayActions
{
    private function createClassicOrder(string $price = '100.00', int $customerId = 0): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->set_customer_id($customerId);
        $order->add_product($this->createProduct(['regular_price' => $price, 'sku' => 'CLASSIC-SKU']));
        $order->set_address([
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
            'email' => 'customer@example.invalid', 'phone' => '4155550100',
        ], 'billing');
        $order->set_address([
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
        ], 'shipping');
        $order->calculate_totals();
        $order->save();

        return $order;
    }

    private function setOrderPayContext(WC_Order $order): void
    {
        global $wp;

        $wp->query_vars['order-pay'] = $order->get_id();
        add_filter('woocommerce_is_checkout', '__return_true');
        add_filter('woocommerce_is_checkout_pay_page', '__return_true');
    }

    private function runOrderPayAction(WC_Order $order, int $customerId, array $post = [], ?string $key = null): void
    {
        global $wp;

        $originalGet = $_GET;
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $originalQueryVars = $wp->query_vars;
        $originalUser = get_current_user_id();
        $outputBufferLevel = ob_get_level();
        wc_clear_notices();
        wp_set_current_user($customerId);
        $_GET = ['key' => $key ?? $order->get_order_key()];
        $_POST = array_replace([
            'woocommerce_pay' => '1',
            'woocommerce-pay-nonce' => wp_create_nonce('woocommerce-pay'),
        ], $post);
        $_REQUEST = $_GET + $_POST;
        $wp->query_vars['order-pay'] = $order->get_id();

        try {
            \WC_Form_Handler::pay_action();
        } finally {
            while (ob_get_level() > $outputBufferLevel) {
                ob_end_clean();
            }
            $_GET = $originalGet;
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
            $wp->query_vars = $originalQueryVars;
            wp_set_current_user($originalUser);
        }
    }

    private function runOrderPayActionAndCaptureRedirect(WC_Order $order, int $customerId, array $post = []): string
    {
        try {
            $this->runOrderPayAction($order, $customerId, $post);
        } catch (RedirectIntercept $intercept) {
            return $intercept->location;
        }

        self::fail('The order-pay redirect was not intercepted.');
    }
}
