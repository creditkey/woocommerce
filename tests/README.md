# Credit Key regression tests

The initial suite exercises the vendored PHP SDK with synthetic Credit Key responses. It covers eligibility, checkout payloads, completion and cancellation, order lookup, refund payloads, and API rejection.

Run with PHP 8.3 (including cURL and the PHPUnit extensions) and Composer:

```sh
composer install
composer test
```

To run the installed tests in a network-disabled PHP container from the repository root:

```sh
docker run --rm --network none -v "$PWD:/workspace:ro" -w /workspace php:8.3-cli vendor/bin/phpunit
```

The bootstrap loads `CreditKey\curl_*` replacements before the SDK. `CreditKeyTests\CreditKeyFake` records requests and provides configurable responses. Its default configuration accepts only the synthetic staging URL and `pk_test_harness` / `sk_test_harness` credentials. No real Credit Key API keys are needed.

This suite establishes an SDK test baseline for the compatibility work. WordPress/WooCommerce installation, storage modes, gateway integration, browser scenarios, and the published-plugin comparison still need their dedicated test harness and evidence. The test files and Composer development dependencies are excluded from plugin distribution archives.
