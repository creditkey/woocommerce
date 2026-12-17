<?php

declare(strict_types=1);

namespace CreditKeyTests;

use InvalidArgumentException;
use UnexpectedValueException;

/** Scripted Credit Key API responses and a per-test request journal. */
final class CreditKeyFake
{
    private static array $journal = [];
    private static array $scripts = [];

    public static function reset(): void
    {
        self::$journal = [];
        self::$scripts = [];
    }

    /** @param array{status?:int, body?:mixed, raw?:string, curl_error?:string, delay_ms?:int, times?:int} $response */
    public static function script(string $path, array $response): void
    {
        $times = $response['times'] ?? 1;
        if (!is_int($times) || $times < 1) {
            throw new InvalidArgumentException('A scripted response must run at least once.');
        }

        unset($response['times']);
        for ($i = 0; $i < $times; $i++) {
            self::$scripts[$path][] = $response;
        }
    }

    /** @return list<array{method:string, path:string, query:array, body:array, options:array}> */
    public static function journal(): array
    {
        return self::$journal;
    }

    public static function calls(string $path): array
    {
        return array_values(array_filter(self::$journal, static function (array $request) use ($path): bool {
            return $request['path'] === $path;
        }));
    }

    /** Called only by the fake cURL functions. No request is forwarded. */
    public static function respond(array $options): array
    {
        $url = parse_url($options[CURLOPT_URL] ?? '');
        $path = $url['path'] ?? '';
        if (($url['scheme'] ?? '') !== 'https'
            || ($url['host'] ?? '') !== 'staging.creditkey.com'
            || !str_starts_with($path, '/app/ecomm/')) {
            throw new UnexpectedValueException('Credit Key tests may only use the synthetic staging API.');
        }

        $path = substr($path, strlen('/app'));
        $method = empty($options[CURLOPT_POST]) ? 'GET' : 'POST';
        parse_str($url['query'] ?? '', $query);
        $body = $method === 'POST'
            ? json_decode($options[CURLOPT_POSTFIELDS] ?? '', true, 512, JSON_THROW_ON_ERROR)
            : [];
        if (!is_array($body)) {
            throw new UnexpectedValueException('Expected a JSON object in the Credit Key request.');
        }

        $parameters = $method === 'POST' ? $body : $query;
        if (($parameters['public_key'] ?? null) !== 'pk_test_harness'
            || ($parameters['shared_secret'] ?? null) !== 'sk_test_harness') {
            self::$journal[] = ['method' => $method, 'path' => $path, 'query' => [], 'body' => [], 'options' => []];
            return self::encodeResponse(['status' => 401, 'body' => ['success' => false]]);
        }

        self::$journal[] = [
            'method' => $method,
            'path' => $path,
            'query' => $query,
            'body' => $body,
            'options' => $options,
        ];

        if (!empty(self::$scripts[$path])) {
            return self::encodeResponse(array_shift(self::$scripts[$path]));
        }

        return self::encodeResponse(['body' => self::defaultBody($path, $parameters)]);
    }

    private static function encodeResponse(array $response): array
    {
        $error = $response['curl_error'] ?? '';
        $status = $response['status'] ?? ($error === '' ? 200 : 0);

        if (!empty($response['delay_ms'])) {
            usleep($response['delay_ms'] * 1000);
        }

        $body = array_key_exists('body', $response)
            ? $response['body']
            : ['success' => $status === 200];

        return [
            'status' => $status,
            'raw' => $response['raw'] ?? json_encode($body, JSON_THROW_ON_ERROR),
            'curl_error' => $error,
        ];
    }

    private static function defaultBody(string $path, array $parameters): array
    {
        switch ($path) {
            case '/ecomm/is_displayed_in_checkout':
                return ['is_displayed_in_checkout' => true];
            case '/ecomm/begin_checkout':
                return ['checkout_url' => 'https://staging.creditkey.com/app/fake-checkout/' . count(self::calls($path))];
            case '/ecomm/authenticate':
            case '/ecomm/complete_checkout':
            case '/ecomm/cancel_checkout':
                return ['success' => true];
            case '/ecomm/confirm_order':
            case '/ecomm/update_order':
            case '/ecomm/find_order':
            case '/ecomm/find_order_by_merchant_order_id':
            case '/ecomm/cancel_order':
            case '/ecomm/refund':
                return [
                    'id' => $parameters['id'] ?? 'ck_123',
                    'merchant_order_id' => $parameters['merchant_order_id'] ?? null,
                    'merchant_status' => $parameters['merchant_status'] ?? 'processing',
                    'status' => 'approved',
                    'capture_status' => 'captured',
                    'amount' => 100,
                    'refunded_amount' => $path === '/ecomm/refund' ? $parameters['amount'] : 0,
                    'items' => [],
                    'shipping_address' => null,
                ];
            default:
                throw new UnexpectedValueException('No fake Credit Key response defined for ' . $path);
        }
    }
}
