<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

final class RestRefundTest extends CkTestCase
{
    /** @dataProvider explicitRefunds */
    public function test_explicit_refund_calls_credit_key_once(string $amount): void
    {
        [$order] = $this->refundableOrder();
        $this->assertCreatedRefund($order, $this->submit($order, ['amount' => $amount]), $amount);
    }

    public static function explicitRefunds(): array
    {
        return ['partial' => ['40.00'], 'full' => ['100.00']];
    }

    public function test_server_computes_total_from_refund_quantity(): void
    {
        [$order, $itemId] = $this->refundableOrder();
        $response = $this->submit($order, [
            'compute_totals' => true,
            'line_items' => [['id' => $itemId, 'quantity' => 1]],
        ]);
        $this->assertCreatedRefund($order, $response, '50.00');
    }

    public function test_tax_inclusive_line_refunds_net_amount_and_tax_once(): void
    {
        $previousCalculateTaxes = get_option('woocommerce_calc_taxes');
        $previousInclusivePrices = get_option('woocommerce_prices_include_tax');
        update_option('woocommerce_calc_taxes', 'yes');
        update_option('woocommerce_prices_include_tax', 'yes');
        $rateId = \WC_Tax::_insert_tax_rate([
            'tax_rate_country' => 'US', 'tax_rate_state' => 'CA', 'tax_rate' => '10.0000',
            'tax_rate_name' => 'California', 'tax_rate_priority' => 1, 'tax_rate_class' => '',
        ]);

        try {
            $order = $this->createCreditKeyOrder();
            $order->set_prices_include_tax(true);
            $itemId = $order->add_product($this->createProduct(['regular_price' => '55.00', 'tax_status' => 'taxable']), 2, [
                'subtotal' => '100.00', 'total' => '100.00',
                'taxes' => ['subtotal' => [$rateId => '10.00'], 'total' => [$rateId => '10.00']],
            ]);
            $order->update_taxes();
            $order->calculate_totals(false);
            $this->markPaid($order);
            $this->markConfirmed($order);
            wp_set_current_user(self::factory()->user->create(['role' => 'shop_manager']));
            self::assertSame(110.0, (float) wc_get_order($order->get_id())->get_total());

            $response = $this->submit($order, [
                'amount' => '55.00',
                'line_items' => [[
                    'id' => $itemId, 'quantity' => 1, 'refund_total' => '50.00',
                    'refund_tax' => [['id' => $rateId, 'refund_total' => '5.00']],
                ]],
            ]);
            $this->assertCreatedRefund($order, $response, '55.00');
            $refund = wc_get_order($order->get_id())->get_refunds()[0];
            self::assertSame(-5.0, (float) $refund->get_total_tax());
        } finally {
            \WC_Tax::_delete_tax_rate($rateId);
            update_option('woocommerce_calc_taxes', $previousCalculateTaxes);
            update_option('woocommerce_prices_include_tax', $previousInclusivePrices);
        }
    }

    public function test_preview_request_creates_no_remote_refund(): void
    {
        [$order, $itemId] = $this->refundableOrder();
        $before = $this->refundState($order);
        $response = $this->submit($order, [
            'line_items' => [['line_item_id' => $itemId, 'quantity' => 1]],
        ], '/preview');

        self::assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        self::assertSame(50.0, (float) $response->get_data()['total']);
        $this->assertUnchanged($order, $before);
    }

    /** @dataProvider invalidAllocations */
    public function test_invalid_refund_allocations_do_not_reach_credit_key(string $kind, string $amount, string $lineAmount): void
    {
        $this->requiresWooCommerce('11.3.0');
        [$order, $itemId] = $this->refundableOrder();
        if ($kind === 'remaining') {
            // Leave just $10 on the first line and $60 overall.
            $order->add_product($this->createProduct(['regular_price' => '50.00']));
            $order->calculate_totals();
            self::assertSame(201, $this->submit($order, [
                'amount' => '90.00', 'line_items' => [['id' => $itemId, 'refund_total' => '90.00']],
            ])->get_status());
            CreditKeyFake::reset();
        }
        $before = $this->refundState(wc_get_order($order->get_id()));

        $response = $this->submit($order, [
            'amount' => $amount,
            'line_items' => [['id' => $kind === 'missing' ? PHP_INT_MAX : $itemId, 'refund_total' => $lineAmount]],
        ]);

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertLessThan(500, $response->get_status());
        $this->assertUnchanged($order, $before);
    }

    public static function invalidAllocations(): array
    {
        return [
            'above request total' => ['total', '20.00', '21.00'],
            'above remaining line balance' => ['remaining', '20.00', '20.00'],
            'unknown item' => ['missing', '20.00', '20.00'],
        ];
    }

    private function refundableOrder(): array
    {
        $order = $this->createCreditKeyOrder();
        $itemId = $order->add_product($this->createProduct(['regular_price' => '50.00']), 2);
        $order->calculate_totals();
        $this->markPaid($order);
        $this->markConfirmed($order);
        wp_set_current_user(self::factory()->user->create(['role' => 'shop_manager']));
        return [$order, $itemId];
    }

    private function submit(WC_Order $order, array $body, string $suffix = ''): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', '/wc/v3/orders/' . $order->get_id() . '/refunds' . $suffix);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body + ($suffix === '' ? ['api_refund' => true] : []), JSON_THROW_ON_ERROR));
        return rest_do_request($request);
    }

    private function assertCreatedRefund(WC_Order $order, WP_REST_Response $response, string $expected): void
    {
        self::assertSame(201, $response->get_status(), wp_json_encode($response->get_data()));
        $calls = CreditKeyFake::calls('/ecomm/refund');
        self::assertCount(1, $calls);
        self::assertSame((float) $expected, (float) $calls[0]['body']['amount']);
        $saved = wc_get_order($order->get_id());
        self::assertCount(1, $saved->get_refunds());
        self::assertSame((float) $expected, (float) $saved->get_meta('ck_refunded_amount'));
        $full = (float) $expected === (float) $saved->get_total();
        self::assertSame($full, (bool) $saved->get_meta('ck_is_refunded'));
        self::assertSame($full ? 'refunded' : 'processing', $saved->get_status());
    }

    private function assertUnchanged(WC_Order $order, array $before): void
    {
        self::assertSame([], CreditKeyFake::calls('/ecomm/refund'));
        self::assertSame($before, $this->refundState(wc_get_order($order->get_id())));
    }

    private function refundState(WC_Order $order): array
    {
        return [count($order->get_refunds()), $order->get_meta('ck_refunded_amount'), $order->get_meta('ck_is_refunded')];
    }
}
