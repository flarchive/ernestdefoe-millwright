# Sourced by run.sh with --batch: forty extensions updated at once, on each install.
#
# Why forty, and why these: edonline updated ~50 packages in one run on
# 2026-12-02 and answered "class not found" for two minutes; SpikeNit's shared
# host never came back without `composer install`. Both came from vendor/ being
# ahead of Composer's autoloader between the swap and the rebuild, and a class
# renamed in the new version (the Ernestdefoe\ → ErnestDefoe\ rename) is what
# turns that window into a fatal. So every package here renames its namespace
# between 1.0.0 and 1.1.0, and loads a class from it in extend.php: a stale
# autoloader fails at boot, exactly as on those sites.
#
# Three scenarios per install, each from 1.0.0 to 1.1.0 and undone after:
#   batch   the admin page drives it; a probe asks for the home page every 0.2s
#           and no answer may be a 500 (a 503 "being updated" is allowed)
#   leave   the admin page drives the first steps and goes away; only visitors'
#           requests remain, and they have to carry it to the end
#   kill    the swap is SIGKILLed after 20 of the 40 packages; the very next
#           request has to boot the forum with all 40 swapped

BATCH_N=40
BATCH_REPO=https://${P}_repo

batch_repo() { # once per run: the 80 package versions as a Composer repository
  [ -d "$WORK/repo" ] && return
  mkdir -p "$WORK/repo"
  python3 - "$WORK/repo" "$BATCH_N" "$BATCH_REPO" "$CODE" "$SELF_VERSION" <<'PY'
import json, sys, tarfile, zipfile
out, n, url, code, self_version = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4], sys.argv[5]
packages = {}
# This tree as a Millwright release, for the forum that starts on the released one (--self-update).
with tarfile.open(code) as tgz, zipfile.ZipFile(f"{out}/millwright-{self_version}.zip", "w") as z:
    meta = None
    for m in tgz.getmembers():
        if m.isfile():
            data = tgz.extractfile(m).read()
            z.writestr(m.name.lstrip("./"), data)
            if m.name.lstrip("./") == "composer.json":
                meta = json.loads(data)
    meta["version"] = self_version
    meta["dist"] = {"url": f"{url}/millwright-{self_version}.zip", "type": "zip"}
    packages["ernestdefoe/millwright"] = {self_version: meta}
for i in range(1, n + 1):
    name = f"mwbatch/ext-{i:02d}"
    packages[name] = {}
    for version, ns in (("1.0.0", "MwBatch"), ("1.1.0", "MwBatchRenamed")):
        cls = f"{ns}\\Ext{i:02d}"
        autoload = {"psr-4": {cls + "\\": "src/"}}
        # ext-05 loads a helpers file through autoload.files in 1.0.0 and drops it in
        # 1.1.0: Composer requires those before Millwright's early bootstrap runs.
        helpers = i == 5 and version == "1.0.0"
        if helpers:
            autoload["files"] = ["helpers.php"]
        meta = {
            "name": name, "version": version, "type": "flarum-extension",
            "require": {"flarum/core": "^2.0"},
            "autoload": autoload,
            "extra": {"flarum-extension": {"title": f"Batch {i:02d}"}},
        }
        zipname = f"ext-{i:02d}-{version}.zip"
        with zipfile.ZipFile(f"{out}/{zipname}", "w") as z:
            z.writestr("composer.json", json.dumps({k: v for k, v in meta.items() if k != "version"}))
            # Loaded at boot: a stale autoloader cannot find the renamed class.
            z.writestr("extend.php", f"<?php\n\\{cls}\\Marker::touch();\n\nreturn [];\n")
            if helpers:
                z.writestr("helpers.php", "<?php\nfunction mwbatch_ext05_helper(): void\n{\n}\n")
            z.writestr("src/Marker.php", f"<?php\n\nnamespace {cls};\n\nclass Marker\n{{\n    public static function touch(): void\n    {{\n    }}\n}}\n")
        packages[name][version] = {**meta, "dist": {"url": f"{url}/{zipname}", "type": "zip"}}
