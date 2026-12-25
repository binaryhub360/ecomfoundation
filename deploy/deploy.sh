#!/bin/bash
# Deploys this repository to a cPanel site. Started by .cpanel.yml
# (cPanel > Git Version Control > Deploy HEAD Commit). See deploy/README.md.
#
# usage: deploy.sh ecom|pos     The branch decides the target: staging or production.
#
# Never touched on the site: .env, storage, public/uploads (existing files),
# public/assets, and any file git does not know. Files are deleted only when
# git itself removed them since the previous deploy.
set -Eeuo pipefail
umask 022

APP="${1:?usage: deploy.sh ecom|pos}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
cd "$REPO"
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
HEAD_COMMIT="$(git rev-parse HEAD)"
DEPLOY_HOME="$HOME/.deploy"
TARGET="$APP-$BRANCH"

say()  { echo "[$(date +%H:%M:%S)] $*"; }
fail() { say "STOPPED: $*"; exit 1; }

case "$APP" in ecom|pos) ;; *) fail "unknown app '$APP'" ;; esac
case "$BRANCH" in staging|production) ;; *) fail "branch '$BRANCH' is not deployable (use staging or production)" ;; esac

mkdir -p "$DEPLOY_HOME/logs" "$DEPLOY_HOME/state"
chmod 700 "$DEPLOY_HOME"
# Run again with the output going to the screen and a log file. Not with ">(tee ...)":
# that needs /dev/fd, which some hosting accounts (CloudLinux CageFS) do not have.
if [ -z "${DEPLOY_LOG:-}" ]; then
    export DEPLOY_LOG="$DEPLOY_HOME/logs/$TARGET-$(date +%Y%m%d-%H%M%S).log"
    code=0
    /bin/bash "$REPO/deploy/deploy.sh" "$@" 2>&1 | tee -a "$DEPLOY_LOG" || code="${PIPESTATUS[0]}"
    exit "$code"
fi
unset DEPLOY_LOG

# ---- settings of this target (kept on the server, not in git) ----
CONF="$DEPLOY_HOME/$TARGET.conf"
[ -f "$CONF" ] || fail "$CONF is missing. Create it first, see deploy/README.md."
APP_DIR=""; SITE_URL=""; FIRST_DEPLOY_FROM=""; RUN_CORE_MIGRATIONS="no"
PHP_BIN="php"; COMPOSER_BIN="$HOME/bin/composer"; KEEP_BACKUPS=5
LIVE_DIR="$HOME/$APP.menevatech.com"
. "$CONF"
[ -n "$APP_DIR" ] && [ -n "$SITE_URL" ] || fail "APP_DIR and SITE_URL must be set in $CONF"
[ -d "$APP_DIR" ] || fail "$APP_DIR does not exist"
APP_DIR="$(cd "$APP_DIR" && pwd -P)"
case "$APP_DIR" in "$(cd "$HOME" && pwd -P)"/?*) ;; *) fail "APP_DIR must be a site folder inside $HOME" ;; esac
[ "$APP_DIR" != "$(pwd -P)" ] || fail "APP_DIR must be the site folder, not the repository"
[ -f "$APP_DIR/.env" ] || fail "$APP_DIR/.env is missing"
[ -x "$COMPOSER_BIN" ] || COMPOSER_BIN="$(command -v composer)" || fail "composer not found"

env_get() { # env_get KEY FILE
    { grep -E "^$1=" "$2" || true; } | tail -1 | tr -d '\r' | sed -E "s/^$1=//; s/^\"(.*)\"[[:space:]]*(#.*)?\$/\1/; t; s/^'(.*)'[[:space:]]*(#.*)?\$/\1/; t; s/[[:space:]]+#.*\$//; s/[[:space:]]+\$//"
}
DB_NAME="$(env_get DB_DATABASE "$APP_DIR/.env")"
[ -n "$DB_NAME" ] || fail "DB_DATABASE is empty in $APP_DIR/.env"

