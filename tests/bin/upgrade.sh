#!/usr/bin/env bash
set -euo pipefail

[[ ${CK_HARNESS:-} == 1 && $PWD == /var/www/html && -d /results && -n ${WC_UPGRADE_VERSION:-} ]]
[[ -f /opt/wc-upgrade/woocommerce/woocommerce.php && -f wp-content/plugins/woocommerce/woocommerce.php ]]

cp /results/installed.json /results/installed-before.json
[[ $(wp --allow-root option get woocommerce_db_version) == "$WC_VERSION" ]] || {
    echo "Expected WooCommerce database version $WC_VERSION before upgrading." >&2
    exit 1
}
rm -r -- wp-content/plugins/woocommerce
cp -a /opt/wc-upgrade/woocommerce wp-content/plugins/woocommerce

wp --allow-root eval-file /workspace/tests/php/upgrade/pending-return.php
wp --allow-root wc update
actual=$(wp --allow-root option get woocommerce_db_version)
if [[ $actual != "$WC_UPGRADE_VERSION" ]]; then
    echo "Database version $actual after wp wc update; running WooCommerce database update actions." >&2
    wp --allow-root action-scheduler run --group=woocommerce-db-updates
fi
WC_VERSION=$WC_UPGRADE_VERSION wp --allow-root eval 'require "/workspace/tests/docker/wp/installed.php";'
actual=$(wp --allow-root option get woocommerce_db_version)
if [[ $actual != "$WC_UPGRADE_VERSION" ]]; then
    echo "WooCommerce database version $actual did not reach $WC_UPGRADE_VERSION." >&2
    exit 1
fi
