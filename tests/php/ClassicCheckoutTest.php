<?php

declare(strict_types=1);

namespace CreditKeyTests;

use WC_Order;

final class CheckoutResultIntercept extends \Error
{
    public $result;

    public function __construct(array $result)
    {
        parent::__construct('Checkout result intercepted.');
        $this->result = $result;
    }
}

final class RedirectIntercept extends \Error
{
    public $location;

    public function __construct(string $location)
    {
        parent::__construct('Redirect intercepted.');
        $this->location = $location;
    }
}

final class ClassicCheckoutTest extends CkTestCase
{
    public function test_classic_checkout_form_submission_persists_custom_billing_values_before_credit_key_payment(): void
    {
        $this->setCheckoutCart($this->createProduct(['regular_price' => '100.00', 'sku' => 'FORM-SKU', 'virtual' => true]));
        $customFields = static function (array $fields): array {
            $fields['billing']['billing_company']['required'] = false;
            $fields['billing']['billing_postcode']['required'] = false;

            return $fields;
        };
        add_filter('woocommerce_checkout_fields', $customFields);
        $orderId = 0;
        $captureOrder = static function (int $createdOrderId) use (&$orderId): void {
            $orderId = $createdOrderId;
        };
        $captureResult = static function (array $result): array {
            throw new CheckoutResultIntercept($result);
        };
        add_action('woocommerce_checkout_order_processed', $captureOrder);
        add_filter('woocommerce_payment_successful_result', $captureResult, 10, 2);

        try {
            $result = $this->submitClassicCheckout([
                'billing_first_name' => 'Ada',
                'billing_last_name' => 'Lovelace',
                'billing_company' => 'Analytical Engines',
                'billing_email' => 'ada@example.invalid',
                'billing_address_1' => '12 St James Square',
                'billing_city' => 'London',
                'billing_country' => 'GB',
                'billing_postcode' => 'SW1Y 4LB',
            ]);
        } finally {
            remove_filter('woocommerce_checkout_fields', $customFields);
            remove_action('woocommerce_checkout_order_processed', $captureOrder);
            remove_filter('woocommerce_payment_successful_result', $captureResult, 10);
        }

        $order = wc_get_order($orderId);
        $request = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body'];

        self::assertInstanceOf(WC_Order::class, $order);
        self::assertSame('success', $result['result']);
        self::assertSame('Ada', $order->get_billing_first_name());
        self::assertSame('Analytical Engines', $order->get_billing_company());
        self::assertSame('SW1Y 4LB', $order->get_billing_postcode());
        self::assertSame('Ada', $request['billing_address']['first_name']);
        self::assertSame('Analytical Engines', $request['billing_address']['company_name']);
        self::assertSame('SW1Y 4LB', $request['billing_address']['zip']);
    }

