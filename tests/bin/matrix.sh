#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

selection=${1:-}
case "$selection" in gating|record|prerelease|all) ;; *)
    echo 'Usage: tests/bin/matrix.sh <gating|record|prerelease|all>' >&2
    exit 2 ;;
esac
rows=$(jq -er --arg selection "$selection" '.cells | to_entries[] |
    select($selection == "all" or .value.class == $selection) | [.key, .value.class] | @tsv' tests/matrix.json)
summary=()
failed=0
while IFS=$'\t' read -r cell class; do
    if tests/bin/run.sh "$cell" --suite all </dev/null; then
        summary+=("$cell ($class): passed")
    else
        status=$?
        summary+=("$cell ($class): did not pass (exit $status)")
        if [[ $class == gating ]]; then failed=1; fi
    fi
done <<< "$rows"
printf '%s\n' "${summary[@]}"
exit "$failed"
