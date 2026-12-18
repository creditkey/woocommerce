<?php

declare(strict_types=1);

if (getenv('CK_HARNESS') !== '1'
    || gethostbyname('staging.creditkey.com') !== '127.0.0.1'
    || gethostbyname('www.creditkey.com') !== '127.0.0.1') {
    throw new RuntimeException('The harness requires its isolated Compose environment.');
}

require_once __DIR__ . '/CreditKeyFake.php';
require_once __DIR__ . '/CreditKeyHttpStub.php';

if (!function_exists('CreditKey\\curl_exec')
    || (new ReflectionFunction('CreditKey\\curl_exec'))->getFileName() !== __DIR__ . '/CreditKeyHttpStub.php') {
    throw new RuntimeException('The Credit Key HTTP stub must be loaded before the SDK.');
}

define('DB_NAME', 'ck_harness');
define('DB_USER', 'ck_harness');
define('DB_PASSWORD', 'ck_harness_db');
define('DB_HOST', 'db');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_TESTS_DOMAIN', 'wp');
define('WP_TESTS_EMAIL', 'admin@example.invalid');
define('WP_TESTS_TITLE', 'Credit Key harness');
define('WP_PHP_BINARY', PHP_BINARY);
define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', '/opt/ck-php/vendor/yoast/phpunit-polyfills');

$table_prefix = 'ck_harness_';
if (!defined('ABSPATH')) {
    define('ABSPATH', '/var/www/html/');
}
