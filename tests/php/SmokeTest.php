<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;
use WC_Order_Refund;

/** @group smoke */
final class SmokeTest extends CkTestCase
{
    public function test_classic_gateway_begins_checkout_for_a_hundred_dollar_order(): void
    {
        $order = $this->createCheckoutOrder();

        $result = $this->gateway()->process_payment($order->get_id());

        self::assertSame('success', $result['result']);
        self::assertSame('https://staging.creditkey.com/app/fake-checkout/1', $result['redirect']);
        $beginCheckout = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $beginCheckout);
        self::assertSame('100.00', $beginCheckout[0]['body']['charges']['grand_total']);
    }

    public function test_store_api_checkout_returns_the_credit_key_redirect(): void
    {
        $product = $this->createProduct();
        $storeApi = new StoreApiClient($this->createCustomer());

        self::assertSame(201, $storeApi->addToCart($product->get_id())->get_status());
        $response = $storeApi->checkout();

        self::assertSame(200, $response->get_status());
        self::assertSame(
            'https://staging.creditkey.com/app/fake-checkout/1',
            $response->get_data()['payment_result']['redirect_url']
        );
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_credit_key_return_url_completes_checkout_and_redirects_to_order_received(): void
    {
        $order = $this->createCheckoutOrder();
        $this->gateway()->process_payment($order->get_id());
        $beginCheckout = CreditKeyFake::calls('/ecomm/begin_checkout');

        $redirect = WebhookRunner::followReturnUrl($beginCheckout[0]['body']['return_url'], 'ck_123');
        $persistedOrder = wc_get_order($order->get_id());

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertNotFalse($persistedOrder);
        self::assertTrue($persistedOrder->is_paid());
        self::assertSame($persistedOrder->get_checkout_order_received_url(), $redirect['location']);
    }

    public function test_completing_a_paid_physical_order_confirms_it_once(): void
    {
        $order = $this->createCheckoutOrder();
        $this->markPaid($order);

        $order->update_status('completed');

        self::assertCount(1, CreditKeyFake::calls('/ecomm/confirm_order'));
    }

    public function test_refunding_a_confirmed_order_sends_the_refund_payment_once(): void
    {
        $order = $this->createCheckoutOrder();
        $this->markPaid($order);
        $this->markConfirmed($order);

        $refund = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => 40.00,
            'reason' => 'Smoke refund',
            'refund_payment' => true,
        ]);

        self::assertInstanceOf(WC_Order_Refund::class, $refund);
        $refundCalls = CreditKeyFake::calls('/ecomm/refund');
        self::assertCount(1, $refundCalls);
        self::assertSame('40', $refundCalls[0]['body']['amount']);
    }

    private function createCheckoutOrder(): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->add_product($this->createProduct());
        $order->set_address([
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'address_1' => '100 Main St',
            'city' => 'San Francisco',
            'state' => 'CA',
            'postcode' => '94105',
            'country' => 'US',
            'email' => 'customer@example.invalid',
            'phone' => '4155550100',
        ], 'billing');
        $order->set_address([
            'first_name' => 'Test',
            'last_name' => 'Customer',
            'address_1' => '100 Main St',
            'city' => 'San Francisco',
            'state' => 'CA',
            'postcode' => '94105',
            'country' => 'US',
        ], 'shipping');
        $order->calculate_totals();
        $order->save();

        return $order;
    }
}
