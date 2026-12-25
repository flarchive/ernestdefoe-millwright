#!/usr/bin/env bash
#
# The hand-over to Flarum's Extension Manager, on a host the way shared hosting
# is: Apache + PHP-FPM with proc_open/exec disabled, driven only through the web
# API. Each case is a fresh forum, handed over, checked, undone from the
# Extension Manager, and checked to be exactly as it was.
#
#   mw      Flarum 2.0.2 + Millwright              → Update Flarum 2.1 with the hand-over
#   both    + Flarum 2.0's Extension Manager, enabled
#   emoff   + Flarum 2.0's Extension Manager, installed but disabled
#   pin     + Flarum 2.0's Extension Manager, required as exactly 2.0.1
#   21      Flarum 2.1.0 + Millwright              → the hand-over on its own
#   21em    Flarum 2.1.0 + Millwright + EM 2.0.1   → the hand-over on its own
#
# Usage:
#   tests/env-matrix/handover.sh --remote root@host   # pack this checkout, run there
#   options: --only mw,both   --keep
#
# Everything is named mwhov_* on 127.0.0.1:18201-18206 and removed at the end.
# Exit status: 0 when every check passed, 1 otherwise.

set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
P=mwhov
ONLY="mw,both,emoff,pin,21,21em"
KEEP=0
CODE=""
REMOTE=""

while [ $# -gt 0 ]; do
  case "$1" in
    --remote) REMOTE=$2; shift ;;
    --only)   ONLY=$2; shift ;;
    --keep)   KEEP=1 ;;
    --code)   CODE=$2; shift ;;
    -h|--help) sed -n '2,22p' "$0"; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

pack() { COPYFILE_DISABLE=1 tar czf "$1" -C "$ROOT" src bootstrap js/dist resources less extend.php composer.json; }

if [ -n "$REMOTE" ]; then
  T=$(mktemp -d)
  pack "$T/code.tgz"
  cp "$0" "$T/handover.sh"
  ssh "$REMOTE" "rm -rf /tmp/$P-run && mkdir -p /tmp/$P-run" || exit 2
  scp -q "$T/code.tgz" "$T/handover.sh" "$REMOTE:/tmp/$P-run/" || exit 2
  rm -rf "$T"
  args="--only $ONLY"
  [ "$KEEP" = 1 ] && args="$args --keep"
  ssh -t "$REMOTE" "bash /tmp/$P-run/handover.sh --code /tmp/$P-run/code.tgz $args; s=\$?; rm -rf /tmp/$P-run; exit \$s"
  exit $?
fi

command -v docker >/dev/null || { echo "Docker is needed on the machine that runs this." >&2; exit 2; }

WORK=$(mktemp -d /tmp/$P.XXXXXX)
chmod 755 "$WORK"
if [ -z "$CODE" ]; then CODE="$WORK/code.tgz"; pack "$CODE"; fi
PASS_DB=$(head -c 18 /dev/urandom | base64 | tr -dc a-zA-Z0-9)
ADMIN_PASS="${PASS_DB}Aa1!"
RESULTS=()
FAILED=0

teardown() {
  docker ps -aq --filter "name=^${P}_" | xargs -r docker rm -f >/dev/null 2>&1
  docker network ls -q --filter "name=^${P}" | xargs -r docker network rm >/dev/null 2>&1
  rm -rf "$WORK" 2>/dev/null || true
}
docker ps -aq --filter "name=^${P}_" | xargs -r docker rm -f >/dev/null 2>&1
docker network ls -q --filter "name=^${P}" | xargs -r docker network rm >/dev/null 2>&1
[ "$KEEP" = 1 ] || trap teardown EXIT

say()   { printf '\n\033[1m== %s\033[0m\n' "$*"; }
check() { # case, what, ok(0/1), detail
  local mark="PASS"; [ "$3" = 1 ] || { mark="FAIL"; FAILED=1; }
  RESULTS+=("$1|$2|$mark")
  printf '  %-4s %-40s %s\n' "$mark" "$2" "${4:-}"
}

