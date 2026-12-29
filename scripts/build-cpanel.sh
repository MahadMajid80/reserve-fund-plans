#!/usr/bin/env bash
# Builds the cPanel version of the site: static HTML, CSS and JS (no Node.js on the server),
# plus the PHP quote form, .htaccess and the install guide, zipped for upload.
# Output: cpanel-package/reservefundplans-cpanel.zip
#
#   NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY=6L... bash scripts/build-cpanel.sh
#
# The reCAPTCHA SITE key is public (it is in every page); the SECRET key never goes in the build,
# it goes in the settings file on the server.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$(pwd)
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# 1. Copy the project without the parts that need a Node server: the API route (replaced by PHP)
#    and proxy.ts (replaced by .htaccess).
tar --exclude=./node_modules --exclude=./.next --exclude=./.git --exclude=./out --exclude=./cpanel-package -cf - . | tar -xf - -C "$WORK"
rm -rf "$WORK/app/api" "$WORK/proxy.ts"
cp -al "$ROOT/node_modules" "$WORK/node_modules"   # hard links: fast, no extra space (Turbopack refuses a symlink)

# 2. Static export
export CPANEL_EXPORT=1
export NEXT_PUBLIC_NO_PREFETCH=1   # no background preloading of other pages (see components/ui.tsx)
export NEXT_PUBLIC_SITE_URL="${NEXT_PUBLIC_SITE_URL:-https://www.reservefundplans.com.au}"
export NEXT_TELEMETRY_DISABLED=1
# The reCAPTCHA v2 checkbox SITE key (public: Google shows it in every page). Same key as in Vercel.
export NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY="${NEXT_PUBLIC_RECAPTCHA_CHECKBOX_SITE_KEY:-6LfCB1MuAAAAAEVptgI2qAiD6j9h2wIMsfBTtpcs}"
(cd "$WORK" && npx next build) || (cd "$WORK" && npx next build)
node "$ROOT/deploy/cpanel/check-export.mjs" "$WORK/out"

# 3. Package
OUT="$ROOT/cpanel-package"
PH="$OUT/public_html"
rm -rf "$OUT" && mkdir -p "$PH"
cp -r "$WORK/out/." "$PH/"
cp -r "$ROOT/deploy/cpanel/public_html/." "$PH/"
# the small logo used in the email (the same one the Vercel version embeds)
node -e 'const s=require("fs").readFileSync(process.argv[1],"utf8");require("fs").writeFileSync(process.argv[2],Buffer.from(s.match(/EMAIL_LOGO_BASE64 =\s*"([^"]+)"/)[1],"base64"))' "$ROOT/lib/emailLogo.ts" "$PH/api/_lib/rfp-logo.png"
node "$ROOT/deploy/cpanel/make-htaccess.mjs" "$PH/.htaccess"
cp "$ROOT/deploy/cpanel/reservefundplans-config.sample.php" "$ROOT/deploy/cpanel/README.md" "$OUT/"
(cd "$OUT" && rm -f reservefundplans-cpanel.zip && zip -qr reservefundplans-cpanel.zip public_html reservefundplans-config.sample.php README.md)
echo "Created cpanel-package/reservefundplans-cpanel.zip"