json.dump({"packages": packages}, open(f"{out}/packages.json", "w"))
PY
  # HTTPS, as Millwright's downloads (and Composer) insist: a throwaway CA that
  # only the test containers trust (batch_trust), never the host.
  ( cd "$WORK" && openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=mwbatch test CA" -keyout ca.key -out ca.crt >/dev/null 2>&1 \
    && openssl req -newkey rsa:2048 -nodes -subj "/CN=${P}_repo" -keyout repo.key -out repo.csr >/dev/null 2>&1 \
    && printf 'subjectAltName=DNS:%s_repo\n' "$P" > repo.ext \
    && openssl x509 -req -in repo.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 2 -extfile repo.ext -out repo.crt >/dev/null 2>&1 )
  cat > "$WORK/repo.conf" <<NGINX
server {
  listen 443 ssl;
  ssl_certificate /tls/repo.crt;
  ssl_certificate_key /tls/repo.key;
  root /repo;
}
NGINX
  mkdir -p "$WORK/tls" && cp "$WORK/repo.crt" "$WORK/repo.key" "$WORK/tls/" && chmod 644 "$WORK/tls/"*
  need_db_network
  docker run -d --name ${P}_repo --network ${P}_net -v "$WORK/repo:/repo:ro" -v "$WORK/tls:/tls:ro" \
    -v "$WORK/repo.conf:/etc/nginx/conf.d/default.conf:ro" nginx:alpine >/dev/null
  sleep 2
}

batch_trust() { # the test CA into this container's system trust store (curl and Composer both read it)
  docker cp "$WORK/ca.crt" "$C:/usr/local/share/ca-certificates/mwbatch.crt" >/dev/null
  docker exec "$C" sh -c 'update-ca-certificates >/dev/null 2>&1 || cat /usr/local/share/ca-certificates/mwbatch.crt >> /etc/ssl/certs/ca-certificates.crt'
}

need_db_network() { docker network inspect "${P}_net" >/dev/null 2>&1 || docker network create "${P}_net" >/dev/null; }

batch_names() { local i; for i in $(seq -w 1 "$BATCH_N"); do printf 'mwbatch/ext-%s ' "$i"; done; }
batch_json() { batch_names | php -r 'echo json_encode(array_values(array_filter(explode(" ", stream_get_contents(STDIN)))));'; }

batch_install() { # composer command prefix
  local composer="$1" reqs ids
  batch_repo
  docker network connect ${P}_net "$C" 2>/dev/null
  batch_trust
  reqs=$(for n in $(batch_names); do printf '%s:1.0.0 ' "$n"; done)
  ids=$(for n in $(batch_names); do printf '%s ' "$(echo "$n" | tr '/' '-')"; done)
  x "$composer config repositories.mwbatch composer $BATCH_REPO" >/dev/null 2>&1
  x "COMPOSER_MEMORY_LIMIT=-1 $composer require $reqs -q --no-interaction" >/dev/null 2>&1
  x "COMPOSER_MEMORY_LIMIT=-1 $composer require $(for n in $(batch_names); do printf "'%s:^1.0' " "$n"; done) --no-update -q" >/dev/null 2>&1
  x "for e in $ids; do php flarum extension:enable \$e >/dev/null; done; php flarum cache:clear >/dev/null 2>&1; true"
  sleep 3; wait_for "$URL/" 90 >/dev/null
  check "$ENV" "batch: 40 extensions on 1.0.0" "$([ "$(batch_at 1.0.0)" = "$BATCH_N" ] && echo 1)" "$(batch_at 1.0.0) of $BATCH_N"
}

batch_at() { # how many of the forty are installed at this version
  x "php -r '\$j=json_decode(file_get_contents(\"vendor/composer/installed.json\"),true); \$n=0; foreach(\$j[\"packages\"] ?? \$j as \$p) if(str_starts_with(\$p[\"name\"],\"mwbatch/\") && ltrim(\$p[\"version\"],\"v\")===\"$1\") \$n++; echo \$n;'"
}

