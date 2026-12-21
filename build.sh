#!/usr/bin/env bash
# ساخت بسته نصب (zip) برای آپلود در DirectAdmin — از آخرین commit
set -euo pipefail
cd "$(dirname "$0")"
VER=$(grep -oP "APP_VERSION', '\K[^']+" app/bootstrap.php)
mkdir -p dist
OUT="dist/TapikPPMC-$VER.zip"
git archive --format=zip -9 -o "$OUT" HEAD -- . ':!build.sh' ':!.gitignore' ':!.github' ':!tests'
echo "$OUT"
