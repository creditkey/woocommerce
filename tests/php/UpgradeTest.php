<?php

declare(strict_types=1);

namespace CreditKeyTests;

use PHPUnit\Framework\TestCase;

/** @group upgrade */
final class UpgradeTest extends TestCase
{
    protected function setUp(): void
    {
        global $wpdb;

        CreditKeyFake::reset();
        self::assertNotFalse($wpdb->query('START TRANSACTION'));
    }

    protected function tearDown(): void
    {
        global $wpdb;

        $wpdb->query('ROLLBACK');
        wp_cache_flush();
    }

    private function seed(): array
    {
        return json_decode(file_get_contents('/results/upgrade-seed.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_database_update_ran_from_the_previous_release(): void
    {
        $seed = $this->seed();
        self::assertSame('11.3.2', $seed['wc_version_before']);
        self::assertSame('11.3.2', $seed['db_version_before']);
        self::assertSame(getenv('WC_UPGRADE_VERSION'), WC()->version);
        self::assertSame(WC()->version, get_option('woocommerce_db_version'));
    }

    public function test_in_flight_order_keeps_its_checkout_binding(): void
    {
        $seed = $this->seed()['awaiting'];
        $order = wc_get_order($seed['id']);
        self::assertSame('credit_key', $order->get_payment_method());
        self::assertSame($seed['status'], $order->get_status());
        self::assertSame($seed['session_id'], $order->get_meta('ck_checkout_session_id'));
        self::assertSame($seed['merchant_order_id'], $order->get_meta('ck_merchant_order_id'));
        self::assertSame('125.50', wc_format_decimal($order->get_total(), 2));
        self::assertFalse($order->is_paid());
    }

    public function test_in_flight_order_completes_once_after_the_update(): void
    {
        $seed = $this->seed()['awaiting'];
        $result = WebhookRunner::followReturnUrl($seed['return_url'], $seed['session_id']);
        $order = wc_get_order($seed['id']);
        self::assertSame($order->get_checkout_order_received_url(), $result['location']);
        self::assertTrue($order->is_paid());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));

        WebhookRunner::followReturnUrl($seed['return_url'], $seed['session_id']);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_in_flight_order_can_be_retried_after_the_update(): void
    {
        $seed = $this->seed()['awaiting'];
        $gateway = WC()->payment_gateways()->payment_gateways()['credit_key'];
        $result = $gateway->process_payment($seed['id']);
        self::assertSame('success', $result['result']);
        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        self::assertSame($seed['merchant_order_id'], $calls[0]['body']['remote_id']);
        self::assertSame('125.50', $calls[0]['body']['charges']['grand_total']);
        self::assertSame(wc_get_checkout_url(), $calls[0]['body']['cancel_url']);
    }

    public function test_order_paid_before_the_update_confirms_and_refunds_once(): void
    {
        $seed = $this->seed()['paid'];
        $order = wc_get_order($seed['id']);
        self::assertTrue($order->is_paid());
        self::assertSame($seed['ck_order_id'], $order->get_meta('ck_order_id'));
        $order->update_status('completed');
        self::assertCount(1, CreditKeyFake::calls('/ecomm/confirm_order'));

        $refund = wc_create_refund(['amount' => 40, 'order_id' => $order->get_id(), 'refund_payment' => true]);
        self::assertInstanceOf(\WC_Order_Refund::class, $refund);
        $calls = CreditKeyFake::calls('/ecomm/refund');
        self::assertCount(1, $calls);
        self::assertSame('40', $calls[0]['body']['amount']);
    }

    public function test_return_during_the_update_completed_exactly_once(): void
    {
        $seed = $this->seed()['mid_upgrade'];
        self::assertSame('11.3.2', $seed['db_version_at_return']);
        self::assertSame(1, $seed['complete_calls']);
        self::assertTrue($seed['paid']);
        self::assertTrue(wc_get_order($seed['id'])->is_paid());

        WebhookRunner::followReturnUrl($seed['return_url'], $seed['session_id']);
        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
    }
}
