#!/usr/bin/env bash
# Fallback deploy when GitHub Actions cannot reach the server over SSH.
# GitHub Actions pushes each tested commit of `production` to the branch
# `production-verified` (DEPLOY_MODE=pull). This script, run by cron on the
# server, deploys that commit when it changes.
#
# cPanel > Cron Jobs, every 5 minutes:
#   */5 * * * * PHP_BIN=/opt/alt/php83/usr/bin/php bash $HOME/inventaire_backend/scripts/deploy/cron-pull.sh $HOME/inventaire_backend >> $HOME/.deploy/cron.log 2>&1
#
# A commit whose deploy failed is not retried; push a new commit, or delete
# ~/.deploy/failed_sha to retry it.

set -Eeuo pipefail
umask 077

APP_DIR="${1:-$HOME/inventaire_backend}"
BRANCH="production-verified"
STATE_DIR="$HOME/.deploy"
mkdir -p "$STATE_DIR"

cd "$APP_DIR"
git fetch --quiet origin "+refs/heads/$BRANCH:refs/remotes/origin/$BRANCH" 2>/dev/null || exit 0
TARGET="$(git rev-parse "origin/$BRANCH")"
[[ "$TARGET" == "$(git rev-parse HEAD)" ]] && exit 0
[[ -f "$STATE_DIR/failed_sha" && "$(cat "$STATE_DIR/failed_sha")" == "$TARGET" ]] && exit 0

echo "=== $(date '+%F %T') deploying $TARGET"
# Run the deploy script of the commit being deployed, like the SSH mode does.
git show "$TARGET:scripts/deploy/deploy.sh" > "$STATE_DIR/deploy.sh"
if bash "$STATE_DIR/deploy.sh" "$APP_DIR" "$BRANCH" "$TARGET" < /dev/null; then
  rm -f "$STATE_DIR/failed_sha"
else
  echo "$TARGET" > "$STATE_DIR/failed_sha"
  echo "=== deploy of $TARGET FAILED; not retried automatically"
  exit 1
fi