    public function test_order_pay_form_submission_redirects_to_the_credit_key_checkout_url(): void
    {
        $order = $this->createClassicOrder();
        $redirect = static function (string $location): string {
            throw new RedirectIntercept($location);
        };
        add_filter('wp_redirect', $redirect);

        try {
            $location = $this->runOrderPayActionAndCaptureRedirect($order, 0, ['payment_method' => 'credit_key']);
        } finally {
            remove_filter('wp_redirect', $redirect);
        }

        self::assertSame('https://staging.creditkey.com/app/fake-checkout/1', $location);
        self::assertCount(1, CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_gateway_processes_a_classic_order_with_custom_billing_fields(): void
    {
        $order = $this->createClassicOrder();
        $order->set_billing_first_name('Ada');
        $order->set_billing_last_name('Lovelace');
        $order->set_billing_company('Analytical Engines');
        $order->set_billing_postcode('94105-1234');
        $order->save();

        $result = $this->gateway()->process_payment($order->get_id());
        $request = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body'];

        self::assertSame('success', $result['result']);
        self::assertSame('Ada', $request['billing_address']['first_name']);
        self::assertSame('Lovelace', $request['billing_address']['last_name']);
        self::assertSame('Analytical Engines', $request['billing_address']['company_name']);
        self::assertSame('94105-1234', $request['billing_address']['zip']);
    }

    public function test_order_pay_with_empty_cart_uses_order_total_and_payment_page_as_cancel_url(): void
    {
        $order = $this->createClassicOrder('125.50');
        WC()->cart->empty_cart();
        $this->setOrderPayContext($order);

        $result = $this->gateway()->process_payment($order->get_id());
        $request = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body'];

        self::assertSame('success', $result['result']);
        self::assertSame('125.50', $request['charges']['grand_total']);
        self::assertSame($order->get_checkout_payment_url(), $request['cancel_url']);
    }

    public function test_order_pay_without_a_method_adds_a_notice_and_does_not_begin_checkout(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);

        $this->runOrderPayAction($order, $customerId);

        $expectedNotice = version_compare(WC()->version, '11.4.0', '>=')
            ? 'Please select a payment method.'
            : 'Invalid payment method.';
        self::assertSame($expectedNotice, wc_get_notices('error')[0]['notice']);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_checkout_draft_order_cannot_begin_checkout(): void
    {
        if (version_compare(WC()->version, '11.3.1', '<')) {
            self::markTestSkipped('Requires the classic order-pay draft rejection introduced in WooCommerce 11.3.1.');
        }
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);
        $order->set_status('checkout-draft');
        $order->save();

        $this->runOrderPayAction($order, $customerId, ['payment_method' => 'credit_key']);

        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_paid_order_cannot_begin_checkout_again(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);
        $this->markPaid($order);

        $this->runOrderPayAction($order, $customerId, ['payment_method' => 'credit_key']);

        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_order_pay_with_a_wrong_key_cannot_begin_checkout(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);

        $this->runOrderPayAction($order, $customerId, ['payment_method' => 'credit_key'], 'wc_order_wrong');

        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_order_pay_by_another_user_cannot_begin_checkout(): void
    {
        if (version_compare(WC()->version, '11.3.1', '<')) {
            self::markTestSkipped('Requires the classic order-pay ownership check introduced in WooCommerce 11.3.1.');
        }
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);

        $this->runOrderPayAction($order, $this->createCustomer(), ['payment_method' => 'credit_key']);

        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_signed_in_tax_exempt_customer_retry_after_address_save_uses_new_order_and_current_totals(): void
    {
        $previousCalculateTaxes = get_option('woocommerce_calc_taxes');
        $previousInclusivePrices = get_option('woocommerce_prices_include_tax');
        $rateId = $this->enableCaliforniaTax();
        $customerId = $this->createCustomer(['user_email' => 'ada@example.invalid']);
        wp_set_current_user($customerId);
        $previousCustomer = WC()->customer;
        $previousSessionCustomer = WC()->session->get('customer');
        WC()->customer = new \WC_Customer($customerId, true);
        $product = $this->createProduct(['regular_price' => '100.00', 'virtual' => true]);
        $this->setCheckoutCart($product);

        $createdOrderIds = [];
        $captureOrder = static function (int $orderId) use (&$createdOrderIds): void {
            $createdOrderIds[] = $orderId;
        };
        $captureResult = static function (array $result): array {
            throw new CheckoutResultIntercept($result);
        };
        add_action('woocommerce_checkout_order_processed', $captureOrder);
        add_filter('woocommerce_payment_successful_result', $captureResult, 10, 2);

        try {
            CreditKeyFake::script('/ecomm/begin_checkout', ['status' => 500, 'times' => 1]);
            $this->submitClassicCheckoutWithoutSuccessfulResult($this->classicCheckoutFields('94105'));

            self::assertCount(1, $createdOrderIds, wp_json_encode(wc_get_notices('error')));
            $failedOrder = wc_get_order($createdOrderIds[0]);
            $firstRequest = CreditKeyFake::calls('/ecomm/begin_checkout')[0]['body'];
            self::assertInstanceOf(WC_Order::class, $failedOrder);
            self::assertFalse($failedOrder->is_paid());
            self::assertSame('110.00', $this->displayedCartTotal());
            self::assertSame($this->displayedCartTotal(), $firstRequest['charges']['grand_total']);
            self::assertSame((string) $failedOrder->get_total(), $firstRequest['charges']['grand_total']);
            self::assertSame((string) $failedOrder->get_order_number(), $firstRequest['remote_id']);

            wc_clear_notices();
            $addressSaveRedirect = $this->saveTaxExemptBillingAddress($customerId, '94105-1234');
            wc_clear_notices();
            WC()->customer = new \WC_Customer($customerId, true);
            self::assertTrue(WC()->customer->get_is_vat_exempt());
            WC()->cart->calculate_totals();

            self::assertStringContainsString('edit-address', $addressSaveRedirect);
            self::assertSame('94105-1234', (new \WC_Customer($customerId))->get_billing_postcode());
            self::assertSame('100.00', $this->displayedCartTotal());

            $result = $this->submitClassicCheckout($this->classicCheckoutFields('94105-1234'));
            $displayedTotal = $this->displayedCartTotal();
        } finally {
            remove_action('woocommerce_checkout_order_processed', $captureOrder);
            remove_filter('woocommerce_payment_successful_result', $captureResult, 10);
            wc_clear_notices();
            WC()->session->set('customer', $previousSessionCustomer);
            WC()->customer = $previousCustomer;
            \WC_Tax::_delete_tax_rate($rateId);
            update_option('woocommerce_calc_taxes', $previousCalculateTaxes);
            update_option('woocommerce_prices_include_tax', $previousInclusivePrices);
        }

        self::assertSame('success', $result['result']);
        self::assertCount(2, $createdOrderIds);
        self::assertNotSame($failedOrder->get_id(), $createdOrderIds[1]);
        self::assertFalse(wc_get_order($failedOrder->get_id())->is_paid());

        $retriedOrder = wc_get_order($createdOrderIds[1]);
        $requests = CreditKeyFake::calls('/ecomm/begin_checkout');
        $retryRequest = $requests[1]['body'];

        self::assertInstanceOf(WC_Order::class, $retriedOrder);
        self::assertCount(2, $requests);
        self::assertSame((string) $retriedOrder->get_total(), $retryRequest['charges']['grand_total']);
        self::assertSame($displayedTotal, $retryRequest['charges']['grand_total']);
        self::assertSame((string) $retriedOrder->get_order_number(), $retryRequest['remote_id']);
        self::assertSame($retriedOrder->get_id(), $this->returnUrlOrderId($retryRequest['return_url']));
    }

    public function test_order_pay_retry_uses_the_same_pending_order(): void
    {
        $customerId = $this->createCustomer();
        $order = $this->createClassicOrder('100.00', $customerId);
        CreditKeyFake::script('/ecomm/begin_checkout', ['status' => 500, 'times' => 1]);
        $redirect = static function (string $location): string {
            throw new RedirectIntercept($location);
        };
        add_filter('wp_redirect', $redirect);

        try {
            $this->runOrderPayAction($order, $customerId, ['payment_method' => 'credit_key']);
            wc_clear_notices();

            $location = $this->runOrderPayActionAndCaptureRedirect($order, $customerId, ['payment_method' => 'credit_key']);
        } finally {
            remove_filter('wp_redirect', $redirect);
            wc_clear_notices();
        }
        $requests = CreditKeyFake::calls('/ecomm/begin_checkout');

        self::assertSame('https://staging.creditkey.com/app/fake-checkout/2', $location);
        self::assertCount(2, $requests);
        self::assertSame($requests[0]['body']['remote_id'], $requests[1]['body']['remote_id']);
        self::assertSame((string) $order->get_order_number(), $requests[1]['body']['remote_id']);
        self::assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    private function createClassicOrder(string $price = '100.00', int $customerId = 0): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $order->set_customer_id($customerId);
        $order->add_product($this->createProduct(['regular_price' => $price, 'sku' => 'CLASSIC-SKU']));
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

    private function setCheckoutCart($product): void
    {
        wc_clear_notices();
        WC()->cart->empty_cart();
        WC()->cart->add_to_cart($product->get_id());
        WC()->cart->calculate_totals();
        add_filter('woocommerce_is_checkout', '__return_true');
    }

    private function enableCaliforniaTax(): int
    {
        update_option('woocommerce_calc_taxes', 'yes');
        update_option('woocommerce_prices_include_tax', 'no');
        return \WC_Tax::_insert_tax_rate([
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

    private function classicCheckoutFields(string $postcode): array
    {
        return [
            'billing_first_name' => 'Ada',
            'billing_last_name' => 'Lovelace',
            'billing_email' => 'ada@example.invalid',
            'billing_address_1' => '12 St James Square',
            'billing_city' => 'San Francisco',
            'billing_state' => 'CA',
            'billing_country' => 'US',
            'billing_postcode' => $postcode,
            'billing_phone' => '4155550100',
        ];
    }

    private function displayedCartTotal(): string
    {
        $total = number_format((float) WC()->cart->get_total('edit'), 2, '.', '');
        self::assertSame(wc_price($total), WC()->cart->get_total());
        return $total;
    }

    private function saveTaxExemptBillingAddress(int $customerId, string $postcode): string
    {
        global $wp;

        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $originalQueryVars = $wp->query_vars;
        $originalUser = get_current_user_id();
        $markTaxExempt = static function (int $savedCustomerId) use ($customerId): void {
            if ($savedCustomerId === $customerId) {
                $sessionCustomer = new \WC_Customer($savedCustomerId, true);
                $sessionCustomer->set_is_vat_exempt(true);
                $sessionCustomer->save();
            }
        };
        $captureRedirect = static function (string $location): string {
            throw new RedirectIntercept($location);
        };
        $location = '';

        wp_set_current_user($customerId);
        $wp->query_vars['edit-address'] = 'billing';
        $_POST = [
            'action' => 'edit_address',
            'woocommerce-edit-address-nonce' => wp_create_nonce('woocommerce-edit_address'),
            'billing_first_name' => 'Ada',
            'billing_last_name' => 'Lovelace',
            'billing_email' => 'ada@example.invalid',
            'billing_address_1' => '12 St James Square',
            'billing_city' => 'San Francisco',
            'billing_state' => 'CA',
            'billing_country' => 'US',
            'billing_postcode' => $postcode,
            'billing_phone' => '4155550100',
        ];
        $_REQUEST = $_POST;
        add_action('woocommerce_customer_save_address', $markTaxExempt);
        add_filter('wp_redirect', $captureRedirect);

        try {
            \WC_Form_Handler::save_address();
        } catch (RedirectIntercept $intercept) {
            $location = $intercept->location;
        } finally {
            remove_action('woocommerce_customer_save_address', $markTaxExempt);
            remove_filter('wp_redirect', $captureRedirect);
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
            $wp->query_vars = $originalQueryVars;
            wp_set_current_user($originalUser);
        }

        return $location;
    }

    private function returnUrlOrderId(string $returnUrl): int
    {
        parse_str((string) wp_parse_url($returnUrl, PHP_URL_QUERY), $parameters);

        return (int) ($parameters['order_id'] ?? 0);
    }

    private function submitClassicCheckout(array $fields): array
    {
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $_POST = array_replace([
            'payment_method' => 'credit_key',
            'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
        ], $fields);
        $_REQUEST = $_POST;

        try {
            WC()->checkout()->process_checkout();
        } catch (CheckoutResultIntercept $intercept) {
            return $intercept->result;
        } finally {
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
        }

        $notices = array_map(static function (array $notice): string {
            return wp_strip_all_tags($notice['notice']);
        }, wc_get_notices('error'));
        self::fail('The checkout response was not intercepted. Notices: ' . implode(' | ', $notices));
    }

    private function submitClassicCheckoutWithoutSuccessfulResult(array $fields): void
    {
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $_POST = array_replace([
            'payment_method' => 'credit_key',
            'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
        ], $fields);
        $_REQUEST = $_POST;

        try {
            WC()->checkout()->process_checkout();
        } catch (CheckoutResultIntercept $intercept) {
            self::fail('The scripted Credit Key failure unexpectedly produced a successful checkout result.');
        } finally {
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
        }
    }

    private function setOrderPayContext(WC_Order $order): void
    {
        global $wp;

        $wp->query_vars['order-pay'] = $order->get_id();
        add_filter('woocommerce_is_checkout', '__return_true');
        add_filter('woocommerce_is_checkout_pay_page', '__return_true');
    }

    private function runOrderPayAction(WC_Order $order, int $customerId, array $post = [], ?string $key = null): void
    {
        global $wp;

        $originalGet = $_GET;
        $originalPost = $_POST;
        $originalRequest = $_REQUEST;
        $originalQueryVars = $wp->query_vars;
        $originalUser = get_current_user_id();
        $outputBufferLevel = ob_get_level();
        wc_clear_notices();
        wp_set_current_user($customerId);
        $_GET = ['key' => $key ?? $order->get_order_key()];
        $_POST = array_replace([
            'woocommerce_pay' => '1',
            'woocommerce-pay-nonce' => wp_create_nonce('woocommerce-pay'),
        ], $post);
        $_REQUEST = $_GET + $_POST;
        $wp->query_vars['order-pay'] = $order->get_id();

        try {
            \WC_Form_Handler::pay_action();
        } finally {
            while (ob_get_level() > $outputBufferLevel) {
                ob_end_clean();
            }
            $_GET = $originalGet;
            $_POST = $originalPost;
            $_REQUEST = $originalRequest;
            $wp->query_vars = $originalQueryVars;
            wp_set_current_user($originalUser);
        }
    }

    private function runOrderPayActionAndCaptureRedirect(WC_Order $order, int $customerId, array $post = []): string
    {
        try {
            $this->runOrderPayAction($order, $customerId, $post);
        } catch (RedirectIntercept $intercept) {
            return $intercept->location;
        }

        self::fail('The order-pay redirect was not intercepted.');
    }
}
