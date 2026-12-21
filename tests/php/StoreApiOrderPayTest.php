<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

final class StoreApiOrderPayTest extends CkTestCase
{
    public function test_pending_order_pay_uses_the_order_total_with_a_different_cart(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createPendingOrder($customerId, '125.50');
        $differentProduct = $this->createProduct(['regular_price' => '25.00']);
        $storeApi = new StoreApiClient($customerId);
        self::assertSame(201, $storeApi->addToCart($differentProduct->get_id())->get_status());

        $response = $storeApi->payForOrder($order->get_id());

        self::assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        self::assertSame('https://staging.creditkey.com/app/fake-checkout/1', $response->get_data()['payment_result']['redirect_url']);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertSame('125.50', CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['charges']['grand_total']);
    }

    public function test_paid_order_pay_is_rejected_without_starting_credit_key(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createPendingOrder($customerId, '125.50');
        $this->markPaid($order);

        $response = (new StoreApiClient($customerId))->payForOrder($order->get_id());

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_draft_order_pay_is_rejected_without_starting_credit_key(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createPendingOrder($customerId, '125.50');
        $order->update_status('checkout-draft');

        $response = (new StoreApiClient($customerId))->payForOrder($order->get_id());

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    /** @dataProvider retryCartStates */
    public function test_order_pay_reuses_order_when_shopper_returns_without_payment(bool $emptyCart): void
    {
        if ($emptyCart && version_compare(WC()->version, '11.3.1', '<')) {
            self::markTestSkipped('WooCommerce 11.3.1+ supplies the order-pay context during Store API gateway selection for an empty cart.');
        }
        $customerId = $this->createCustomer();
        $order = $this->createPendingOrder($customerId, '125.50');
        $client = new StoreApiClient($customerId);
        if (!$emptyCart) {
            $unrelatedProduct = $this->createProduct(['regular_price' => '25.00']);
            self::assertSame(201, $client->addToCart($unrelatedProduct->get_id())->get_status());
        }
        $first = $client->payForOrder($order->get_id());
        self::assertSame(200, $first->get_status(), wp_json_encode($first->get_data()));
        $begin = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $begin);
        $expectedCancel = version_compare(WC()->version, '11.3.1', '<')
            ? wc_get_checkout_url()
            : $order->get_checkout_payment_url();
        self::assertSame($expectedCancel, $begin[0]['body']['cancel_url']);
        self::assertFalse(wc_get_order($order->get_id())->is_paid());

        $retry = $client->payForOrder($order->get_id());

        self::assertSame(200, $retry->get_status(), wp_json_encode($retry->get_data()));
        $begin = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(2, $begin);
        self::assertSame((string) $order->get_order_number(), $begin[0]['body']['remote_id']);
        self::assertSame($begin[0]['body']['remote_id'], $begin[1]['body']['remote_id']);
        self::assertSame('125.50', $begin[1]['body']['charges']['grand_total']);
        self::assertSame($expectedCancel, $begin[1]['body']['cancel_url']);
    }

    public static function retryCartStates(): array
    {
        return ['different cart' => [false], 'empty cart' => [true]];
    }

    public function test_order_pay_by_another_customer_is_rejected_without_starting_credit_key(): void
    {
        $ownerId = $this->createCustomer();
        $order = $this->createPendingOrder($ownerId, '125.50');

        $response = (new StoreApiClient($this->createCustomer()))->payForOrder($order->get_id());

        self::assertSame(403, $response->get_status());
        self::assertArrayNotHasKey('redirect_url', $response->get_data()['payment_result'] ?? []);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    private function createPendingOrder(int $customerId, string $price): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->set_customer_id($customerId);
        $order->add_product($this->createProduct(['regular_price' => $price]));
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
}
