#!/usr/bin/env bash
# Builds the release zip from the committed tree (ADR-0006, decision D70).
#
#   tools/build-zip.sh [output-directory]     (default: dist/)
#
# It refuses a working tree with uncommitted changes, exports HEAD with `git archive` into a
# temporary directory, builds there (npm ci, npm run build, composer install --no-dev), copies
# what .distignore allows into webhook-craft/, checks that only release files are left, and
# writes webhook-craft-<version>.zip. Nothing in the checkout is changed and nothing is uploaded.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
cd "$root"

fail() {
	echo "build-zip: $*" >&2
	exit 1
}

for tool in git npm composer php rsync zip; do
	command -v "$tool" > /dev/null || fail "$tool is required"
done
[ -z "$(git status --porcelain)" ] || fail 'the working tree has uncommitted changes; the zip is built from HEAD only'

# The version, from the plugin header; the constant and the readme's stable tag must agree.
# A pre-release suffix such as -alpha.1 is allowed (issue #57).
version=$(sed -n 's/^ \* Version: *\([0-9][0-9.]*\(-[0-9A-Za-z.]*\)\{0,1\}\)$/\1/p' webhook-craft.php)
[ -n "$version" ] || fail 'no Version header in webhook-craft.php'
grep -q "^define( 'WEBHOOK_CRAFT_VERSION', '$version' );\$" webhook-craft.php || fail "WEBHOOK_CRAFT_VERSION is not $version"
grep -q "^Stable tag: $version\$" readme.txt || fail "the readme.txt stable tag is not $version"

out=${1:-$root/dist}
mkdir -p "$out"
out=$(cd "$out" && pwd)
zip_file="$out/webhook-craft-$version.zip"

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/tree" "$work/webhook-craft"

git archive --format=tar HEAD | tar -x -C "$work/tree"
(
	cd "$work/tree"
	npm ci --no-audit --no-fund
	npm run build
	composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --classmap-authoritative
)

rsync -a --exclude-from="$work/tree/.distignore" "$work/tree/" "$work/webhook-craft/"

# Only the release files of ADR-0006 may be left.
allowed=' LICENSE readme.txt webhook-craft.php uninstall.php assets schema src vendor vendor-prefixed languages '
for entry in "$work/webhook-craft"/* "$work/webhook-craft"/.[!.]*; do
	[ -e "$entry" ] || continue
	name=$(basename "$entry")
	case "$allowed" in
		*" $name "*) ;;
		*) fail "unexpected file in the release: $name" ;;
	esac
done
for required in LICENSE readme.txt webhook-craft.php uninstall.php assets/build/index.js assets/build/index.asset.php schema src vendor/autoload.php vendor-prefixed/autoload.php vendor/woocommerce/action-scheduler/action-scheduler.php; do
	[ -e "$work/webhook-craft/$required" ] || fail "missing from the release: $required"
done
for forbidden in vendor/bin vendor/giggsey vendor/phpunit vendor/squizlabs vendor/phpstan; do
	[ ! -e "$work/webhook-craft/$forbidden" ] || fail "development files in the release: $forbidden"
done
[ "$(ls "$work/webhook-craft/assets")" = 'build' ] || fail 'assets/ holds more than build/'

# Every class in the authoritative class map exists, and the phone library is reachable only
# under the plugin's prefix (D54, D58).
cat > "$work/check.php" <<'PHP'
<?php
$dir = $argv[1];
foreach ( require $dir . '/vendor/composer/autoload_classmap.php' as $class => $file ) {
	if ( ! is_file( $file ) ) {
		fwrite( STDERR, "class map entry without a file: $class\n" );
		exit( 1 );
	}
}
require $dir . '/vendor/autoload.php';
require $dir . '/vendor-prefixed/autoload.php';
if ( class_exists( 'libphonenumber\\PhoneNumberUtil' ) ) {
	fwrite( STDERR, "the phone library is loadable without the prefix\n" );
	exit( 1 );
}
$util = \WPVibes\WebhookCraft\Vendor\libphonenumber\PhoneNumberUtil::getInstance();
echo $util->format( $util->parse( '98765 43210', 'IN' ), \WPVibes\WebhookCraft\Vendor\libphonenumber\PhoneNumberFormat::E164 ), "\n";
PHP
[ "$(php "$work/check.php" "$work/webhook-craft")" = '+919876543210' ] || fail 'the release autoloader check failed'

rm -f "$zip_file"
(cd "$work" && zip -qrX "$zip_file" webhook-craft)
echo "$zip_file"
