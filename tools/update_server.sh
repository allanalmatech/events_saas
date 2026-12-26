#!/bin/bash
# Update an installed copy that is kept as releases under one folder:
#   sudo bash tools/update_server.sh [commit or branch]     (default: origin/master)
#
# Layout: repo/ (git clone), releases/<commit>/, storage/ (uploads), current -> releases/<commit>,
# backups/. The site pauses for a few seconds while the database is copied and updated.
# If the update fails, the database and the previous version are put back.
set -euo pipefail
umask 022

ROOT=${ROOT:-/srv/eventsaas}
APP_USER=${APP_USER:-eventsaas}
SERVICE=${SERVICE:-eventsaas-fpm}
DATABASE=${DATABASE:-eventsaas}

[ "$(id -u)" = 0 ] || { echo "Run this with sudo." >&2; exit 1; }
exec 9>"$ROOT/.update.lock"
flock -n 9 || { echo "Another update is running." >&2; exit 1; }

git -C "$ROOT/repo" fetch --quiet --prune origin
commit=$(git -C "$ROOT/repo" rev-parse --verify --quiet "${1:-origin/master}^{commit}") || { echo "Unknown version: $1" >&2; exit 1; }
short=${commit:0:7}
previous=$(readlink -f "$ROOT/current")
release="$ROOT/releases/$short"
[ -f "$previous/includes/config.php" ] || { echo "No settings file in $previous." >&2; exit 1; }
if [ "$previous" = "$release" ]; then
    echo "Version $short is already live."
    exit 0
fi

# Prepare the new release next to the live one
rm -rf "$release.new"
mkdir -p "$release.new"
git -C "$ROOT/repo" archive "$commit" | tar -x --no-same-owner -C "$release.new"
(cd "$release.new" && rm -rf storage tests docker Dockerfile docker-compose.yml .dockerignore setup.php prompt.txt toDo.md)
ln -s "$ROOT/storage" "$release.new/storage"
cp -p "$previous/includes/config.php" "$release.new/includes/config.php"
find "$release.new" -name '*.php' -print0 | xargs -0 -n1 -P2 php -l >/dev/null
rm -rf "$release"
mv "$release.new" "$release"

install -d -m 0700 "$ROOT/backups"
backup="$ROOT/backups/$(date -u +%Y%m%dT%H%M%SZ)-before-$short"
restore_needed=no

log="$backup.log"

# Keep going if the connection drops, as it can on a phone: ignore the hang-up
# and never depend on the screen being there.
trap '' HUP PIPE
say() {
    echo "$*" >> "$log"
    echo "$*" 2>/dev/null || true
}

put_back() {
    trap '' ERR INT TERM
    set +e
    say "The update failed. Putting the previous version back. Details: $log"
    if [ "$restore_needed" = yes ] && ! gunzip -c "$backup.sql.gz" | mariadb 2>> "$log"; then
        say "THE DATABASE WAS NOT PUT BACK. The site stays off. Backup: $backup.sql.gz"
        exit 2
    fi
    ln -sfn "$previous" "$ROOT/current.new" && mv -T "$ROOT/current.new" "$ROOT/current"
    systemctl start "$SERVICE"
    say "Previous version is live again: $(basename "$previous")"
    exit 1
}
trap put_back ERR INT TERM

systemctl stop "$SERVICE"
(
    umask 077
    mariadb-dump --single-transaction --routines --triggers --add-drop-database --databases "$DATABASE" | gzip > "$backup.sql.gz"
    tar -czf "$backup-storage.tar.gz" -C "$ROOT" storage
)
gunzip -c "$backup.sql.gz" | tail -n 1 | grep -q 'Dump completed'
say "Backup: $backup.sql.gz"

restore_needed=yes
(cd "$release" && runuser -u "$APP_USER" -- php tools/migrate.php) >> "$log" 2>&1
ln -sfn "$release" "$ROOT/current.new" && mv -T "$ROOT/current.new" "$ROOT/current"
systemctl start "$SERVICE"
trap - ERR INT TERM
say "Live version: $short (was $(basename "$previous"))"
