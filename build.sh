#!/usr/bin/env bash
# CaptchaLa Joomla plugin build.
#
# Produces release/plg_captcha_captchala-<version>.zip — installable via
# Joomla's System → Install → Extensions screen.
#
# The Joomla installer expects the manifest XML (captchala.xml) at the ZIP
# root, NOT nested in plg_captcha_captchala/. We therefore zip the contents
# of plg_captcha_captchala/ rather than the directory itself.
#
# The zip bundles vendor/ (the CaptchaLa PHP SDK). It comes from Packagist,
# or from a local checkout when CAPTCHALA_SDK_PATH is set (composer path
# repository, for pre-release builds). The build refuses a
# captchala-php older than 1.2.8.
#
#   ./build.sh
#   CAPTCHALA_SDK_PATH=/path/to/captchala-php ./build.sh

set -euo pipefail

PLUGIN_SLUG="plg_captcha_captchala"
JOOMLA_DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGINS_DIR="$(cd "$JOOMLA_DIR/.." && pwd)"
SOURCE_DIR="$JOOMLA_DIR/$PLUGIN_SLUG"
VERSION="${VERSION:-$(cat "$JOOMLA_DIR/VERSION" 2>/dev/null || cat "$PLUGINS_DIR/VERSION")}"
STAGING="$JOOMLA_DIR/release/staging"
OUTPUT_DIR="$JOOMLA_DIR/release"
OUTPUT="$OUTPUT_DIR/${PLUGIN_SLUG}-${VERSION}.zip"

[ -d "$SOURCE_DIR" ] || { echo "no source dir: $SOURCE_DIR" >&2; exit 2; }
[ -f "$SOURCE_DIR/composer.json" ] || { echo "no composer.json in $SOURCE_DIR" >&2; exit 3; }
[ -f "$SOURCE_DIR/captchala.xml" ] || { echo "no captchala.xml manifest" >&2; exit 4; }

echo "==> building $PLUGIN_SLUG $VERSION"
rm -rf "$STAGING" "$OUTPUT"
mkdir -p "$STAGING" "$OUTPUT_DIR"

# Stage a copy we can mutate without polluting the source tree.
cp -R "$SOURCE_DIR/." "$STAGING/"

# Vendor production deps into the stage (fresh resolve, never a stale lock
# or a local vendor/).
rm -rf "$STAGING/vendor" "$STAGING/composer.lock"
(
    cd "$STAGING"
    if [[ -n "${CAPTCHALA_SDK_PATH:-}" ]]; then
        cp composer.json composer.json.orig
        composer config repositories.captchala-sdk \
            "{\"type\":\"path\",\"url\":\"${CAPTCHALA_SDK_PATH}\",\"options\":{\"symlink\":false,\"versions\":{\"captchala/captchala-php\":\"1.2.9\"}}}"
        composer update --no-dev --no-interaction --no-progress --no-scripts --optimize-autoloader
        mv composer.json.orig composer.json
    else
        composer update --no-dev --no-interaction --no-progress --no-scripts --optimize-autoloader
    fi
)

# Require captchala/captchala-php 1.2.8 or newer in the bundled vendor/.
SDK_VERSION="$(php -r '$i = require $argv[1]; echo ltrim($i["versions"]["captchala/captchala-php"]["pretty_version"] ?? "", "v");' "$STAGING/vendor/composer/installed.php")"
if ! php -r 'exit(version_compare($argv[1], "1.2.8", ">=") ? 0 : 1);' "$SDK_VERSION"; then
    echo "bundled captchala-php (${SDK_VERSION:-unknown}) is older than 1.2.8; aborting" >&2
    rm -rf "$STAGING"
    exit 1
fi
# Bundled libraries' own tests / dev config are not needed at runtime.
find "$STAGING/vendor" -mindepth 3 -maxdepth 3 \
    \( -name tests -o -name phpunit.xml -o -name phpunit.xml.dist -o -name composer.lock \) \
    -exec rm -rf {} +
find "$STAGING/vendor" -name .gitignore -delete
rm -f "$STAGING"/vendor/captchala/captchala-php/CHANGELOG*.md

# The SDK is a single PSR-4 package, so a small autoloader replaces Composer's
# generated one. Every bundled PHP file then carries its license, as the
# Joomla Extensions Directory checks require.
rm -rf "$STAGING/vendor/composer" "$STAGING/vendor/autoload.php"
cat > "$STAGING/vendor/autoload.php" <<'PHP'
<?php
/*
 * @package     plg_captcha_captchala
 * @copyright   (C) 2026 CaptchaLa
 * @license     GPL-2.0-or-later
 *
 * Autoloader for the bundled CaptchaLa PHP SDK (captchala/captchala-php,
 * MIT License, see captchala/captchala-php/LICENSE).
 */

defined('_JEXEC') or die;

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'Captchala\\', 10) !== 0) {
        return;
    }
    $file = __DIR__ . '/captchala/captchala-php/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
PHP
find "$STAGING/vendor/captchala" -name '*.php' -print0 | while IFS= read -r -d '' f; do
    php -r '$f = $argv[1]; $s = file_get_contents($f);
        $s = preg_replace("/^<\?php\R/", "<?php\n// CaptchaLa PHP SDK - MIT License (see LICENSE in the captchala-php folder).\n", $s, 1, $n);
        if ($n !== 1) { fwrite(STDERR, "no php open tag: $f\n"); exit(1); }
        file_put_contents($f, $s);' "$f"
done

# Strip composer artefacts the Joomla installer doesn't need.
rm -f "$STAGING/composer.lock"

# Zip the contents of the plugin dir (manifest at zip root).
( cd "$STAGING" && zip -qr "$OUTPUT" . -x "release/*" "release" )
rm -rf "$STAGING"

echo "==> wrote $OUTPUT"
ls -lh "$OUTPUT"
