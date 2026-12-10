#!/usr/bin/env bash
# One-time setup of a NEW client server, run on that server from the fresh
# clone. Guide: docs/NEW_CLIENT_AR.md (Arabic).
#
#   cd ~ && git clone https://github.com/khaledbouhoun/inventaire-backend.git <client>_inventaire_backend
#   cd <client>_inventaire_backend
#   bash scripts/deploy/setup-client.sh <client> <domain>
#
# Example: bash scripts/deploy/setup-client.sh wiffak wiffak.softel.dz
#
# It asks for the database name, user and password (created beforehand in
# cPanel > MySQL Databases) and for the first administrator's name and
# password. Passwords are read without echo and never printed.
#
# What it does: finds PHP >= 8.3 and composer, composer install --no-dev,
# writes .env (only if there is none yet), APP_KEY, a new APP_API_KEY,
# migrate --force, first administrator, git hygiene for cPanel files,
# caches, and a dedicated SSH key for GitHub Actions. At the end it prints
# what to enter in GitHub (environment <client>) and in the apps' env.json.
#
# Safe to run again: it never overwrites an existing .env, user or key.

set -Eeuo pipefail
umask 077

CLIENT="${1:-}"
DOMAIN="${2:-}"
if [[ ! "$CLIENT" =~ ^[a-z][a-z0-9_-]{1,30}$ || -z "$DOMAIN" ]]; then
  echo "Usage: bash scripts/deploy/setup-client.sh <client> <domain>"
  echo "  <client>: lowercase letters/digits, e.g. wiffak (same name as the GitHub environment)"
  exit 1
fi
DOMAIN="${DOMAIN#https://}"; DOMAIN="${DOMAIN#http://}"; DOMAIN="${DOMAIN%%/*}"

say()  { printf '\n\033[1m== %s\033[0m\n' "$*"; }
fail() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

APP_DIR="$(pwd)"
[[ -f artisan && -f scripts/deploy/deploy.sh ]] || fail "run this from the cloned project folder"
DEPLOY_PATH="${APP_DIR#"$HOME"/}"
[[ "$DEPLOY_PATH" != "$APP_DIR" ]] || fail "the project must be inside your home folder ($HOME)"
case "$APP_DIR" in "$HOME/public_html"|"$HOME/public_html/"*) fail "do not put the project inside public_html";; esac

# ------------------------------------------------------------------ PHP
say "PHP"
PHP_BIN=""
for c in php /opt/alt/php85/usr/bin/php /opt/alt/php84/usr/bin/php /opt/alt/php83/usr/bin/php \
         /opt/cpanel/ea-php85/root/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php; do
  if command -v "$c" >/dev/null 2>&1 && "$c" -r 'exit(version_compare(PHP_VERSION,"8.3.0",">=")?0:1);' 2>/dev/null; then
    PHP_BIN="$(command -v "$c")"; break
  fi
done
[[ -n "$PHP_BIN" ]] || fail "no PHP >= 8.3 found. In cPanel > MultiPHP Manager / Select PHP Version, enable 8.3."
echo "Using $PHP_BIN ($("$PHP_BIN" -r 'echo PHP_VERSION;'))"
for ext in pdo_mysql mbstring gd zip; do
  "$PHP_BIN" -r "exit(extension_loaded('$ext')?0:1);" || echo "WARNING: PHP extension $ext is not loaded (enable it in cPanel > Select PHP Version > Extensions)"
done
PHP_IS_DEFAULT=0
[[ "$PHP_BIN" == "$(command -v php 2>/dev/null || true)" ]] && PHP_IS_DEFAULT=1

