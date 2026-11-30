#!/usr/bin/env bash
#
# build-release.sh — ساخت Release Artifact تمیز (Pilot/Staging Gate)
#
# خروجی: dist/clinic-practice-management-<version>.zip + .sha256 + manifest
# سیاست محتوا (Whitelist — نه Blacklist): فقط فایلهای Production داخل ZIP می‌آیند.
#   شامل: clinic-practice-management.php, README.md, THIRD-PARTY-NOTICES.md,
#          uninstall.php, src/**, assets/**, templates/**, bin/cpms,
#          locked production vendor (runtime autoload + upstream licenses/NOTICE).
#   هرگز: .git، .env، tests/، dev dependencies، composer.json/lock، auth/cache، logs، ابزارهای Gate
#
# استفاده: bin/build-release.sh [version]   (پیش‌فرض از CPMS_VERSION فایل اصلی)

set -euo pipefail
cd "$(dirname "$0")/.."
SOURCE="$PWD"

# --- Release key gate -------------------------------------------------------
# منبع حقیقت از کد: `LicenseKeys::PRODUCTION_PUBLIC_B64` و
# `ReleaseKeys::PRODUCTION_PUBLIC_B64`. مقدار Placeholderِ کد =
# «REPLACE_AT_RELEASE...»؛ کلید «معتبر» = base64 استاندارد که دقیقاً 32 بایت
# (طول کلید عمومی Ed25519) decode می‌کند. هر چیز دیگر (خالی، کوتاه/بلند،
# نویسه‌ی بیرون از الفبای base64، padding غلط) «نامعتبر» است.
#
# ci.yml و closure-gate.yml این اسکریپت را صدا می‌زنند، پس پیش‌فرض عوض نمی‌شود:
# پیش‌فرض فقط هشدار بلند می‌دهد و ZIP را نمی‌شکند؛ `CPMS_RELEASE_STRICT=1` گیت را
# به حالت شکست می‌برد. شکستنِ ZIPی که این keyها را دارد، تغییرِ workflow و
# تأیید مالک لازم دارد (این PR آن را انجام نمی‌دهد).
classify_release_key() {
  local value="$1"
  if [ -z "$value" ]; then echo 'invalid'; return; fi
  case "$value" in
    *REPLACE_AT_RELEASE*) echo 'placeholder'; return ;;
  esac
  # base64 یک کلید عمومی 32 بایتی: 44 نویسه، پایان '='، دقیقاً 32 بایت decode.
  if [ "${#value}" -ne 44 ] || [ "${value: -1}" != '=' ]; then echo 'invalid'; return; fi
  case "$value" in
    *[!A-Za-z0-9+/=]*) echo 'invalid'; return ;;
  esac
  if [ "$(printf '%s' "$value" | base64 -d 2>/dev/null | wc -c)" -ne 32 ]; then
    echo 'invalid'
    return
  fi
  echo 'valid'
}

