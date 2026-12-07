#!/usr/bin/env bash
# Deploys one commit of this repository into an existing clone on the server.
#
# Usage (on the server, from anywhere):
#   bash deploy.sh <app_dir> <source_branch> <commit_sha>
#
#   app_dir        the clone that holds artisan and .env, e.g. ~/inventaire_backend
#   source_branch  the remote branch the commit must belong to, e.g. production
#   commit_sha     the exact commit to deploy (GitHub Actions passes $GITHUB_SHA)
#
# Optional environment variables:
#   PHP_BIN        PHP CLI to use (default: php). cPanel example:
#                  /opt/alt/php83/usr/bin/php
#   COMPOSER_BIN   composer.phar to run with PHP_BIN (default: ~/composer.phar,
#                  then a `composer` command on PATH)
#   BACKUP_DIR     where database dumps go (default: ~/backups/<app_dir name>)
#   KEEP_BACKUPS   how many dumps to keep (default: 15)
#
# What it does, in order. It stops at the first error.
#   1. Checks: .env exists, no local edits to tracked files, PHP >= 8.2,
#      composer and mysqldump found, the commit belongs to source_branch.
#   2. php artisan down (phones keep their data offline and retry).
#   3. mysqldump of the database named in .env, gzipped and verified.
#   4. Switches the code to the commit, composer install --no-dev.
#   5. php artisan migrate --force.
#   6. Rebuilds config, route and view caches. php artisan up.
#
# It never writes, copies over or deletes .env. It reads the DB_* values from it.
#
# If a step before the migration fails, the previous commit and its vendor/
# are restored and the site comes back up. If the migration or a later step
# fails, the site STAYS in maintenance mode on purpose: read the log, fix,
# and either deploy again or restore the backup printed below.

set -Eeuo pipefail
umask 077

APP_DIR="${1:?app_dir missing}"
SOURCE_BRANCH="${2:?source_branch missing}"
TARGET_SHA="${3:?commit_sha missing}"

PHP_BIN="${PHP_BIN:-php}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/$(basename "$1")}"
KEEP_BACKUPS="${KEEP_BACKUPS:-15}"
LOCAL_BRANCH="deploy"

