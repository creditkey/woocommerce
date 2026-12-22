<?php

declare(strict_types=1);

if (getenv('WP_TESTS_SKIP_INSTALL') !== '1') {
    throw new RuntimeException('Run the integration suite against a provisioned disposable database via tests/bin/run.sh.');
}

define('WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/support/harness-config.php');
require '/opt/wp-tests/includes/bootstrap.php';

if (!class_exists('WC_Credit_Key') || !function_exists('WC')) {
    throw new RuntimeException('Both WooCommerce and Credit Key must be active in the harness database.');
}

foreach (['CkTestCase', 'OrderPayActions', 'StoreApiClient', 'WebhookRunner', 'DeprecationRecorder', 'TestCardGateway', 'ThirdPartyItemMeta'] as $helper) {
    require_once __DIR__ . '/support/' . $helper . '.php';
}

$registry = WC()->payment_gateways();
$testCard = new \CreditKeyTests\TestCardGateway();
$testCard->enabled = 'no';
$registry->payment_gateways[] = $testCard;
rest_get_server();
