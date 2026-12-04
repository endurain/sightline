#!/bin/sh
# Builds a throwaway WordPress for the test suite (used by GitHub Actions; also
# works on any Linux/macOS box with PHP, MySQL and WP-CLI).
#
#   sh tests/ci/setup-wp.sh <wp root> <site url>
#
# Expects: the plugin already at <wp root>/wp-content/plugins/vantage, MySQL
# reachable with DB_USER/DB_PASS (default root/root), `wp` on the PATH.
# Plugin versions match the dev site the suite was written against.
set -eu
ROOT="$1"
URL="$2"
DB_NAME="${DB_NAME:-vantage_test}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-root}"
DB_HOST="${DB_HOST:-127.0.0.1}"
WP_VERSION="${WP_VERSION:-latest}"
wp() { command wp --path="$ROOT" --allow-root "$@"; }

mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\`;"

wp core download --version="$WP_VERSION" --skip-content --force
mkdir -p "$ROOT/wp-content/themes" "$ROOT/wp-content/plugins"
wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --force
wp config set WP_ENVIRONMENT_TYPE local
wp core install --url="$URL" --title="Vantage CI" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp rewrite structure '/%postname%/'
wp theme install twentytwentyfive --activate

# Form plugins, pinned to the versions the suite was verified with. All are
# installed before any is activated: with WPForms active, installing Formidable
# printed nothing and installed nothing (exit 0).
wp plugin install contact-form-7 --version=6.1.4
wp plugin install wpforms-lite --version=2.0.5.1
wp plugin install formidable --version=7.1.1
wp plugin install fluentform --version=6.2.17
wp plugin install ninja-forms --version=3.16.2
# Installed, not active: consent-client.js switches it on and off.
wp plugin install wp-consent-api --version=2.1.0
wp plugin activate contact-form-7 wpforms-lite formidable fluentform ninja-forms
wp plugin activate vantage
# The suite expects iframe attribution on (Settings > Iframe forms).
wp option update vantage_iframe_enabled 1
wp plugin list --fields=name,status,version
for p in contact-form-7 wpforms-lite formidable fluentform ninja-forms vantage; do
  wp plugin is-active "$p" || { echo "Plugin $p is not active" >&2; exit 1; }
done
