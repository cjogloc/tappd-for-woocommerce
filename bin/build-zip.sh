#!/usr/bin/env bash
# Build dist/tappd-for-woocommerce-<version>.zip, ready for WordPress.org or manual install.
set -euo pipefail
cd "$(dirname "$0")/.."
SLUG=tappd-for-woocommerce
VERSION=$(grep -m1 -E '^\s*\*\s*Version:' "$SLUG/$SLUG.php" | awk '{print $NF}')
STABLE=$(grep -m1 -E '^Stable tag:' "$SLUG/readme.txt" | awk '{print $NF}')
CONST=$(grep -m1 "TAPPD_WC_VERSION'," "$SLUG/$SLUG.php" | grep -oE "[0-9]+\.[0-9]+\.[0-9]+")
if [[ "$VERSION" != "$STABLE" || "$VERSION" != "$CONST" ]]; then
  echo "Version mismatch: header=$VERSION readme Stable tag=$STABLE TAPPD_WC_VERSION=$CONST" >&2
  exit 1
fi
if command -v php >/dev/null; then
  find "$SLUG" -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
fi
mkdir -p dist
OUT="dist/$SLUG-$VERSION.zip"
rm -f "$OUT"
zip -rq "$OUT" "$SLUG" -x "*.DS_Store" "*/.git*" "*/node_modules/*" "*/tests/*" "*.log"
echo "Built $OUT"
unzip -l "$OUT" | tail -n +4 | head -n -2 | awk '{print "  " $4}'
