#!/usr/bin/env bash
set -euo pipefail

[[ ${CK_HARNESS:-} == 1 && $PWD == /var/www/html && -d /opt/wp-tests && -d /results ]]
case "${CK_ORDER_STORAGE:?}" in hpos|legacy) ;; *) exit 2 ;; esac

cat > wp-config.php <<'PHP'
<?php
define('DISABLE_WP_CRON', true);
require_once '/workspace/tests/php/support/harness-config.php';
require_once ABSPATH . 'wp-settings.php';
PHP

wp --allow-root core install --url=http://wp --title='Credit Key harness' \
    --admin_user=ck_harness --admin_password=ck_harness_admin --admin_email=admin@example.invalid --skip-email
wp --allow-root plugin activate woocommerce
wp --allow-root wc update
wp --allow-root option update woocommerce_default_country 'US:CA'
wp --allow-root option update woocommerce_custom_orders_table_data_sync_enabled no
storage_enabled=no
if [[ $CK_ORDER_STORAGE == hpos ]]; then storage_enabled=yes; fi
wp --allow-root option update woocommerce_custom_orders_table_enabled "$storage_enabled"
wp --allow-root eval '
    require_once "/workspace/tests/php/support/GatewaySettings.php";
    \CreditKeyTests\GatewaySettings::apply();
'
wp --allow-root plugin activate credit-key-payment-gateway
wp --allow-root eval 'require "/workspace/tests/docker/wp/installed.php";'
