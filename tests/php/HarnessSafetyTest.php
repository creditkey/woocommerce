<?php

declare(strict_types=1);

namespace CreditKeyTests;

use CreditKey\Api;
use CreditKey\Checkout;
use Automattic\WooCommerce\Utilities\OrderUtil;

final class HarnessSafetyTest extends \WP_UnitTestCase
{
    public function test_credit_key_http_stub_is_active(): void
    {
        self::assertTrue(function_exists('CreditKey\\curl_exec'));
        $gateway = WC()->payment_gateways()->payment_gateways()['credit_key'];
        Api::configure($gateway->api_url, $gateway->public_key, $gateway->shared_secret);
        CreditKeyFake::reset();

        self::assertTrue(Checkout::isDisplayedInCheckout([], 0));

        $journal = CreditKeyFake::journal();
        self::assertCount(1, $journal);
        self::assertSame('/ecomm/is_displayed_in_checkout', $journal[0]['path']);
        self::assertSame('pk_test_harness', $journal[0]['body']['public_key']);
    }

    public function test_credit_key_hosts_are_blackholed(): void
    {
        self::assertSame('127.0.0.1', gethostbyname('staging.creditkey.com'));
        self::assertSame('127.0.0.1', gethostbyname('www.creditkey.com'));
    }

    public function test_environment_matches_cell(): void
    {
        $storage = getenv('CK_ORDER_STORAGE');
        self::assertContains($storage, ['hpos', 'legacy']);
        self::assertSame(getenv('WP_VERSION'), get_bloginfo('version'));
        self::assertSame(getenv('WC_VERSION'), WC()->version);
        self::assertSame(getenv('PHP_VERSION'), PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
        self::assertSame($storage === 'hpos', OrderUtil::custom_orders_table_usage_is_enabled());
        self::assertSame('no', get_option('woocommerce_custom_orders_table_data_sync_enabled'));
    }

    public function test_gateway_is_staging_with_dummy_keys(): void
    {
        $gateway = WC()->payment_gateways()->payment_gateways()['credit_key'];

        self::assertTrue($gateway->testmode);
        self::assertSame('https://staging.creditkey.com/app', $gateway->api_url);
        self::assertSame('pk_test_harness', $gateway->public_key);
        self::assertSame('sk_test_harness', $gateway->shared_secret);
    }
}
