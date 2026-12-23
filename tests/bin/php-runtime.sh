#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

if (( $# == 0 )); then
    series_list=$(jq -er '[.cells[] | select(has("not_run") | not) | .php] | unique | .[]' tests/matrix.json)
    mapfile -t series_args <<< "$series_list"
else
    series_args=("$@")
fi
for series in "${series_args[@]}"; do
    if [[ ! $series =~ ^[0-9]+\.[0-9]+$ ]]; then
        echo 'Usage: tests/bin/php-runtime.sh [<php-series>...]' >&2
        exit 2
    fi
done

probe() {
    timeout --kill-after=5s 60s docker run --rm --network none \
        -v "$PWD/tests/docker/php-runtime-probe.php:/var/www/html/ck-probe.php:ro" "$1" sh -c '
apache2-foreground >/dev/null 2>&1 &
out=
for attempt in $(seq 1 40); do
    out=$(php -r '\''echo @file_get_contents("http://127.0.0.1/ck-probe.php");'\'') || true
    [ -n "$out" ] && break
    sleep 0.25
done
[ -n "$out" ] || exit 1
printf "%s\n" "$out"
dpkg-query -W -f '\''${Package}=${Version}\n'\'' "libcurl4*" "libbrotli1*" "libssl3*" apache2-bin
'
}

status=0
mkdir -p tests/.results
records=()
for series in "${series_args[@]}"; do
    image="php:${series}-apache"
    digest=
    record=
    if timeout --kill-after=10s 300s docker pull --quiet "$image" >&2 &&
        digest=$(timeout --kill-after=5s 15s docker image inspect --format '{{index .RepoDigests 0}}' "$image") &&
        output=$(probe "$digest") &&
        input=$(jq -ce --arg series "$series" --arg image "$image" --arg digest "$digest" \
            --arg packages "$(printf '%s\n' "$output" | tail -n +2)" \
            '. + {$series, $image, $digest, packages: ($packages | split("\n") | map(select(length > 0)))}' \
            <<< "${output%%$'\n'*}"); then
        record=$(python3 tests/bin/php_floor.py <<< "$input") || status=1
    fi
    if [[ -z $record ]]; then
        echo "$series: could not collect or check the Apache runtime" >&2
        record=$(jq -cn --arg series "$series" --arg image "$image" --arg digest "$digest" \
            '{$series, $image, digest: (if $digest == "" then null else $digest end), ok: false}')
        status=1
    fi
    records+=("$record")
    jq -r '"\(.series): \(.php // "unknown") \(.sapi // "unknown") floor \(.php_security_floor // "unknown") \(if .ok then "ok" else "NOT OK" end)"' <<< "$record"
done
printf '%s\n' "${records[@]}" | jq -s . > tests/.results/php-runtime.json
exit "$status"
