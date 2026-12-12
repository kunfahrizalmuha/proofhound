#!/usr/bin/env bash
# Deploys the committed code to the Proofhound service on Railway, from a clean export: only files git tracks,
# plus the seed database, so .env, notes and local data never leave this machine.
#
# Needs the Railway CLI logged in to the account that owns the project ("railway whoami" to check).
# Usage, from the repository root:  bash deploy/railway/deploy.sh
set -euo pipefail

PROJECT_ID="523fe667-a80d-4c88-b460-38c68e60e3c9"
SERVICE="proofhound"
ENVIRONMENT="production"
RAILWAY="railway"
command -v railway >/dev/null 2>&1 || RAILWAY="railway.cmd"

root="$(git rev-parse --show-toplevel)"
cd "$root"

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "There are uncommitted changes. Commit them first: the deploy ships the committed files only." >&2
  exit 1
fi
if ! "$RAILWAY" whoami >/dev/null 2>&1; then
  echo "The Railway CLI is not logged in. Run: railway login" >&2
  exit 1
fi

out="$(mktemp -d)/deploy-proofhound"
git checkout-index -a -f --prefix="$out/"
mkdir -p "$out/deploy/railway/seed"
cp deploy/railway/seed/proofhound.sqlite.xz "$out/deploy/railway/seed/"

echo "Deploying $(git log --format='%h %s' -1)"
cd "$out"
"$RAILWAY" up --no-gitignore --service "$SERVICE" --project "$PROJECT_ID" --environment "$ENVIRONMENT" --ci
echo "Done. Check it with: python tests/verify_live.py"
