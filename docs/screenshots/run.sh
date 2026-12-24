#!/usr/bin/env bash
# Take every image in docs/images again, from a demo store that runs the plugin of this checkout.
#
#   npm ci && npm run build && docs/screenshots/run.sh [slot]
#
# The store is one of bin/test-env, with the synthetic products of the tests. It is removed at the end.
set -euo pipefail
cd "$(dirname "$0")/../.."

slot="${1:-5}"
bin/test-env up --slot "$slot"
trap 'bin/test-env down --slot "$slot"' EXIT
rm -rf -- test-results/images
bin/test-env run --slot "$slot" -- bash docs/screenshots/setup.sh
bin/test-env browser --slot "$slot" -- npx playwright test --config docs/screenshots/playwright.config.ts
cp test-results/images/*.png docs/images/
