#!/usr/bin/env bash
# Runs the WordPress.org plugin check on the build that a directory release would contain: the installed
# zip without the GitHub updater. Needs a store that was started with --zip, and changes the plugin in it:
#   bin/test-env run -- bash tests/env/plugin-check.sh
set -euo pipefail

plugins=/var/www/html/wp-content/plugins
plugin="$plugins/casoware-custom-choices"

[[ -d "$plugins/plugin-check" ]] || { echo "Start the store with --zip first." >&2; exit 1; }
wp plugin is-active plugin-check || wp plugin activate plugin-check

sed -i -e '/^ \* Update URI:/d' -e '/^\/\/ GITHUB UPDATER/,$d' "$plugin/casoware-custom-choices.php"
rm -rf -- "$plugin/src/Updater"

check() {
	wp plugin check casoware-custom-choices --require="$plugins/plugin-check/cli.php" "$@"
}

check
# The command succeeds whatever it finds. One JSON row is one error.
errors="$(check --ignore-warnings --format=strict-json)"
if grep -q '"code":' <<<"$errors"; then
	echo "The plugin check found errors." >&2
	exit 1
fi
