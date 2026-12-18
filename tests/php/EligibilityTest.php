<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

final class EligibilityTest extends CkTestCase
{
    public function test_classic_gateway_is_hidden_when_total_equals_minimum_checkout(): void
    {
        $this->configureGateway(['min_checkout' => '100.00']);
        $this->setCheckoutCart($this->createProduct(['regular_price' => '100.00']));

        $available = $this->availableGateways();

        self::assertArrayNotHasKey('credit_key', $available);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout'));
    }

    public function test_classic_gateway_is_present_one_cent_over_minimum_checkout(): void
    {
        $this->configureGateway(['min_checkout' => '100.00']);
        $this->setCheckoutCart($this->createProduct(['regular_price' => '100.01']));

        $available = $this->availableGateways();

        self::assertArrayHasKey('credit_key', $available);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout'));
    }

    /** @dataProvider unavailableEligibilityResponses */
    public function test_classic_gateway_is_hidden_when_eligibility_api_is_unavailable(array $response): void
    {
        $this->setCheckoutCart($this->createProduct());
        CreditKeyFake::script('/ecomm/is_displayed_in_checkout', $response);

        self::assertArrayNotHasKey('credit_key', $this->availableGateways());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout'));
    }

    public function unavailableEligibilityResponses(): array
    {
        return [
            'api says false' => [['body' => ['is_displayed_in_checkout' => false]]],
            'server error' => [['status' => 500, 'body' => ['error' => 'Unavailable']]],
            'unauthorized' => [['status' => 401, 'body' => ['error' => 'Unauthorized']]],
            'curl error' => [['curl_error' => 'Connection refused']],
        ];
    }

    public function test_classic_eligibility_sends_guest_customer_id_zero(): void
    {
        wp_set_current_user(0);
        $this->setCheckoutCart($this->createProduct());

        $this->availableGateways();

        self::assertSame(0, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout')[0]['body']['remote_customer_id']);
    }

    public function test_classic_eligibility_sends_signed_in_customer_id(): void
    {
        $customerId = $this->createCustomer();
        wp_set_current_user($customerId);
        $this->setCheckoutCart($this->createProduct());

        $this->availableGateways();

        self::assertSame($customerId, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout')[0]['body']['remote_customer_id']);
    }

    public function test_order_pay_uses_the_order_total_and_items_when_cart_is_empty(): void
    {
        $this->configureGateway(['min_checkout' => '100.00']);
        $order = $this->createOrderWithProduct('100.01', 2);
        WC()->cart->empty_cart();
        $this->setOrderPayContext($order);

        $available = $this->gateway()->credit_key_gateway_enable_condition(['credit_key' => $this->gateway()]);
        $request = CreditKeyFake::calls('/ecomm/is_displayed_in_checkout')[0]['body'];

        self::assertArrayHasKey('credit_key', $available);
        self::assertSame($order->get_items()[key($order->get_items())]->get_product_id(), $request['cart_items'][0]['merchant_id']);
        self::assertSame(2, $request['cart_items'][0]['quantity']);
    }

    public function test_blocks_data_uses_a_float_minimum_and_calls_no_api_without_a_cart(): void
    {
        $this->configureGateway(['min_checkout' => '123.45']);
        $blocks = new \WC_Credit_Key_Blocks_Support();
        $blocks->initialize();
        $cart = WC()->cart;
        WC()->cart = null;

        try {
            $data = $blocks->get_payment_method_data();
        } finally {
            WC()->cart = $cart;
        }

        self::assertFalse($data['isEligible']);
        self::assertSame(123.45, $data['minCheckout']);
        self::assertSame([], CreditKeyFake::calls('/ecomm/is_displayed_in_checkout'));
    }

    private function setCheckoutCart($product): void
    {
        WC()->cart->empty_cart();
        WC()->cart->add_to_cart($product->get_id());
        WC()->cart->calculate_totals();
        add_filter('woocommerce_is_checkout', '__return_true');
    }

    private function availableGateways(): array
    {
        return $this->gateway()->credit_key_gateway_enable_condition(['credit_key' => $this->gateway()]);
    }

    private function setOrderPayContext(WC_Order $order): void
    {
        global $wp;

        $wp->query_vars['order-pay'] = $order->get_id();
        add_filter('woocommerce_is_checkout', '__return_true');
    }

    private function createOrderWithProduct(string $price, int $quantity): WC_Order
    {
        $product = $this->createProduct(['regular_price' => $price, 'sku' => 'ORDER-PAY-SKU']);
        $order = $this->createCreditKeyOrder();
        $order->add_product($product, $quantity);
        $order->calculate_totals();
        $order->save();

        return $order;
    }
}
