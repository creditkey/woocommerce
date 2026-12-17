<?php

declare(strict_types=1);

use Automattic\WooCommerce\Utilities\OrderUtil;

$installed = [
    'wordpress' => get_bloginfo('version'),
    'woocommerce' => WC()->version,
    'woocommerce_db_version' => get_option('woocommerce_db_version'),
    'php' => PHP_VERSION,
    'curl' => curl_version()['version'],
    'order_storage' => OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'legacy',
    'hpos_sync' => get_option('woocommerce_custom_orders_table_data_sync_enabled'),
];
file_put_contents('/results/installed.json', json_encode($installed, JSON_THROW_ON_ERROR));

if ($installed['wordpress'] !== getenv('WP_VERSION') || $installed['woocommerce'] !== getenv('WC_VERSION')
    || PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION !== getenv('PHP_VERSION')
    || $installed['order_storage'] !== getenv('CK_ORDER_STORAGE') || $installed['hpos_sync'] !== 'no'
    || !$installed['woocommerce_db_version'] || wc_get_base_location()['country'] !== 'US') {
    WP_CLI::error('The installed versions, storage mode, or base country did not match the requested cell.');
}
