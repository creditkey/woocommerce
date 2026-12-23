<?php

use CreditKey\Api;
use CreditKey\CartContents;
use CreditKey\Checkout;
use CreditKey\Models\CartItem;

final class WC_Credit_Key_Eligibility
{
    const CONNECT_TIMEOUT_MS = 1000;
    const TOTAL_TIMEOUT_MS = 2000;

    private static $results = [];

    public static function is_above_minimum($total, $min_total)
    {
        return (float) $total > (float) $min_total;
    }

    public static function cart_items_from_cart($cart)
    {
        $items = [];
        foreach ($cart->get_cart() as $line) {
            $product = $line['data'];
            $items[] = new CartItem(
                $product->get_id(), $product->get_title(), $product->get_price(),
                $product->get_sku(), $line['quantity'], null, null
            );
        }
        return $items;
    }

    public static function cache_key($api_url, $public_key, $customer_id, array $cart_items)
    {
        return hash('sha256', serialize([$api_url, $public_key, $customer_id, CartContents::buildFormCartItems($cart_items)]));
    }

    public static function is_displayed($api_url, $public_key, $shared_secret, array $cart_items, $customer_id, $on_error = null)
    {
        if (function_exists('apply_filters')) {
            $api_url = apply_filters('credit_key_eligibility_api_url', $api_url);
        }

        $key = self::cache_key($api_url, $public_key, $customer_id, $cart_items);
        if (isset(self::$results[$key])) {
            return self::$results[$key];
        }

        try {
            Api::configure($api_url, $public_key, $shared_secret);
            self::$results[$key] = Checkout::isDisplayedInCheckout($cart_items, $customer_id, [
                'connect_timeout_ms' => self::CONNECT_TIMEOUT_MS,
                'timeout_ms' => self::TOTAL_TIMEOUT_MS,
            ]);
        } catch (\Throwable $error) {
            self::$results[$key] = false;
            if (is_callable($on_error)) {
                $on_error($error);
            }
        }

        return self::$results[$key];
    }

    public static function reset()
    {
        self::$results = [];
    }
}