x()  { docker exec -u application "$C" sh -c "cd /app && $1"; }
put() { docker cp "$1" "$C:$2" && docker exec "$C" chown 1000:1000 "$2"; }
code() { curl -s -o /dev/null -m 60 -w '%{http_code}' "$URL$1"; }

need_db() {
  docker network inspect "${P}_net" >/dev/null 2>&1 || docker network create "${P}_net" >/dev/null
  if ! docker ps -q --filter "name=^${P}_db$" | grep -q .; then
    docker run -d --name ${P}_db --network ${P}_net -e MARIADB_ROOT_PASSWORD="$PASS_DB" mariadb:11 >/dev/null
    local i=0; until docker exec ${P}_db mariadb -uroot -p"$PASS_DB" -e 'select 1' >/dev/null 2>&1 || [ $i -gt 60 ]; do sleep 2; i=$((i+1)); done
  fi
  docker exec ${P}_db mariadb -uroot -p"$PASS_DB" -e "CREATE DATABASE IF NOT EXISTS $1; CREATE USER IF NOT EXISTS 'flarum'@'%' IDENTIFIED BY '$PASS_DB'; GRANT ALL ON $1.* TO 'flarum'@'%';"
}

# The forum's state, read from its files and database.
cat > "$WORK/state.php" <<'PHP'
<?php
$l = json_decode(file_get_contents('composer.lock'), true); $v = [];
foreach ($l['packages'] as $p) { $v[$p['name']] = $p['version']; }
$c = include 'config.php'; $d = $c['database'];
$db = new PDO("mysql:host={$d['host']};port={$d['port']};dbname={$d['database']}", $d['username'], $d['password']);
$t = fn ($n) => ($d['prefix'] ?? '').$n;
$setting = fn ($k) => $db->query('select value from '.$t('settings')." where `key` = '$k'")->fetchColumn();
$em = $db->query('select migration from '.$t('migrations')." where extension = 'flarum-extension-manager' order by migration")->fetchAll(PDO::FETCH_COLUMN);
echo json_encode([
    'core' => $v['flarum/core'] ?? '', 'em' => $v['flarum/extension-manager'] ?? '', 'mw' => $v['ernestdefoe/millwright'] ?? '',
    'mwfiles' => is_dir('vendor/ernestdefoe/millwright') ? 'yes' : 'no',
    'enabled' => $setting('extensions_enabled'), 'version' => $setting('version'),
    'emMigrations' => implode(',', $em),
    'coreMigrations' => (string) $db->query('select count(*) from '.$t('migrations').' where extension is null')->fetchColumn(),
    'composerJson' => md5_file('composer.json'),
]);
PHP
# composer.json as a forum has it: Millwright from Packagist, Flarum 2.0's Extension Manager when asked for.
# Throwaway only: Flarum 2.0.x is under PKSA-ydz5-2ygk-wtsv since 2026-12-22, so Composer would refuse to install it.
cat > "$WORK/require.php" <<'PHP'
<?php
$j = json_decode(file_get_contents('composer.json'), true);
$j['require']['flarum/core'] = '^2.0';
$j['require']['ernestdefoe/millwright'] = '*';
if ($argv[1] !== 'none') { $j['require']['flarum/extension-manager'] = $argv[1]; }
$j['config']['audit']['block-insecure'] = false;
file_put_contents('composer.json', json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
PHP
cat > "$WORK/key.php" <<'PHP'
<?php
$c = include 'config.php'; $d = $c['database'];
$db = new PDO("mysql:host={$d['host']};port={$d['port']};dbname={$d['database']}", $d['username'], $d['password']);
$k = bin2hex(random_bytes(20));
$db->prepare('insert into '.$d['prefix'].'api_keys (`key`, user_id, created_at) values (?, 1, now())')->execute([$k]);
echo $k;
PHP
field() { php -r '$j=json_decode($argv[1],true); echo $j[$argv[2]] ?? "";' "$1" "$2"; }
state() { put "$WORK/state.php" /tmp/mwhov-state.php; x "php /tmp/mwhov-state.php"; }

# One case: name, port, skeleton, core, EM requirement (or none), EM enabled (1/0), how (core|alone)
run_case() {
  local name=$1 port=$2 skel=$3 core=$4 em=$5 emon=$6 how=$7
  C=${P}_$name URL=http://127.0.0.1:$port
  local db=flarum_hov_$name
  say "$name: Flarum $core, Extension Manager ${em}$([ "$em" != none ] && [ "$emon" = 0 ] && echo ' (disabled)'), $how"
  need_db "$db"
  mkdir -p "$WORK/$C"; chown 1000:1000 "$WORK/$C"
  docker run -d --name "$C" --network ${P}_net -p 127.0.0.1:$port:80 -v "$WORK/$C:/app" \
    -e WEB_DOCUMENT_ROOT=/app/public -e PHP_MEMORY_LIMIT=-1 webdevops/php-apache:8.4 >/dev/null
  sleep 5
  x "COMPOSER_MEMORY_LIMIT=-1 composer create-project -q --no-interaction --no-install 'flarum/flarum:$skel' ." >/dev/null 2>&1
  # Millwright from Packagist, as forums install it; this tree goes over its files below.
  put "$WORK/require.php" /tmp/mwhov-require.php && x "php /tmp/mwhov-require.php '$em'"
  x "COMPOSER_MEMORY_LIMIT=-1 composer update -q --no-interaction --with flarum/core:$core" >/dev/null 2>&1
  cat > "$WORK/$C/install.yml" <<YML
debug: false
baseUrl: $URL
databaseConfiguration: {driver: mariadb, host: ${P}_db, database: $db, username: flarum, password: "$PASS_DB", prefix: "hov_", port: 3306}
adminUser: {username: admin, password: "$ADMIN_PASS", password_confirmation: "$ADMIN_PASS", email: admin@example.test}
settings: {forum_title: Hand-over matrix}
YML
  chown 1000:1000 "$WORK/$C/install.yml"
  x "php flarum install --file=/app/install.yml >/dev/null 2>&1; rm -f install.yml"
  put "$CODE" /tmp/mwhov-code.tgz
  x "tar xzf /tmp/mwhov-code.tgz -C vendor/ernestdefoe/millwright"
  x "php flarum extension:enable ernestdefoe-millwright >/dev/null"
  [ "$em" != none ] && [ "$emon" = 1 ] && x "php flarum extension:enable flarum-extension-manager >/dev/null"
  x "php flarum assets:publish >/dev/null 2>&1; php flarum cache:clear >/dev/null 2>&1; php flarum millwright:check --force >/dev/null 2>&1; true"
  # Now lock it down, the way a shared host is.
  docker exec "$C" sh -c 'echo "disable_functions=proc_open,exec,shell_exec,system,passthru,popen" > /usr/local/etc/php/conf.d/zz-shared-host.ini; supervisorctl restart php-fpm:php-fpmd >/dev/null'
  sleep 2
  echo '<?php echo function_exists("proc_open") ? "on" : "off";' > "$WORK/$C/public/mwhov-probe.php"; chown 1000:1000 "$WORK/$C/public/mwhov-probe.php"
  check "$name" "proc_open disabled for the web" "$([ "$(curl -s "$URL/mwhov-probe.php")" = off ] && echo 1)"; rm -f "$WORK/$C/public/mwhov-probe.php"

  local key; put "$WORK/key.php" /tmp/mwhov-key.php; key=$(x "php /tmp/mwhov-key.php")
  req() { curl -s -m 900 -X "$1" -H "Authorization: Token $key" -H 'Content-Type: application/json' ${3:+-d "$3"} "$URL/api/$2"; }

  local before after undone body i=0 r st
  before=$(state)
  if [ "$how" = core ]; then body='{"packages":["flarum/core"],"mode":"update","handOver":true}'; else body='{"packages":["flarum/extension-manager","ernestdefoe/millwright"],"mode":"update","handOver":true}'; fi
  req POST millwright/update "$body" >/dev/null
  while [ $i -lt 300 ]; do i=$((i+1)); r=$(req POST millwright/step '{}'); echo "$r" | grep -q '"state":"\(done\|failed\|rolled-back\)"' && break; echo "$r" | grep -q '"idle":true' && break; done
  st=$(echo "$r" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["run"]["state"] ?? "?", " ", substr((string)($j["run"]["error"] ?? ""),0,160);')
  check "$name" "hand-over finished ($i steps)" "$(echo "$st" | grep -q '^done' && echo 1)" "$st"
  after=$(state)
  check "$name" "Extension Manager is 2.1" "$(field "$after" em | grep -q '^v2\.1' && echo 1)" "$(field "$after" em)"
  check "$name" "Millwright removed" "$([ -z "$(field "$after" mw)" ] && [ "$(field "$after" mwfiles)" = no ] && echo 1)"
  check "$name" "EM enabled, Millwright not" "$(field "$after" enabled | grep -q flarum-extension-manager && ! field "$after" enabled | grep -q ernestdefoe-millwright && echo 1)"
  check "$name" "EM 2.1 migrations ran" "$(field "$after" emMigrations | grep -q 2026_10_23_000000 && echo 1)"
  check "$name" "site answers" "$([ "$(code /)" = 200 ] && echo 1)" "home $(code /)"
  # Signed in, the admin page's JS compiled on the new code: EM 2.1's routes, never 2.0's.
  local jar="$WORK/$name.cookies" csrf js
  csrf=$(curl -s -c "$jar" "$URL/" | grep -o '"csrfToken":"[^"]*"' | head -1 | cut -d'"' -f4)
  curl -s -b "$jar" -c "$jar" -o /dev/null -X POST -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "{\"identification\":\"admin\",\"password\":\"$ADMIN_PASS\"}" "$URL/login"
  js=$(curl -s -b "$jar" "$URL/admin" | grep -o '/assets/admin\.js?v=[a-z0-9]*' | head -1)
  js=$(curl -s "$URL$js")
  check "$name" "admin runs EM 2.1's JS" "$(echo "$js" | grep -q 'extension-manager/state' && ! echo "$js" | grep -q 'extension-manager/composer' && echo 1)"
  # Undo, from the Extension Manager; the next requests boot the restored code.
  local u; u=$(req POST extension-manager/rollback '{}' | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["run"]["state"] ?? ("error ".substr(json_encode($j),0,160));')
  check "$name" "undo from the Extension Manager" "$([ "$u" = rolled-back ] && echo 1)" "$u"
  code / >/dev/null; sleep 1; code / >/dev/null
  undone=$(state)
  for k in core em mw enabled composerJson coreMigrations emMigrations version; do
    check "$name" "undo: $k as before" "$([ "$(field "$undone" $k)" = "$(field "$before" $k)" ] && echo 1)" "$([ "$(field "$undone" $k)" = "$(field "$before" $k)" ] || echo "before=$(field "$before" $k | cut -c1-60) now=$(field "$undone" $k | cut -c1-60)")"
  done
  check "$name" "undo: note cleared" "$(x "test ! -e storage/millwright/hand-over.json" && echo 1)"
  check "$name" "undo: site answers" "$([ "$(code /)" = 200 ] && echo 1)"
}

for c in ${ONLY//,/ }; do
  case "$c" in
    mw)    run_case mw    18201 '~2.0.0' 2.0.2 none  1 core ;;
    both)  run_case both  18202 '~2.0.0' 2.0.2 '*'   1 core ;;
    emoff) run_case emoff 18203 '~2.0.0' 2.0.2 '*'   0 core ;;
    pin)   run_case pin   18204 '~2.0.0' 2.0.2 2.0.1 1 core ;;
    21)    run_case 21    18205 '^2.1'   2.1.0 none  1 alone ;;
    21em)  run_case 21em  18206 '^2.1'   2.1.0 2.0.1 1 alone ;;
    *) echo "Unknown case: $c" >&2; FAILED=1 ;;
  esac
done

say "Summary"
for r in "${RESULTS[@]}"; do IFS='|' read -r c w m <<<"$r"; printf '  %-6s %-40s %s\n' "$c" "$w" "$m"; done
echo
if [ "$FAILED" = 0 ]; then echo "All checks passed."; else echo "Some checks FAILED."; fi
exit $FAILED