# — سنجهٔ خط‌محور (tripwire)، نه parserِ PHP. سه شمارشِ کل‌فایل پیش از هر استخراج:
# ۱) خطوطِ «توکن‌دار»: هر خطی که توکنِ PRODUCTION_PUBLIC_B64 را به‌صورتِ whole word
#    دارد (کد، کامنت، رشته یا heredoc — تفاوتی نمی‌کند)، مگر خطی که ارجاع است، یعنی
#    توکنش با `self::` یا `static::` می‌آید، یا خطی که با `//`، `*`، `/*` یا `#`
#    شروع می‌شود. شکلِ (a): خطِ جعلیِ کامنت + اعلانِ شکسته، دو خطِ توکن‌دار می‌دهد.
# ۲) خطوطِ اعلان‌نما (DECL)، و ۳) خطِ اعلانِ کلاس با نامش. هر سه باید دقیقاً ۱
#    باشند و آن یک خطِ اعلان باید شکلِ تک‌خطیِ پذیرفته‌شده را کامل تطبیق دهد و پس از
#    خطِ کلاس بیاید؛ وگرنه کلید `invalid` است.
# هر چیزی که این سه شرط اثباتش نکنند در حالتِ strict می‌شکند و در حالتِ پیش‌فرض
# فقط هشدار می‌دهد. این سنجه همان شکل‌هایی را رد می‌کند که در تست‌ها آزموده شده‌اند؛
# parser نیست، پس شکلی که این شمارش‌ها را هم‌زمان گمراه کند در دامنهٔ اثباتِ آن نیست.
# دو استثنا (دو استثنای شناخته‌شده، فقط با ویرایشِ دستیِ فایل‌های کلید شدنی): خطِ
# اعلانِ واقعی که خودش با `/*` شروع شود در شمارشِ خطوطِ توکن‌دار کنار گذاشته می‌شود،
# و خطی که در آن توکن بعد از `self::` یا `static::` می‌آید به‌عنوانِ ارجاع شمرده
# می‌شود؛ این دو شکل را این سنجه نمی‌گیرد و فایل‌های واقعیِ کلید چنین خطوطی ندارند.
RELEASE_KEY_TOKEN_RE='(^|[^A-Za-z0-9_])PRODUCTION_PUBLIC_B64([^A-Za-z0-9_]|$)'
RELEASE_KEY_DECL_RE='^[[:space:]]*(public|protected|private|final)?[[:space:]]*const[[:space:]]+PRODUCTION_PUBLIC_B64[[:space:]]*='

# شکلِ مجازِ همان یک خط: یک اعلانِ تک‌خطی با یک رشتهٔ quoted و بدونِ الحاق، متغیر
# یا interpolation، سپس `;` و حداکثر یک کامنتِ پایانی (`//`). اعلانِ چندخطی،
# کامنت میانِ نام و `=`، `#` یا کامنتِ بلوکی در دُمِ خط عمداً رد می‌شوند: تطبیق با
# `grep -x` روی کلِ خط انجام می‌شود، پس دُمِ خط هم بخشی از همان شکل است.
RELEASE_KEY_LINE_RE="^[[:space:]]*(public|protected|private|final)?[[:space:]]*const[[:space:]]+PRODUCTION_PUBLIC_B64[[:space:]]*=[[:space:]]*'[^']*'[[:space:]]*;[[:space:]]*(//.*)?"

# خطِ اعلانِ کلاس: حداکثر یک خط، با اختیاری final/abstract/readonly و نامِ کلاس.
RELEASE_KEY_CLASS_RE='^[[:space:]]*(final[[:space:]]+|abstract[[:space:]]+|readonly[[:space:]]+)*class[[:space:]]+([A-Za-z_][A-Za-z0-9_]*)'

