#!/usr/bin/env bash
set -euo pipefail
umask 077
script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
backup=${1:?Specify the verified backup directory}
manifest=${2:?Specify the private manifest file}
cd "$backup"
sha256sum -c SHA256SUMS
restore_dir=$(mktemp -d)
mariadb-install-db --no-defaults --datadir="$restore_dir/db" --auth-root-authentication-method=normal >"$restore_dir/install.log" 2>&1
/usr/sbin/mariadbd --no-defaults --datadir="$restore_dir/db" --socket="$restore_dir/db.sock" --skip-networking --pid-file="$restore_dir/server.pid" --log-error="$restore_dir/server.log" &
restore_pid=$!
trap 'kill "$restore_pid" 2>/dev/null || true; wait "$restore_pid" 2>/dev/null || true; python3 -c "import shutil,sys; shutil.rmtree(sys.argv[1])" "$restore_dir"' EXIT
for attempt in $(seq 1 50); do
    if mariadb-admin --no-defaults --socket="$restore_dir/db.sock" -uroot ping >/dev/null 2>&1; then break; fi
    sleep 0.2
done
for svc in api messages paint world storage; do
    mariadb --no-defaults --socket="$restore_dir/db.sock" -uroot -e "CREATE DATABASE rehearsal_$svc"
    gzip -dc "$svc.sql.gz" | mariadb --no-defaults --socket="$restore_dir/db.sock" -uroot "rehearsal_$svc"
done
tar -xzf resources.tar.gz -C "$restore_dir"
cp demo-ledger.json "$restore_dir/demo-ledger.json"
php "$script_dir/migrate.php" rehearse "$manifest" "$restore_dir"
