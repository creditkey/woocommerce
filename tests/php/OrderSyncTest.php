<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class OrderSyncTest extends CkTestCase
{
    public function test_completed_status_confirms_once(): void
    {
        $order = $this->processingOrder();
        $order->update_status('completed');
        $order = wc_get_order($order->get_id());
        $order->save();

        self::assertTrue((bool) $order->get_meta('ck_is_confirmed'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/confirm_order'));
    }

    /** @dataProvider terminalStatuses */
    public function test_terminal_status_cancels_remote_and_cannot_be_reactivated(string $status): void
    {
        $this->registerReturnedStatus();
        $order = $this->processingOrder();
        $order->update_status($status);

        self::assertCount(1, CreditKeyFake::calls('/ecomm/cancel_order'));
        self::assertTrue((bool) wc_get_order($order->get_id())->get_meta('ck_is_cancelled'));
        foreach (['processing', 'completed'] as $invalidStatus) {
            wc_get_order($order->get_id())->update_status($invalidStatus);
            self::assertSame($status, wc_get_order($order->get_id())->get_status());
        }
        self::assertCount(1, CreditKeyFake::calls('/ecomm/cancel_order'));
        self::assertSame([], CreditKeyFake::calls('/ecomm/confirm_order'));
    }

    public static function terminalStatuses(): array
    {
        return ['cancelled' => ['cancelled'], 'returned' => ['returned']];
    }

    public function test_cancel_api_failure_does_not_mark_cancelled_remotely(): void
    {
        $order = $this->processingOrder();
        CreditKeyFake::script('/ecomm/cancel_order', ['status' => 500]);
        $order->update_status('cancelled');

        $saved = wc_get_order($order->get_id());
        self::assertSame('cancelled', $saved->get_status());
        self::assertEmpty($saved->get_meta('ck_is_cancelled'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/cancel_order'));
    }

    public function test_failed_update_resets_guard_for_next_save(): void
    {
        $order = $this->processingOrder();
        CreditKeyFake::script('/ecomm/update_order', ['status' => 500, 'times' => 1]);
        $order->set_billing_city('Oakland');
        $order->save();
        $order->set_billing_city('Albany');
        $order->save();

        self::assertCount(2, CreditKeyFake::calls('/ecomm/update_order'));
        self::assertNotEmpty(wc_get_order($order->get_id())->get_meta('ck_order_updated_timestamp'));
    }

    public function test_confirmed_order_non_terminal_save_sends_no_update(): void
    {
        $order = $this->processingOrder();
        $this->markConfirmed($order);
        CreditKeyFake::reset();
        $order->set_billing_city('Oakland');
        $order->save();

        self::assertSame([], CreditKeyFake::calls('/ecomm/update_order'));
    }

    public function test_item_edit_and_removal_send_one_update_with_current_charges(): void
    {
        $order = $this->processingOrder();
        $retained = array_values($order->get_items())[0];
        $removedId = $order->add_product($this->createProduct(['regular_price' => '50.00']));
        $order->calculate_totals();
        CreditKeyFake::reset();

        $retained->set_quantity(2);
        $retained->set_subtotal('200.00');
        $retained->set_total('200.00');
        $order->remove_item($removedId);
        $order->calculate_totals(false);

        $calls = CreditKeyFake::calls('/ecomm/update_order');
        self::assertCount(1, $calls);
        self::assertSame('200.00', $calls[0]['body']['charges']['grand_total']);
        self::assertCount(1, $calls[0]['body']['cart_items']);
        self::assertSame(2, $calls[0]['body']['cart_items'][0]['quantity']);
        $saved = wc_get_order($order->get_id());
        self::assertFalse($saved->get_item($removedId));
        self::assertSame('200.00', (string) $saved->get_total());
    }

    public function test_order_without_remote_id_sends_no_update(): void
    {
        $order = $this->createCreditKeyOrder(['status' => 'processing']);
        $order->set_billing_city('Oakland');
        $order->save();

        self::assertSame([], CreditKeyFake::calls('/ecomm/update_order'));
    }

    public function test_non_credit_key_orders_trigger_no_remote_calls(): void
    {
        $order = $this->createCreditKeyOrder(['payment_method' => 'cod']);
        $order->update_status('completed');
        $order->update_status('cancelled');

        self::assertSame([], CreditKeyFake::journal());
    }

    public function test_order_with_deleted_product_does_not_fatal(): void
    {
        $product = $this->createProduct(['name' => 'Discontinued product', 'regular_price' => '50.00']);
        $order = $this->createCreditKeyOrder();
        $itemId = $order->add_product($product, 2);
        $order->calculate_totals();
        $product->delete(true);
        $saved = wc_get_order($order->get_id());
        $savedLine = $saved->get_item($itemId);
        self::assertFalse($savedLine->get_product());
        $productId = $savedLine->get_product_id();

        $payment = $this->gateway()->process_payment($order->get_id());
        self::assertSame('success', $payment['result']);
        $begin = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $begin);
        self::assertSame('100.00', $begin[0]['body']['charges']['grand_total']);
        $this->assertDeletedProductLine($begin[0]['body']['cart_items'][0], $productId);

        WebhookRunner::followReturnUrl($begin[0]['body']['return_url'], 'ck_123');
        $updates = CreditKeyFake::calls('/ecomm/update_order');
        self::assertNotEmpty($updates);
        $this->assertDeletedProductLine($updates[0]['body']['cart_items'][0], $productId);

        wc_get_order($order->get_id())->update_status('completed');
        $confirm = CreditKeyFake::calls('/ecomm/confirm_order');
        self::assertCount(1, $confirm);
        $this->assertDeletedProductLine($confirm[0]['body']['cart_contents'][0], $productId);
    }

    private function assertDeletedProductLine(array $item, int $productId): void
    {
        self::assertSame($productId, (int) $item['merchant_id']);
        self::assertSame('Discontinued product', $item['name']);
        self::assertSame(50.0, (float) $item['price']);
        self::assertSame(2, $item['quantity']);
    }

    private function processingOrder(): \WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->add_product($this->createProduct());
        $order->calculate_totals();
        $this->markPaid($order);
        CreditKeyFake::reset();
        return $order;
    }
}
