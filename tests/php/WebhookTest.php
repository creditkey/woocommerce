<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

final class WebhookTest extends CkTestCase
{
    /** @dataProvider legacyMerchantNumbers */
    public function test_legacy_callback_requires_matching_merchant_number(?string $remoteNumber, bool $shouldComplete): void
    {
        $order = $this->createCreditKeyOrder();
        $merchantNumber = 'LEGACY-' . $order->get_id();
        add_filter('woocommerce_order_number', static fn () => $merchantNumber);
        add_filter('woocommerce_credit_key_order_id_from_number', static fn () => $order->get_id());
        if ($remoteNumber !== null) {
            CreditKeyFake::script('/ecomm/find_order', ['body' => [
                'id' => 'ck_123', 'merchant_order_id' => $shouldComplete ? (string) $order->get_id() : $remoteNumber,
                'merchant_status' => 'processing', 'status' => 'approved', 'capture_status' => 'captured',
                'amount' => 100, 'refunded_amount' => 0, 'items' => [], 'shipping_address' => null,
            ]]);
        }

        $result = WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => $merchantNumber]);
        self::assertCount($shouldComplete ? 1 : 0, CreditKeyFake::calls('/ecomm/complete_checkout'));
        $reloaded = wc_get_order($order->get_id());
        self::assertSame($shouldComplete, $reloaded->is_paid());
        self::assertSame($shouldComplete ? $order->get_checkout_order_received_url() : wc_get_checkout_url(), $result['location']);

        if ($shouldComplete) {
            CreditKeyFake::script('/ecomm/find_order', ['status' => 404, 'body' => ['message' => 'Not found']]);
            self::assertSame($result, WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => $merchantNumber]));
            self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
            $reloaded->update_status('completed');
        }
        $verifiedNumber = $shouldComplete ? (string) $order->get_id() : '';
        foreach (['/ecomm/update_order', '/ecomm/confirm_order'] as $path) {
            self::assertSame(
                $shouldComplete ? [$verifiedNumber] : [],
                array_unique(array_column(array_column(CreditKeyFake::calls($path), 'body'), 'merchant_order_id')),
                $path
            );
        }
        self::assertSame($verifiedNumber, wc_get_order($order->get_id())->get_meta('ck_merchant_order_id', true));
    }

    public static function legacyMerchantNumbers(): array
    {
        return ['matches' => ['fixture', true], 'unrelated' => ['unrelated', false], 'missing' => [null, false]];
    }

    public function test_legacy_callback_redirects_to_checkout_when_order_lookup_fails(): void
    {
        $order = $this->createCreditKeyOrder();
        $merchantNumber = 'LEGACY-' . $order->get_id();
        add_filter('woocommerce_order_number', static fn () => $merchantNumber);
        add_filter('woocommerce_credit_key_order_id_from_number', static fn ($id, $number) =>
            $number === $merchantNumber ? $order->get_id() : $id, 10, 2);
        CreditKeyFake::script('/ecomm/find_order', ['status' => 500, 'raw' => 'Synthetic lookup error']);

        $result = WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => $merchantNumber]);

        self::assertSame(['location' => wc_get_checkout_url(), 'status' => 302], $result);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/find_order'));
        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    public function test_custom_awaiting_status_is_saved_and_can_complete(): void
    {
        register_post_status('wc-ck-waiting', ['label' => 'Waiting for financing', 'public' => true]);
        add_filter('wc_order_statuses', static fn (array $statuses): array => $statuses + ['wc-ck-waiting' => 'Waiting for financing']);
        $this->configureGateway(['awaiting_status' => 'ck-waiting']);

        $order = $this->placeOrder(false);
        $saved = wc_get_order($order->get_id());
        self::assertSame('ck-waiting', $saved->get_status());
        $notes = wc_get_order_notes(['order_id' => $order->get_id()]);
        self::assertStringContainsString('Customer sent to Credit Key.', implode("\n", array_column($notes, 'content')));
        self::assertSame([], CreditKeyFake::calls('/ecomm/update_order'));

        $this->followReturn();
        $this->followReturn();
        self::assertTrue(wc_get_order($order->get_id())->is_paid());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
    }

    public function test_saved_awaiting_status_can_complete_after_gateway_setting_changes(): void
    {
        register_post_status('wc-ck-waiting', ['label' => 'Waiting for financing', 'public' => true]);
        register_post_status('wc-ck-review', ['label' => 'Review financing', 'public' => true]);
        add_filter('wc_order_statuses', static fn (array $statuses): array => $statuses + [
            'wc-ck-waiting' => 'Waiting for financing',
            'wc-ck-review' => 'Review financing',
        ]);
        $this->configureGateway(['awaiting_status' => 'ck-waiting']);

        $order = $this->placeOrder(false);
        $this->configureGateway(['awaiting_status' => 'ck-review']);
        $this->followReturn();

        self::assertTrue(wc_get_order($order->get_id())->is_paid());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
    }

    public function test_completion_failure_adds_a_private_order_note(): void
    {
        $order = $this->placeOrder(false);
        CreditKeyFake::script('/ecomm/complete_checkout', ['status' => 500, 'raw' => 'Synthetic completion error sk_test_harness']);
        $this->followReturn();
        self::assertFalse(wc_get_order($order->get_id())->is_paid());

        $notes = wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'internal']);
        $content = implode("\n", array_column($notes, 'content'));
        self::assertStringContainsString('Synthetic completion error', $content);
        self::assertStringNotContainsString('sk_test_harness', $content);
    }

    public function test_return_completes_physical_order(): void
    {
        $order = $this->placeOrder(false);
        WC()->cart->add_to_cart($this->createProduct()->get_id());
        $result = $this->followReturn();
        $saved = wc_get_order($order->get_id());

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertSame('processing', $saved->get_status());
        self::assertSame('ck_123', $saved->get_meta('ck_order_id'));
        self::assertSame($saved->get_checkout_order_received_url(), $result['location']);
        self::assertTrue(WC()->cart->is_empty());
        self::assertSame([], CreditKeyFake::calls('/ecomm/confirm_order'));
    }

    public function test_return_completes_virtual_order_and_confirms_once(): void
    {
        $order = $this->placeOrder(true);
        $this->followReturn();
        self::assertSame('completed', wc_get_order($order->get_id())->get_status());
        $confirm = CreditKeyFake::calls('/ecomm/confirm_order');
        self::assertCount(1, $confirm);
        self::assertSame($order->get_order_number(), $confirm[0]['body']['merchant_order_id']);
    }

    public function test_duplicate_return_does_not_repeat_side_effects(): void
    {
        $order = $this->placeOrder(true);
        $first = $this->followReturn();
        $writes = $this->paymentWrites();
        $second = $this->followReturn();

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertSame($order->get_checkout_order_received_url(), $first['location']);
        self::assertSame($first, $second);
        self::assertSame($writes, $this->paymentWrites());
    }

    public function test_paid_order_does_not_acquire_new_cart_items(): void
    {
        $client = new StoreApiClient($this->createCustomer());
        $firstItem = $this->createProduct(['virtual' => true]);
        self::assertSame(201, $client->addToCart($firstItem->get_id())->get_status());
        $first = $client->checkout();
        self::assertSame(200, $first->get_status());
        $orderId = $first->get_data()['order_id'];
        $this->followReturn();
        $paid = wc_get_order($orderId);
        self::assertTrue($paid->is_paid());
        $originalTotal = $paid->get_total();
        $originalItems = array_keys($paid->get_items());

        $replacementItem = $this->createProduct(['regular_price' => '150.00', 'virtual' => true]);
        self::assertSame(201, $client->addToCart($replacementItem->get_id())->get_status());
        $second = $client->checkout();
        self::assertSame(200, $second->get_status());
        self::assertNotSame($orderId, $second->get_data()['order_id']);
        self::assertCount(2, CreditKeyFake::calls('/ecomm/begin_checkout'));

        $paid = wc_get_order($orderId);
        self::assertSame($originalTotal, $paid->get_total());
        self::assertSame($originalItems, array_keys($paid->get_items()));
    }

    public function test_late_return_on_cancelled_order_cancels_remote_checkout(): void
    {
        $order = $this->placeOrder(false);
        $order->update_status('cancelled');
        $result = $this->followReturn();

        self::assertCount(1, CreditKeyFake::calls('/ecomm/cancel_checkout'));
        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertSame('cancelled', wc_get_order($order->get_id())->get_status());
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
        self::assertSame(wc_get_checkout_url(), $result['location']);
    }

    public function test_merchant_order_id_mismatch_is_not_completed(): void
    {
        $order = $this->placeOrder(false);
        CreditKeyFake::script('/ecomm/find_order', ['body' => [
            'id' => 'ck_123', 'merchant_order_id' => 'different-synthetic-order', 'merchant_status' => 'processing',
            'status' => 'approved', 'capture_status' => 'captured', 'amount' => 100, 'refunded_amount' => 0,
            'items' => [], 'shipping_address' => null,
        ]]);
        $result = $this->followReturn();

        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
        self::assertSame(wc_get_checkout_url(), $result['location']);
    }

    /** @dataProvider preCompletionLookups */
    public function test_bound_checkout_allows_missing_remote_merchant_order_id(array $lookup): void
    {
        $order = $this->placeOrder(false);
        self::assertSame('ck_123', wc_get_order($order->get_id())->get_meta('ck_checkout_session_id'));
        CreditKeyFake::script('/ecomm/find_order', $lookup);

        $result = $this->followReturn();
        $this->followReturn();

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertTrue(wc_get_order($order->get_id())->is_paid());
        self::assertSame($order->get_checkout_order_received_url(), $result['location']);
    }

    public static function preCompletionLookups(): array
    {
        return [
            'not yet placed' => [['status' => 404, 'body' => ['message' => 'Not found']]],
            'blank merchant number' => [['body' => [
                'id' => 'ck_123', 'merchant_order_id' => '', 'merchant_status' => 'processing',
                'status' => 'approved', 'capture_status' => 'captured', 'amount' => 100, 'refunded_amount' => 0,
                'items' => [], 'shipping_address' => null,
            ]]],
        ];
    }

    public function test_begin_checkout_without_a_service_session_does_not_redirect(): void
    {
        CreditKeyFake::script('/ecomm/begin_checkout', ['body' => [
            'checkout_url' => 'https://staging.creditkey.com/app/fake-checkout/1',
        ]]);
        $this->expectExceptionMessage('Credit Key could not start checkout.');
        $this->placeOrder(false);
    }

    public function test_retry_accepts_only_the_current_saved_session(): void
    {
        $order = $this->placeOrder(true);
        $this->gateway()->process_payment($order->get_id());
        $saved = wc_get_order($order->get_id());
        self::assertSame('ck_124', $saved->get_meta('ck_checkout_session_id'));
        self::assertEmpty($saved->get_meta('ck_order_id'));
        CreditKeyFake::script('/ecomm/find_order', ['status' => 404, 'body' => ['message' => 'Not found']]);

        $this->assertRejectedCallback($order, 'ck_123');
        $this->assertRejectedCallback($order, 'ck_other_synthetic_session');

        $returnUrl = CreditKeyFake::calls('/ecomm/begin_checkout')[1]['body']['return_url'];
        $result = WebhookRunner::followReturnUrl($returnUrl, 'ck_124');
        self::assertSame($result, WebhookRunner::followReturnUrl($returnUrl, 'ck_124'));
        self::assertSame($order->get_checkout_order_received_url(), $result['location']);
        self::assertSame('ck_124', wc_get_order($order->get_id())->get_meta('ck_order_id'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/confirm_order'));
    }

    public function test_unverified_upgrade_callbacks_leave_pending_and_cancelled_orders_unchanged(): void
    {
        $pending = $this->createCreditKeyOrder();
        $cancelled = $this->createCreditKeyOrder(['status' => 'cancelled']);
        CreditKeyFake::script('/ecomm/find_order', ['status' => 404, 'body' => ['message' => 'Not found']]);

        $this->assertRejectedCallback($pending, 'ck_unverified');
        $this->assertRejectedCallback($cancelled, 'ck_unverified');
    }

    public function test_legacy_id_alone_does_not_verify_an_upgrade_callback(): void
    {
        $order = $this->createCreditKeyOrder();
        $order->update_meta_data('ck_order_id', 'ck_legacy_attempt');
        $order->save_meta_data();
        CreditKeyFake::script('/ecomm/find_order', ['status' => 404]);

        $this->assertRejectedCallback($order, 'ck_legacy_attempt');
    }

    public function test_pending_upgrade_order_retries_only_after_reconciled_legacy_id_is_removed(): void
    {
        $order = $this->createCreditKeyOrder();
        $order->update_meta_data('ck_order_id', 'ck_legacy_attempt');
        $order->save_meta_data();
        $this->assertPaymentStartRefused($order, 'Contact Credit Key support');

        $reconciled = wc_get_order($order->get_id());
        self::assertSame('ck_legacy_attempt', $reconciled->get_meta('ck_order_id'));
        self::assertEmpty($reconciled->get_meta('ck_checkout_session_id'));
        self::assertFalse($reconciled->is_paid());

        $reconciled->delete_meta_data('ck_order_id');
        $reconciled->save_meta_data();
        self::assertEmpty(wc_get_order($order->get_id())->get_meta('ck_order_id'));
        self::assertSame('success', $this->gateway()->process_payment($order->get_id())['result']);

        $bound = wc_get_order($order->get_id());
        self::assertSame('ck_123', $bound->get_meta('ck_checkout_session_id'));
        self::assertEmpty($bound->get_meta('ck_order_id'));
        CreditKeyFake::script('/ecomm/find_order', ['status' => 404, 'times' => 2]);
        $this->assertRejectedCallback($order, 'ck_legacy_attempt');
        $this->followReturn();
        self::assertTrue(wc_get_order($order->get_id())->is_paid());
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
    }

    private function assertPaymentStartRefused(WC_Order $order, string $message): void
    {
        $before = CreditKeyFake::journal();
        $error = null;
        try {
            $this->gateway()->process_payment($order->get_id());
        } catch (\Exception $exception) {
            $error = $exception->getMessage();
        }
        self::assertNotNull($error, 'Expected checkout start to be refused.');
        self::assertStringContainsString($message, $error);
        self::assertSame($before, CreditKeyFake::journal());
    }

    private function assertRejectedCallback(WC_Order $order, string $session): void
    {
        $before = wc_get_order($order->get_id());
        $result = WebhookRunner::dispatch(['order_id' => $order->get_id(), 'id' => $session]);
        $after = wc_get_order($order->get_id());

        self::assertSame(wc_get_checkout_url(), $result['location']);
        self::assertFalse($after->is_paid());
        self::assertSame($before->get_status(), $after->get_status());
        foreach (['ck_checkout_session_id', 'ck_remote_completion_id', 'ck_order_id', 'ck_is_cancelled'] as $key) {
            self::assertSame($before->get_meta($key), $after->get_meta($key), $key);
        }
        self::assertSame([0, 0, 0, 0], array_values($this->paymentWrites()));
        self::assertSame([], CreditKeyFake::calls('/ecomm/cancel_checkout'));
    }

    public function test_ambiguous_internal_and_legacy_callback_without_remote_identity_is_not_completed(): void
    {
        $internal = $this->createCreditKeyOrder();
        $legacy = $this->createCreditKeyOrder();
        add_filter('woocommerce_credit_key_order_id_from_number', static fn () => $legacy->get_id());

        $result = WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => $internal->get_id()]);

        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertFalse(wc_get_order($internal->get_id())->is_paid());
        self::assertFalse(wc_get_order($legacy->get_id())->is_paid());
        self::assertSame(wc_get_checkout_url(), $result['location']);
    }

    public function test_remote_completion_is_not_repeated_when_the_first_local_payment_transition_is_suppressed(): void
    {
        $order = $this->placeOrder(false);
        $suppressPaymentTransition = static function (array $statuses): array {
            return array_values(array_diff($statuses, ['pending']));
        };
        add_filter('woocommerce_valid_order_statuses_for_payment_complete', $suppressPaymentTransition, 100);
        try {
            $this->followReturn();
        } finally {
            remove_filter('woocommerce_valid_order_statuses_for_payment_complete', $suppressPaymentTransition, 100);
        }

        self::assertFalse(wc_get_order($order->get_id())->is_paid());
        self::assertSame('ck_123', wc_get_order($order->get_id())->get_meta('ck_remote_completion_id'));
        $originalReturn = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['return_url'];
        $this->assertPaymentStartRefused($order, 'return from the original checkout');
        $reloaded = wc_get_order($order->get_id());
        foreach (['ck_checkout_session_id', 'ck_remote_completion_id', 'ck_order_id'] as $key) {
            self::assertSame('ck_123', $reloaded->get_meta($key), $key);
        }
        $paidTransitions = 0;
        add_action('woocommerce_payment_complete', static function () use (&$paidTransitions): void {
            ++$paidTransitions;
        });
        $result = WebhookRunner::followReturnUrl($originalReturn, 'ck_123');
        self::assertSame($result, WebhookRunner::followReturnUrl($originalReturn, 'ck_123'));
        self::assertSame($order->get_checkout_order_received_url(), $result['location']);

        self::assertSame(1, $paidTransitions);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertTrue(wc_get_order($order->get_id())->is_paid());
    }

    public function test_wrong_payment_method_or_missing_order_is_not_completed(): void
    {
        $otherGatewayOrder = $this->createCreditKeyOrder(['payment_method' => 'cod']);

        $missing = WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => 0]);
        $other = WebhookRunner::dispatch(['id' => 'ck_123', 'order_id' => $otherGatewayOrder->get_id()]);

        self::assertSame(wc_get_checkout_url(), $missing['location']);
        self::assertSame(wc_get_checkout_url(), $other['location']);
        self::assertFalse(wc_get_order($otherGatewayOrder->get_id())->is_paid());
        self::assertSame([], CreditKeyFake::journal());
    }

    public function test_merchant_order_id_is_consistent_with_custom_order_numbers(): void
    {
        $orderNumber = static function (string $number): string {
            return 'STORE-' . $number;
        };
        add_filter('woocommerce_order_number', $orderNumber);
        try {
            $order = $this->placeOrder(false);
            $expected = $order->get_order_number();
            $this->followReturn();
            wc_get_order($order->get_id())->update_status('completed');

            $begin = CreditKeyFake::calls('/ecomm/begin_checkout');
            $confirm = CreditKeyFake::calls('/ecomm/confirm_order');
            $updates = CreditKeyFake::calls('/ecomm/update_order');
            self::assertCount(1, $begin);
            self::assertCount(1, $confirm);
            self::assertNotEmpty($updates);
            self::assertSame($expected, $begin[0]['body']['remote_id']);
            self::assertSame($expected, $confirm[0]['body']['merchant_order_id']);
            foreach ($updates as $request) {
                self::assertSame($expected, $request['body']['merchant_order_id']);
            }
        } finally {
            remove_filter('woocommerce_order_number', $orderNumber);
        }
    }

    public function test_internal_id_callback_accepts_the_persisted_merchant_number_with_custom_display_number(): void
    {
        $orderNumber = static function (string $number): string {
            return 'STORE-' . $number;
        };
        add_filter('woocommerce_order_number', $orderNumber);
        try {
            $order = $this->placeOrder(false);
            $result = $this->followReturn();

            self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
            self::assertTrue(wc_get_order($order->get_id())->is_paid());
            self::assertSame($order->get_checkout_order_received_url(), $result['location']);
        } finally {
            remove_filter('woocommerce_order_number', $orderNumber);
        }
    }

    /** @dataProvider failedCompletionResponses */
    public function test_complete_checkout_failure_leaves_order_unpaid(array $response): void
    {
        $order = $this->placeOrder(false);
        CreditKeyFake::script('/ecomm/complete_checkout', $response);
        $result = $this->followReturn();
        $saved = wc_get_order($order->get_id());

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertFalse($saved->is_paid());
        self::assertEmpty($saved->get_meta('ck_checkout_completed'));
        self::assertSame([], CreditKeyFake::calls('/ecomm/confirm_order'));
        self::assertSame(wc_get_checkout_url(), $result['location']);
    }

    public static function failedCompletionResponses(): array
    {
        return [
            'server error' => [['status' => 500, 'body' => ['message' => 'Synthetic failure']]],
            'declined' => [['body' => ['success' => false]]],
            'transport error' => [['status' => 0, 'curl_error' => 'Synthetic transport failure']],
        ];
    }

    /** @dataProvider completionHolds */
    public function test_completion_hold_blocks_further_mutations(array $response, string $reason, ?array $postLookup = null): void
    {
        $order = $this->placeOrder(true);
        if ($reason === 'identity_conflict' && $postLookup === null) {
            CreditKeyFake::script('/ecomm/find_order', ['status' => 404]);
            CreditKeyFake::script('/ecomm/find_order', ['body' => [
                'id' => 'ck_123', 'merchant_order_id' => 'different-order',
                'status' => 'approved', 'merchant_status' => 'processing', 'capture_status' => 'captured',
                'amount' => 100, 'refunded_amount' => 0, 'items' => [], 'shipping_address' => null,
            ]]);
        } elseif ($postLookup !== null) {
            CreditKeyFake::script('/ecomm/find_order', ['status' => 404]);
            CreditKeyFake::script('/ecomm/find_order', $postLookup);
        }
        CreditKeyFake::script('/ecomm/complete_checkout', $response);
        $paidTransitions = 0;
        add_action('woocommerce_payment_complete', static function () use (&$paidTransitions): void {
            ++$paidTransitions;
        });

        self::assertSame(wc_get_checkout_url(), $this->followReturn()['location']);
        $saved = wc_get_order($order->get_id());
        self::assertSame('ck_123', $saved->get_meta('ck_checkout_session_id'));
        $hold = ['session_id' => 'ck_123', 'reason' => $reason];
        self::assertSame($hold, $saved->get_meta('ck_checkout_completion_hold'));
        self::assertEmpty($saved->get_meta('ck_remote_completion_id'));
        $this->assertPaymentStartRefused($saved, 'contact Credit Key support');

        CreditKeyFake::script('/ecomm/find_order', ['status' => 404]);
        self::assertSame(wc_get_checkout_url(), $this->followReturn()['location']);
        self::assertSame(wc_get_checkout_url(), $this->followReturn()['location']);
        $saved = wc_get_order($order->get_id());
        self::assertSame($hold, $saved->get_meta('ck_checkout_completion_hold'));
        self::assertSame('ck_123', $saved->get_meta('ck_checkout_session_id'));
        self::assertFalse($saved->is_paid());
        self::assertEmpty($saved->get_meta('ck_checkout_completed'));
        self::assertSame(0, $paidTransitions);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        foreach (['cancel_checkout', 'update_order', 'confirm_order', 'refund'] as $operation) {
            self::assertSame([], CreditKeyFake::calls('/ecomm/' . $operation), $operation);
        }
    }

    public static function completionHolds(): array
    {
        return [
            'contradictory identity' => [['body' => ['success' => true]], 'identity_conflict'],
            'contradictory acknowledgement, lookup unavailable' => [
                ['body' => ['success' => true, 'id' => 'ck_different']], 'identity_conflict', ['status' => 404],
            ],
            'contradictory rejection, lookup unavailable' => [
                ['body' => ['success' => false, 'id' => 'ck_different']], 'identity_conflict', ['status' => 404],
            ],
            'malformed rejection identity' => [
                ['body' => ['success' => false, 'id' => []]], 'unknown_outcome',
            ],
            'malformed conflict' => [['status' => 409, 'raw' => '{'], 'unknown_outcome'],
            'unrecognized conflict' => [
                ['status' => 409, 'body' => ['success' => false, 'result' => 'other', 'id' => 'ck_123']], 'unknown_outcome',
            ],
            'wrong-session conflict' => [
                ['status' => 409, 'body' => ['success' => false, 'result' => 'checkout_pending', 'id' => 'ck_different']], 'unknown_outcome',
            ],
            'non-boolean conflict' => [
                ['status' => 409, 'body' => ['success' => 'false', 'result' => 'checkout_pending', 'id' => 'ck_123']], 'unknown_outcome',
            ],
            'server error' => [['status' => 500], 'unknown_outcome'],
            'lost response' => [['status' => 0, 'curl_error' => 'Synthetic timeout'], 'unknown_outcome'],
            'invalid JSON' => [['raw' => 'not JSON'], 'unknown_outcome'],
            'missing success' => [['raw' => '{}'], 'unknown_outcome'],
            'unreadable success' => [['body' => ['success' => 'maybe']], 'unknown_outcome'],
            'empty post-completion order' => [[], 'unknown_outcome', ['raw' => '{}']],
            'malformed post-completion items' => [[], 'unknown_outcome', ['body' => ['id' => 'ck_123', 'items' => 'invalid']]],
        ];
    }

    /** @dataProvider definitiveCompletionRejections */
    public function test_definitive_completion_rejection_keeps_same_session_retryable(array $response): void
    {
        $order = $this->placeOrder(false);
        $holdAtPost = null;
        CreditKeyFake::script('/ecomm/complete_checkout', $response + [
            'observe' => static function () use ($order, &$holdAtPost): void {
                $saved = wc_get_order($order->get_id());
                $saved->read_meta_data(true);
                $holdAtPost = $saved->get_meta('ck_checkout_completion_hold');
            },
        ]);
        self::assertSame(wc_get_checkout_url(), $this->followReturn()['location']);
        self::assertSame(['session_id' => 'ck_123', 'reason' => 'unknown_outcome'], $holdAtPost);
        $saved = wc_get_order($order->get_id());
        self::assertSame('ck_123', $saved->get_meta('ck_checkout_session_id'));
        self::assertEmpty($saved->get_meta('ck_checkout_completion_hold'));
        self::assertFalse($saved->is_paid());
        self::assertEmpty($saved->get_meta('ck_remote_completion_id'));
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        CreditKeyFake::script('/ecomm/find_order', ['status' => 404, 'times' => 2]);
        CreditKeyFake::script('/ecomm/complete_checkout', ['body' => ['success' => true, 'id' => 'ck_123']]);
        self::assertSame($order->get_checkout_order_received_url(), $this->followReturn()['location']);
        self::assertSame($order->get_checkout_order_received_url(), $this->followReturn()['location']);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
        self::assertSame(['ck_123', 'ck_123'], array_map(static function ($call) {
            return $call['body']['id'];
        }, CreditKeyFake::calls('/ecomm/complete_checkout')));
        $saved = wc_get_order($order->get_id());
        self::assertTrue($saved->is_paid());
        self::assertSame('ck_123', $saved->get_meta('ck_remote_completion_id'));
        self::assertEmpty($saved->get_meta('ck_checkout_completion_hold'));
    }

    public static function definitiveCompletionRejections(): array
    {
        $responses = [
            'legacy explicit rejection' => [['body' => ['success' => false]]],
            'matching explicit rejection' => [['body' => ['success' => false, 'id' => 'ck_123']]],
        ];
        foreach (['checkout_pending', 'checkout_not_completed', 'pay_now_pending', 'pay_now_not_completed'] as $result) {
            $responses[$result] = [['status' => 409, 'body' => ['success' => false, 'result' => $result, 'id' => 'ck_123']]];
        }
        return $responses;
    }

    public function test_missing_provisional_hold_stops_before_completion(): void
    {
        $order = $this->placeOrder(false);
        $removeHold = static function ($metaId, $orderId, $key) use ($order): void {
            if ((int) $orderId === $order->get_id() && $key === 'ck_checkout_completion_hold') {
                $saved = wc_get_order($orderId);
                $saved->read_meta_data(true);
                $saved->delete_meta_data($key);
                $saved->save_meta_data();
            }
        };
        add_action('added_order_meta', $removeHold, 10, 3);
        try {
            self::assertSame(wc_get_checkout_url(), $this->followReturn()['location']);
        } finally {
            remove_action('added_order_meta', $removeHold, 10);
        }
        self::assertSame([], CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    public function test_support_confirmed_unpaid_attempt_can_be_replaced_after_reconciliation(): void
    {
        $order = $this->placeOrder(false);
        $originalReturn = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['return_url'];
        CreditKeyFake::script('/ecomm/complete_checkout', ['status' => 500]);
        $this->followReturn();
        $saved = wc_get_order($order->get_id());
        self::assertSame(['session_id' => 'ck_123', 'reason' => 'unknown_outcome'], $saved->get_meta('ck_checkout_completion_hold'));
        self::assertTrue($saved->needs_payment());
        $this->assertPaymentStartRefused($saved, 'contact Credit Key support');

        $saved->delete_meta_data('ck_checkout_completion_hold');
        $saved->save_meta_data();
        self::assertSame('success', $this->gateway()->process_payment($saved->get_id())['result']);
        self::assertSame('ck_124', wc_get_order($saved->get_id())->get_meta('ck_checkout_session_id'));
        self::assertSame(wc_get_checkout_url(), WebhookRunner::followReturnUrl($originalReturn, 'ck_123')['location']);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        $newReturn = CreditKeyFake::calls('/ecomm/begin_checkout')[1]['body']['return_url'];
        self::assertSame($order->get_checkout_order_received_url(), WebhookRunner::followReturnUrl($newReturn, 'ck_124')['location']);
        self::assertCount(2, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertTrue(wc_get_order($saved->get_id())->is_paid());
    }

    public function test_callback_without_session_completes_once(): void
    {
        $order = $this->placeOrder(false);
        [$session, $cart] = [WC()->session, WC()->cart];
        try {
            [WC()->session, WC()->cart] = [null, null];
            $first = $this->followReturn();
            $second = $this->followReturn();
        } finally {
            [WC()->session, WC()->cart] = [$session, $cart];
        }

        self::assertCount(1, CreditKeyFake::calls('/ecomm/complete_checkout'));
        self::assertTrue(wc_get_order($order->get_id())->is_paid());
        self::assertSame($order->get_checkout_order_received_url(), $first['location']);
        self::assertSame($first, $second);
    }

    private function placeOrder(bool $virtual): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->add_product($this->createProduct(['virtual' => $virtual, 'downloadable' => $virtual]));
        $address = [
            'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
            'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
        ];
        $order->set_address($address + ['email' => 'customer@example.invalid', 'phone' => '4155550100'], 'billing');
        $order->set_address($address, 'shipping');
        $order->calculate_totals();
        $order->save();
        $this->gateway()->process_payment($order->get_id());
        return $order;
    }

    private function followReturn(): array
    {
        $returnUrl = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body']['return_url'];
        return WebhookRunner::followReturnUrl($returnUrl, 'ck_123');
    }

    private function paymentWrites(): array
    {
        $writes = [];
        foreach (['complete_checkout', 'confirm_order', 'update_order', 'refund'] as $operation) {
            $writes[$operation] = count(CreditKeyFake::calls('/ecomm/' . $operation));
        }
        return $writes;
    }
}