if [ "$BRANCH" = staging ] && [ -d "$LIVE_DIR" ]; then
    [ "$APP_DIR" != "$(cd "$LIVE_DIR" && pwd -P)" ] || fail "staging points at the live folder"
    if [ -f "$LIVE_DIR/.env" ] && [ "$DB_NAME" = "$(env_get DB_DATABASE "$LIVE_DIR/.env")" ]; then
        fail "staging uses the live database ($DB_NAME)"
    fi
fi

LOCK="$DEPLOY_HOME/$TARGET.lock"
mkdir "$LOCK" 2>/dev/null || fail "another deploy is running (if not, remove the folder $LOCK)"

STATE="$DEPLOY_HOME/state/$TARGET.commit"
BACKUPS="$HOME/backups/deploy/$TARGET"
BACKUP="$BACKUPS/$(date +%Y%m%d-%H%M%S)"
TMP="$(mktemp -d)"
TOUCHED=no      # yes once site files may have changed
artisan() { (cd "$APP_DIR" && "$PHP_BIN" artisan "$@"); }

clear_caches() {
    rm -f "${APP_DIR:?}"/bootstrap/cache/{packages,services,config}.php "${APP_DIR:?}"/bootstrap/cache/routes*.php
    artisan package:discover
    # Deliberately no config:cache: the code reads env() outside config files.
    artisan config:clear; artisan route:clear; artisan view:clear; artisan cache:clear
}

rollback() {
    set +e
    say "Putting the previous code back"
    if [ -d "$APP_DIR/vendor.previous" ]; then
        rm -rf "${APP_DIR:?}/vendor.failed"
        [ -d "$APP_DIR/vendor" ] && mv "$APP_DIR/vendor" "$APP_DIR/vendor.failed"
        mv "$APP_DIR/vendor.previous" "$APP_DIR/vendor"
        rm -rf "${APP_DIR:?}/vendor.failed"
    fi
    while IFS= read -r -d '' f; do rm -f "${APP_DIR:?}/${f:?}"; done < "$TMP/added"
    tar -xzf "$BACKUP/code.tar.gz" -C "$APP_DIR" || say "WARNING: could not unpack $BACKUP/code.tar.gz"
    clear_caches
    artisan up
    say "The previous code is back. The database was NOT restored."
    say "If a migration caused this, the database copy is $BACKUP/database.sql.gz"
}

finish() {
    code=$?
    trap - EXIT
    if [ "$code" -ne 0 ]; then
        say "DEPLOY FAILED (exit $code)"
        if [ "$TOUCHED" = yes ]; then
            if [ -f "$BACKUP/code.tar.gz" ]; then rollback; else say "First install: nothing to go back to. Fix the problem and deploy again."; fi
        else
            say "The site was not changed."
        fi
    fi
    rm -rf "${TMP:?}" "${APP_DIR:?}/vendor.new" "${REPO:?}/vendor"
    rmdir "$LOCK" 2>/dev/null
    exit "$code"
}
trap finish EXIT

say "Deploying $TARGET $(git log -1 --format='%h %s') to $APP_DIR"

# ---- 1. prepare everything while the site keeps running ----
export COMPOSER_MEMORY_LIMIT=-1
rm -rf "${APP_DIR:?}/vendor.new" "${REPO:?}/vendor"

# Hosting accounts limit the number of files, and the packages are most of them. So packages
# that the site has already are kept, and new ones are moved there, not copied.
same_packages() { # exactly the packages and versions of composer.lock, without the development ones
    [ -f "$APP_DIR/vendor/autoload.php" ] && [ -f "$APP_DIR/vendor/composer/installed.json" ] || return 1
    "$PHP_BIN" -r '
        $list = function ($packages) {
            $list = [];
            foreach ($packages as $p) { $list[$p["name"]] = $p["version"]." ".($p["dist"]["reference"] ?? $p["source"]["reference"] ?? ""); }
            ksort($list);
            return $list;
        };
        $lock = json_decode(file_get_contents($argv[1]), true);
        $site = json_decode(file_get_contents($argv[2]), true);
        $same = isset($lock["packages"], $site["packages"]) && $list($lock["packages"]) === $list($site["packages"]);
        echo $same ? "same" : "different";
    ' composer.lock "$APP_DIR/vendor/composer/installed.json" 2>/dev/null | grep -qx same
}
files_left() { { command -v uapi >/dev/null && uapi Quota get_quota_info 2>/dev/null || true; } | sed -nE "s/^ *inodes_remain: *'?([0-9]+).*/\1/p" | head -1; }

