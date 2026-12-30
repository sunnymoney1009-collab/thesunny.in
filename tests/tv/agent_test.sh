#!/bin/sh
# Tally Connector agent tests (demos/tview/app/agent/tally-sync.ps1). Started by tests/tv/run.sh after run.php,
# with its throwaway MariaDB and env (TVIEW_MODE=real, TV_DB_HOST, TV_DB_PORT, TV_SECRETS_DIR, TV_TEST_SCRATCH).
# Starts php -S on demos/tview/app (real mode; the fake thesunny.in of request_prepend.php says the tenant may sync)
# and the node fake Tally (tests/tv/fake-tally-tv.js), creates tenant 1 with a key, then runs the real agent with
# Windows PowerShell 5.1. Stops only the PIDs it started.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
APP="$ROOT/demos/tview/app"
: "${TV_TEST_SCRATCH:?run through tests/tv/run.sh}"
S="$TV_TEST_SCRATCH/agent"
rm -rf "$S"; mkdir -p "$S/bin" "$S/sess"
m() { cygpath -m "$1" 2>/dev/null || echo "$1"; }
w() { cygpath -w "$1" 2>/dev/null || echo "$1"; }
PHPX="php -d extension_dir=C:/php/ext -d extension=pdo_mysql -d extension=openssl -d extension=mbstring"
PHP_PID=""; TALLY_PID=""; TALLY2_PID=""; TALLY3_PID=""; pass=0; fail=0

