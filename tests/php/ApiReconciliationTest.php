<?php

declare(strict_types=1);

namespace CreditKeyTests;

use CreditKey\Api;
use CreditKey\Exceptions\OperationErrorException;

final class ApiReconciliationTest extends CkTestCase
{
    public function test_sdk_logging_respects_gateway_setting(): void
    {
        $messages = [];
        $capture = static function (string $message, string $level, array $context) use (&$messages) {
            if ($level === 'debug' && ($context['source'] ?? null) === 'credit_key') {
                $messages[] = $message;
                return null;
            }
            return $message;
        };
        $previousThreshold = get_option('woocommerce_logger_threshold');
        update_option('woocommerce_logger_threshold', 'debug');
        add_filter('woocommerce_logger_log_message', $capture, 10, 3);
        try {
            Api::configure(Api::STAGING, 'pk_test_harness', 'sk_test_harness');
            $this->configureGateway(['logging' => 'no']);
            self::assertTrue(\CreditKey\Checkout::completeCheckout('ck_123'));
            self::assertSame([], $messages);
            $this->configureGateway(['logging' => 'yes']);
            self::assertTrue(\CreditKey\Checkout::completeCheckout('ck_123'));
            self::assertStringContainsString('checkout.complete.request', implode("\n", $messages));
            self::assertStringContainsString('checkout.complete.response', implode("\n", $messages));
        } finally {
            update_option('woocommerce_logger_threshold', $previousThreshold);
            remove_filter('woocommerce_logger_log_message', $capture, 10);
        }
    }

    public function test_checkout_sends_the_same_url_for_shopper_and_server_completion(): void
    {
        $order = $this->createCreditKeyOrder();
        $result = $this->gateway()->process_payment($order->get_id());
        self::assertSame('success', $result['result']);

        $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
        self::assertCount(1, $calls);
        $payload = $calls[0]['body'];
        self::assertStringContainsString('order_id=' . $order->get_id() . '&id=%CKKEY%', $payload['return_url']);
        self::assertSame($payload['return_url'], $payload['order_complete_url'] ?? null);
        self::assertSame('redirect', $payload['mode']);
        self::assertArrayNotHasKey('merchant_data', $payload);
    }

    public function test_api_requests_set_timeouts(): void
    {
        Api::configure(Api::STAGING, 'pk_test_harness', 'sk_test_harness');
        Api::get('/ecomm/find_order', ['id' => 'ck_123']);
        Api::post('/ecomm/is_displayed_in_checkout', ['cart_items' => [], 'remote_customer_id' => 0]);

        $calls = CreditKeyFake::journal();
        self::assertSame(['GET', 'POST'], array_column($calls, 'method'));
        foreach ($calls as $call) {
            self::assertSame(10, $call['options'][CURLOPT_CONNECTTIMEOUT] ?? null);
            self::assertSame(30, $call['options'][CURLOPT_TIMEOUT] ?? null);
        }
    }

    public function test_api_error_message_truncates_response_to_500_chars(): void
    {
        Api::configure(Api::STAGING, 'pk_test_harness', 'sk_test_harness');
        $excerpt = str_repeat('a', 500);
        CreditKeyFake::script('/ecomm/find_order', ['status' => 500, 'raw' => $excerpt . 'unlogged-tail']);

        try {
            Api::get('/ecomm/find_order', ['id' => 'ck_123']);
            self::fail('Expected an API error.');
        } catch (OperationErrorException $error) {
            self::assertSame('Credit Key API request failed with HTTP status 500: ' . $excerpt, $error->getMessage());
        }
    }
}