NEEDED=500
KEEP_PACKAGES=no
if same_packages; then
    KEEP_PACKAGES=yes
elif [ -d "$APP_DIR/vendor" ]; then
    NEEDED=$((NEEDED + $(find "$APP_DIR/vendor" | wc -l)))
fi
LEFT="$(files_left)"
if [ -n "$LEFT" ] && [ "$LEFT" -lt "$NEEDED" ]; then
    fail "the hosting account can hold only $LEFT more files, but about $NEEDED are needed. Remove files, or ask the host for a higher limit (inodes)."
fi

if [ "$KEEP_PACKAGES" = yes ]; then
    say "The PHP packages have not changed"
else
    say "Installing PHP packages"
    "$COMPOSER_BIN" install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist --optimize-autoloader
    [ -f vendor/autoload.php ] || fail "composer did not create vendor/autoload.php"
    mv vendor "$APP_DIR/vendor.new"
fi

PREVIOUS=""
[ -f "$STATE" ] && PREVIOUS="$(cat "$STATE")"
[ -n "$PREVIOUS" ] || PREVIOUS="$FIRST_DEPLOY_FROM"
: > "$TMP/deleted"
if [ -n "$PREVIOUS" ]; then
    git cat-file -e "$PREVIOUS^{commit}" || fail "previous commit $PREVIOUS is not in this repository"
    git diff -z --name-only --no-renames --diff-filter=D "$PREVIOUS" HEAD -- . \
        ':(exclude)storage' ':(exclude)public/uploads' ':(exclude)public/assets' ':(exclude).env*' > "$TMP/deleted"
elif [ -f "$APP_DIR/artisan" ]; then
    say "WARNING: no previous commit known (FIRST_DEPLOY_FROM), so files removed in git stay on the site"
fi

git ls-files -z -- . ':(exclude)storage' ':(exclude)public/uploads' ':(exclude)deploy' ':(exclude).cpanel.yml' > "$TMP/files"
: > "$TMP/existing"; : > "$TMP/added"
while IFS= read -r -d '' f; do
    if [ -e "$APP_DIR/$f" ]; then printf '%s\0' "$f" >> "$TMP/existing"; else printf '%s\0' "$f" >> "$TMP/added"; fi
done < "$TMP/files"
while IFS= read -r -d '' f; do
    if [ -e "$APP_DIR/$f" ]; then printf '%s\0' "$f" >> "$TMP/existing"; fi
done < "$TMP/deleted"
# The list of classes is made again below, so the backup needs the old one.
[ "$KEEP_PACKAGES" = no ] || printf 'vendor/autoload.php\0vendor/composer\0' >> "$TMP/existing"

# ---- 2. backup ----
if [ -f "$APP_DIR/artisan" ]; then
    say "Backing up code and database to $BACKUP"
    ( umask 077; mkdir -p "$BACKUP"
      cp "$APP_DIR/.env" "$BACKUP/env"
      tar -czf "$BACKUP/code.tar.gz" -C "$APP_DIR" --null -T "$TMP/existing"
      esc() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }
      port="$(env_get DB_PORT "$APP_DIR/.env")"
      printf '[client]\nhost="%s"\nport=%s\nuser="%s"\npassword="%s"\n' \
          "$(esc "$(env_get DB_HOST "$APP_DIR/.env")")" "${port:-3306}" \
          "$(esc "$(env_get DB_USERNAME "$APP_DIR/.env")")" "$(esc "$(env_get DB_PASSWORD "$APP_DIR/.env")")" > "$TMP/my.cnf"
      mysqldump --defaults-extra-file="$TMP/my.cnf" --single-transaction --quick --no-tablespaces "$DB_NAME" | gzip > "$BACKUP/database.sql.gz" )
    say "Database backup: $(du -h "$BACKUP/database.sql.gz" | cut -f1)"
    TOUCHED=yes
    artisan down --retry=60
