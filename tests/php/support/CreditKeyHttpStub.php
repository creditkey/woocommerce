<?php

declare(strict_types=1);

namespace CreditKey;

use CreditKeyTests\CreditKeyFake;

final class CreditKeyHttpStubHandle
{
    public array $options = [];
    public int $status = 0;
    public string $error = '';
}

// The SDK calls cURL without a leading backslash inside this namespace.
// Load these functions before the SDK, so its requests always use the fake.
function curl_init(?string $url = null): CreditKeyHttpStubHandle
{
    $handle = new CreditKeyHttpStubHandle();
    if ($url !== null) {
        $handle->options[CURLOPT_URL] = $url;
    }

    return $handle;
}

function curl_setopt(CreditKeyHttpStubHandle $handle, int $option, $value): bool
{
    $handle->options[$option] = $value;
    return true;
}

function curl_exec(CreditKeyHttpStubHandle $handle)
{
    $response = CreditKeyFake::respond($handle->options);
    $handle->status = $response['status'];
    $handle->error = $response['curl_error'];

    return $handle->error === '' ? $response['raw'] : false;
}

function curl_getinfo(CreditKeyHttpStubHandle $handle, int $option): int
{
    if ($option !== CURLINFO_RESPONSE_CODE) {
        throw new \UnexpectedValueException('The HTTP stub only supports the response code.');
    }

    return $handle->status;
}

function curl_error(CreditKeyHttpStubHandle $handle): string
{
    return $handle->error;
}
