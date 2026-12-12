#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

node "${ROOT_DIR}/scripts/e2e-fixture.js" assert-no-target-overrides

if [ ! -x "${ROOT_DIR}/node_modules/.bin/wp-env" ]; then
	echo 'Run npm ci to install the locked wp-env before starting the fixture.' >&2
	exit 1
fi
export PATH="${ROOT_DIR}/node_modules/.bin:${PATH}"

if [ ! -f "vendor/autoload.php" ]; then
	if ! command -v composer >/dev/null 2>&1; then
		echo "Composer dependencies are missing. Install Composer or run composer install before npm run test:e2e." >&2
		exit 1
	fi

	composer install --no-progress --prefer-dist
fi

npm run build

wp-env start
wp-env run cli wp plugin activate previewshare
node "${ROOT_DIR}/scripts/e2e-fixture.js" assert-cli-binding

export WP_BASE_URL="http://localhost:8889"
export PREVIEWSHARE_E2E_BASE_URL="http://localhost:8889"
export PREVIEWSHARE_E2E_WP_CLI="wp-env run cli wp"

npm run test:e2e:playwright
