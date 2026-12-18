<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class StoreApiCheckoutTest extends CkTestCase
{
    public function test_stale_persisted_session_post_returns_409_then_fresh_retry_uses_current_total(): void
    {
        $this->requiresWooCommerce('11.3.0');
        $customerId = $this->createCustomer();
        $product = $this->createProduct(['virtual' => true]);
        $staleClient = new StoreApiClient($customerId);
        self::assertSame(201, $staleClient->addToCart($product->get_id())->get_status());

        $stale = $this->checkoutAfterOtherTabAddsItem($customerId, $product->get_id(), [$staleClient, 'checkout']);

        self::assertSame(409, $stale->get_status(), wp_json_encode($stale->get_data()));
        self::assertSame('woocommerce_rest_checkout_session_changed', $stale->get_data()['code']);
        self::assertArrayNotHasKey('redirect_url', $stale->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));

        $fresh = (new StoreApiClient($customerId))->checkout(['expected_total' => '20000']);
        self::assertSame(200, $fresh->get_status(), wp_json_encode($fresh->get_data()));
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame('200.00', $calls[0]['body']['charges']['grand_total']);
        self::assertSame('200.00', wc_get_order($fresh->get_data()['order_id'])->get_total());
    }

    public function test_checkout_get_with_stale_session_keeps_existing_draft(): void
    {
        $this->requiresWooCommerce('11.3.2');
        $customerId = $this->createCustomer();
        $client = new StoreApiClient($customerId);
        $product = $this->createProduct(['virtual' => true]);
        $draft = $this->createCreditKeyOrder(['customer_id' => $customerId, 'status' => 'checkout-draft']);
        $draft->add_product($product, 2);
        $draft->calculate_totals();

        $seedDraftReference = static function ($response) use ($draft) {
            WC()->session->set('store_api_draft_order', $draft->get_id());
            return $response;
        };
        add_filter('rest_request_after_callbacks', $seedDraftReference);
        try {
            self::assertSame(201, $client->addToCart($product->get_id())->get_status());
        } finally {
            remove_filter('rest_request_after_callbacks', $seedDraftReference);
        }

        $response = $this->checkoutAfterOtherTabAddsItem($customerId, $product->get_id(), static function () use ($client) {
            return $client->request('GET', '/wc/store/v1/checkout');
        });

        self::assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        self::assertSame($draft->get_id(), $response->get_data()['order_id']);
        $saved = wc_get_order($draft->get_id());
        self::assertSame('checkout-draft', $saved->get_status());
        self::assertSame('200.00', $saved->get_total());
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    private function checkoutAfterOtherTabAddsItem(int $customerId, int $productId, callable $checkout): \WP_REST_Response
    {
        $changeCart = static function ($response, array $handler, \WP_REST_Request $request) use ($customerId, $productId, &$changeCart) {
            if ($request->get_route() === '/wc/store/v1/checkout') {
                remove_filter('rest_request_before_callbacks', $changeCart, 10);
                $otherTab = new StoreApiClient($customerId);
                self::assertSame(201, $otherTab->addToCart($productId)->get_status());
            }
            return $response;
        };
        add_filter('rest_request_before_callbacks', $changeCart, 10, 3);
        try {
            return $checkout();
        } finally {
            remove_filter('rest_request_before_callbacks', $changeCart, 10);
        }
    }

    public function test_expected_total_mismatch_returns_409_without_starting_credit_key_then_fresh_retry_uses_current_total(): void
    {
        $product = $this->createProduct(['regular_price' => '100.00']);
        $customerId = $this->createCustomer();
        $staleClient = new StoreApiClient($customerId);

        self::assertSame(201, $staleClient->addToCart($product->get_id())->get_status());
        $mismatch = $staleClient->checkout(['expected_total' => '1']);

        self::assertSame(409, $mismatch->get_status());
        self::assertSame('woocommerce_rest_checkout_total_mismatch', $mismatch->get_data()['code']);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));

        $retry = (new StoreApiClient($customerId))->checkout(['expected_total' => '10000']);

        self::assertSame(200, $retry->get_status());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertSame('100.00', CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['charges']['grand_total']);
    }

    /** @dataProvider unavailablePaymentMethods */
    public function test_missing_or_unknown_payment_method_is_rejected(string $paymentMethod): void
    {
        $product = $this->createProduct(['regular_price' => '100.00']);
        $storeApi = new StoreApiClient($this->createCustomer());
        self::assertSame(201, $storeApi->addToCart($product->get_id())->get_status());

        $response = $storeApi->checkout(['payment_method' => $paymentMethod]);

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public static function unavailablePaymentMethods(): array
    {
        return ['missing' => [''], 'unknown' => ['unknown_test_gateway']];
    }

    /** @dataProvider invalidAddresses */
    public function test_invalid_address_is_rejected_without_payment(string $field, string $value): void
    {
        $client = new StoreApiClient($this->createCustomer());
        $product = $this->createProduct(['virtual' => true]);
        self::assertSame(201, $client->addToCart($product->get_id())->get_status());
        $address = [
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
            'email' => 'customer@example.invalid', 'phone' => '4155550100',
        ];
        $address[$field] = $value;

        $response = $client->checkout(['billing_address' => $address]);

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertLessThan(500, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public static function invalidAddresses(): array
    {
        return ['country' => ['country', 'ZZ'], 'state' => ['state', 'ZZ'], 'postcode' => ['postcode', 'not-a-zip']];
    }

    public function test_invalid_quantity_is_rejected_then_accepted_quantity_drives_charge(): void
    {
        $client = new StoreApiClient($this->createCustomer());
        $product = $this->createProduct(['virtual' => true]);
        $rejected = $client->request('POST', '/wc/store/v1/cart/add-item', [
            'id' => $product->get_id(), 'quantity' => 'invalid',
        ]);
        self::assertSame(400, $rejected->get_status());
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertSame(201, $client->addToCart($product->get_id())->get_status());

        $checkout = $client->checkout(['expected_total' => '10000']);

        self::assertSame(200, $checkout->get_status(), wp_json_encode($checkout->get_data()));
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame('100.00', $calls[0]['body']['charges']['grand_total']);
    }

    public function test_removing_all_coupons_recalculates_checkout_totals(): void
    {
        $this->requiresWooCommerce('11.3.1');
        [$client] = $this->cartWithCoupon();
        $deleted = $client->request('DELETE', '/wc/store/v1/cart/coupons');
        self::assertSame(200, $deleted->get_status(), wp_json_encode($deleted->get_data()));
        $cart = $client->request('GET', '/wc/store/v1/cart');
        self::assertSame('10000', $cart->get_data()['totals']->total_price);
        self::assertSame([], $cart->get_data()['coupons']);

        $this->assertCheckoutUsesCartTotal($client, '10000', '100.00');
    }

    public function test_shipping_rate_no_longer_available_refreshes_totals(): void
    {
        $zone = new \WC_Shipping_Zone();
        $zone->set_zone_name('Harness shipping');
        $zone->add_location('US:CA', 'state');
        $zone->save();
        $flatRate = $zone->add_shipping_method('flat_rate');
        $replacementRate = $zone->add_shipping_method('flat_rate');
        update_option('woocommerce_flat_rate_' . $flatRate . '_settings', ['cost' => '12.00']);
        update_option('woocommerce_flat_rate_' . $replacementRate . '_settings', ['cost' => '5.00']);
        \WC_Cache_Helper::get_transient_version('shipping', true);

        $client = new StoreApiClient($this->createCustomer());
        $product = $this->createProduct();
        $address = [
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
            'email' => 'customer@example.invalid', 'phone' => '4155550100',
        ];

        try {
            self::assertSame(201, $client->addToCart($product->get_id())->get_status());
            $customer = $client->request('POST', '/wc/store/v1/cart/update-customer', [
                'shipping_address' => $address, 'billing_address' => $address,
            ]);
            self::assertSame(200, $customer->get_status(), wp_json_encode($customer->get_data()));
            $selected = $client->request('POST', '/wc/store/v1/cart/select-shipping-rate', [
                'package_id' => 0, 'rate_id' => 'flat_rate:' . $flatRate,
            ]);
            self::assertSame(200, $selected->get_status(), wp_json_encode($selected->get_data()));
            self::assertSame('11200', $selected->get_data()['totals']->total_price);

            $zone->delete_shipping_method($flatRate);
            \WC_Cache_Helper::get_transient_version('shipping', true);
            $address['postcode'] = '94105-1234';
            $refreshed = $client->request('POST', '/wc/store/v1/cart/update-customer', [
                'shipping_address' => $address, 'billing_address' => $address,
            ]);
            self::assertSame(200, $refreshed->get_status(), wp_json_encode($refreshed->get_data()));
            $replacement = $client->request('POST', '/wc/store/v1/cart/select-shipping-rate', [
                'package_id' => 0, 'rate_id' => 'flat_rate:' . $replacementRate,
            ]);
            self::assertSame(200, $replacement->get_status(), wp_json_encode($replacement->get_data()));
            self::assertSame('10500', $replacement->get_data()['totals']->total_price);
            $checkout = $client->checkout(['shipping_address' => $address, 'billing_address' => $address, 'expected_total' => '10500']);
            self::assertSame(200, $checkout->get_status(), wp_json_encode($checkout->get_data()));
            $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
            self::assertCount(1, $calls);
            self::assertSame('105.00', $calls[0]['body']['charges']['grand_total']);
            $order = wc_get_order($checkout->get_data()['order_id']);
            self::assertSame('105.00', $order->get_total());
            self::assertSame((int) $replacementRate, (int) array_values($order->get_shipping_methods())[0]->get_instance_id());
        } finally {
            $zone->delete(true);
            \WC_Cache_Helper::get_transient_version('shipping', true);
        }
    }

    public function test_coupons_disabled_with_existing_coupon(): void
    {
        [$client, $coupon] = $this->cartWithCoupon();
        add_filter('woocommerce_coupons_enabled', '__return_false');
        try {
            $offerAgain = $client->request('POST', '/wc/store/v1/cart/apply-coupon', ['code' => $coupon]);
            self::assertSame(404, $offerAgain->get_status());
            self::assertSame('woocommerce_rest_cart_coupon_disabled', $offerAgain->get_data()['code']);
            self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
            $cart = $client->request('GET', '/wc/store/v1/cart');
            self::assertSame(200, $cart->get_status());
            $cents = $cart->get_data()['totals']->total_price;
            self::assertContains($cents, ['9000', '10000']);
            $this->assertCheckoutUsesCartTotal($client, $cents, $cents === '9000' ? '90.00' : '100.00');
        } finally {
            remove_filter('woocommerce_coupons_enabled', '__return_false');
        }
    }

    private function cartWithCoupon(): array
    {
        $client = new StoreApiClient($this->createCustomer());
        $product = $this->createProduct(['virtual' => true]);
        $coupon = new \WC_Coupon();
        $coupon->set_code('compat-fixed-' . $product->get_id());
        $coupon->set_discount_type('fixed_cart');
        $coupon->set_amount(10);
        $coupon->save();
        self::assertSame(201, $client->addToCart($product->get_id())->get_status());
        $cart = $client->request('POST', '/wc/store/v1/cart/apply-coupon', ['code' => $coupon->get_code()]);
        self::assertSame(200, $cart->get_status(), wp_json_encode($cart->get_data()));
        self::assertSame('9000', $cart->get_data()['totals']->total_price);
        return [$client, $coupon->get_code()];
    }

    private function assertCheckoutUsesCartTotal(StoreApiClient $client, string $cents, string $amount): void
    {
        $checkout = $client->checkout(['expected_total' => $cents]);
        self::assertSame(200, $checkout->get_status(), wp_json_encode($checkout->get_data()));
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame($amount, $calls[0]['body']['charges']['grand_total']);
        self::assertSame($amount, wc_get_order($checkout->get_data()['order_id'])->get_total());
    }

    public function test_checkout_only_begins_checkout_without_other_remote_writes(): void
    {
        $product = $this->createProduct(['regular_price' => '100.00']);
        $client = new StoreApiClient($this->createCustomer());
        self::assertSame(201, $client->addToCart($product->get_id())->get_status());

        $response = $client->checkout();

        self::assertSame(200, $response->get_status());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        foreach (['update_order', 'confirm_order', 'cancel_order', 'refund'] as $operation) {
            self::assertSame([], CreditKeyFake::calls('/ecomm/' . $operation));
        }
    }

    public function test_checkout_emits_no_deprecations_from_plugin_files(): void
    {
        $events = $this->recordCheckoutDeprecations();
        $pluginDirectory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        foreach ($events as $event) {
            $path = realpath($event['file']) ?: $event['file'];
            self::assertStringNotContainsString($pluginDirectory, $path, $event['message']);
        }
    }

    public function test_checkout_does_not_report_spl_object_storage_deprecation_on_php_85(): void
    {
        if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 5) {
            self::markTestSkipped('The SplObjectStorage::contains diagnostic is specific to PHP 8.5.');
        }
        $this->requiresWooCommerce('11.3.2');
        foreach ($this->recordCheckoutDeprecations() as $event) {
            self::assertStringNotContainsString('SplObjectStorage::contains', $event['message']);
        }
    }

    public function test_order_save_failure_stops_before_payment(): void
    {
        $this->requiresWooCommerce('11.3.0');
        $customerId = $this->createCustomer();
        $client = new StoreApiClient($customerId);
        $product = $this->createProduct(['regular_price' => '100.00']);
        self::assertSame(201, $client->addToCart($product->get_id())->get_status());

        $failedOrderId = 0;
        $failSave = static function (\WC_Order $order) use (&$failedOrderId): void {
            if ($order->get_created_via() === 'store-api' && $order->has_status('pending')) {
                $failedOrderId = $order->get_id();
                throw new \RuntimeException('Synthetic checkout order persistence failure');
            }
        };
        add_action('woocommerce_before_order_object_save', $failSave);
        try {
            $failed = $client->checkout();
        } finally {
            remove_action('woocommerce_before_order_object_save', $failSave);
        }

        self::assertGreaterThan(0, $failedOrderId);
        self::assertGreaterThanOrEqual(400, $failed->get_status());
        self::assertArrayNotHasKey('redirect_url', $failed->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertFalse(wc_get_order($failedOrderId)->is_paid());

        $retry = (new StoreApiClient($customerId))->checkout();

        self::assertSame(200, $retry->get_status());
        $retryOrderId = $retry->get_data()['order_id'];
        self::assertNotSame($failedOrderId, $retryOrderId);
        self::assertSame(100.0, (float) wc_get_order($retryOrderId)->get_total());
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame((string) $retryOrderId, $calls[0]['body']['remote_id']);
        self::assertSame('100.00', $calls[0]['body']['charges']['grand_total']);
    }

    public function test_below_minimum_cart_is_rejected_without_starting_credit_key(): void
    {
        $this->configureGateway(['min_checkout' => '100.00']);
        $product = $this->createProduct(['regular_price' => '100.00']);
        $storeApi = new StoreApiClient($this->createCustomer());
        self::assertSame(201, $storeApi->addToCart($product->get_id())->get_status());

        $response = $storeApi->checkout();

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_failed_checkout_does_not_leak_customer_or_order_state_into_a_second_store_api_request(): void
    {
        $firstCustomerId = $this->createCustomer(['user_email' => 'first@example.invalid']);
        $secondCustomerId = $this->createCustomer(['user_email' => 'second@example.invalid']);
        $firstProduct = $this->createProduct(['regular_price' => '100.00']);
        $secondProduct = $this->createProduct(['regular_price' => '125.50']);
        $firstClient = new StoreApiClient($firstCustomerId);
        $secondClient = new StoreApiClient($secondCustomerId);

        self::assertSame(201, $firstClient->addToCart($firstProduct->get_id())->get_status());
        self::assertSame(409, $firstClient->checkout(['expected_total' => '1'])->get_status());
        self::assertSame(201, $secondClient->addToCart($secondProduct->get_id())->get_status());

        $response = $secondClient->checkout(['expected_total' => '12550']);
        $request = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body'];

        self::assertSame(200, $response->get_status());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertSame('second@example.invalid', $request['billing_address']['email']);
        self::assertSame('125.50', $request['charges']['grand_total']);
        self::assertSame((string) $response->get_data()['order_id'], $request['remote_id']);

        $firstRetry = (new StoreApiClient($firstCustomerId))->checkout(['expected_total' => '10000']);
        self::assertSame(200, $firstRetry->get_status(), wp_json_encode($firstRetry->get_data()));
        $requests = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(2, $requests);
        self::assertNotSame($response->get_data()['order_id'], $firstRetry->get_data()['order_id']);
        self::assertSame((string) $firstRetry->get_data()['order_id'], $requests[1]['body']['remote_id']);
        self::assertSame('first@example.invalid', $requests[1]['body']['billing_address']['email']);
        self::assertSame('100.00', $requests[1]['body']['charges']['grand_total']);
    }

    /** @return list<array{message:string, file:string}> */
    private function recordCheckoutDeprecations(): array
    {
        $product = $this->createProduct();
        $client = new StoreApiClient($this->createCustomer());
        $recorder = new DeprecationRecorder();
        $recorder->start();
        try {
            self::assertSame(201, $client->addToCart($product->get_id())->get_status());
            self::assertSame(200, $client->checkout()->get_status());
        } finally {
            $events = $recorder->stop();
        }

        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        return $events;
    }
}
