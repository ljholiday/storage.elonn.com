#!/usr/bin/env bash
set -euo pipefail
script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
domains=$(cd "$script_dir/../../.." && pwd)
manifest=$(realpath "${1:?Specify the reviewed private manifest}")
backup_root=$(realpath "${2:?Specify the private backup directory}")
run=$(mktemp -d "$backup_root/development-apply.XXXXXXXX")
chmod 700 "$run"
services=(api messages paint world storage demo)
resume=1
cleanup() {
    status=$?
    if [[ "$resume" == 1 ]]; then
        for svc in "${services[@]}"; do
            public="$domains/$svc.elonn.local/public"
            if [[ -f "$run/htaccess-$svc" ]]; then
                cp -p "$run/htaccess-$svc" "$public/.resource-resume-htaccess"
                mv -f "$public/.resource-resume-htaccess" "$public/.htaccess"
                if [[ -f "$public/.resource-migration-pause" ]]; then unlink "$public/.resource-migration-pause"; fi
            fi
        done
    else
        printf 'Writes remain paused. Recovery files are in %s\n' "$run" >&2
    fi
    return "$status"
}
trap cleanup EXIT
printf 'Development backup and recovery directory %s\n' "$run"
for svc in "${services[@]}"; do
    public="$domains/$svc.elonn.local/public"
    test ! -e "$public/.resource-migration-pause"
    cp -p "$public/.htaccess" "$run/htaccess-$svc"
    printf 'RewriteEngine On\nRewriteRule ^ - [R=503,L]\n' > "$public/.resource-pause-htaccess"
    chmod --reference="$public/.htaccess" "$public/.resource-pause-htaccess"
    touch "$public/.resource-migration-pause"
    mv -f "$public/.resource-pause-htaccess" "$public/.htaccess"
done
for svc in "${services[@]}"; do
    status=$(curl -ksS --max-time 4 -o /dev/null -w '%{http_code}' "https://$svc.elonn.local/health")
    [[ "$status" == 503 ]]
done
printf 'All six development Services report maintenance status.\n'
ELONN_MIGRATION_CHECKOUTS="$domains" ELONN_BACKUP_DIRECTORY="$run" python3 - <<'PY'
import gzip, hashlib, json, os, pathlib, shutil, subprocess
os.umask(0o077)
base = pathlib.Path(os.environ['ELONN_MIGRATION_CHECKOUTS'])
backup = pathlib.Path(os.environ['ELONN_BACKUP_DIRECTORY'])
for svc in ('api', 'messages', 'paint', 'world', 'storage'):
    checkout = base / (svc + '.elonn.local')
    config = json.loads(subprocess.check_output(['php', '-r', r'define("BASE_PATH", getcwd()); require "vendor/autoload.php"; Dotenv\Dotenv::createImmutable(BASE_PATH)->safeLoad(); $c = require "config/config.php"; echo json_encode(["database"=>$c["database"],"path"=>$c["storage"]["resource_path"]??null]);'], cwd=checkout))
    db = config['database']
    if db['host'] not in ('localhost','127.0.0.1','::1') or not db['name'].startswith('elonn_'):
        raise RuntimeError('Expected development database for ' + svc)
    env = dict(os.environ, MYSQL_PWD=db['password'])
    args = ['--host='+db['host'], '--port='+str(db['port']), '--user='+db['username']]
    with (backup / (svc + '.sql.gz')).open('wb') as dest, subprocess.Popen(['mariadb-dump', *args, '--single-transaction', '--quick', '--skip-lock-tables', db['name']], env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as proc:
        with gzip.GzipFile(fileobj=dest, mode='wb') as payload:
            shutil.copyfileobj(proc.stdout, payload)
        if proc.wait(): raise RuntimeError('Dump failure for ' + svc)
    if svc == 'storage': storage = pathlib.Path(config['path'])
with (backup/'resources.tar.gz').open('wb') as output:
    subprocess.run(['tar', '-czf', '-', '-C', str(storage.parent), storage.name], stdout=output, check=True)
shutil.copyfile(base / 'demo.elonn.local/storage/narration-audio-ledger.json', backup/'demo-ledger.json')
with (backup/'SHA256SUMS').open('w') as verification:
    for name in ['api.sql.gz','messages.sql.gz','paint.sql.gz','world.sql.gz','storage.sql.gz','resources.tar.gz','demo-ledger.json']:
        with (backup/name).open('rb') as content:
            print(hashlib.file_digest(content,'sha256').hexdigest(), ' '+name, file=verification)
PY
bash "$script_dir/rehearse-backup.sh" "$run" "$manifest"
umask 0002
runner="$script_dir/migrate.php"
resume=0
if php "$runner" apply-development "$manifest" && php "$runner" apply-development "$manifest" && php "$runner" verify-development "$manifest"; then
    resume=1
else
    printf 'Development migration failed. Attempting guarded rollback.\n' >&2
    if php "$runner" rollback-development "$manifest"; then resume=1; fi
    exit 1
fi