# ------------------------------------------------------------- composer
say "Composer"
if [[ -f "$HOME/composer.phar" ]]; then COMPOSER=("$PHP_BIN" "$HOME/composer.phar")
elif command -v composer >/dev/null 2>&1; then COMPOSER=("$PHP_BIN" "$(command -v composer)")
else
  echo "Installing ~/composer.phar"
  (cd "$HOME" && curl -sS https://getcomposer.org/installer | "$PHP_BIN")
  COMPOSER=("$PHP_BIN" "$HOME/composer.phar")
fi
"${COMPOSER[@]}" install --no-dev --optimize-autoloader --no-interaction --no-progress
command -v mysqldump >/dev/null 2>&1 || echo "WARNING: mysqldump not found: automatic deploys need it for backups"

# ------------------------------------------------------------------ .env
say ".env"
API_KEY=""
if [[ -f .env ]]; then
  echo ".env already exists: left as it is."
  API_KEY="$("$PHP_BIN" -r 'require "vendor/autoload.php"; $v=Dotenv\Dotenv::parse(file_get_contents(".env")); echo $v["APP_API_KEY"] ?? "";')"
else
  echo "Database created in cPanel > MySQL Databases (user added with ALL PRIVILEGES)."
  read -r -p "  DB name (e.g. ${USER}_${CLIENT}): " DB_NAME
  read -r -p "  DB user [${DB_NAME}]: " DB_USER; DB_USER="${DB_USER:-$DB_NAME}"
  read -r -s -p "  DB password: " DB_PASS; echo
  [[ -n "$DB_NAME" && -n "$DB_PASS" ]] || fail "DB name and password are required"
  API_KEY="$("$PHP_BIN" -r 'echo bin2hex(random_bytes(32));')"
  CLIENT="$CLIENT" DOMAIN="$DOMAIN" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" API_KEY="$API_KEY" \
  "$PHP_BIN" -r '
    function q($v) {                         // dotenv-safe value
      if ($v !== "" && preg_match("/^[A-Za-z0-9_.:\/@+-]+$/", $v)) return $v;
      if (strpos($v, "\x27") === false) return "\x27".$v."\x27";   // single quotes: literal
      return "\"".addcslashes($v, "\\\"\$")."\"";
    }
    $set = [
      "APP_NAME" => q(ucfirst(getenv("CLIENT"))." Inventaire"),
      "APP_ENV" => "production", "APP_DEBUG" => "false",
      "APP_URL" => "https://".getenv("DOMAIN"), "LOG_LEVEL" => "warning",
      "DB_CONNECTION" => "mysql", "DB_HOST" => "localhost", "DB_PORT" => "3306",
      "DB_DATABASE" => q(getenv("DB_NAME")), "DB_USERNAME" => q(getenv("DB_USER")),
      "DB_PASSWORD" => q(getenv("DB_PASS")),
      "APP_API_KEY" => getenv("API_KEY"), "ALLOW_LEGACY_CLIENTS" => "false",
    ];
    $lines = file(".env.example", FILE_IGNORE_NEW_LINES);
    foreach ($lines as &$l) {
      if (preg_match("/^([A-Z0-9_]+)=/", $l, $m) && array_key_exists($m[1], $set)) {
        $l = $m[1]."=".$set[$m[1]]; unset($set[$m[1]]);
      }
    }
    foreach ($set as $k => $v) $lines[] = "$k=$v";
    file_put_contents(".env", implode("\n", $lines)."\n");
  '
  chmod 600 .env
  "$PHP_BIN" artisan key:generate --force --no-interaction
  echo ".env written."
fi

# -------------------------------------------------------------- database
say "Database"
"$PHP_BIN" artisan config:clear >/dev/null
"$PHP_BIN" artisan migrate --force --no-interaction \
  || fail "migrate failed: check DB_DATABASE / DB_USERNAME / DB_PASSWORD in .env and the user's privileges"

ADMIN_COUNT="$("$PHP_BIN" artisan tinker --execute='echo App\Models\User::count();' 2>/dev/null | tail -n 1)"
if [[ "$ADMIN_COUNT" == "0" ]]; then
  read -r -p "  First administrator name [admin]: " ADMIN_NAME; ADMIN_NAME="${ADMIN_NAME:-admin}"
  while :; do
    read -r -s -p "  Administrator password (8+ characters): " ADMIN_PASS; echo
    [[ ${#ADMIN_PASS} -ge 8 ]] && break; echo "  Too short."
  done
  ADMIN_NAME="$ADMIN_NAME" ADMIN_PASS="$ADMIN_PASS" "$PHP_BIN" artisan tinker --execute='
    $u = new App\Models\User; $u->usr_nom = getenv("ADMIN_NAME"); $u->usr_pas = Hash::make(getenv("ADMIN_PASS")); $u->save();'
  "$PHP_BIN" artisan inventory:set-role "$ADMIN_NAME" admin
else
  echo "Users already exist ($ADMIN_COUNT): no administrator created."
fi

# ------------------------------------------------------- git and cPanel
say "Git"
git config core.fileMode false
grep -qxF 'public/.user.ini' .git/info/exclude 2>/dev/null || printf 'public/.user.ini\npublic/php.ini\n.well-known/\n' >> .git/info/exclude
# cPanel's PHP selector may rewrite public/.htaccess and drop the rule that
# passes "Authorization: Bearer" to PHP: every logged-in request then gets
# 401 token_required. Put the rule back, keeping cPanel's lines.
if ! grep -q 'HTTP_AUTHORIZATION' public/.htaccess; then
  cp public/.htaccess "$HOME/htaccess.before-setup.$(date +%s)"
  if grep -q 'RewriteEngine On' public/.htaccess; then
    sed -i '0,/RewriteEngine On/s//RewriteEngine On\n    RewriteCond %{HTTP:Authorization} .\n    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]/' public/.htaccess
  else
    git show HEAD:public/.htaccess >> public/.htaccess
  fi
  echo "public/.htaccess: Authorization rule restored (cPanel had removed it)."
fi
if ! git diff --quiet -- public/.htaccess; then
  git update-index --skip-worktree public/.htaccess
  echo "public/.htaccess changed by cPanel: kept, and ignored by git."
fi
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
  git status --short --untracked-files=no
  echo "WARNING: files above are modified: automatic deploys will refuse to run until they are clean."
fi

"$PHP_BIN" artisan config:cache >/dev/null
"$PHP_BIN" artisan route:cache >/dev/null

# --------------------------------------------------- GitHub Actions key
say "SSH key for GitHub Actions"
KEY="$HOME/.ssh/gha_${CLIENT}"
mkdir -p "$HOME/.ssh"; chmod 700 "$HOME/.ssh"
[[ -f "$KEY" ]] || ssh-keygen -q -t ed25519 -C "github-actions-${CLIENT}" -f "$KEY" -N ""
touch "$HOME/.ssh/authorized_keys"; chmod 600 "$HOME/.ssh/authorized_keys"
grep -qF "$(cut -d' ' -f2 "$KEY.pub")" "$HOME/.ssh/authorized_keys" || cat "$KEY.pub" >> "$HOME/.ssh/authorized_keys"
echo "Key authorized for this account."

# --------------------------------------------------------------- report
CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "https://$DOMAIN/api/products" || echo 000)"
cat <<EOF

=====================================================================
 Server ready for client: $CLIENT    (https://$DOMAIN/api/products -> HTTP $CODE, expected 401)
=====================================================================

GitHub > inventaire-backend > Settings > Environments > New environment: $CLIENT

 Environment secrets
   SSH_PRIVATE_KEY   the output of:  cat $KEY      (then: rm $KEY)
   SSH_HOST          this server's host name or IP
   SSH_PORT          this server's SSH port
   SSH_USER          $USER
   SSH_KNOWN_HOSTS   on your PC:  ssh-keyscan -p <port> <host>

 Environment variables
   DEPLOY_TARGET     $CLIENT
   DEPLOY_PATH       $DEPLOY_PATH
EOF
[[ "$PHP_IS_DEFAULT" == 1 ]] || echo "   SERVER_PHP_BIN    $PHP_BIN"
cat <<EOF
   HEALTHCHECK_URL   https://$DOMAIN/api/test

 Repository variable DEPLOY_TARGETS: add "$CLIENT" to the list.

Apps (Android + Windows) for this client, env.json:
   API URL      https://$DOMAIN/api
   APP_API_KEY  ${API_KEY:-(see APP_API_KEY in .env)}
EOF
