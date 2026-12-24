#!/usr/bin/env bash
# Installs and seeds the store, then takes the snapshot that every reset returns to.
# Runs in the "cli" container; running it again gives the same store.
set -euo pipefail

files=/var/www/html/wp-content/cwchoice-test
mkdir -p "$files"

installed() {
	wp "$1" is-installed "$2" 2>/dev/null
}

wp core is-installed 2>/dev/null ||
	wp core install --title='Test Store' --admin_user=admin --admin_password=admin --admin_email=admin@shop.test --skip-email

installed plugin woocommerce || wp plugin install /tmp/woocommerce.zip
wp plugin is-active woocommerce || wp plugin activate woocommerce

# After its activation WooCommerce redirects the next admin request to its wizard. That would end the command below
# without an error and without a theme.
wp transient delete _wc_activation_redirect

if [[ "$CWCHOICE_THEME" == classic ]]; then theme=storefront; else theme=twentytwentyfive; fi
# The archive replaces the copy that WordPress ships, so that the version is the pinned one.
wp theme install "/tmp/$theme.zip" --force --activate
[[ "$(wp option get stylesheet)" == "$theme" ]] || {
	echo "The theme $theme is not active." >&2
	exit 1
}

for archive in /tmp/plugin-check.zip /tmp/casoware-custom-choices.zip; do
	[[ ! -f "$archive" ]] || wp plugin install "$archive" --force
done
wp plugin is-active casoware-custom-choices || wp plugin activate casoware-custom-choices

wp rewrite structure '/%postname%/' >/dev/null
wp eval "require '$CWCHOICE_CHECKOUT/tests/env/seed.php';"
wp action-scheduler run --quiet

if [[ -n "$CWCHOICE_CACHE" ]]; then
	installed plugin redis-cache || wp plugin install /tmp/redis-cache.zip
	wp plugin is-active redis-cache || wp plugin activate redis-cache
	wp redis enable
	wp cache flush
fi

rm -f "$files"/*.jsonl "$files"/*.log "$files/dirty"
mariadb-dump --skip-ssl --host="$WORDPRESS_DB_HOST" --user="$WORDPRESS_DB_USER" --password="$WORDPRESS_DB_PASSWORD" \
	--single-transaction --no-tablespaces --skip-add-locks --skip-add-drop-table --skip-comments \
	"$WORDPRESS_DB_NAME" >"$files/snapshot.sql"
