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
wp --allow-root option update permalink_structure '/%postname%/'
wp --allow-root option update woocommerce_custom_orders_table_data_sync_enabled no
storage_enabled=no
if [[ $CK_ORDER_STORAGE == hpos ]]; then storage_enabled=yes; fi
wp --allow-root option update woocommerce_custom_orders_table_enabled "$storage_enabled"
if [[ ${CK_BROWSER_SERVER:-0} == 1 ]]; then
    install -d -o www-data -g www-data -m 0700 /var/lib/ck-harness
    cat > .htaccess <<'APACHE'
RewriteEngine On
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
APACHE
    install -d -m 0755 wp-content/mu-plugins
    install -m 0644 /workspace/tests/php/mu-plugins/ck-test-harness.php wp-content/mu-plugins/ck-test-harness.php
fi
wp --allow-root eval '
    require_once "/workspace/tests/php/support/GatewaySettings.php";
    $browser = getenv("CK_BROWSER_SERVER") === "1";
    \CreditKeyTests\GatewaySettings::apply($browser ? ["product_page" => "yes", "cart_page" => "yes", "min_checkout" => 75, "min_cart" => 75] : []);
'
wp --allow-root plugin activate credit-key-payment-gateway
if [[ ${CK_BROWSER_SERVER:-0} == 1 ]]; then
    wp --allow-root option update woocommerce_coming_soon no
    wp --allow-root option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
    wp --allow-root eval '
        delete_transient("_wc_activation_redirect");
        WC_Install::create_pages();
        wp_insert_post([
            "post_title" => "Classic checkout fixture",
            "post_name" => "classic-checkout",
            "post_type" => "page",
            "post_status" => "publish",
            "post_content" => "[woocommerce_checkout]",
        ], true);
        wp_insert_post([
            "post_title" => "Classic cart fixture",
            "post_name" => "classic-cart",
            "post_type" => "page",
            "post_status" => "publish",
            "post_content" => "[woocommerce_cart]",
        ], true);
        foreach (["synthetic-checkout-product" => "100.00", "synthetic-threshold-product" => "40.00"] as $slug => $price) {
            $product = new WC_Product_Simple();
            $product->set_name(ucfirst(str_replace("-", " ", $slug)));
            $product->set_slug($slug);
            $product->set_regular_price($price);
            $product->set_virtual(true);
            $product->set_status("publish");
            $product->save();
        }
    '
fi
wp --allow-root eval 'require "/workspace/tests/docker/wp/installed.php";'
