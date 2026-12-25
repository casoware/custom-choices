#!/usr/bin/env bash
# Build dist/casoware-custom-choices.zip, the file WordPress installs and the updater downloads.
# Only committed files go in; the scripts in build/ are compiled from them.
# Every build of a commit gives the same file: its date is the one of the commit.
# Needs Git, Node 24, Python 3 and Docker.
# Usage: bin/build-zip.sh [commit] [expected-version]
set -euo pipefail
cd "$(dirname "$0")/.."

slug=casoware-custom-choices
ref="${1:-HEAD}"
expected="${2:-}"
repository="$PWD"
cli=wordpress:cli-3.0.1-php8.3
built="$(git show --no-patch --format=%ct "$ref^{commit}")"

work="$(mktemp -d)"
trap 'rm -r -- "$work"' EXIT
mkdir "$work/source" "$work/pack" "$work/pack/$slug" "$work/check"

git archive --format=tar "$ref" | tar -x -C "$work/source"

header="$(sed -nE 's/^ \* Version: +(.+)$/\1/p' "$work/source/$slug.php")"
constant="$(sed -nE "s/^define\( 'CWCHOICE_VERSION', '([^']+)' \);.*/\1/p" "$work/source/$slug.php")"
stable="$(sed -nE 's/^Stable tag: (.+)$/\1/p' "$work/source/readme.txt")"

[[ "$header" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Plugin header version is not x.y.z: '$header'" >&2; exit 1; }
for found in "$constant" "$stable" "${expected:-$header}"; do
	if [[ "$found" != "$header" ]]; then
		echo "Versions differ: header=$header constant=$constant stable-tag=$stable expected=${expected:-any}" >&2
		exit 1
	fi
done

(cd "$work/source" && npm ci --no-audit --no-fund && npm run build)

# The template for translators. It names the compiled scripts, because WordPress finds their translations by that path.
mkdir "$work/source/languages"
docker run --rm --network none --name "cwchoice-pot-$$" --user "$(id -u):$(id -g)" \
	--volume "$work/source:/source" --workdir /source --entrypoint php \
	"$cli" -d memory_limit=1G /usr/local/bin/wp i18n make-pot . "languages/$slug.pot" \
	--slug="$slug" --domain="$slug" --include="$slug.php,src,templates,build" \
	--headers="{\"POT-Creation-Date\":\"$(date --utc --date="@$built" +%Y-%m-%dT%H:%M:%S+00:00)\"}"

# The allowlist. Folders that the plugin does not have yet are left out.
for path in "$slug.php" uninstall.php src build schemas templates languages readme.txt LICENSE; do
	if [[ -e "$work/source/$path" ]]; then
		cp -R "$work/source/$path" "$work/pack/$slug/$path"
	fi
done

zip="$repository/dist/$slug.zip"
mkdir -p "$repository/dist"
rm -f -- "$zip"
find "$work/pack" -exec touch --no-dereference --date="@$built" {} +
(cd "$work/pack" && TZ=UTC python3 -I -m zipfile -c "$zip" "$slug")

listing="$(unzip -Z1 "$zip")"
allowed="^$slug/(($slug\.php|uninstall\.php|readme\.txt|LICENSE)$|((src|build|schemas|templates|languages)/.*)?$)"
if unexpected="$(grep -vE "$allowed" <<<"$listing")" || unexpected="$(grep -E '(^|/)\.' <<<"$listing")"; then
	printf 'Paths outside the allowlist:\n%s\n' "$unexpected" >&2
	exit 1
fi
for required in "$slug.php" readme.txt LICENSE src/Plugin.php build/configurator.js build/configurator.asset.php "languages/$slug.pot"; do
	grep -qxF "$slug/$required" <<<"$listing" || { echo "Missing from the zip: $required" >&2; exit 1; }
done

unzip -q "$zip" "$slug/$slug.php" -d "$work/check"
docker run --rm --network none --name "cwchoice-lint-$$" --user "$(id -u):$(id -g)" \
	--volume "$work/check:/check:ro" --entrypoint php \
	"$cli" -l "/check/$slug/$slug.php"

echo "dist/$slug.zip ($header)"
