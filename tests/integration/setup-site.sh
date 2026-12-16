#!/usr/bin/env bash
# Installs a throwaway WordPress lab for tests/integration/run.sh (used by CI).
# Env: WP (wp-cli command with --path), SITE_URL, WP_VERSION (default latest),
#      DB_HOST, DB_USER, DB_PASS, DB_NAME, MULTISITE (0/1).
set -euo pipefail
: "${WP:?}" "${SITE_URL:?}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"

$WP core download --version="${WP_VERSION:-latest}" --skip-content --force --quiet
$WP config create --dbname="${DB_NAME:-wp}" --dbuser="${DB_USER:-root}" --dbpass="${DB_PASS:-root}" --dbhost="${DB_HOST:-127.0.0.1}" --skip-check --force --quiet \
  --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', true );
PHP
$WP db create --quiet 2>/dev/null || true
ADMIN_PASS="$(openssl rand -hex 16)"
if [[ "${MULTISITE:-0}" == 1 ]]; then
  $WP core multisite-install --url="$SITE_URL" --title="wp-bisect lab" --admin_user=admin --admin_email=admin@example.com --admin_password="$ADMIN_PASS" --skip-email --quiet
else
  $WP core install --url="$SITE_URL" --title="wp-bisect lab" --admin_user=admin --admin_email=admin@example.com --admin_password="$ADMIN_PASS" --skip-email --quiet
fi
CONTENT="$($WP eval 'echo WP_CONTENT_DIR;' --skip-plugins --skip-themes)"
mkdir -p "$CONTENT/plugins" "$CONTENT/themes"
cp -R "$ROOT"/tests/fixtures/plugins/* "$CONTENT/plugins/"
cp -R "$ROOT"/tests/fixtures/themes/* "$CONTENT/themes/"
# Parent of the fixture child theme, and a default theme to fall back to.
$WP theme install twentytwentyfour twentytwentythree --quiet
$WP theme activate twentytwentyfour --quiet
echo "WordPress $($WP core version --skip-plugins --skip-themes) installed for $SITE_URL"