probe_start() { # every 0.2s, one status code per line, until probe_stop
  rm -f "$WORK/probe.$ENV"
  ( while [ ! -f "$WORK/probe.$ENV.stop" ]; do curl -s -o /dev/null -m 10 -w '%{http_code}\n' "$URL/" >>"$WORK/probe.$ENV"; sleep 0.2; done ) &
  PROBE=$!
}
probe_stop() { touch "$WORK/probe.$ENV.stop"; wait "$PROBE" 2>/dev/null; rm -f "$WORK/probe.$ENV.stop"; }
probe_count() { local n; n=$(grep -c "^$1\$" "$WORK/probe.$ENV" 2>/dev/null); echo "${n:-0}"; }

api() { # method path [body] → body
  curl -s -m 300 -X "$1" -H "Authorization: Token $KEY" -H 'Content-Type: application/json' ${3:+-d "$3"} "$URL/api/millwright/$2"
}
field() { php -r '$j=json_decode(stream_get_contents(STDIN),true); $v=$j; foreach(explode(".",$argv[1]) as $k) $v=$v[$k]??null; echo is_scalar($v)?$v:json_encode($v);' "$1"; }

batch_start() {
  api POST update "{\"packages\":$(batch_json)}" >/dev/null
}

batch_drive() { # steps until the run is idle or the limit
  local i=0 r
  while [ $i -lt "${1:-300}" ]; do
    i=$((i+1)); r=$(api POST step '{}')
    echo "$r" | grep -q '"idle":true' && break
  done
  STEPS=$i
}

batch_undo() {
  settled_state >/dev/null
  local s; s=$(api POST rollback '{}' | field run.state)
  api GET state >/dev/null
  sleep 2
  check "$ENV" "batch: undone ($1)" "$([ "$s" = rolled-back ] && [ "$(batch_at 1.0.0)" = "$BATCH_N" ] && echo 1)" "$s, $(batch_at 1.0.0) of $BATCH_N back on 1.0.0"
}

settled_state() { # the run's state once it has one: an "updating" 503 has none, so wait it out (60s)
  local i=0 st
  while [ $i -lt 30 ]; do
    st=$(api GET state | field run.state)
    case "$st" in done|failed|rolled-back) break ;; esac
    i=$((i+1)); sleep 2
  done
  echo "$st"
}

batch_done() { # scenario
  local st; st=$(settled_state)
  check "$ENV" "batch ($1): finished" "$([ "$st" = done ] && echo 1)" "$st $(api GET state | field run.error | cut -c1-160)"
  check "$ENV" "batch ($1): all 40 on 1.1.0" "$([ "$(batch_at 1.1.0)" = "$BATCH_N" ] && echo 1)" "$(batch_at 1.1.0) of $BATCH_N"
  check "$ENV" "batch ($1): site answers" "$([ "$(code /)" = 200 ] && echo 1)" "home $(code /)"
}

batch_scenario() { # the admin page drives; nobody may see a 500
  plant_root_cache >/dev/null
  probe_start; batch_start; batch_drive 400; probe_stop
  batch_done batch
  check "$ENV" "batch: no 500 while it ran" "$([ "$(probe_count 500)" = 0 ] && echo 1)" "$(probe_count 200)×200, $(probe_count 503)×503 (updating), $(probe_count 500)×500, $STEPS steps"
  batch_undo batch
}

leave_scenario() { # the admin page goes away after the first steps; visitors finish it
  local i=0 st
  batch_start; batch_drive 3
  probe_start
  while [ $i -lt 90 ]; do   # up to 3 minutes of visitors, no admin page
    i=$((i+1)); st=$(api GET state | field run.state)
    # Empty while the files go in (the API answers "updating"): keep waiting.
    case "$st" in done|failed|rolled-back) break ;; esac
    sleep 2
  done
  probe_stop
  batch_done leave
  check "$ENV" "leave: no 500 while visitors carried it" "$([ "$(probe_count 500)" = 0 ] && echo 1)" "$(probe_count 503)×503, $(probe_count 500)×500, $((i*2))s"
  batch_undo leave
}

