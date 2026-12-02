#!/usr/bin/env bash
# Test-local only: uses a disposable wp-env site and its ordinary login form.
set -euo pipefail
repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$repo_dir"
wp_env=( "$repo_dir/node_modules/.bin/wp-env" "--config=.wp-env.test.json" )
wp_cli() { "${wp_env[@]}" run cli -- wp "$@"; }
cleanup() {
  wp_cli option delete abilities_catalog_mcp_exposed_abilities --quiet >/dev/null 2>&1 || true
  wp_cli option delete abilities_catalog_mcp_enabled --quiet >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM
wp_cli plugin activate abilities-catalog mcp-adapter --quiet >/dev/null
# PHPUnit resets this fixture; OAuth discovery needs pretty permalinks.
wp_cli rewrite structure '/%postname%/' --hard --quiet >/dev/null
wp_cli option update abilities_catalog_mcp_enabled 1 --quiet >/dev/null
wp_cli option update abilities_catalog_mcp_exposed_abilities '["og-users/get-current-user","og-settings/get-reading"]' --format=json --quiet >/dev/null
node tests/e2e/oauth-http.mjs