cleanup() {
  for p in $PHP_PID $TALLY_PID $TALLY2_PID $TALLY3_PID; do kill "$p" 2>/dev/null; wait "$p" 2>/dev/null; done
  # what the app wrote into its own storage/ during these tests (the throttle file of the 401 test, probe dumps)
  rm -rf "$APP/storage/tally-auth"
  rm -f "$APP"/storage/probe_*.xml "$APP/storage/tally_unreadable.xml"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

ok() { echo "PASS $1"; pass=$((pass + 1)); }
bad() { echo "FAIL $1: $2"; fail=$((fail + 1)); }
freeport() { node -e "const s=require('net').createServer().listen(0,'127.0.0.1',()=>{console.log(s.address().port);s.close()})"; }

# --- the tenant and DB checks, in PHP (the harness's own helpers) ---
cat > "$S/db.php" <<'PHP'
<?php
declare(strict_types=1);
define('TV_APP', getenv('TV_AGENT_APP'));
require TV_APP . '/config/database.php';
require_once TV_APP . '/includes/functions.php';
require getenv('TV_AGENT_TESTS') . '/helpers.php';
$cmd = $argv[1] ?? '';
if ($cmd === 'tenant') {           // a fresh tenant 1 with one active key: prints the full key
  tv_reset();
  tv_provision(1, ['email' => 'owner1@sample-traders.example', 'name' => 'Owner 1']);
  $secret = bin2hex(random_bytes(24));
  tv_pdo(1)->prepare("INSERT INTO sync_keys (name, sync_key, all_companies, active) VALUES ('Accounts PC', ?, 1, 1)")->execute([$secret]);
  echo "1.$secret";
  exit(0);
}
$pdo = tv_pdo(1);
if ($cmd === 'untouched') {        // only the provisioned empty company, no sync data, no sync log
  $n = [(int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM companies WHERE tally_name IS NOT NULL')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM sync_log')->fetchColumn(), (string)$pdo->query('SELECT COALESCE(last_companies, \'\') FROM sync_keys')->fetchColumn()];
  echo $n === [1, 0, 0, 0, 0, ''] ? 'OK' : 'changed: ' . json_encode($n);
  exit(0);
}
if ($cmd === 'status') {           // the synced company's last sync status
  echo (string)$pdo->query("SELECT last_sync_status FROM companies WHERE tally_name = 'Sample Traders Pvt Ltd'")->fetchColumn();
  exit(0);
}
if ($cmd === 'synced') {           // the fixtures arrived, non-ASCII text byte for byte
  $err = [];
  $co = $pdo->query("SELECT * FROM companies WHERE tally_name = 'Sample Traders Pvt Ltd'")->fetch();
  if (!$co) { echo 'company not synced'; exit(0); }
  $cid = (int)$co['id'];
  if ($co['last_sync_status'] !== 'OK (full sync)') $err[] = 'status ' . $co['last_sync_status'];
  $cust = $pdo->query("SELECT tally_name FROM customers WHERE company_id = $cid AND tally_name IS NOT NULL ORDER BY tally_name")->fetchAll(PDO::FETCH_COLUMN);
  $hindi = "\u{0930}\u{093E}\u{092E} \u{091F}\u{094D}\u{0930}\u{0947}\u{0921}\u{0930}\u{094D}\u{0938}";
  if (array_map('bin2hex', $cust) !== array_map('bin2hex', ['Om Sai Distributors', 'Shree Ganesh Enterprises', $hindi])) $err[] = 'customers ' . json_encode($cust, JSON_UNESCAPED_UNICODE);
  $inv = $pdo->query("SELECT invoice_no FROM invoices WHERE company_id = $cid AND source = 'tally' ORDER BY invoice_no")->fetchAll(PDO::FETCH_COLUMN);
  if ($inv !== ['ST/001', 'ST/002', 'ST/003']) $err[] = 'invoices ' . json_encode($inv);
  $desc = (string)$pdo->query("SELECT description FROM invoices WHERE invoice_no = 'ST/002'")->fetchColumn();
  if ($desc !== "Sales ST/002 - ₹ 5,900 - राम ट्रेडर्स का ऑर्डर") $err[] = "narration bytes $desc";
  if ((string)$pdo->query('SELECT remarks FROM payments')->fetchColumn() !== "Received \u{20B9} 5,000 by NEFT") $err[] = 'receipt remarks';
  if ((string)$pdo->query("SELECT SUM(amount) FROM daily_sales WHERE company_id = $cid")->fetchColumn() !== '20060.00') $err[] = 'daily sales';
  $e = (int)$pdo->query("SELECT COUNT(*) FROM sync_log WHERE level = 'error'")->fetchColumn();
  if ($e) $err[] = "$e error(s) in the sync log";
  if ((string)$pdo->query('SELECT last_companies FROM sync_keys')->fetchColumn() !== 'Sample Traders Pvt Ltd') $err[] = 'key last_companies';
  echo $err ? implode('; ', $err) : 'OK';
  exit(0);
}
fwrite(STDERR, "unknown command\n"); exit(2);
PHP
db() { TV_AGENT_APP=$(m "$APP") TV_AGENT_TESTS=$(m "$HERE") $PHPX "$(m "$S/db.php")" "$@"; }

# --- the servers ---
PP=$(freeport); TP=$(freeport); TP2=$(freeport); TP3=$(freeport); DEAD=$(freeport)
printf '%s' '{"central":{"/api/sso/tenant-state":{"ok":true,"alive":true,"read_only":false}}}' > "$S/spec.json"
TV_TEST_SPEC=$(m "$S/spec.json") $PHPX -d session.save_path="$(m "$S/sess")" -d log_errors=1 -d display_errors=0 \
  -d auto_prepend_file="$(m "$HERE/request_prepend.php")" -S 127.0.0.1:$PP -t "$(m "$APP")" >"$S/php.log" 2>&1 &
PHP_PID=$!
node "$HERE/fake-tally-tv.js" $TP "$(m "$HERE/fixtures")" "$(m "$S/tally.log")" >"$S/node.log" 2>&1 &
TALLY_PID=$!
# a second fake Tally that fails the Ledgers and Stock Items requests (HTTP 500)
FAKE_TALLY_FAIL='<ACCOUNTTYPE>Ledgers</ACCOUNTTYPE>|<ACCOUNTTYPE>Stock Items</ACCOUNTTYPE>' \
  node "$HERE/fake-tally-tv.js" $TP2 "$(m "$HERE/fixtures")" "$(m "$S/tally2.log")" >"$S/node2.log" 2>&1 &
TALLY2_PID=$!
# a third fake Tally that answers slowly: each answer in 10 pieces, 400 ms apart (about 4 s in all)
FAKE_TALLY_TRICKLE_MS=400 node "$HERE/fake-tally-tv.js" $TP3 "$(m "$HERE/fixtures")" "$(m "$S/tally3.log")" >"$S/node3.log" 2>&1 &
TALLY3_PID=$!
i=0
until curl -s -o /dev/null "http://127.0.0.1:$PP/api/tally.php" && curl -s -o /dev/null -X POST -d x "http://127.0.0.1:$TP/" \
  && curl -s -o /dev/null -X POST -d x "http://127.0.0.1:$TP2/"; do
  i=$((i + 1)); if [ $i -gt 80 ]; then echo "php -S or fake Tally did not start" >&2; cat "$S/php.log" "$S/node.log" >&2; exit 1; fi
  sleep 0.25
done
: > "$S/php.log"; : > "$S/tally.log"; : > "$S/tally2.log"

KEY=$(db tenant) || { echo "could not create the tenant: $KEY" >&2; exit 1; }
SECRET=${KEY#*.}

# the agent as a customer has it: its own folder, agent.log next to the script
cp "$APP/agent/tally-sync.ps1" "$S/bin/" 2>/dev/null
cfg() { printf '{"server":"%s","key":"%s","tally_port":%s}' "$1" "$2" "$3" > "$S/config.json"; }
# agent <TV_AGENT_TEST value or ""> [more args]: runs it once, RC = its exit code
agent() {
  t=$1; shift
  rm -f "$S/bin/agent.log"
  if [ -n "$t" ]; then
    env TV_AGENT_TEST="$t" timeout 600 powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$(w "$S/bin/tally-sync.ps1")" -ConfigPath "$(w "$S/config.json")" -Once "$@" >"$S/ps.out" 2>&1
  else
    env -u TV_AGENT_TEST timeout 600 powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$(w "$S/bin/tally-sync.ps1")" -ConfigPath "$(w "$S/config.json")" -Once "$@" >"$S/ps.out" 2>&1
  fi
  RC=$?
}
show() { echo "  --- agent output:"; sed 's/^/  /' "$S/ps.out" | tail -20; [ -f "$S/bin/agent.log" ] && { echo "  --- agent.log:"; sed 's/^/  /' "$S/bin/agent.log" | tail -20; }; }
posts() { grep -c 'action=post' "$S/php.log"; }
srvreq() { grep -c '/api/tally.php' "$S/php.log"; }
LOCAL="http://127.0.0.1:$PP"

# agent_refuses_http_server: exit 3, the server never called
: > "$S/php.log"
cfg "$LOCAL" "$KEY" $TP; agent ""; r1=$RC
agent "1"; r2=$RC
cfg "https://receivables.thesunny.in" "$KEY" $TP; agent "" -Server "$LOCAL"; r3=$RC
cfg "https://receivables.thesunny.in" "" $TP; agent "1" -Server "$LOCAL"; r4=$RC
if [ "$r1 $r2 $r3 $r4" = "3 3 3 3" ] && [ "$(srvreq)" = 0 ]; then ok agent_refuses_http_server
else bad agent_refuses_http_server "exit codes $r1 $r2 $r3 $r4 (want 3 3 3 3), server requests $(srvreq)"; show; fi

# agent_tally_down_exit_2_nothing_posted: Tally's port has nothing listening
: > "$S/php.log"
cfg "https://receivables.thesunny.in" "$KEY" $DEAD; agent "1" -Server "$LOCAL"
u=$(db untouched)
if [ "$RC" = 2 ] && [ "$(posts)" = 0 ] && [ "$u" = OK ] && grep -qi 'tally' "$S/bin/agent.log" 2>/dev/null; then ok agent_tally_down_exit_2_nothing_posted
else bad agent_tally_down_exit_2_nothing_posted "exit $RC (want 2), posts $(posts), db $u"; show; fi

# agent_syncs_fixtures_into_tenant: the full run from the fake Tally
: > "$S/php.log"; : > "$S/tally.log"
cfg "https://receivables.thesunny.in" "$KEY" $TP; agent "1" -Server "$LOCAL"
s=$(db synced)
if [ "$RC" = 0 ] && [ "$s" = OK ] && [ "$(posts)" -gt 5 ] && grep -q daybook.xml "$S/tally.log" && ! grep -q 'agent_tmp\|tvagent' "$S/php.log"; then ok agent_syncs_fixtures_into_tenant
else bad agent_syncs_fixtures_into_tenant "exit $RC (want 0), db: $s, posts $(posts)"; show; tail -5 "$S/php.log"; fi

# agent_log_masks_key: the log of that run names the key only as 1.****
if [ -s "$S/bin/agent.log" ] && ! grep -qF "$SECRET" "$S/bin/agent.log" "$S/ps.out" && grep -qF '1.****' "$S/bin/agent.log"; then ok agent_log_masks_key
else bad agent_log_masks_key "the secret is in the log, or 1.**** is missing"; fi

# agent_counts_company_errors_for_finish: Tally fails the Ledgers job (company_id: counted) and the Stock Items
# job (inv_company: never fails the sync); the run goes on and finish reports 1 error for the company
: > "$S/php.log"
cfg "https://receivables.thesunny.in" "$KEY" $TP2; agent "1" -Server "$LOCAL"
st=$(db status)
if [ "$RC" = 0 ] && [ "$st" = 'Completed with 1 error(s)' ] && [ "$(grep -c 'FAIL 500' "$S/tally2.log")" = 2 ] && grep -q 'type=finish' "$S/php.log" \
   && grep -q 'Tally error' "$S/bin/agent.log"; then ok agent_counts_company_errors_for_finish
else bad agent_counts_company_errors_for_finish "exit $RC (want 0), status '$st', Tally 500s $(grep -c 'FAIL 500' "$S/tally2.log")"; show; fi

# agent_test_mode_posts_nothing: -Test checks the server and Tally, posts nothing; exit 2 when Tally is down
: > "$S/php.log"
cfg "https://receivables.thesunny.in" "$KEY" $TP; agent "1" -Server "$LOCAL" -Test; t1=$RC
cfg "https://receivables.thesunny.in" "$KEY" $DEAD; agent "1" -Server "$LOCAL" -Test; t2=$RC
if [ "$t1 $t2" = "0 2" ] && [ "$(posts)" = 0 ] && [ "$(grep -c 'action=start' "$S/php.log")" = 2 ]; then ok agent_test_mode_posts_nothing
else bad agent_test_mode_posts_nothing "exit codes $t1 $t2 (want 0 2), posts $(posts)"; show; fi

# agent_401_exit_1: a wrong key, the server's message logged, the key masked
: > "$S/php.log"
WRONG="1.$(php -r 'echo bin2hex(random_bytes(24));')"
cfg "https://receivables.thesunny.in" "$WRONG" $TP; agent "1" -Server "$LOCAL"
if [ "$RC" = 1 ] && grep -q 'Connector key not accepted' "$S/bin/agent.log" 2>/dev/null && grep -q '401' "$S/bin/agent.log" \
   && ! grep -qF "${WRONG#*.}" "$S/bin/agent.log" "$S/ps.out" && [ "$(posts)" = 0 ]; then ok agent_401_exit_1
else bad agent_401_exit_1 "exit $RC (want 1), posts $(posts)"; show; fi
rm -rf "$APP/storage/tally-auth"

# agent_install_bat_no_admin: a per-user task every 15 minutes that also runs on battery (Register-ScheduledTask),
# never SYSTEM / highest privileges; the PowerShell it runs parses (checked only, never run: no task is created here)
B="$APP/agent/install.bat"
if [ -f "$B" ] && grep -qF "Register-ScheduledTask -TaskName 'thesunny Tally Connector'" "$B" && grep -q 'run-hidden.vbs' "$B" \
   && grep -q 'New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries' "$B" \
   && grep -q 'New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 15)' "$B" \
   && ! grep -qi 'RepetitionDuration' "$B" \
   && ! grep -qiE '/RL([[:space:]]|$)' "$B" && ! grep -qi 'SYSTEM' "$B" && ! grep -qiE '/RU([[:space:]]|$)' "$B" \
   && ! grep -qi 'Highest' "$B" && ! grep -qi 'RunLevel' "$B" && ! grep -qiE -- '[[:space:]]-User(Id)?[[:space:]]' "$B" && ! grep -qi 'Principal' "$B" \
   && grep -q 'schtasks /Delete /TN "thesunny Tally Connector"' "$APP/agent/uninstall.bat"; then
  # the -Command "..." text of the powershell line, parsed by PowerShell's own parser
  grep -o 'powershell.exe -NoProfile -ExecutionPolicy Bypass -Command ".*"' "$B" | sed 's/^[^"]*"//; s/"$//' > "$S/task.ps1"
  perr=$(powershell.exe -NoProfile -Command "\$e = \$null; [void][System.Management.Automation.Language.Parser]::ParseFile('$(w "$S/task.ps1")', [ref]\$null, [ref]\$e); if ((Get-Item '$(w "$S/task.ps1")').Length -lt 50) { 'empty' } elseif (\$e.Count) { \$e[0].Message } else { 'OK' }" 2>&1 | tr -d '\r')
  if [ "$perr" = OK ]; then ok agent_install_bat_no_admin; else bad agent_install_bat_no_admin "the task PowerShell does not parse: $perr"; fi
else bad agent_install_bat_no_admin "install.bat missing, or not a plain per-user battery-friendly task"; fi

# agent_job_cap_exit_0: the job cap of one run is hit -> a clear log line, exit 0, the next run continues
: > "$S/php.log"
cfg "https://receivables.thesunny.in" "$KEY" $TP
export TV_AGENT_MAX_JOBS=3; agent "1" -Server "$LOCAL"; unset TV_AGENT_MAX_JOBS
if [ "$RC" = 0 ] && [ "$(posts)" = 3 ] && grep -q 'Stopped after 3 jobs in one run. The next run continues' "$S/bin/agent.log" 2>/dev/null; then ok agent_job_cap_exit_0
else bad agent_job_cap_exit_0 "exit $RC (want 0), posts $(posts) (want 3)"; show; fi

# agent_tally_total_time_cap: the Tally time cap is the total per request (Stopwatch), not per read: a Tally that
# keeps trickling bytes past the cap is stopped (cap 2 s here, the answer takes about 4 s)
: > "$S/php.log"
cfg "https://receivables.thesunny.in" "$KEY" $TP3
export TV_AGENT_TALLY_MS=2000; agent "1" -Server "$LOCAL"; unset TV_AGENT_TALLY_MS
if [ "$RC" = 2 ] && [ "$(posts)" = 0 ] && grep -q 'Tally took longer than 2 s' "$S/bin/agent.log" 2>/dev/null; then ok agent_tally_total_time_cap
else bad agent_tally_total_time_cap "exit $RC (want 2), posts $(posts)"; show; fi

# agent_loop_limits_log: every loop iteration first trims agent.log (a long-running window never grows it past 1 MB)
if tr -d '\r' < "$APP/agent/tally-sync.ps1" | grep -A1 -E '^    while \(\$true\) \{$' | grep -qE '^        Limit-Log$'; then ok agent_loop_limits_log
else bad agent_loop_limits_log "Limit-Log is not the first line of the main loop"; fi

# agent_files_and_config_template: every zip file exists, config.json is exactly the three-key template, the
# script is plain ASCII (Windows PowerShell 5.1 reads a BOM-less script as ANSI)
A="$APP/agent"
missing=""
for f in tally-sync.ps1 config.json install.bat sync-now.bat test.bat uninstall.bat run-hidden.vbs README.txt; do [ -f "$A/$f" ] || missing="$missing $f"; done
tpl=$(php -r '$c = json_decode((string)@file_get_contents($argv[1]), true); echo $c === ["server" => "https://receivables.thesunny.in", "key" => "", "tally_port" => 9000] ? "OK" : "bad";' "$(m "$A/config.json")")
if [ -z "$missing" ] && [ "$tpl" = OK ] && [ -f "$A/tally-sync.ps1" ] && ! tr -d '\r\t' < "$A/tally-sync.ps1" | LC_ALL=C grep -q '[^ -~]'; then ok agent_files_and_config_template
else bad agent_files_and_config_template "missing:$missing, config $tpl, or non-ASCII in tally-sync.ps1"; fi

echo "agent: $pass passed, $fail failed"
[ $fail -eq 0 ]
