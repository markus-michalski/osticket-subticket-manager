#!/usr/bin/env bash
# Downloads osTicket's source for PHPStan (phpstan.neon.dist reads osTicket's
# classes from .osticket/upload). Does nothing when the source is already there.
#
# Usage: tests/phpstan/osticket-source.sh
set -euo pipefail

version="1.18.5"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# shellcheck source=tests/Smoke/releases.sh
. "$root/tests/Smoke/releases.sh"
sha256="$(osticket_sha256 "$version")"
target="$root/.osticket"
stamp="$target/.version"

if [ -f "$stamp" ] && [ "$(cat "$stamp")" = "$version" ]; then
    exit 0
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

curl -fsSL --retry 3 --retry-connrefused -o "$tmp/osticket.zip" \
    "https://github.com/osTicket/osTicket/releases/download/v${version}/osTicket-v${version}.zip"
echo "${sha256}  $tmp/osticket.zip" | sha256sum -c - >/dev/null
unzip -q "$tmp/osticket.zip" 'upload/*' -d "$tmp/src"

rm -rf "$target"
mkdir -p "$target"
mv "$tmp/src/upload" "$target/upload"
echo "$version" > "$stamp"