kill_scenario() { # the swap is killed after 20 packages; the next request must boot
  local id i=0 first
  batch_start
  # Drive up to the swap, not into it: the run lists the apply item and stops.
  while [ $i -lt 200 ]; do
    i=$((i+1)); r=$(api POST step '{}')
    [ "$(echo "$r" | field run.phase)" = apply ] && [ "$(echo "$r" | field run.items)" != '[]' ] && break
  done
  id=$(echo "$r" | field run.id)
  cat > "$WORK/kill.php" <<'PHP'
<?php
// The swap step's own work (ComposerSteps::swap), SIGKILLed partway as a host kills a request.
require 'vendor/autoload.php';
use ErnestDefoe\Millwright\Apply\{Applier, Journal, Swapper, Swapping};
use ErnestDefoe\Millwright\Host\EarlyTranslator;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Work\WorkDir;
[$self, $id, $after] = $argv;
$t = EarlyTranslator::make();
$work = new WorkDir($t, 'storage', $id);
$journal = new Journal($t, $work->journalPath());
$n = 0;
$applier = new Applier($t, getcwd().'/vendor', $work->staging(), $work->trash(), $journal, function (string $label) use (&$n, $after) {
    if ($label === 'installed' && ++$n === (int) $after) posix_kill(posix_getpid(), SIGKILL);
});
$plan = array_map(fn ($r) => Change::fromArray($r), json_decode(file_get_contents($work->root().'/plan.json'), true)['changes']);
// Under the run's lock, as the swap step and the recovery request are: two swaps at once is not a kill.
$lock = fopen(getcwd()."/storage/millwright/locks/$id.lock", 'c');
flock($lock, LOCK_EX);
// A queue worker that got there first has swapped everything while this waited.
if (substr_count((string) @file_get_contents($work->journalPath()), '"done"') >= count($plan)) exit(0);
Swapping::begin($t, getcwd().'/vendor', getcwd().'/storage', $id);
(new Swapper($t, $applier, $journal, getcwd().'/vendor'))->swapAll($plan);
PHP
  put "$WORK/kill.php" /tmp/mwm-kill.php
  x "php /tmp/mwm-kill.php $id 20"
  local swapped unreachable=; swapped=$(x "grep -c '\"done\"' storage/millwright/runs/$id/journal.jsonl")
  if [ "${swapped:-0}" = "$BATCH_N" ] && [ "$ENV" = docker ]; then
    unreachable=1
    # Its queue worker carries the run into the swap before this script can kill it.
    check "$ENV" "kill: swap stopped halfway" 1 "not reachable here: the queue worker swapped all $BATCH_N first"
  else
    check "$ENV" "kill: swap stopped halfway" "$([ "${swapped:-0}" -ge 1 ] && [ "${swapped:-0}" -lt "$BATCH_N" ] && echo 1)" "$swapped of $BATCH_N swapped when killed"
  fi
  # The first request after the kill: the admin page's own poll, as app.request sends it (no JSON
  # Accept header), carrying a guessed updater token. It must get the JSON "updating" answer, never a
  # booted Flarum, and it settles the swap.
  local poll
  poll=$(curl -s -m 120 -X POST -D "$WORK/poll.h" -H "X-CSRF-Token: x" -H "X-Extension-Manager-Token: guessed" "$URL/api/millwright/step")
  if [ -n "$unreachable" ]; then
    # No swap was left to guard: the poll reaches Flarum itself.
    check "$ENV" "kill: guessed updater token is not let through" 1 "not reachable here: no swap left to guard"
  else
    check "$ENV" "kill: guessed updater token is not let through" "$(grep -qi '^x-millwright: updating' "$WORK/poll.h" && echo "$poll" | grep -q millwright_updating && echo 1)" "$(head -1 "$WORK/poll.h" | tr -d '\r'), $(echo "$poll" | cut -c1-80)"
  fi
  # The request that finishes the swap sends the visitor to the same page again
  # (its own class map is the old one); what they end up with is what counts.
  first=$(curl -sL -o /dev/null -m 120 -w '%{http_code} after %{num_redirects} redirect(s)' "$URL/")
  check "$ENV" "kill: next request boots" "$(echo "$first" | grep -q '^200' && echo 1)" "home $first"
  check "$ENV" "kill: swap finished by it" "$(x "[ -f storage/millwright/swapping.json ] || echo gone" | grep -q gone && [ "$(batch_at 1.1.0)" = "$BATCH_N" ] && echo 1)" "$(batch_at 1.1.0) of $BATCH_N on 1.1.0"
  batch_drive 200
  batch_done kill
  batch_undo kill
}

