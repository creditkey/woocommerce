<?php

declare(strict_types=1);

require_once __DIR__ . '/support/CreditKeyFake.php';
require_once __DIR__ . '/support/CreditKeyHttpStub.php';

if (!function_exists('CreditKey\\curl_exec')) {
    throw new RuntimeException('The Credit Key HTTP stub must be loaded before the SDK.');
}

$sdk = dirname(__DIR__, 2) . '/sdk/';

foreach ([
    'Exceptions/ApiNotConfiguredException.php',
    'Exceptions/ApiUnauthorizedException.php',
    'Exceptions/InvalidRequestException.php',
    'Exceptions/NotFoundException.php',
    'Exceptions/OperationErrorException.php',
    'Exceptions/UnknownOutcomeException.php',
    'Exceptions/ConflictResponseException.php',
    'Exceptions/CheckoutIdentityConflictException.php',
    'Models/Address.php',
    'Models/CartItem.php',
    'Models/Charges.php',
    'Models/Order.php',
    'Api.php',
    'Authentication.php',
    'CartContents.php',
    'Checkout.php',
    'Orders.php',
] as $file) {
    require_once $sdk . $file;
}
