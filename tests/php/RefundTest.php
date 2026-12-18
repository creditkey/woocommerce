<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

final class RefundTest extends CkTestCase
{
    public function test_partial_refund_calls_api_once_and_tracks_amount(): void
    {
        $order = $this->refundableOrder();

        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 40));
        $this->assertRefunds($order, [40.0], false);
    }

    public function test_two_partials_to_total_refund_exactly_the_total(): void
    {
        $order = $this->refundableOrder();

        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 40));
        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 60));
        self::assertSame('refunded', wc_get_order($order->get_id())->get_status());
        $this->assertRefunds($order, [40.0, 60.0], true);
    }

    public function test_full_refund_calls_api_once(): void
    {
        $order = $this->refundableOrder();

        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 100));
        $this->assertRefunds($order, [100.0], true);
    }

    public function test_refund_beyond_remaining_is_rejected_without_api_call(): void
    {
        $order = $this->refundableOrder();

        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 40));
        self::assertWPError($this->refund($order, 61));
        self::assertCount(1, wc_get_order($order->get_id())->get_refunds());
        $this->assertRefunds($order, [40.0], false);
    }

    /** @dataProvider refundFailures */
    public function test_api_failure_does_not_mark_refunded(array $response): void
    {
        $order = $this->refundableOrder();
        $prior = $this->refundState($order);
        CreditKeyFake::script('/ecomm/refund', $response);

        self::assertWPError($this->refund($order, 40));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/refund'));
        self::assertSame($prior, $this->refundState(wc_get_order($order->get_id())));
    }

    public static function refundFailures(): array
    {
        return [
            'server error' => [['status' => 500]],
            'unauthorized' => [['status' => 401]],
            'transport error' => [['status' => 0, 'curl_error' => 'Synthetic transport failure']],
        ];
    }

    public function test_unconfirmed_order_refund_is_refused_without_api_call(): void
    {
        $order = $this->refundableOrder(false);
        $prior = $this->refundState($order);

        self::assertWPError($this->refund($order, 40));
        self::assertSame([], CreditKeyFake::calls('/ecomm/refund'));
        self::assertSame($prior, $this->refundState(wc_get_order($order->get_id())));
    }

    /** @dataProvider ambiguousRefunds */
    public function test_unknown_outcome_blocks_both_paths_until_reconciled(bool $statusDriven, array $response): void
    {
        $order = $this->refundableOrder();
        $orderId = $order->get_id();
        $expected = $statusDriven ? 100.0 : 40.0;
        CreditKeyFake::script('/ecomm/refund', $response);

        if ($statusDriven) {
            $this->gateway()->call_credit_key_order_refund($orderId);
        } else {
            $result = $this->refund($order, 40);
            self::assertWPError($result);
            self::assertStringContainsString('Contact Credit Key', $result->get_error_message());
        }

        $saved = wc_get_order($orderId);
        self::assertSame($expected, (float) $saved->get_meta('_ck_refund_pending_review'));
        self::assertSame(0.0, (float) $saved->get_meta('ck_refunded_amount'));
        self::assertCount(0, $saved->get_refunds());
        $notes = wc_get_order_notes(['order_id' => $orderId]);
        self::assertStringContainsString('Contact Credit Key', implode("\n", array_column($notes, 'content')));

        self::assertWPError($this->refund($saved, 40));
        $this->gateway()->call_credit_key_order_refund($orderId);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/refund'));

        $saved->update_meta_data('ck_refunded_amount', $expected);
        $saved->update_meta_data('ck_is_refunded', $statusDriven);
        $saved->delete_meta_data('_ck_refund_pending_review');
        $saved->save_meta_data();
        $this->gateway()->call_credit_key_order_refund($orderId);
        $this->assertRefunds($order, $statusDriven ? [100.0] : [40.0, 60.0], true);
    }

    public static function ambiguousRefunds(): array
    {
        return [
            'direct timeout after headers' => [false, ['status' => 200, 'curl_error' => 'Operation timed out']],
            'status refund timeout before headers' => [true, ['status' => 0, 'curl_error' => 'Operation timed out']],
            'status refund server error' => [true, ['status' => 500]],
        ];
    }

    public function test_definite_rejection_does_not_block_corrected_refund(): void
    {
        $order = $this->refundableOrder();
        CreditKeyFake::script('/ecomm/refund', ['status' => 400]);

        self::assertWPError($this->refund($order, 40));
        self::assertSame('', wc_get_order($order->get_id())->get_meta('_ck_refund_pending_review'));
        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 30));
        self::assertSame(30.0, (float) wc_get_order($order->get_id())->get_meta('ck_refunded_amount'));
        self::assertCount(2, CreditKeyFake::calls('/ecomm/refund'));
    }

    public function test_manual_refund_to_full_follows_established_policy(): void
    {
        $order = $this->refundableOrder();

        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 40));
        self::assertInstanceOf(\WC_Order_Refund::class, $this->refund($order, 60, false));
        self::assertSame('refunded', wc_get_order($order->get_id())->get_status());
        $this->assertRefunds($order, [40.0, 60.0], true);
    }

    private function refundableOrder(bool $confirmed = true): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->add_product($this->createProduct());
        $order->calculate_totals();
        $this->markPaid($order);
        if ($confirmed) {
            $this->markConfirmed($order);
        }
        return $order;
    }

    private function refund(WC_Order $order, int $amount, bool $api = true)
    {
        return wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => $amount,
            'refund_payment' => $api,
        ]);
    }

    private function assertRefunds(WC_Order $order, array $expectedAmounts, bool $fullyRefunded): void
    {
        $amounts = array_map(static function (array $call): float {
            return (float) $call['body']['amount'];
        }, CreditKeyFake::calls('/ecomm/refund'));
        $saved = wc_get_order($order->get_id());

        self::assertSame($expectedAmounts, $amounts);
        self::assertSame(array_sum($expectedAmounts), (float) $saved->get_meta('ck_refunded_amount'));
        self::assertSame($fullyRefunded, (bool) $saved->get_meta('ck_is_refunded'));
    }

    private function refundState(WC_Order $order): array
    {
        return [$order->get_status(), count($order->get_refunds()), $order->get_meta('ck_refunded_amount'), $order->get_meta('ck_is_refunded')];
    }
}