fi
TOUCHED=yes

# ---- 3. update files ----
say "Updating files"
# Lines cPanel writes itself (PHP version, folder password) must survive a deploy.
cpanel_lines() {
    [ -f "$1" ] || return 0
    awk '/^# php -- BEGIN cPanel/ {k=1}
         k {print}
         /^# php -- END cPanel/ {k=0; next}
         !k && tolower($0) ~ /^[ \t]*(authtype|authname|authuserfile|require[ \t]+valid-user|require[ \t]+ip)/ {print}' "$1"
}
cpanel_lines "$APP_DIR/.htaccess" > "$TMP/htaccess"

mkdir -p "$APP_DIR"/storage/{logs,app/public,framework/{cache/data,sessions,views,testing}} "$APP_DIR/bootstrap/cache" "$APP_DIR/public/uploads"
# tar.umask: cPanel refuses to run group-writable PHP files.
git -c tar.umask=0022 archive HEAD -- . ':(exclude)storage' ':(exclude)public/uploads' ':(exclude)deploy' ':(exclude).cpanel.yml' | tar -x -C "$APP_DIR"
git -c tar.umask=0022 archive HEAD -- public/uploads | tar -x --skip-old-files -C "$APP_DIR"
git -c tar.umask=0022 archive HEAD -- public/uploads/.htaccess | tar -x -C "$APP_DIR"
if [ -s "$TMP/htaccess" ]; then { echo; cat "$TMP/htaccess"; } >> "$APP_DIR/.htaccess"; fi
while IFS= read -r -d '' f; do rm -f "${APP_DIR:?}/${f:?}"; done < "$TMP/deleted"

rm -rf "${APP_DIR:?}/vendor.previous"
if [ "$KEEP_PACKAGES" = yes ]; then
    (cd "$APP_DIR" && "$COMPOSER_BIN" dump-autoload --no-dev --no-scripts --no-interaction --optimize)
else
    [ ! -d "$APP_DIR/vendor" ] || mv "$APP_DIR/vendor" "$APP_DIR/vendor.previous"
    mv "$APP_DIR/vendor.new" "$APP_DIR/vendor"
fi
clear_caches

# ---- 4. database ----
say "Running migrations"
"$PHP_BIN" "$REPO/deploy/migrate.php" "$APP_DIR" "$BRANCH" "$RUN_CORE_MIGRATIONS"
artisan queue:restart || say "WARNING: queue:restart failed"
artisan up

# ---- 5. check ----
# -k: the request goes to our own server, and a new subdomain may not have its certificate yet.
status="$(curl -skL -o "$TMP/page" -m 60 -w '%{http_code}' "$SITE_URL" || true)"
say "$SITE_URL answered $status"
[ "$status" = 200 ] || fail "the site does not load"

echo "$HEAD_COMMIT" > "$STATE"
rm -rf "${APP_DIR:?}/vendor.previous"
if [ -d "$BACKUPS" ]; then
    find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d -name '20*' | sort -r | tail -n +"$((KEEP_BACKUPS + 1))" \
        | while IFS= read -r old; do rm -rf "${old:?}"; done
fi
[ -d "$APP_DIR/public/assets" ] || [ "$APP" = pos ] || say "WARNING: public/assets is missing, the store has no styling. Copy it from the live site."
say "DONE: $TARGET is at $(git rev-parse --short HEAD)"
