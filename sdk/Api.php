<?php
    namespace CreditKey;

    final class Api
    {
        const PRODUCTION = 'https://www.creditkey.com/app';
        const STAGING = 'https://staging.creditkey.com/app';
        const LOCAL_DEVELOPMENT = 'http://localhost:9100';

        private static $isConfigured = false;
        private static $apiUrlBase;
        private static $publicKey;
        private static $sharedSecret;

        public static function configure($apiUrlBase, $publicKey, $sharedSecret)
        {
            self::$apiUrlBase = $apiUrlBase;
            self::$publicKey = $publicKey;
            self::$sharedSecret = $sharedSecret;
            self::$isConfigured = true;
        }

        public static function isConfigured()
        {
            return self::$isConfigured;
        }

        public static function get($url, $args)
        {
            if (!self::$isConfigured)
            {
                throw new \CreditKey\Exceptions\ApiNotConfiguredException();
            }

            $requestArgs = self::requestArgs($args);
            $fullUrl = self::$apiUrlBase . $url . '?' . http_build_query($requestArgs);

            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, $fullUrl);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($curl, CURLOPT_TIMEOUT, 30);
            $result = self::executeAndDecode($curl);

            return $result;
        }

        public static function post($url, $args, $options = array())
        {
            if (!self::$isConfigured)
            {
                throw new \CreditKey\Exceptions\ApiNotConfiguredException();
            }

            $json = json_encode(self::requestArgs($args));

            // fwrite(STDERR, print_r($fullArgs, true));
            $fullUrl = self::$apiUrlBase . $url;

            $curl = curl_init();
            curl_setopt($curl, CURLOPT_POST, 1);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $json);
            curl_setopt($curl, CURLOPT_URL, $fullUrl);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/json',
                'Content-Length: ' . strlen($json)
            ));
            if (isset($options['connect_timeout_ms'])) {
                curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, $options['connect_timeout_ms']);
            } else {
                curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
            }
            if (isset($options['timeout_ms'])) {
                curl_setopt($curl, CURLOPT_TIMEOUT_MS, $options['timeout_ms']);
            } else {
                curl_setopt($curl, CURLOPT_TIMEOUT, 30);
            }
            $result = self::executeAndDecode($curl);
            return $result;
        }

        private static function requestArgs($args)
        {
            $auth = array(
                'public_key' => self::$publicKey,
                'shared_secret' => self::$sharedSecret
            );

            return isset($args)
                ? array_merge($args, $auth)
                : $auth;
        }

        private static function executeAndDecode($curl)
        {
            $response = curl_exec($curl);
            if ($response === false) {
                throw new \CreditKey\Exceptions\OperationErrorException(
                    'HTTP 0: cURL error ' . curl_errno($curl) . ': ' . curl_error($curl)
                );
            }
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            // Keep the API's own error message so logs say more than the status code
            $detail = is_string($response) && trim($response) !== '' ? ': ' . substr(trim($response), 0, 500) : '';

            if ($status == 401)
                throw new \CreditKey\Exceptions\ApiUnauthorizedException('HTTP 401 Unauthorized' . $detail);
            else if ($status == 404)
                throw new \CreditKey\Exceptions\NotFoundException('HTTP 404 Not Found' . $detail);
            else if ($status == 400)
                throw new \CreditKey\Exceptions\InvalidRequestException('HTTP 400 Bad Request' . $detail);
            else if ($status != 200)
                throw new \CreditKey\Exceptions\OperationErrorException('HTTP ' . $status . $detail);

            // fwrite(STDERR, print_r($result, true));
            return json_decode($response);
        }
    }
?>
