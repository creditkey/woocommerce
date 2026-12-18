<?php

declare(strict_types=1);

namespace CreditKeyTests;

use CreditKey\Api;
use CreditKey\Checkout;
use CreditKey\Exceptions\ApiUnauthorizedException;
use CreditKey\Exceptions\InvalidRequestException;
use CreditKey\Exceptions\OperationErrorException;
use CreditKey\Exceptions\UnknownOutcomeException;
use CreditKey\Models\Address;
use CreditKey\Models\CartItem;
use CreditKey\Models\Charges;
use CreditKey\Orders;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class SdkHttpIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        CreditKeyFake::reset();
        Api::configure(Api::STAGING, 'pk_test_harness', 'sk_test_harness');
    }

    public function test_credit_key_http_stub_is_active(): void
    {
        self::assertTrue(function_exists('CreditKey\\curl_exec'));
        self::assertTrue(Checkout::isDisplayedInCheckout([], 0));

        $calls = CreditKeyFake::journal();
        self::assertCount(1, $calls);
        self::assertSame('/ecomm/is_displayed_in_checkout', $calls[0]['path']);
        self::assertSame('POST', $calls[0]['method']);
        self::assertSame('pk_test_harness', $calls[0]['body']['public_key']);
        self::assertSame('sk_test_harness', $calls[0]['body']['shared_secret']);
        self::assertSame(0, $calls[0]['body']['remote_customer_id']);
    }

    public function test_begin_checkout_sends_the_order_amount_and_return_urls(): void
    {
        $address = new Address('Test', 'Buyer', 'Test Business', 'buyer@example.test', '100 Test St', '', 'Denver', 'CO', '80202', '5550100');
        $items = [new CartItem('item-1', 'Test item', 100, 'TEST-SKU', 1, '', '')];
        $charges = new Charges(100, 10, 8, 5, 113);
        $returnUrl = 'https://store.example.test/return';
        $cancelUrl = 'https://store.example.test/cancel';

        $redirect = Checkout::beginCheckout($items, $address, $address, $charges, 'wc-42', 7, $returnUrl, $cancelUrl, 'redirect');

        self::assertSame('https://staging.creditkey.com/app/fake-checkout/1', $redirect);
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame('wc-42', $calls[0]['body']['remote_id']);
        self::assertSame(113, $calls[0]['body']['charges']['grand_total']);
        self::assertSame($returnUrl, $calls[0]['body']['return_url']);
        self::assertSame($cancelUrl, $calls[0]['body']['cancel_url']);
    }

    public function test_completion_and_cancellation_use_the_given_checkout_id(): void
    {
        self::assertTrue(Checkout::completeCheckout('ck_complete'));
        self::assertTrue(Checkout::cancelCheckout('ck_cancel'));

        $calls = CreditKeyFake::journal();
        self::assertCount(2, $calls);
        self::assertSame('/ecomm/complete_checkout', $calls[0]['path']);
        self::assertSame('ck_complete', $calls[0]['body']['id']);
        self::assertSame('/ecomm/cancel_checkout', $calls[1]['path']);
        self::assertSame('ck_cancel', $calls[1]['body']['id']);
    }

    /** @dataProvider completionResponses */
    public function test_completion_classifies_the_service_response(array $response, ?bool $expected): void
    {
        CreditKeyFake::script('/ecomm/complete_checkout', $response);
        if ($expected === null) {
            $this->expectException(OperationErrorException::class);
        }
        try {
            self::assertSame($expected, Checkout::completeCheckout('ck_complete'));
        } finally {
            self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        }
    }

    public static function completionResponses(): array
    {
        $responses = [
            'matching acknowledgement' => [['body' => ['success' => true, 'id' => 'ck_complete']], true],
            'contradictory acknowledgement' => [['body' => ['success' => true, 'id' => 'ck_different']], null],
            'malformed acknowledgement id' => [['body' => ['success' => true, 'id' => []]], null],
            'matching negative acknowledgement' => [['body' => ['success' => false, 'id' => 'ck_complete']], false],
            'contradictory negative acknowledgement' => [['body' => ['success' => false, 'id' => 'ck_different']], null],
            'malformed negative acknowledgement id' => [['body' => ['success' => false, 'id' => []]], null],
            'legacy negative acknowledgement' => [['body' => ['success' => false]], false],
            'malformed conflict' => [['status' => 409, 'raw' => '{'], null],
            'wrong session' => [['status' => 409, 'body' => ['success' => false, 'result' => 'checkout_pending', 'id' => 'ck_different']], null],
            'wrong result' => [['status' => 409, 'body' => ['success' => false, 'result' => 'other', 'id' => 'ck_complete']], null],
            'non-boolean negative' => [['status' => 409, 'body' => ['success' => 'false', 'result' => 'checkout_pending', 'id' => 'ck_complete']], null],
        ];
        foreach (['checkout_pending', 'checkout_not_completed', 'pay_now_pending', 'pay_now_not_completed'] as $result) {
            $responses[$result] = [['status' => 409, 'body' => ['success' => false, 'result' => $result, 'id' => 'ck_complete']], false];
        }
        return $responses;
    }

    public function test_refund_sends_the_exact_order_id_and_amount(): void
    {
        $order = Orders::refund('ck_refund', 12.34);

        self::assertSame('ck_refund', $order->getOrderId());
        self::assertSame(12.34, $order->getRefundedAmount());
        $calls = CreditKeyFake::calls('/ecomm/refund');
        self::assertCount(1, $calls);
        self::assertSame('ck_refund', $calls[0]['body']['id']);
        self::assertSame(12.34, $calls[0]['body']['amount']);
    }

    /** @dataProvider incompleteRefundDetails */
    public function test_refund_rejects_incomplete_order_details(array $details): void
    {
        CreditKeyFake::script('/ecomm/refund', ['body' => $details + [
            'id' => 'ck_refund', 'status' => 'approved', 'amount' => 100,
            'refunded_amount' => 40, 'items' => [],
        ]]);

        $this->expectException(UnknownOutcomeException::class);
        Orders::refund('ck_refund', 40);
    }

    public static function incompleteRefundDetails(): array
    {
        return [
            'empty item object' => [['items' => [(object) []]]],
            'empty shipping address object' => [['shipping_address' => (object) []]],
        ];
    }

    public function test_lookup_uses_get_with_merchant_order_id(): void
    {
        $order = Orders::findByMerchantOrderId('wc-42');

        self::assertSame('wc-42', $order->getMerchantOrderId());
        $calls = CreditKeyFake::calls('/ecomm/find_order_by_merchant_order_id');
        self::assertCount(1, $calls);
        self::assertSame('GET', $calls[0]['method']);
        self::assertSame('wc-42', $calls[0]['query']['merchant_order_id']);
        self::assertSame([], $calls[0]['body']);
    }

    public function test_scripted_eligibility_response_can_be_consumed_before_retry(): void
    {
        CreditKeyFake::script('/ecomm/is_displayed_in_checkout', ['body' => ['is_displayed_in_checkout' => false]]);

        self::assertFalse(Checkout::isDisplayedInCheckout([], 0));
        self::assertTrue(Checkout::isDisplayedInCheckout([], 0));
        self::assertCount(2, CreditKeyFake::calls('/ecomm/is_displayed_in_checkout'));
    }

    public function test_refund_http_rejection_is_propagated(): void
    {
        CreditKeyFake::script('/ecomm/refund', ['status' => 400, 'body' => ['error' => 'Invalid refund']]);

        $this->expectException(InvalidRequestException::class);
        Orders::refund('ck_refund', 12.34);
    }

    public function test_missing_dummy_credentials_are_rejected(): void
    {
        Api::configure(Api::STAGING, '', '');

        $this->expectException(ApiUnauthorizedException::class);
        Checkout::isDisplayedInCheckout([], 0);
    }

    public function test_rejected_payment_attempt_is_recorded_without_parameters(): void
    {
        Api::configure(Api::STAGING, 'unexpected_key', 'unexpected_secret');

        try {
            Checkout::isDisplayedInCheckout([], 0);
            self::fail('Unexpected credentials were accepted.');
        } catch (ApiUnauthorizedException $exception) {
            self::assertSame([
                ['method' => 'POST', 'path' => '/ecomm/is_displayed_in_checkout', 'query' => [], 'body' => [], 'options' => []],
            ], CreditKeyFake::journal());
        }
    }

    public function test_production_requests_are_rejected_by_the_stub(): void
    {
        Api::configure(Api::PRODUCTION, 'pk_test_harness', 'sk_test_harness');

        $this->expectException(UnexpectedValueException::class);
        Checkout::completeCheckout('ck_never_sent');
    }
}
