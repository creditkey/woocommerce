<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Session_Handler;
use WP_REST_Request;
use WP_REST_Response;

final class StoreApiClient
{
    private int $customerId;
    private ?WC_Session_Handler $session = null;

    public function __construct(int $customerId = 0)
    {
        $this->customerId = $customerId;
    }

    public function addToCart(int $productId, int $quantity = 1): WP_REST_Response
    {
        return $this->request('POST', '/wc/store/v1/cart/add-item', ['id' => $productId, 'quantity' => $quantity]);
    }

    public function checkout(array $overrides = []): WP_REST_Response
    {
        $address = [
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
            'phone' => '4155550100',
        ];
        $customer = $this->customerId ? get_userdata($this->customerId) : false;
        return $this->request('POST', '/wc/store/v1/checkout', array_replace([
            'payment_method' => 'credit_key',
            'billing_address' => $address + ['email' => $customer ? $customer->user_email : 'customer@example.invalid'],
            'shipping_address' => $address,
        ], $overrides));
    }

    public function payForOrder(int $orderId, array $overrides = []): WP_REST_Response
    {
        $address = [
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
            'phone' => '4155550100',
        ];
        $customer = $this->customerId ? get_userdata($this->customerId) : false;

        return $this->request('POST', '/wc/store/v1/checkout/' . $orderId, array_replace([
            'payment_method' => 'credit_key',
            'billing_address' => $address + ['email' => $customer ? $customer->user_email : 'customer@example.invalid'],
            'shipping_address' => $address,
        ], $overrides));
    }

    public function request(string $method, string $route, array $body = []): WP_REST_Response
    {
        global $wp_filter, $wp_actions;

        rest_get_server();
        $hooks = array_map(static function (\WP_Hook $hook): \WP_Hook { return clone $hook; }, $wp_filter);
        $wc = WC();
        $original = [$wc->session, $wc->cart, $wc->customer];
        $previousCart = $wc->cart;
        $pauseCartUpdates = $previousCart && method_exists(\WC_Cart_Session::class, 'set_updates_enabled_for_cart')
            && \WC_Cart_Session::are_updates_enabled_for_cart($previousCart);
        $originalUser = get_current_user_id();
        $originalCartLoads = $wp_actions['woocommerce_load_cart_from_session'] ?? null;
        $originalCookies = $_COOKIE;
        $_COOKIE = [];

        try {
            if ($pauseCartUpdates) {
                \WC_Cart_Session::set_updates_enabled_for_cart($previousCart, false);
            }
            wp_set_current_user($this->customerId);
            if ($this->session === null) {
                $this->session = new WC_Session_Handler();
                $this->session->init_session_cookie();
            }
            [$wc->session, $wc->cart, $wc->customer] = [$this->session, null, null];
            unset($wp_actions['woocommerce_load_cart_from_session']);
            $wc->initialize_cart();

            $request = new WP_REST_Request($method, $route);
            $request->set_header('Nonce', wp_create_nonce('wc_store_api'));
            if (in_array($method, ['GET', 'HEAD'], true)) {
                $request->set_query_params($body);
            } else {
                $request->set_header('Content-Type', 'application/json');
                $request->set_body(wp_json_encode($body, JSON_THROW_ON_ERROR));
            }
            $response = rest_do_request($request);
            $this->session->save_data();
            return $response;
        } finally {
            if ($pauseCartUpdates) {
                \WC_Cart_Session::set_updates_enabled_for_cart($previousCart, true);
            }
            [$wc->session, $wc->cart, $wc->customer] = $original;
            if ($originalCartLoads === null) {
                unset($wp_actions['woocommerce_load_cart_from_session']);
            } else {
                $wp_actions['woocommerce_load_cart_from_session'] = $originalCartLoads;
            }
            $_COOKIE = $originalCookies;
            $wp_filter = $hooks;
            wp_set_current_user($originalUser);
        }
    }
}
