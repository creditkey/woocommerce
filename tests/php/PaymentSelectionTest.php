<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class PaymentSelectionTest extends CkTestCase
{
    use OrderPayActions;

    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'block' => ['block'], 'order pay' => ['order_pay']];
    }

    /** @dataProvider surfaces */
    public function test_checkout_starts_with_nothing_selected_when_the_store_asks_for_it(string $surface): void
    {
        $this->requiresWooCommerce('11.4.0');
        $customerId = $this->createCustomer();
        $this->enableTestCardGateway();
        $this->startWithNoPaymentSelection();

        self::assertSame('', $this->startingMethod($surface, $customerId));
        self::assertArrayHasKey('credit_key', WC()->payment_gateways()->get_available_payment_gateways());
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    /** @dataProvider surfaces */
    public function test_first_listed_gateway_is_the_default_without_a_saved_card(string $surface): void
    {
        $customerId = $this->createCustomer();
        $this->enableTestCardGateway();
        self::assertSame('ck_test_card', $this->startingMethod($surface, $customerId));

        $this->enableTestCardGateway(false);
        self::assertSame('credit_key', $this->startingMethod($surface, $customerId));
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    /** @dataProvider surfaces */
    public function test_checkout_starts_on_the_saved_card_of_another_gateway(string $surface): void
    {
        $customerId = $this->createCustomer();
        $this->enableTestCardGateway(false);
        $this->saveDefaultCard($customerId);

        $expected = $surface !== 'block' && version_compare(WC()->version, '11.4.0', '<') ? 'credit_key' : 'ck_test_card';
        self::assertSame($expected, $this->startingMethod($surface, $customerId));
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    /** @dataProvider surfaces */
    public function test_paying_with_another_method_makes_no_credit_key_call(string $surface): void
    {
        $this->enableTestCardGateway();
        [$order, $redirect] = $this->submit($surface, 'ck_test_card');
        self::assertInstanceOf(\WC_Order::class, $order);
        self::assertTrue($order->is_paid());
        self::assertSame('ck_test_card', $order->get_payment_method());
        self::assertSame($order->get_checkout_order_received_url(), $redirect);
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    /** @dataProvider surfaces */
    public function test_submitting_without_a_method_is_refused_and_makes_no_credit_key_call(string $surface): void
    {
        $this->enableTestCardGateway();
        $this->startWithNoPaymentSelection();
        [$order, $redirect] = $this->submit($surface, '');
        self::assertTrue(!$order || !$order->is_paid());
        self::assertSame('', $redirect);
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    /** @dataProvider surfaces */
    public function test_choosing_credit_key_from_no_selection_starts_exactly_one_checkout(string $surface): void
    {
        $this->enableTestCardGateway();
        $this->startWithNoPaymentSelection();
        [$order, $redirect] = $this->submit($surface, 'credit_key');
        self::assertSame('credit_key', $order->get_payment_method());
        $this->assertSingleCreditKeyStart('100.00', $redirect);
    }

    public static function preassignedMethods(): array
    {
        return [['credit_key'], ['ck_test_card']];
    }

    /** @dataProvider preassignedMethods */
    public function test_admin_created_order_paid_with_the_card_makes_no_credit_key_call(string $preassigned): void
    {
        $this->enableTestCardGateway();
        $customerId = $this->createCustomer();
        foreach (['order_pay', 'store_api'] as $surface) {
            $order = $this->createAdminOrder($customerId, $preassigned);
            if ($surface === 'order_pay') {
                $this->setOrderPayContext($order);
                $this->payLink($order, $customerId, 'ck_test_card');
            } else {
                $this->assertSuccessfulStoreResponse((new StoreApiClient($customerId))->payForOrder(
                    $order->get_id(), ['key' => $order->get_order_key(), 'payment_method' => 'ck_test_card']
                ));
            }
            $saved = wc_get_order($order->get_id());
            self::assertTrue($saved->is_paid());
            self::assertSame('ck_test_card', $saved->get_payment_method());
        }
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    public function test_admin_created_credit_key_order_starts_one_checkout_for_the_order_total(): void
    {
        $this->enableTestCardGateway();
        $customerId = $this->createCustomer();
        $order = $this->createAdminOrder($customerId, 'credit_key', '125.50');
        WC()->cart->empty_cart();
        $this->setOrderPayContext($order);
        $this->assertSingleCreditKeyStart('125.50', $this->payLink($order, $customerId, 'credit_key'));
        self::assertSame($order->get_checkout_payment_url(), CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['cancel_url']);
    }

    public function test_admin_created_credit_key_order_with_no_selection_requires_a_choice(): void
    {
        $this->enableTestCardGateway();
        $this->startWithNoPaymentSelection();
        $customerId = $this->createCustomer();
        $order = $this->createAdminOrder($customerId, 'credit_key');
        $this->setOrderPayContext($order);
        WC()->session->set('chosen_payment_method', '');
        self::assertSame('', $this->chosenGatewayId(WC()->payment_gateways()->get_available_payment_gateways()));
        self::assertSame('', $this->payLink($order, $customerId, ''));
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    public function test_stale_credit_key_choice_is_dropped_when_the_cart_falls_to_the_minimum(): void
    {
        $this->enableTestCardGateway();
        $this->configureGateway(['min_checkout' => 75]);
        add_filter('woocommerce_is_checkout', '__return_true');
        $customerId = $this->createCustomer();
        $client = new StoreApiClient($customerId);
        $product = $this->createProduct(['regular_price' => '40.00', 'virtual' => true]);
        $cart = $this->assertSuccessfulStoreResponse($client->addToCart($product->get_id(), 2), 201);
        self::assertContains('credit_key', $cart['payment_methods']);
        $line = $cart['items'][0]['key'];
        $selection = $this->assertSuccessfulStoreResponse($client->request('PUT', '/wc/store/v1/checkout', ['payment_method' => 'credit_key']));
        self::assertSame('credit_key', $selection['payment_method']);

        $cart = $this->assertSuccessfulStoreResponse($client->request('POST', '/wc/store/v1/cart/update-item', ['key' => $line, 'quantity' => 1]));
        self::assertSame('4000', $cart['totals']->total_price);
        self::assertNotContains('credit_key', $cart['payment_methods']);
        $draftHint = $this->assertSuccessfulStoreResponse($client->request('GET', '/wc/store/v1/checkout'))['payment_method'];
        self::assertSame('credit_key', $draftHint);
        if (version_compare(WC()->version, '11.4.0', '>=')) {
            $this->startWithNoPaymentSelection();
            $checkout = $this->assertSuccessfulStoreResponse($client->request('GET', '/wc/store/v1/checkout'));
            self::assertSame('', $checkout['payment_method']);
        }
        $this->assertBlocksNeedsPaymentChoice($client);
        $this->assertNoPayment($customerId);
        $cart = $this->assertSuccessfulStoreResponse($client->request('POST', '/wc/store/v1/cart/update-item', ['key' => $line, 'quantity' => 2]));
        self::assertContains('credit_key', $cart['payment_methods']);
    }

    /** @dataProvider surfaces */
    public function test_disabled_saved_card_gateway_does_not_start_credit_key(string $surface): void
    {
        $this->enableTestCardGateway();
        $customerId = $this->createCustomer();
        $this->saveDefaultCard($customerId);
        WC()->payment_gateways()->payment_gateways()['ck_test_card']->enabled = 'no';
        self::assertArrayNotHasKey('ck_test_card', WC()->payment_gateways()->get_available_payment_gateways());
        if ($surface === 'block') {
            $client = new StoreApiClient($customerId);
            $cart = $this->assertSuccessfulStoreResponse($client->addToCart($this->createProduct(['virtual' => true])->get_id()), 201);
            self::assertNotContains('ck_test_card', $cart['payment_methods']);
            $checkout = $this->assertSuccessfulStoreResponse($client->request('GET', '/wc/store/v1/checkout'));
            self::assertSame('ck_test_card', $checkout['payment_method']);
            $this->assertBlocksNeedsPaymentChoice($client);
        } else {
            wp_set_current_user($customerId);
            if ($surface === 'classic') {
                $this->fillCart();
            } else {
                $order = $this->createClassicOrder('100.00', $customerId);
                $this->setOrderPayContext($order);
            }
            $available = WC()->payment_gateways()->get_available_payment_gateways();
            self::assertSame('credit_key', $this->chosenGatewayId($available));
            if (version_compare(WC()->version, '11.4.0', '>=')) {
                $this->startWithNoPaymentSelection();
                self::assertSame('', $this->chosenGatewayId($available));
                if ($surface === 'classic') {
                    [$order, $redirect] = $this->submitClassic('');
                } else {
                    $redirect = $this->payLink($order, $customerId, '');
                }
                self::assertSame('', $redirect);
                self::assertTrue(!$order || !wc_get_order($order->get_id())->is_paid());
            }
        }
        $this->assertNoPayment($customerId);
    }

    private function assertBlocksNeedsPaymentChoice(StoreApiClient $client): void
    {
        $response = $client->checkout(['payment_method' => '']);
        self::assertSame(400, $response->get_status(), wp_json_encode($response->get_data()));
        self::assertSame('woocommerce_rest_checkout_missing_payment_method', $response->get_data()['code']);
    }

    private function assertNoPayment(int $customerId): void
    {
        self::assertSame([], wc_get_orders(['customer_id' => $customerId, 'status' => wc_get_is_paid_statuses()]));
        self::assertSame([], $this->creditKeyFinancialCalls());
    }

    private function createAdminOrder(int $customerId, string $method, string $price = '100.00'): \WC_Order
    {
        $order = $this->createClassicOrder($price, $customerId);
        $order->set_created_via('admin');
        $order->set_payment_method($method);
        $order->save();
        return $order;
    }

    private function assertSingleCreditKeyStart(string $total, string $redirect): void
    {
        self::assertSame('https://staging.creditkey.com/app/fake-checkout/1', $redirect);
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame($total, $calls[0]['body']['charges']['grand_total']);
    }

    private function submit(string $surface, string $method, ?int $customerId = null): array
    {
        $customerId ??= $this->createCustomer();
        if ($surface === 'order_pay') {
            $order = $this->createClassicOrder('100.00', $customerId);
            $this->setOrderPayContext($order);
            $redirect = $this->payLink($order, $customerId, $method);
            return [wc_get_order($order->get_id()), $redirect];
        }
        if ($surface === 'block') {
            $client = new StoreApiClient($customerId);
            $this->assertSuccessfulStoreResponse($client->addToCart($this->createProduct(['virtual' => true])->get_id()), 201);
            $draft = $this->assertSuccessfulStoreResponse($client->request('GET', '/wc/store/v1/checkout'));
            $response = $client->checkout(['payment_method' => $method]);
            if ($method === '') {
                self::assertGreaterThanOrEqual(400, $response->get_status());
                return [wc_get_order($draft['order_id']), ''];
            }
            $checkout = $this->assertSuccessfulStoreResponse($response);
            return [wc_get_order($checkout['order_id']), $checkout['payment_result']['redirect_url']];
        }
        wp_set_current_user($customerId);
        $this->fillCart();
        return $this->submitClassic($method);
    }

    private function payLink(\WC_Order $order, int $customerId, string $method): string
    {
        if ($method === '') {
            $this->runOrderPayAction($order, $customerId);
            self::assertSame('Please select a payment method.', wc_get_notices('error')[0]['notice']);
            return '';
        }
        $capture = static function (string $location): string {
            throw new RedirectIntercept($location);
        };
        add_filter('wp_redirect', $capture);
        try {
            return $this->runOrderPayActionAndCaptureRedirect($order, $customerId, ['payment_method' => $method]);
        } finally {
            remove_filter('wp_redirect', $capture);
        }
    }

    private function submitClassic(string $method): array
    {
        wc_clear_notices();
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $orderId = 0;
        $captureOrder = static function (int $createdOrderId) use (&$orderId): void {
            $orderId = $createdOrderId;
        };
        $captureResult = static function (array $result): array {
            throw new CheckoutResultIntercept($result);
        };
        $captureRedirect = static function (string $location): string {
            throw new RedirectIntercept($location);
        };
        add_action('woocommerce_checkout_order_processed', $captureOrder);
        add_filter('woocommerce_payment_successful_result', $captureResult);
        add_filter('wp_redirect', $captureRedirect);
        $_POST = $_REQUEST = [
            'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
            'payment_method' => $method,
            'billing_first_name' => 'Test', 'billing_last_name' => 'Customer', 'billing_address_1' => '100 Main St',
            'billing_city' => 'San Francisco', 'billing_state' => 'CA', 'billing_postcode' => '94105', 'billing_country' => 'US',
            'billing_email' => 'customer@example.invalid', 'billing_phone' => '4155550100',
        ];
        try {
            WC()->checkout()->process_checkout();
            self::assertSame('Please select a payment method.', wc_get_notices('error')[0]['notice']);
            return [wc_get_order($orderId), ''];
        } catch (CheckoutResultIntercept $result) {
            return [wc_get_order($orderId), $result->result['redirect']];
        } catch (RedirectIntercept $result) {
            return [wc_get_order($orderId), $result->location];
        } finally {
            remove_action('woocommerce_checkout_order_processed', $captureOrder);
            remove_filter('woocommerce_payment_successful_result', $captureResult);
            remove_filter('wp_redirect', $captureRedirect);
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
        }
    }

    private function startingMethod(string $surface, int $customerId): string
    {
        wp_set_current_user($customerId);
        WC()->session->set('chosen_payment_method', '');
        remove_filter('woocommerce_is_checkout_pay_page', '__return_true');
        unset($GLOBALS['wp']->query_vars['order-pay']);
        if ($surface === 'order_pay') {
            $this->setOrderPayContext($this->createClassicOrder('100.00', $customerId));
        } elseif ($surface === 'classic') {
            $this->fillCart();
        } else {
            $client = new StoreApiClient($customerId);
            $cart = $this->assertSuccessfulStoreResponse($client->addToCart($this->createProduct(['virtual' => true])->get_id()), 201);
            $card = WC()->payment_gateways()->payment_gateways()['ck_test_card'];
            self::assertSame($card->enabled === 'yes', in_array('ck_test_card', $cart['payment_methods'], true));
            return $this->assertSuccessfulStoreResponse($client->request('GET', '/wc/store/v1/checkout'))['payment_method'];
        }

        return $this->chosenGatewayId(WC()->payment_gateways()->get_available_payment_gateways());
    }

    private function fillCart(): void
    {
        WC()->cart->empty_cart();
        WC()->cart->add_to_cart($this->createProduct(['virtual' => true])->get_id());
        WC()->cart->calculate_totals();
        add_filter('woocommerce_is_checkout', '__return_true');
    }

    private function assertSuccessfulStoreResponse(\WP_REST_Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->get_status(), wp_json_encode($response->get_data()));
        return $response->get_data();
    }
}