log()  { printf '\n[deploy %s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
fail() { printf '\n[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

case "$APP_DIR" in "~/"*) APP_DIR="$HOME/${APP_DIR#\~/}";; esac
case "$APP_DIR" in /*) ;; *) APP_DIR="$HOME/$APP_DIR";; esac
[[ "$TARGET_SHA" =~ ^[0-9a-f]{7,40}$ ]] || fail "commit_sha is not a commit id: $TARGET_SHA"

# ---------------------------------------------------------------- 1. checks
log "Preflight in $APP_DIR"
cd "$APP_DIR" || fail "app_dir not found: $APP_DIR"
[[ -f artisan ]] || fail "no artisan in $APP_DIR"
[[ -f .env ]] || fail ".env missing in $APP_DIR. Create it by hand once; this script never writes it."
git rev-parse --git-dir >/dev/null 2>&1 || fail "$APP_DIR is not a git clone"

# Only one deploy at a time.
LOCK_DIR="$APP_DIR/storage/framework/deploy.lock"
mkdir "$LOCK_DIR" 2>/dev/null || fail "another deploy is running (or a crashed one left $LOCK_DIR; delete it if no deploy runs)"

if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
  git status --short --untracked-files=no >&2
  rmdir "$LOCK_DIR"
  fail "tracked files were edited on the server. Save them (git diff > ~/server-edits.patch), then git checkout -- . and deploy again."
fi

"$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' \
  || { rmdir "$LOCK_DIR"; fail "$PHP_BIN is $("$PHP_BIN" -r 'echo PHP_VERSION;'), composer.lock needs >= 8.2. Set PHP_BIN (repository variable SERVER_PHP_BIN)."; }

# Composer runs with PHP_BIN, so it sees the same PHP version as artisan.
if [[ -n "${COMPOSER_BIN:-}" ]]; then
  case "$COMPOSER_BIN" in "~/"*) COMPOSER_BIN="$HOME/${COMPOSER_BIN#\~/}";; esac
  [[ -f "$COMPOSER_BIN" ]] || { rmdir "$LOCK_DIR"; fail "COMPOSER_BIN not found: $COMPOSER_BIN"; }
  COMPOSER=("$PHP_BIN" "$COMPOSER_BIN")
elif [[ -f "$HOME/composer.phar" ]]; then COMPOSER=("$PHP_BIN" "$HOME/composer.phar")
elif command -v composer >/dev/null 2>&1; then COMPOSER=("$(command -v composer)")
else rmdir "$LOCK_DIR"; fail "composer not found. Install it: cd ~ && curl -sS https://getcomposer.org/installer | $PHP_BIN  (creates ~/composer.phar)"
fi
command -v mysqldump >/dev/null 2>&1 || { rmdir "$LOCK_DIR"; fail "mysqldump not found on the server"; }

log "Fetching origin/$SOURCE_BRANCH"
git fetch --quiet origin "+refs/heads/$SOURCE_BRANCH:refs/remotes/origin/$SOURCE_BRANCH" \
  || { rmdir "$LOCK_DIR"; fail "git fetch failed (deploy key?)"; }
git cat-file -e "$TARGET_SHA^{commit}" 2>/dev/null \
  || { rmdir "$LOCK_DIR"; fail "commit $TARGET_SHA not found after fetch"; }
git merge-base --is-ancestor "$TARGET_SHA" "origin/$SOURCE_BRANCH" \
  || { rmdir "$LOCK_DIR"; fail "commit $TARGET_SHA is not on origin/$SOURCE_BRANCH"; }

PREV_SHA="$(git rev-parse HEAD)"
if [[ "$PREV_SHA" == "$(git rev-parse "$TARGET_SHA")" ]]; then
  log "Already on $TARGET_SHA. Deploying it again (backup, migrate, caches)."
fi

# Read DB settings from .env without changing it, with Laravel's own parser.
[[ -f vendor/autoload.php ]] || { rmdir "$LOCK_DIR"; fail "vendor/ missing: run composer install once by hand (first-time setup)"; }
env_value() {
  "$PHP_BIN" -r 'require "vendor/autoload.php"; $v = Dotenv\Dotenv::parse(file_get_contents(".env")); echo $v[$argv[1]] ?? "";' "$1"
}
DB_CONNECTION="$(env_value DB_CONNECTION)"
DB_HOST="$(env_value DB_HOST)"; DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_value DB_PORT)"; DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="$(env_value DB_DATABASE)"
DB_USERNAME="$(env_value DB_USERNAME)"
DB_PASSWORD="$(env_value DB_PASSWORD)"
[[ "${DB_CONNECTION:-mysql}" == "mysql" ]] || { rmdir "$LOCK_DIR"; fail "DB_CONNECTION is $DB_CONNECTION; this script backs up MySQL only"; }
[[ -n "$DB_DATABASE" && -n "$DB_USERNAME" ]] || { rmdir "$LOCK_DIR"; fail "DB_DATABASE or DB_USERNAME empty in .env"; }

mkdir -p "$BACKUP_DIR"
MYCNF="$(mktemp "$BACKUP_DIR/.my.cnf.XXXXXX")"
PW_ESC="${DB_PASSWORD//\\/\\\\}"
PW_ESC="${PW_ESC//\"/\\\"}"
printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\nport=%s\n' \
  "$DB_USERNAME" "$PW_ESC" "$DB_HOST" "$DB_PORT" > "$MYCNF"

# ------------------------------------------------------------- failure handling
STAGE="preflight"
WENT_DOWN=0
BACKUP_FILE=""
cleanup() { rm -f "$MYCNF"; rmdir "$LOCK_DIR" 2>/dev/null || true; }
on_error() {
  local code=$?
  trap - ERR
  set +e
  printf '\n[deploy] FAILED during stage: %s (exit %s)\n' "$STAGE" "$code" >&2
  case "$STAGE" in
    preflight|backup|code)
      if [[ "$STAGE" == backup && -n "$BACKUP_FILE" ]]; then rm -f "$BACKUP_FILE"; fi
      if [[ "$(git rev-parse HEAD)" != "$PREV_SHA" ]]; then
        echo "[deploy] Restoring previous code $PREV_SHA" >&2
        git checkout --quiet -B "$LOCAL_BRANCH" "$PREV_SHA"
        "${COMPOSER[@]}" install --no-dev --optimize-autoloader --no-interaction --no-progress >&2
      fi
      if [[ "$WENT_DOWN" == 1 ]]; then "$PHP_BIN" artisan up >&2; fi
      echo "[deploy] Nothing in the database was changed. The site runs $PREV_SHA." >&2
      ;;
    *)
      echo "[deploy] The site is LEFT IN MAINTENANCE MODE on purpose." >&2
      echo "[deploy] Code now: $(git rev-parse HEAD). Previous code: $PREV_SHA" >&2
      echo "[deploy] Database backup taken before the migration: ${BACKUP_FILE:-none}" >&2
      echo "[deploy] Read storage/logs/laravel.log, fix, then deploy again." >&2
      echo "[deploy] To bring it back without a fix: php artisan up" >&2
      ;;
  esac
  cleanup
  exit "$code"
}
trap on_error ERR
trap cleanup EXIT

# ------------------------------------------------------------- 2. maintenance
log "Maintenance mode on"
"$PHP_BIN" artisan down --retry=60
WENT_DOWN=1

# ------------------------------------------------------------------ 3. backup
STAGE="backup"
STAMP="$(date +%F_%H%M%S)"
BACKUP_FILE="$BACKUP_DIR/${DB_DATABASE}_${STAMP}_${PREV_SHA:0:7}.sql.gz"
log "Backing up $DB_DATABASE to $BACKUP_FILE"
mysqldump --defaults-extra-file="$MYCNF" --single-transaction --routines --triggers \
  --no-tablespaces --default-character-set=utf8mb4 "$DB_DATABASE" | gzip -c > "$BACKUP_FILE"
gzip -t "$BACKUP_FILE"
zcat "$BACKUP_FILE" | tail -n 1 | grep -q 'Dump completed' || { echo "dump is incomplete" >&2; false; }
log "Backup OK ($(du -h "$BACKUP_FILE" | cut -f1))"
# Keep the newest $KEEP_BACKUPS dumps.
ls -1t "$BACKUP_DIR"/*.sql.gz 2>/dev/null | tail -n +"$((KEEP_BACKUPS + 1))" | xargs -r rm -f

# -------------------------------------------------------------------- 4. code
STAGE="code"
log "Switching code $PREV_SHA -> $TARGET_SHA"
git checkout --quiet -B "$LOCAL_BRANCH" "$TARGET_SHA"
log "composer install --no-dev"
"${COMPOSER[@]}" install --no-dev --optimize-autoloader --no-interaction --no-progress
"$PHP_BIN" artisan optimize:clear

# ---------------------------------------------------------------- 5. migrate
STAGE="migrate"
log "Migrating"
"$PHP_BIN" artisan migrate --force

# ---------------------------------------------------------- 6. caches and up
STAGE="caches"
log "Caching config, routes, views"
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache

STAGE="up"
"$PHP_BIN" artisan up
WENT_DOWN=0
log "Deployed $(git rev-parse --short HEAD) ($(git log -1 --format=%s))"
log "Backup kept at $BACKUP_FILE"
