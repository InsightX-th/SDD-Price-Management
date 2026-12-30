#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
output="${1:-$root/outputs/gateway}"
mkdir -p "$output"
output="$(cd "$output" && pwd)"
app="$output/SoundDD AI Gateway.app"
mkdir -p "$app/Contents/MacOS"
cat > "$app/Contents/Info.plist" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>CFBundleExecutable</key><string>SoundDD AI Gateway</string>
<key>CFBundleIdentifier</key><string>shop.sounddd.ai-gateway</string>
<key>CFBundleName</key><string>SoundDD AI Gateway</string>
<key>CFBundleShortVersionString</key><string>0.10.0</string>
<key>CFBundleVersion</key><string>8</string>
<key>CFBundlePackageType</key><string>APPL</string>
<key>LSMinimumSystemVersion</key><string>13.0</string>
<key>NSHighResolutionCapable</key><true/>
<key>NSAppTransportSecurity</key><dict><key>NSAllowsLocalNetworking</key><true/></dict>
<key>NSLocalNetworkUsageDescription</key><string>SoundDD AI Gateway ต้องเชื่อมต่อ Local AI บน DGX Spark เพื่อวิเคราะห์เอกสารราคา</string>
</dict></plist>
PLIST
mkdir -p "$output/module-cache"
xcrun swiftc -module-cache-path "$output/module-cache" -swift-version 5 -target arm64-apple-macosx13.0 -O -parse-as-library "$root"/gateway/Sources/*.swift -o "$app/Contents/MacOS/SoundDD AI Gateway"
codesign --force --sign "${SDD_GATEWAY_SIGN_IDENTITY:--}" --options runtime "$app"
codesign --verify --strict "$app"
if [[ "${SDD_GATEWAY_APP_ONLY:-0}" == "1" ]]; then exit 0; fi
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
ditto "$app" "$stage/SoundDD AI Gateway.app"
ln -s /Applications "$stage/Applications"
hdiutil create -quiet -ov -volname "SoundDD AI Gateway" -srcfolder "$stage" -format UDZO "$output/SoundDD-AI-Gateway.dmg"
printf 'Built %s\n' "$output/SoundDD-AI-Gateway.dmg"
