#!/usr/bin/env bash
set -euo pipefail
# Source-integration only. Explicit versions are NOT a publication check.
# This modifies the local Composer manifest. Run in a disposable checkout.
mkdir -p .audit-dependencies
while read -r repo package sha version; do
    path=".audit-dependencies/$repo"
    if [ -e "$path" ]; then
        echo "Refusing to replace existing audit dependency: $path" >&2
        exit 1
    fi
    git init -q "$path"
    git -C "$path" remote add origin "https://github.com/componenta/$repo.git"
    git -C "$path" fetch --depth=1 origin "$sha"
    git -C "$path" checkout --detach FETCH_HEAD
    composer config "repositories.audit-$repo" "{\"type\":\"path\",\"url\":\"$path\",\"options\":{\"symlink\":false,\"versions\":{\"componenta/$package\":\"$version\"}}}"
done <<'SOURCES'
file-reader file-reader 9f59d162ea56aad5a13c696ecb82d28dea6db148 1.0.0
file-writer file-writer 00506738bb1bbebcfd0fd9d4ac31cfe55ce628ab 1.0.0
resource-stream-reader resource-stream-reader f4d885bd7e58967e816959b69d9ff9b874f526b5 1.0.0
resource-stream-writer resource-stream-writer 1d80b96c2a4f5a1c26d3697252c97e6ff0a3e19e 1.0.0
random-token random-token 72b05e75471e7aac52d16077455551a61a36af96 1.0.0
http-cockie http-cookie be9cdc897595f4448c330d5d31d695e48552d84b 1.0.0
clock clock b767502d09cbbae14a7f3646550668952883e5e3 dev-refactor/monotonic-standalone-clock-2026-11-29
config config 4685e71d86500a7b51f4a773bb3022dd787fba7f 4.0.0
arrayable arrayable 482acfddffa3b1b85e982d1bf4ab6c007d084a8a 1.0.0
default-value default-value fd12431c2120bc1db336da59d1ea4429c03f1429 1.0.0
SOURCES
composer update --no-interaction --prefer-dist
