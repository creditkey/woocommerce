<?php

declare(strict_types=1);

if (getenv('CK_HARNESS') !== '1' || !getenv('WC_UPGRADE_VERSION') || !is_file('/results/upgrade-seed.json')) {
    throw new RuntimeException('The upgrade group requires a seeded disposable upgrade cell.');
}

require '/var/www/html/wp-load.php';
require_once __DIR__ . '/../support/WebhookRunner.php';

WC()->payment_gateways();
