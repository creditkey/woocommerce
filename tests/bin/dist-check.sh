#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

archive=$(mktemp)
trap 'rm -f -- "$archive"' EXIT
prefix=credit-key-payment-gateway/
git archive --format=tar --prefix="$prefix" "${1:-HEAD}" > "$archive"
manifest=$(tar -tf "$archive")
for file in credit-key.php readme.txt sdk/Checkout.php includes/class-wc-credit-key-gateway.php; do
    if ! grep -Fxq "${prefix}${file}" <<< "$manifest"; then
        printf 'Missing runtime file: %s\n' "$file" >&2
        exit 1
    fi
done

if grep -E "^${prefix}(tests|docs|\.github|\.idea|vendor|node_modules)(/|$)|^${prefix}(composer\.(json|lock)|package(-lock)?\.json|docker-compose\.test\.yml|phpunit(\.integration)?\.xml\.dist|playwright\.config\.ts)$" <<< "$manifest"; then
    echo 'Distribution contains development files' >&2
    exit 1
fi
sha256sum < "$archive" | cut -d ' ' -f 1
