#!/bin/bash
set -e
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
echo "Installing PayHub crons from $ROOT/install/crontab.txt"
# ensure log dir
mkdir -p "$ROOT/logs"
# patch absolute paths in crontab to this checkout
sed "s|/home/user/PROJECTS/PAYHUB|$ROOT|g; s|/home/user/PROJECTS/VTU|$(cd "$ROOT/../VTU" 2>/dev/null && pwd)|g" "$ROOT/install/crontab.txt" | crontab -
echo "Crontab installed — verify: crontab -l"
crontab -l | grep -E "settlement|payout|subscription|analytics|health|vtu" || true
# smoke
echo "Running smoke-all (expects test keys in admin vault)..."
php "$ROOT/bin/smoke-all.php" || true
