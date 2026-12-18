<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Shipping;

final class ChargesTest extends CkTestCase
{
    private $originalCalculateTaxes;
    private $originalPricesIncludeTax;

    public function set_up()
    {
        parent::set_up();
        global $wpdb;

        $this->originalCalculateTaxes = get_option('woocommerce_calc_taxes');
        $this->originalPricesIncludeTax = get_option('woocommerce_prices_include_tax');
        update_option('woocommerce_calc_taxes', 'no');
        update_option('woocommerce_prices_include_tax', 'no');
        $wpdb->query("DELETE FROM {$wpdb->prefix}woocommerce_tax_rates");
        \WC_Cache_Helper::get_transient_version('taxes', true);
    }

    public function tear_down()
    {
        update_option('woocommerce_calc_taxes', $this->originalCalculateTaxes);
        update_option('woocommerce_prices_include_tax', $this->originalPricesIncludeTax);
        \WC_Cache_Helper::get_transient_version('taxes', true);
        parent::tear_down();
    }

    public function test_store_api_reports_a_translated_error_when_begin_checkout_has_no_redirect_url(): void
    {
        $product = $this->createProduct(['regular_price' => '100.00']);
        $storeApi = new StoreApiClient($this->createCustomer());
        self::assertSame(201, $storeApi->addToCart($product->get_id())->get_status());
        CreditKeyFake::script('/ecomm/begin_checkout', ['raw' => '{}']);

        $response = $storeApi->checkout();

        self::assertSame(400, $response->get_status());
        self::assertSame('woocommerce_rest_checkout_process_payment_error', $response->get_data()['code']);
        self::assertSame('Credit Key could not start checkout. Please try again.', $response->get_data()['message']);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_begin_checkout_serializes_plain_order_charges_and_items(): void
    {
        $order = $this->createOrder('100.00', 2, 'PLAIN-SKU');

        $request = $this->beginCheckout($order);

        self::assertSame((string) $order->get_total(), $request['charges']['grand_total']);
        self::assertSame('200.00', $request['charges']['total']);
        self::assertSame('0.00', $request['charges']['discount_amount']);
        self::assertSame($request['charges']['grand_total'], $this->chargeTotal($request['charges']));
        self::assertSame((string) $order->get_id(), $request['remote_id']);
        self::assertStringContainsString('order_id=' . $order->get_id(), $request['return_url']);
        self::assertStringContainsString('id=%CKKEY%', $request['return_url']);
        self::assertSame($order->get_items()[key($order->get_items())]->get_product_id(), $request['cart_items'][0]['merchant_id']);
        self::assertSame('PLAIN-SKU', $request['cart_items'][0]['sku']);
        self::assertSame(2, $request['cart_items'][0]['quantity']);
        self::assertSame('100.00', $request['cart_items'][0]['price']);
    }

    public function test_percent_coupon_keeps_charge_components_reconciled(): void
    {
        $order = $this->createOrder('100.00', 1);
        $this->applyCoupon($order, 'percent-ten', 'percent', '10');

        $request = $this->beginCheckout($order);

        $this->assertReconciledCharges($order, $request);
        self::assertSame('10.00', $request['charges']['discount_amount']);
    }

    public function test_fixed_coupon_keeps_charge_components_reconciled(): void
    {
        $order = $this->createOrder('100.00', 1);
        $this->applyCoupon($order, 'fixed-ten', 'fixed_cart', '10');

        $request = $this->beginCheckout($order);

        $this->assertReconciledCharges($order, $request);
        self::assertSame('10.00', $request['charges']['discount_amount']);
    }

    public function test_two_sequential_coupons_keep_charge_components_reconciled(): void
    {
        $order = $this->createOrder('100.00', 1);
        $this->applyCoupon($order, 'percent-ten', 'percent', '10');
        $this->applyCoupon($order, 'fixed-five', 'fixed_cart', '5');

        $request = $this->beginCheckout($order);

        $this->assertReconciledCharges($order, $request);
        self::assertSame('15.00', $request['charges']['discount_amount']);
    }

    /** @dataProvider shippingMethods */
    public function test_shipping_method_keeps_charge_components_reconciled(string $methodId, string $title): void
    {
        $order = $this->createOrder('100.00', 1);
        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_method_id($methodId);
        $shipping->set_method_title($title);
        $shipping->set_total('12.50');
        $order->add_item($shipping);
        $order->calculate_totals();
        $order->save();

        $request = $this->beginCheckout($order);

        $this->assertReconciledCharges($order, $request);
        self::assertSame('12.50', $request['charges']['shipping']);
    }

    public function shippingMethods(): array
    {
        return [
            'flat rate' => ['flat_rate:1', 'Flat rate'],
            'local pickup' => ['local_pickup:1', 'Local pickup'],
        ];
    }

    public function test_fee_order_preserves_saved_grand_total(): void
    {
        $order = $this->createOrder('100.00', 1);
        $fee = new WC_Order_Item_Fee();
        $fee->set_name('Handling');
        $fee->set_total('5.00');
        $order->add_item($fee);
        $order->calculate_totals();
        $order->save();

        $request = $this->beginCheckout($order);

        $this->assertGrandTotalAndRecordComponentDelta('fee', $order, $request);
    }

    public function test_tax_inclusive_order_preserves_saved_grand_total(): void
    {
        $this->enableCaliforniaTax(true);
        $order = $this->createOrder('110.00', 1);

        $request = $this->beginCheckout($order);

        $this->assertGrandTotalAndRecordComponentDelta('tax-inclusive', $order, $request);
    }

    public function test_exclusive_tax_is_included_in_the_saved_grand_total(): void
    {
        $this->enableCaliforniaTax();
        $order = $this->createOrder('100.00', 1);

        $request = $this->beginCheckout($order);

        self::assertSame((string) $order->get_total(), $request['charges']['grand_total']);
        self::assertSame('10.00', $request['charges']['tax']);
    }

    public function test_signed_in_tax_exempt_customer_keeps_zip_plus_four_and_zero_tax(): void
    {
        $this->enableCaliforniaTax();
        $customerId = $this->createCustomer();
        wp_set_current_user($customerId);
        $order = $this->createOrder('100.00', 1);
        $order->set_customer_id($customerId);
        $order->set_billing_postcode('94105-1234');
        $order->set_shipping_postcode('94105-1234');
        $order->calculate_totals();
        self::assertSame(10.0, (float) $order->get_total_tax());

        $order->update_meta_data('is_vat_exempt', 'yes');
        $order->calculate_totals();
        $order->save();

        $request = $this->beginCheckout(wc_get_order($order->get_id()));

        self::assertSame('94105-1234', $request['billing_address']['zip']);
        self::assertSame('0.00', $request['charges']['tax']);
        self::assertSame((string) $order->get_total(), $request['charges']['grand_total']);
    }

    /** @dataProvider malformedBeginCheckoutResponses */
    public function test_malformed_begin_checkout_response_throws_a_checkout_error_and_leaves_order_unpaid(array $response): void
    {
        $order = $this->createOrder('100.00', 1);
        CreditKeyFake::script('/ecomm/begin_checkout', $response);

        $caught = null;
        try {
            $this->gateway()->process_payment($order->get_id());
        } catch (\Exception $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(\Exception::class, $caught);
        self::assertSame('Credit Key could not start checkout. Please try again.', $caught->getMessage());
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    public function malformedBeginCheckoutResponses(): array
    {
        return [
            'invalid json' => [['raw' => 'not json']],
            'empty object' => [['raw' => '{}']],
        ];
    }

    private function createOrder(string $price, int $quantity, string $sku = 'CHARGE-SKU'): WC_Order
    {
        $product = $this->createProduct(['regular_price' => $price, 'sku' => $sku]);
        $order = $this->createCreditKeyOrder();
        $order->add_product($product, $quantity);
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

    private function applyCoupon(WC_Order $order, string $code, string $type, string $amount): void
    {
        $coupon = new WC_Coupon();
        $coupon->set_code($code);
        $coupon->set_discount_type($type);
        $coupon->set_amount($amount);
        $coupon->save();
        $order->apply_coupon($coupon);
        $order->calculate_totals();
        $order->save();
    }

    private function enableCaliforniaTax(bool $pricesIncludeTax = false): void
    {
        update_option('woocommerce_calc_taxes', 'yes');
        update_option('woocommerce_prices_include_tax', $pricesIncludeTax ? 'yes' : 'no');
        \WC_Tax::_insert_tax_rate([
            'tax_rate_country' => 'US',
            'tax_rate_state' => 'CA',
            'tax_rate' => '10.0000',
            'tax_rate_name' => 'California',
            'tax_rate_priority' => 1,
            'tax_rate_compound' => 0,
            'tax_rate_shipping' => 1,
            'tax_rate_order' => 1,
            'tax_rate_class' => '',
        ]);
    }

    private function beginCheckout(WC_Order $order): array
    {
        $result = $this->gateway()->process_payment($order->get_id());
        self::assertSame('success', $result['result']);

        return CreditKeyFake::calls('/ecomm/begin_checkout')[count(CreditKeyFake::calls('/ecomm/begin_checkout')) - 1]['body'];
    }

    private function assertReconciledCharges(WC_Order $order, array $request): void
    {
        $charges = $request['charges'];
        self::assertSame((string) $order->get_total(), $charges['grand_total']);
        self::assertSame(
            $charges['grand_total'],
            $this->chargeTotal($charges)
        );
    }

    private function assertGrandTotalAndRecordComponentDelta(string $scenario, WC_Order $order, array $request): void
    {
        $charges = $request['charges'];
        $componentTotal = $this->chargeTotal($charges);
        $delta = number_format((float) $charges['grand_total'] - (float) $componentTotal, 2, '.', '');

        self::assertSame((string) $order->get_total(), $charges['grand_total']);
        fwrite(STDERR, sprintf('[D3] %s component delta: %s%s', $scenario, $delta, PHP_EOL));
    }

    private function chargeTotal(array $charges): string
    {
        return number_format(
            (float) $charges['total'] - (float) $charges['discount_amount']
            + (float) $charges['shipping'] + (float) $charges['tax'],
            2,
            '.',
            ''
        );
    }
}
