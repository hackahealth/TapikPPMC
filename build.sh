#!/usr/bin/env bash
# ساخت بسته نصب (zip) برای آپلود در DirectAdmin — از آخرین commit
set -euo pipefail
cd "$(dirname "$0")"
VER=$(grep -oP "APP_VERSION', '\K[^']+" app/bootstrap.php)
mkdir -p dist
OUT="dist/TapikPPMC-$VER.zip"
# The runtime does not download libraries/fonts. Bundle the exact locked PDF renderer.
# Build PHP must be >=8.3; older shared hosts can use print/DOCX fallback.
if [[ "${PPMC_SKIP_PDF:-0}" != "1" ]]; then
  php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "PDF package build requires PHP 8.3+" >&2; exit 1; }
  composer install --no-dev --no-interaction --no-scripts --prefer-dist
  composer audit --locked --no-dev
  php vendor/tecnickcom/tc-lib-pdf-font/util/build_fonts.php
  test -s vendor/tecnickcom/tc-lib-pdf-font/target/fonts/core/helvetica.json
  test -s vendor/tecnickcom/tc-lib-pdf-font/target/fonts/dejavu/dejavusans.json
  test -s vendor/tecnickcom/tc-lib-pdf-font/target/fonts/dejavu/dejavusansb.json
  # The root rewrite protects vendor, with an additional folder-local defense.
  cp app/.htaccess vendor/.htaccess
  php tests/minutes_pdf.php
fi
git archive --format=zip -9 -o "$OUT" HEAD -- . ':!build.sh' ':!.gitignore' ':!.github' ':!tests'
if [[ "${PPMC_SKIP_PDF:-0}" != "1" ]]; then
  # Runtime uses only core and DejaVu; omit the build-only mirror and unused families.
  zip -q -r -9 "$OUT" vendor -x     'vendor/tecnickcom/tc-lib-pdf-font/util/vendor/*'     'vendor/tecnickcom/tc-lib-pdf-font/target/fonts/cid0/*'     'vendor/tecnickcom/tc-lib-pdf-font/target/fonts/freefont/*'     'vendor/tecnickcom/tc-lib-pdf-font/target/fonts/pdfa/*'     'vendor/tecnickcom/tc-lib-pdf-font/target/fonts/unifont/*'
fi
echo "$OUT"
