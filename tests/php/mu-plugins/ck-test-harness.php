<?php

declare(strict_types=1);

use CreditKeyTests\CreditKeyFake;

if (getenv('CK_HARNESS') !== '1' || getenv('CK_BROWSER_STORE') === false) {
    return;
}

require_once '/workspace/tests/php/support/BrowserFixtures.php';
\CreditKeyTests\BrowserFixtures::register();

add_action('rest_api_init', static function (): void {
    register_rest_route('ck-test/v1', '/fake/reset', [
        'methods' => 'POST',
        'permission_callback' => 'ck_test_harness_authorized',
        'callback' => static function (): WP_REST_Response {
            CreditKeyFake::reset();
            return new WP_REST_Response(['ok' => true]);
        },
    ]);
    register_rest_route('ck-test/v1', '/fake/script', [
        'methods' => 'POST',
        'permission_callback' => 'ck_test_harness_authorized',
        'callback' => static function (WP_REST_Request $request): WP_REST_Response {
            $path = $request->get_param('path');
            $response = $request->get_param('response');
            if (!is_string($path) || !is_array($response)) {
                return new WP_REST_Response(['message' => 'Invalid fake response.'], 400);
            }
            CreditKeyFake::script($path, $response);
            return new WP_REST_Response(['ok' => true]);
        },
    ]);
    register_rest_route('ck-test/v1', '/fake/journal', [
        'methods' => 'GET',
        'permission_callback' => 'ck_test_harness_authorized',
        'callback' => static fn (): WP_REST_Response => new WP_REST_Response(CreditKeyFake::journal()),
    ]);
    register_rest_route('ck-test/v1', '/payment/(?P<id>\d+)', [
        'methods' => 'POST',
        'permission_callback' => 'ck_test_harness_authorized',
        'callback' => static function (WP_REST_Request $request): WP_REST_Response {
            try {
                $gateway = WC()->payment_gateways()->payment_gateways()['credit_key'];
                return new WP_REST_Response($gateway->process_payment((int) $request['id']));
            } catch (Exception $error) {
                return new WP_REST_Response(['message' => $error->getMessage()], 400);
            }
        },
    ]);
});

function ck_test_harness_authorized(WP_REST_Request $request): bool
{
    $token = getenv('CK_TEST_RUN_TOKEN');
    return is_string($token) && $token !== '' && hash_equals($token, (string) $request->get_header('x-ck-test-token'));
}
