# Verify PHP runtimes for the Credit Key WooCommerce gateway

## Purpose and limits

Passing compatibility runs show how the gateway behaves on the tested PHP builds against a synthetic Credit Key API. The Apache probe records the web-served build of each harness base image. Neither verifies a hosted or merchant runtime, other plugins, production safety, or live sandbox payments.

## Patched versions

Minimum upstream builds for the December 17, 2026 security release ([PHP changelog](https://www.php.net/ChangeLog-8.php), [PHP support dates](https://www.php.net/supported-versions.php)):

| PHP series | Patched upstream build | Upstream security support ends | Harness |
| --- | --- | --- | --- |
| 8.2 | 8.2.37 | December 31, 2026 | Not in the matrix |
| 8.3 | 8.3.38 | December 31, 2027 | In matrix |
| 8.4 | 8.4.29 | December 31, 2028 | In matrix |
| 8.5 | 8.5.14 | December 31, 2029 | In matrix |
| 8.6 | 8.6.1 | December 31, 2030 | Not run; WooCommerce support unverified |

PHP 8.1 and older have no upstream security support.

## Environments and owners

| Environment | Owner | What we can verify | Status |
| --- | --- | --- | --- |
| Disposable Docker harness | Engineering | Apache base image and installed matrix runtime | Use `tests/bin/php-runtime.sh` and matrix receipts |
| GitHub Actions: WooCommerce compatibility | Engineering | Matrix on GitHub-hosted runners using the same base image series; inspect actual builds in results | CI runs the gating matrix, not the standalone probe |
| Any Credit Key-hosted WooCommerce store | Story owner to identify host owner | Web-worker build and host patch evidence, once located | None identified in the repository, the GitHub org or Confluence as of 2026-12-22; confirmation needed from the story owner (CJ DeGennaro) |
| Merchant-owned stores | Merchant and hosting provider | Credit Key has no access; the merchant and host can verify the installation | Use the checklist below |

## How Credit Key verifies its own runtime

Run from the repository root with Docker Compose v2, Bash, GNU `timeout`, `jq`, and Python 3:

```sh
python3 tests/bin/test_harness.py
tests/bin/php-runtime.sh
timeout --kill-after=30s 30m tests/bin/matrix.sh gating
timeout --kill-after=30s 20m tests/bin/matrix.sh record
```

A cell fails the floor check if its reported PHP series has no declared floor, its patch number is below that floor, or the version is a prerelease at the floor's patch number. A missing or unparseable PHP version is recorded as unknown (`php_meets_security_floor: null`); that alone does not fail the cell or demonstrate that the floor was met.

The standalone probe requires a verified floor match and confirms the response was served by Apache. It records the base image digest, OS, library and package versions, and session settings. Package versions alone do not establish whether a distribution backported a fix; verify that against the distribution's security tracker before making a claim. Receipts are saved in ignored `tests/.results/`; report them on the Paperclip task and PR. Never provide live credentials to the harness.

## Host verification checklist for merchant-owned stores

1. In WordPress admin, open **Tools → Site Health → Info → Server** and record **PHP version**, **PHP SAPI**, and **cURL version**, or check **WooCommerce → Status**. Also record the WordPress and WooCommerce versions. Do not rely on `php -v` over SSH: CLI PHP may be a different package from the web worker.
2. Ask the host to confirm the OS, PHP package/build, and applicable December fixes. Compare with the table. For distribution or control-panel packages with lower version numbers, ask for written confirmation or a vendor advisory or package changelog covering the December 17, 2026 fixes. Record the exact package name and build. Route unpatched or unknown builds to the host for prompt remediation and re-check the web worker afterward.
3. On Windows, ask the host to confirm the rebuilt package includes Brotli 1.2.1 or later (October follow-up). This matters where automatic cURL response decompression is enabled.
4. For the October session upload-progress follow-up, ask the host to check the whole installation for plugins or themes that change the PHP session serializer at runtime and to confirm patch or mitigation applicability. The Credit Key gateway does not start PHP sessions or change the serializer.
5. If on PHP 8.2, plan and verify a move to a host- and platform-supported 8.3 or later before December 31, 2026. If on PHP 8.1 or older, upgrade promptly to a supported version.
6. After patching, use a nonproduction store with the gateway's **Staging** setting and your own staging keys. Place a test order and complete the return, cancel a separate order, refund an order, and check **WooCommerce → Status → Logs** for new fatal errors or warnings.
7. If a check fails, send Credit Key support the versions from step 1, the affected order number, and a relevant log excerpt. Remove credentials and customer data before sharing.

## What the gateway code does and does not use

At the source revision for this runbook, `sdk/Api.php` sends gateway requests using PHP cURL without automatic response decompression (`CURLOPT_ENCODING` / `CURLOPT_ACCEPT_ENCODING`) or a `CURLOPT_READFUNCTION` callback. The plugin and SDK do not start PHP sessions or change the session serializer (`credit-key.php`, `includes/`, `template-parts/`, and `sdk/`). These observations do not cover other installed code or the server.

## PHP 8.2 and PHP 8.6

PHP 8.2 is not in the maintained matrix; no cell was added. The matrix covers PHP 8.3, 8.4, and 8.5. PHP 8.6 stays `not_run` until WooCommerce lists support. The plugin's declared minimums and tested-version claims are unchanged.

## On the next PHP security release

Update the `floor` and `released` fields in `tests/php-security-floor.json`, run the four verification commands, update the patched-versions table, and record the new receipts. If a harness image falls below the floor, record its digest and retry once after pulling the image; never lower the floor to turn a failure into a pass.

## Open owner actions

- **CJ DeGennaro (story owner):** Confirm whether Credit Key hosts any WooCommerce validation or support store. If found, identify its owner and ask for actual web-worker and vendor patch evidence using the checklist.
- **CJ DeGennaro (story owner):** Arrange live sandbox smoke testing with an authorized operator on a patched nonproduction store with staging keys. Record platform and runtime versions, checkout and return/cancel outcomes, repeat-callback behavior, capture, partial and full refunds, and API errors for HPOS and legacy storage. Check local and remote amounts, absence of duplicates, and logs. The synthetic harness does not replace this action.
