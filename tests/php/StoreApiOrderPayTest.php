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
