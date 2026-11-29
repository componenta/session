#!/usr/bin/env bash
set -euo pipefail
# Source-integration only. Explicit versions are NOT a publication check.
# This modifies the local Composer manifest. Run in a disposable checkout.
mkdir -p .audit-dependencies
while read -r repo package sha; do
    path=".audit-dependencies/$repo"
    if [ -e "$path" ]; then
        echo "Refusing to replace existing audit dependency: $path" >&2
        exit 1
    fi
    git init -q "$path"
    git -C "$path" remote add origin "https://github.com/componenta/$repo.git"
    git -C "$path" fetch --depth=1 origin "$sha"
    git -C "$path" checkout --detach FETCH_HEAD
    composer config "repositories.audit-$repo" "{\"type\":\"path\",\"url\":\"$path\",\"options\":{\"symlink\":false,\"versions\":{\"componenta/$package\":\"1.0.0\"}}}"
done <<'SOURCES'
file-reader file-reader 9f59d162ea56aad5a13c696ecb82d28dea6db148
file-writer file-writer 00506738bb1bbebcfd0fd9d4ac31cfe55ce628ab
resource-stream-reader resource-stream-reader f4d885bd7e58967e816959b69d9ff9b874f526b5
resource-stream-writer resource-stream-writer 1d80b96c2a4f5a1c26d3697252c97e6ff0a3e19e
random-token random-token 72b05e75471e7aac52d16077455551a61a36af96
http-cockie http-cookie 4652ea2ef6500d4e0020c9829c122d073e7866e7
SOURCES
composer update --no-interaction --prefer-dist
