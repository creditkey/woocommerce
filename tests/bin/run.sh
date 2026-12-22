#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

usage() {
    echo 'Usage: tests/bin/run.sh <cell> [--suite php|browser|all] [--filter <filter>] [--group <group>] [--browser-grep <pattern>]' >&2
    exit 2
}

cell=${1:-}
[[ $cell =~ ^[a-z][0-9]+$ ]] || usage
shift
suite=php
filter=()
group=()
browser_grep=()
while (( $# )); do
    [[ $# -ge 2 && -n $2 ]] || usage
    case "$1" in
        --suite) suite=$2 ;;
        --filter) filter=(--filter "$2") ;;
        --group) group=(--group "$2") ;;
        --browser-grep) browser_grep=(--grep "$2") ;;
        *) usage ;;
    esac
    shift 2
done
case "$suite" in php|browser|all) ;; *) usage ;; esac

definition=$(jq -ce --arg cell "$cell" '.cells[$cell]' tests/matrix.json) || usage
export WP_VERSION WC_VERSION WC_UPGRADE_VERSION PHP_VERSION CK_ORDER_STORAGE CK_PLUGIN_SOURCE CK_ZIP_SHA256 CK_RUN_DIR
WP_VERSION=$(jq -er .wordpress <<< "$definition")
WC_VERSION=$(jq -er .woocommerce <<< "$definition")
WC_UPGRADE_VERSION=$(jq -r '.upgrade_to // empty' <<< "$definition")
PHP_VERSION=$(jq -er .php <<< "$definition")
CK_ORDER_STORAGE=$(jq -er .order_storage <<< "$definition")
CK_PLUGIN_SOURCE=$(jq -er .plugin_source <<< "$definition")
CK_ZIP_SHA256=$(jq -er .published_sha256 tests/matrix.json)
if [[ $CK_PLUGIN_SOURCE == worktree ]]; then
    identity=$(git rev-parse HEAD)
else
    identity=$CK_ZIP_SHA256
fi
default_group=$(jq -r '.group // empty' <<< "$definition")
if [[ -n $default_group ]]; then
    group=(--group "$default_group")
else
    group+=(--exclude-group upgrade)
fi
default_browser_grep=$(jq -r '.browser_grep // empty' <<< "$definition")
if [[ -n $default_browser_grep && ${#browser_grep[@]} == 0 ]]; then browser_grep=(--grep "$default_browser_grep"); fi
run_php=false
run_browser=false
if [[ $suite != browser ]]; then run_php=true; fi
if [[ $suite == browser || ( $suite == all && $(jq '.suites | index("browser") != null' <<< "$definition") == true ) ]]; then
    run_browser=true
fi

mkdir -p tests/.results
CK_RUN_DIR=$(mktemp -d "$PWD/tests/.results/.mtl37283-$cell-XXXXXXXX")
project="mtl37283-$cell-$(basename "$CK_RUN_DIR" | awk -F- '{print tolower($NF)}')"
compose=(docker compose --env-file /dev/null -f docker-compose.test.yml -p "$project")
started_at=$(date -u +%FT%TZ)
phase=selection
compose_used=false
not_run=$(jq -r '.not_run // empty' <<< "$definition")
cleanup() {
    status=$?
    trap - EXIT
    trap '' INT TERM
    set +e
    if $compose_used; then
        timeout --kill-after=5s 45s "${compose[@]}" down -v --remove-orphans --rmi local
        cleanup_status=$?
        if [[ $cleanup_status != 0 ]]; then
            echo "Cleanup failed for Compose project $project (exit $cleanup_status)." >&2
            if [[ $status == 0 ]]; then status=$cleanup_status; phase=cleanup; fi
        fi
    fi
    python3 tests/bin/result.py "$CK_RUN_DIR" "$cell" "$CK_PLUGIN_SOURCE" "$identity" \
        "$started_at" "$phase" "$status" "$run_php" "$run_browser" "$not_run"
    report_status=$?
    if [[ $report_status == 0 ]]; then
        mv -f -- "$CK_RUN_DIR/result.json" "tests/.results/$cell.json"
        report_status=$?
        if [[ $report_status == 0 ]]; then
            status=$(jq -er .exit_code "tests/.results/$cell.json") || status=1
        fi
    fi
    if [[ $report_status != 0 && $status == 0 ]]; then status=$report_status; fi
    if [[ $status == 0 ]]; then
        rm -f -- "$CK_RUN_DIR"/{installed.json,installed-before.json,upgrade-seed.json,php.xml,php.teamcity}
    elif [[ -n $(find "$CK_RUN_DIR" -mindepth 1 -maxdepth 1 -print -quit) ]]; then
        echo "Raw diagnostics retained in $CK_RUN_DIR" >&2
    fi
    rmdir -- "$CK_RUN_DIR" 2>/dev/null || true
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
rm -f -- "tests/.results/$cell.json"

if [[ -n $not_run ]]; then
    echo "$cell: $not_run" >&2
    exit 2
fi
if $run_browser && [[ $(jq '.suites | index("browser") != null' <<< "$definition") != true ]]; then
    not_run="Cell $cell does not include the browser suite."
    echo "$not_run" >&2
    exit 2
fi

if $run_php; then
    compose_used=true
    phase=build
    timeout --kill-after=10s 420s "${compose[@]}" build wp
    phase=database
    timeout --kill-after=10s 105s "${compose[@]}" up --wait --wait-timeout 90 db
    phase=php
    timeout --kill-after=10s 180s "${compose[@]}" run --rm --no-deps --pull never -T wp \
        bash -ec 'bash /workspace/tests/bin/provision.sh
            if [[ -n $WC_UPGRADE_VERSION ]]; then
                wp --allow-root eval-file /workspace/tests/php/upgrade/seed.php
                bash /workspace/tests/bin/upgrade.sh
                set -- --bootstrap /workspace/tests/php/upgrade/bootstrap.php "$@" /workspace/tests/php/UpgradeTest.php
            fi
            exec /opt/ck-php/vendor/bin/phpunit \
            -c /workspace/phpunit.integration.xml.dist --log-junit /results/php.xml \
            --log-teamcity /results/php.teamcity "$@"' bash "${filter[@]}" "${group[@]}"
fi

if $run_browser; then
    export CK_BROWSER_SERVER=1
    CK_TEST_RUN_TOKEN=$(openssl rand -hex 32)
    export CK_TEST_RUN_TOKEN
    compose_used=true
    phase=browser
    timeout --kill-after=10s 420s "${compose[@]}" build --quiet wp playwright
    timeout --kill-after=10s 180s "${compose[@]}" up -d --wait --wait-timeout 165 db wp
    timeout --kill-after=10s 180s "${compose[@]}" run --rm --no-deps -T playwright \
        node /opt/ck-browser/node_modules/@playwright/test/cli.js test --config=/workspace/playwright.config.ts "${browser_grep[@]}"
fi
phase=complete