release_key_gate() {
  local status=0 spec file label value kind detail decl_line decl_body decl_no class_line class_no
  local refs cands decls classes class_name
  for spec in \
    'src/Domain/Licensing/LicenseKeys.php:LicenseKeys' \
    'src/Domain/Update/ReleaseKeys.php:ReleaseKeys'; do
    file="${spec%%:*}"
    label="${spec##*:}"
    # قاعدهٔ خط‌محور (tripwire): شمارشِ همهٔ خطوطِ فایل، پیش از هر استخراج.
    # خطوطِ ارجاع (هر توکن با `self::`/`static::`) و خطوطِ کامنت کنار گذاشته
    # می‌شوند؛ باقی خطوطِ توکن‌دار باید دقیقاً یکی باشند و همان یک خط باید همان
    # خطِ اعلان باشد.
    refs="$(grep -E "$RELEASE_KEY_TOKEN_RE" "$file" 2>/dev/null \
      | grep -cE '^[[:space:]]*[^#]*[^A-Za-z0-9_](self|static)::PRODUCTION_PUBLIC_B64([^A-Za-z0-9_]|$).*' || true)"
    cands="$(grep -nE "$RELEASE_KEY_TOKEN_RE" "$file" 2>/dev/null \
      | grep -vE '^[0-9]+:[[:space:]]*[^#]*[^A-Za-z0-9_](self|static)::PRODUCTION_PUBLIC_B64([^A-Za-z0-9_]|$).*' \
      | grep -vE '^[0-9]+:[[:space:]]*(//|\*|/\*|#)' || true)"
    token_lines="$(printf '%s' "$cands" | grep -cE '^[0-9]+:' || true)"
    decls="$(grep -cE "$RELEASE_KEY_DECL_RE" "$file" 2>/dev/null || true)"
    classes="$(grep -cE "$RELEASE_KEY_CLASS_RE" "$file" 2>/dev/null || true)"
    class_name=''
    class_no=0
    if [ "${classes:-0}" = '1' ]; then
      class_line="$(grep -nE "$RELEASE_KEY_CLASS_RE" "$file" 2>/dev/null | head -n 1)"
      class_no="${class_line%%:*}"
      class_name="$(printf '%s\n' "$class_line" \
        | sed -E 's/^[0-9]+:[[:space:]]*(final[[:space:]]+|abstract[[:space:]]+|readonly[[:space:]]+)*class[[:space:]]+([A-Za-z_][A-Za-z0-9_]*).*/\2/')"
    fi
    decl_no=0
    if [ "${decls:-0}" = '1' ]; then
      decl_line="$(grep -nE "$RELEASE_KEY_DECL_RE" "$file" 2>/dev/null | head -n 1)"
      decl_no="${decl_line%%:*}"
    fi
    if [ "${token_lines:-0}" = '1' ] && [ "${decls:-0}" = '1' ] \
       && [ "${classes:-0}" = '1' ] && [ "$class_name" = "$label" ] \
       && [ "$decl_no" -gt "$class_no" ]; then
      decl_body="$(printf '%s\n' "$decl_line" | sed -E 's/^[0-9]+://')"
      if printf '%s\n' "$decl_body" | grep -qEx "$RELEASE_KEY_LINE_RE"; then
        value="$(printf '%s\n' "$decl_body" | sed -E "s/^[^']*'([^']*)'.*/\1/")" || value=''
        kind="$(classify_release_key "$value")"
        detail=''
      else
        value=''
        kind='invalid'
        detail=' (the single declaration line is not the accepted single-line quoted form)'
      fi
    else
      value=''
      kind='invalid'
      detail=''
      if [ "${token_lines:-0}" != '1' ]; then
        detail="$detail ${token_lines:-0} non-comment token lines;"
      fi
      if [ "${refs:-0}" != '0' ]; then
        detail="$detail ${refs:-0} self-references;"
      fi
      if [ "${decls:-0}" != '1' ]; then
        detail="$detail ${decls:-0} declaration lines;"
      fi
      if [ "${classes:-0}" != '1' ]; then
        detail="$detail ${classes:-0} class lines;"
      elif [ "$class_name" != "$label" ]; then
        detail="$detail class is named ${class_name}, not ${label};"
      elif [ "${decls:-0}" = '1' ] && [ "$decl_no" -le "$class_no" ]; then
        detail="$detail the declaration is not after the class line;"
      fi
      detail=" ($(printf '%s' "$detail" | sed -E 's/^ +//') the tripwire needs one non-comment token line, one declaration line, one class line, the class name ${label}, and the declaration line after the class line)"
    fi
    case "$kind" in
      valid)
        echo "RELEASE KEY: $label ${value:0:8}… (32-byte base64 public key)"
        ;;
      placeholder|invalid)
        if [ "${CPMS_RELEASE_STRICT:-0}" = '1' ]; then
          echo "RELEASE KEY GATE FAILED: $label PRODUCTION_PUBLIC_B64 is $kind$detail — a release ZIP cannot carry it (CPMS_RELEASE_STRICT=1)." >&2
          status=1
        else
          echo '!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!' >&2
          echo "!! WARNING: $label PRODUCTION_PUBLIC_B64 is $kind$detail." >&2
          echo '!! This ZIP is NOT commercially shippable: license/update verification' >&2
          echo '!! cannot trust its own key. Internal noncommercial test builds only.' >&2
          echo '!! (license-activation-design.md: Release criterion 6, internal TEST ZIP)' >&2
          echo '!! Re-run with CPMS_RELEASE_STRICT=1 to make this a build failure.' >&2
          echo '!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!' >&2
        fi
        ;;
    esac
  done
  return "$status"
}

# حالت check-only: فقط گیت کلید؛ هیچ artifact ساخته نمی‌شود (برای تست).
if [ "${1:-}" = '--check-only' ]; then
  release_key_gate || exit 1
  echo 'CHECK-ONLY: release key gate finished; no artifact was built'
  exit 0
fi

# Never let Composer install solve a new tree because the release lock is absent.
[ -f composer.lock ] || { echo 'BUILD FAILED: committed composer.lock is required' >&2; exit 1; }
release_key_gate || exit 1
composer validate --strict --no-check-publish

MAIN='clinic-practice-management.php'
VERSION="${1:-$(grep -oE "CPMS_VERSION',\s*'[^']+'" "$MAIN" | grep -oE "[0-9]+\.[0-9]+\.[0-9]+")}"
NAME='clinic-practice-management'
OUT='dist'
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

# --- Whitelist copy ---
mkdir -p "$STAGE/$NAME/src" "$STAGE/$NAME/bin" "$STAGE/$NAME/assets" "$STAGE/$NAME/templates"
cp "$MAIN" "$STAGE/$NAME/"
cp README.md THIRD-PARTY-NOTICES.md uninstall.php "$STAGE/$NAME/"
cp bin/cpms "$STAGE/$NAME/bin/cpms"
chmod +x "$STAGE/$NAME/bin/cpms"
cp -R src/. "$STAGE/$NAME/src/"
cp -R assets/. "$STAGE/$NAME/assets/"
if [ -d templates ]; then
  cp -R templates/. "$STAGE/$NAME/templates/"
fi

# A fresh stage, NEVER the checkout's potentially dev-contaminated vendor.
# Composer home/cache are siblings of the plugin stage and cannot enter the ZIP.
cp composer.json composer.lock "$STAGE/$NAME/"
(
  cd "$STAGE/$NAME"
  unset COMPOSER COMPOSER_AUTH COMPOSER_VENDOR_DIR COMPOSER_IGNORE_PLATFORM_REQS COMPOSER_IGNORE_PLATFORM_REQ
  export COMPOSER_HOME="$STAGE/composer-home" COMPOSER_CACHE_DIR="$STAGE/composer-cache"
  composer install --no-dev --prefer-dist --no-interaction --no-progress \
    --no-plugins --no-scripts --optimize-autoloader
  cmp composer.lock "$SOURCE/composer.lock"
  composer check-platform-reqs --no-dev
  # Any advisory or abandoned production package blocks release packaging.
  composer audit --locked --no-dev --abandoned=fail --format=json
  composer licenses --no-dev --format=json > "$STAGE/production-licenses.json"
  php -r '
    $data = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $licenses = [];
    foreach ($data["dependencies"] as $package) {
        foreach ($package["license"] as $license) {
            $licenses[$license] = true;
        }
    }
    $ids = array_keys($licenses);
    sort($ids);
    if (count($data["dependencies"]) !== 14 || $ids !== ["Apache-2.0", "MIT"]) {
        fwrite(STDERR, "BUILD FAILED: runtime license closure differs from reviewed evidence\n");
        exit(1);
    }
    echo "LICENSES:   14 runtime packages; Apache-2.0 + MIT\n";
  ' "$STAGE/production-licenses.json"
)

# Retain complete official runtime code/service models, Composer runtime PHP,
# upstream license texts/copyrights and AWS NOTICE. Strip only non-runtime content.
VENDOR="$STAGE/$NAME/vendor"
# Both AWS packages autoload only src/. Native-extension source, SDK generators,
# compatibility fixtures and build configuration are not PHP runtime dependencies.
find "$VENDOR/aws/aws-sdk-php" -mindepth 1 -maxdepth 1 \
  ! -name src ! -name LICENSE ! -name NOTICE ! -name THIRD-PARTY-LICENSES -exec rm -rf {} +
find "$VENDOR/aws/aws-crt-php" -mindepth 1 -maxdepth 1 \
  ! -name src ! -name LICENSE ! -name NOTICE -exec rm -rf {} +
find "$VENDOR" -type d \( -iname tests -o -iname test -o -iname docs -o -iname examples \
  -o -name .github -o -name .git -o -name .cache -o -name node_modules -o -name bin \) \
  -prune -exec rm -rf {} +
find "$VENDOR" -type f \( -name composer.json -o -name composer.lock -o -name installed.json \
  -o -name '.git*' -o -name '.editorconfig' -o -name 'phpunit*' -o -name 'phpstan*' \
  -o -name 'phpcs*' -o -name '*.neon' -o -iname 'README*' -o -iname 'CHANGELOG*' \
  -o -iname 'UPGRADING*' -o -iname 'CONTRIBUTING*' -o -name Makefile \) -delete
# These repository/build manifests are not needed by Composer's runtime loader.
rm "$STAGE/$NAME/composer.json" "$STAGE/$NAME/composer.lock"
find "$STAGE/$NAME" -name '.DS_Store' -delete
find "$STAGE/$NAME" -name '*.log' -delete

# --- ZIP ---
mkdir -p "$OUT"
ZIP="$OUT/${NAME}-${VERSION}.zip"
rm -f "$ZIP" "$OUT/${NAME}-${VERSION}.zip.sha256" "$OUT/${NAME}-${VERSION}-manifest.txt"
(cd "$STAGE" && zip -qr "$SOURCE/$ZIP" "$NAME")
(cd "$STAGE/$NAME" && find . -type f | LC_ALL=C sort) > "$OUT/${NAME}-${VERSION}-manifest.txt"
SHA=$(sha256sum "$ZIP" | cut -d' ' -f1)
echo "$SHA  ${NAME}-${VERSION}.zip" > "$OUT/${NAME}-${VERSION}.zip.sha256"

echo "VERSION:    $VERSION"
echo "ZIP:        $ZIP ($(du -h "$ZIP" | cut -f1))"
echo "FILES:      $(wc -l < "$OUT/${NAME}-${VERSION}-manifest.txt")"
echo "SHA256:     $SHA"
echo "VENDOR:     $(du -sh "$VENDOR" | cut -f1) / $(find "$VENDOR" -type f | wc -l) files"

# --- Policy self-check (شکست = build fail) ---
MANIFEST="$OUT/${NAME}-${VERSION}-manifest.txt"
# Credentials/*.php is official SDK code, not a stored credential file.
FORBIDDEN='(^|/)(\.git[^/]*|\.env[^/]*|tests?|docs|node_modules|\.cache|cache|auth\.json|phpunit[^/]*|phpstan|php-stubs|yoast|szepeviktor|composer\.(json|lock)|installed\.json|[^/]*\.log|pilot-[^/]*)(/|$)|(^|/)credentials$'
if grep -Eqi "$FORBIDDEN" "$MANIFEST"; then
  echo 'POLICY VIOLATION: forbidden file in manifest' >&2
  grep -Ei "$FORBIDDEN" "$MANIFEST" >&2
  exit 1
fi
[ -f "$VENDOR/autoload.php" ] && [ -f "$VENDOR/aws/aws-sdk-php/src/S3/S3Client.php" ] \
  || { echo 'POLICY VIOLATION: required runtime SDK/autoload missing' >&2; exit 1; }
echo 'POLICY:     OK (whitelist + locked production runtime; no forbidden files)'
