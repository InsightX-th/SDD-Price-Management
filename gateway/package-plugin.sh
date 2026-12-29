#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
dmg="${1:-$root/outputs/gateway/SoundDD-AI-Gateway.dmg}"
[[ -f "$dmg" ]] || { echo "Build the Gateway DMG first" >&2; exit 1; }
version="$(sed -n 's/^ \* Version: //p' "$root/sdd-stock-price.php")"
output="$root/outputs/releases/$version/sdd-stock-price-$version.zip"
mkdir -p "$(dirname "$output")"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
plugin="$stage/sdd-stock-price"
mkdir -p "$plugin/assets/gateway"
cp "$root"/sdd-stock-price.php "$root"/README.md "$root"/CHANGELOG.md "$plugin/"
cp -R "$root/assets/." "$plugin/assets/"
cp -R "$root/includes" "$plugin/"
cp "$dmg" "$plugin/assets/gateway/SoundDD-AI-Gateway.dmg"
mkdir -p "$plugin/docs/releases" "$plugin/docs/plans"
cp "$root/docs/ai-gateway-user-guide.md" "$root"/docs/ai-price-import-*.md "$plugin/docs/"
cp "$root/docs/plans/ai-price-import-production.md" "$plugin/docs/plans/"
if [[ -f "$root/docs/releases/$version.md" ]]; then cp "$root/docs/releases/$version.md" "$plugin/docs/releases/"; fi
(cd "$stage" && zip -q -r "$output.tmp.zip" sdd-stock-price -x '*.DS_Store')
mv "$output.tmp.zip" "$output"
printf 'Built %s\n' "$output"
