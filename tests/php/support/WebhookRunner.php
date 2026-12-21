<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class CapturedWebhookRedirect extends \RuntimeException
{
}

final class WebhookRunner
{
    /** @return array{location:string, status:int} */
    public static function dispatch(array $query): array
    {
        $originalQuery = $_GET;
        $originalRequest = $_REQUEST;
        $_GET = $_REQUEST = wp_slash($query);
        $capture = static function (string $location, int $status): string {
            throw new CapturedWebhookRedirect($location, $status);
        };

        add_filter('wp_redirect', $capture, PHP_INT_MAX, 2);
        try {
            do_action('woocommerce_api_credit_key');
            return ['location' => '', 'status' => 200];
        } catch (CapturedWebhookRedirect $redirect) {
            return ['location' => $redirect->getMessage(), 'status' => $redirect->getCode()];
        } finally {
            remove_filter('wp_redirect', $capture, PHP_INT_MAX);
            $_GET = $originalQuery;
            $_REQUEST = $originalRequest;
        }
    }

    public static function followReturnUrl(string $returnUrl, string $ckOrderId): array
    {
        $url = wp_parse_url(str_replace('%CKKEY%', rawurlencode($ckOrderId), $returnUrl));
        $expected = wp_parse_url(home_url('/wc-api/credit_key'));
        foreach (['scheme', 'host', 'port', 'path', 'user', 'pass', 'fragment'] as $part) {
            if (($url[$part] ?? null) !== ($expected[$part] ?? null)) {
                throw new \UnexpectedValueException('The return URL does not target the harness Credit Key callback.');
            }
        }
        parse_str($url['query'] ?? '', $query);
        if (($query['id'] ?? null) !== $ckOrderId || empty($query['order_id'])) {
            throw new \UnexpectedValueException('The return URL is missing its checkout or order ID.');
        }
        return self::dispatch($query);
    }
}
