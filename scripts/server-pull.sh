#!/bin/bash
# Runs on the NEOSERV account from cron every 5 min. Pulls the tested build from the `deploy`
# branch (built by GitHub Actions only after validate + audit + E2E pass) and syncs it into the web root.
set -euo pipefail
REPO_URL="${PAWVIO_REPO_URL:-git@github.com:tilen-pixel/pawvio.git}"
SRC="$HOME/pawvio-deploy"
DOCROOT="$HOME/pawvio.pixel-aura.si"
export GIT_SSH_COMMAND="ssh -i $HOME/.ssh/pawvio_deploy -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"

if [ ! -d "$SRC/.git" ]; then
  git clone -q --depth 1 -b deploy "$REPO_URL" "$SRC"
fi
cd "$SRC"
git fetch -q --depth 1 origin deploy
NEW=$(git rev-parse origin/deploy)
OLD=$(cat "$HOME/.pawvio-deployed" 2>/dev/null || true)
[ "$NEW" = "$OLD" ] && exit 0
git reset -q --hard origin/deploy
if command -v rsync >/dev/null; then
  rsync -a --delete --exclude .git --exclude .well-known --exclude cgi-bin ./ "$DOCROOT/"
else
  cp -a ./. "$DOCROOT/" && rm -rf "$DOCROOT/.git"
fi
echo "$NEW" > "$HOME/.pawvio-deployed"
echo "$(date -u +%FT%TZ) deployed $(cat .deployed-from 2>/dev/null || echo "$NEW")"
