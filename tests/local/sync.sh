#!/usr/bin/env bash
# Copies the working tree into the disposable test site (run after every code change).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$HERE/../.." && pwd)"
SITE="${YASO_TEST_DIR:-/tmp/yaso-test}/site"
DEST="$SITE/wp-content/plugins/yaso-permissions"
rm -rf "$DEST"; mkdir -p "$DEST"
( cd "$PLUGIN" && tar cf - --exclude=./tests --exclude=./tools --exclude=./vendor --exclude=./.git --exclude=./.github --exclude=./node_modules . ) | tar xf - -C "$DEST"
echo "synced"
