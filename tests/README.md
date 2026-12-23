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

## WordPress and WooCommerce integration

From the repository root, with Docker Compose v2+, Bash, GNU `timeout`, `jq`,
and Python 3:

```sh
tests/bin/run.sh p1 --suite php --filter HarnessSafetyTest
tests/bin/run.sh p2 --suite php --filter HarnessSafetyTest
```

`tests/matrix.json` defines the exact versions and storage modes: `p1`–`p4`
cover WordPress 7.2 / WooCommerce 11.4.1, `c1` and `c2` run the previous
WooCommerce 11.3.2 controls on HPOS and legacy storage, and `o1` is the older
pair. `a1`–`a4` select the SHA-256-pinned WordPress.org 2.3.2 artifact and the
`smoke` group; `x2` is not run.
`u1` and `u2` seed test orders on 11.3.2, exercise a payment return after
swapping in 11.4.1 files but before updating the database, and then run the
`upgrade` group exclusively. Its separate bootstrap preserves legacy orders
because the standard WordPress test bootstrap deletes all posts. The result
includes `upgraded_from` versions.
The single-cell runner defaults to PHP; `--suite all`
requires every suite listed for that cell. Missing suites fail rather than
reporting a pass, as do reports with only skipped tests. Run the runner checks
locally with `python3 tests/bin/test_harness.py`. Run a
matrix group with `tests/bin/matrix.sh gating|record|prerelease|all`.

`p1` runs all browser specs; `p2` runs the gateway overlap and storage control
specs against legacy storage. To run that subset on HPOS, use
`tests/bin/run.sh p1 --suite browser --browser-grep 'gateway overlap:|storage control:'`.

The image build fetches the matching core, WooCommerce and WordPress PHPUnit
library. The plugin is not executed during the build. At runtime the checkout
under test is read-only, the WordPress and database containers share only a
private internal network, and no host ports are published. Both Credit Key
hostnames resolve to loopback. The configuration verifies the cURL stub was
loaded before WordPress starts and installs only the dummy staging keys. Never
provide real Credit Key credentials to the harness.

The runner starts a fresh task-named project for each invocation and removes
its containers, volume, network, and local image on exit. The integration
bootstrap uses the pre-provisioned database, and PHPUnit runs separately from
the standalone SDK suite. `tests/.results/<cell>.json` records what actually
ran, installed versions (or `null` if unavailable), the storage mode, and test
counts. On the working tree, `plugin_identity` is the base Git HEAD; it does
not include uncommitted edits.

This is development tooling only. The harness and Composer dependencies are
excluded from plugin distribution archives. The shipped PHP floor is unchanged.
WooCommerce 11.6 is planned for February 2027 and raises its own PHP minimum
to 8.1; it is not a gating cell here.

Check the release archive manifest with `tests/bin/dist-check.sh [commit]`.
The printed SHA-256 refers to the Git tar archive of that exact commit.

## PHP security floor

`tests/php-security-floor.json` declares the minimum patched build for each
matrix PHP series. A cell fails if its installed PHP reports a version below
the floor or a series without a floor. Cell results include
`php_security_floor` and `php_meets_security_floor` (`null` when the installed
PHP version is unknown and no comparison can be made).

Run `tests/bin/php-runtime.sh` to record Apache-served PHP and library versions
from the maintained base images in `tests/.results/php-runtime.json`. See the
[PHP runtime verification runbook](../docs/php-runtime-verification.md) for the
full procedure and the merchant host checklist.