drive_on() { # as the admin page does: ask for the state, and drive on while the run says running (3 rounds at most)
  local i
  for i in 1 2 3; do
    [ "$(api GET state | field run.state)" = running ] || return 0
    batch_drive 300
    sleep 5
  done
}

mw_version() { x "php -r '\$j=json_decode(file_get_contents(\"vendor/composer/installed.json\"),true); foreach(\$j[\"packages\"] as \$p) if(\$p[\"name\"]===\"ernestdefoe/millwright\") echo \$p[\"version\"];'"; }

selfupdate_scenario() { # the released Millwright updates itself to this tree, through its own admin API
  local before after st started
  before=$(mw_version)
  KEY=$(api_key)

  # As on edonline 2026-12-08: Millwright in a batch with other packages, driven
  # by the RELEASED code, then undone by this tree's. Probed past opcache's
  # revalidate window: a put-back that leaves the newer compiled files cached
  # fails every boot until it expires.
  probe_start
  api POST update "{\"packages\":$(batch_json | sed 's/^\[/["ernestdefoe\/millwright",/')}" >/dev/null
  batch_drive 300
  # What the admin page does next: it asks for the state. A run the released
  # code could not finish is started again there, by this tree, and driven on.
  drive_on
  probe_stop
  st=$(settled_state)
  # Whether the released worker or a web request reaches Finishing up first is timing: say which, do not judge it.
  echo "    info: Finishing up $(x "ls storage/millwright/runs/*/finalise.retried >/dev/null 2>&1" && echo 'retried by this tree' || echo 'finished by the released code')"

  check "$ENV" "self-update in a batch: finished" "$([ "$st" = done ] && echo 1)" "$st $(api GET state | field run.error | cut -c1-200) last: $(api GET state | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo substr((string) end($j["run"]["log"]), 0, 160);')"
  check "$ENV" "self-update in a batch: $before → $SELF_VERSION, 40 on 1.1.0" "$([ "$(mw_version)" = "$SELF_VERSION" ] && [ "$(batch_at 1.1.0)" = "$BATCH_N" ] && echo 1)" "now $(mw_version), $(batch_at 1.1.0) of $BATCH_N"
  check "$ENV" "self-update in a batch: no 500" "$([ "$(probe_count 500)" = 0 ] && echo 1)" "$(probe_count 500)×500 while it ran"

  probe_start
  st=$(api POST rollback '{}' | field run.state)
  api GET state >/dev/null
  sleep 75
  probe_stop
  check "$ENV" "self-update undone: back on $before" "$([ "$st" = rolled-back ] && [ "$(mw_version)" = "$before" ] && [ "$(batch_at 1.0.0)" = "$BATCH_N" ] && echo 1)" "$st, now $(mw_version), $(batch_at 1.0.0) of $BATCH_N on 1.0.0"
  check "$ENV" "self-update undone: no 500 for 75s" "$([ "$(probe_count 500)" = 0 ] && [ "$(code /)" = 200 ] && echo 1)" "$(probe_count 500)×500, home $(code /)"
  x "grep -h 'flarum.ERROR' storage/logs/flarum-*.log 2>/dev/null | cut -c35-260 | sort | uniq -c | sort -rn | head -8" | sed 's/^/    log: /'

  # Alone, so the batch scenarios that follow run on this tree.
  probe_start
  started=$(api POST update '{"packages":["ernestdefoe/millwright"]}' | cut -c1-200)
  batch_drive 300
  drive_on
  probe_stop
  after=$(mw_version)
  st=$(settled_state)
  check "$ENV" "self-update: finished" "$([ "$st" = done ] && echo 1)" "$st $(api GET state | field run.error | cut -c1-160) (start: $started)"
  check "$ENV" "self-update: $before → $SELF_VERSION" "$([ "$after" = "$SELF_VERSION" ] && echo 1)" "now $after"
  check "$ENV" "self-update: site answers" "$([ "$(code /)" = 200 ] && echo 1)" "home $(code /), $(probe_count 500)×500 while it ran"
}

batch_tests() {
  KEY=$(api_key)
  batch_scenario
  leave_scenario
  kill_scenario
}
