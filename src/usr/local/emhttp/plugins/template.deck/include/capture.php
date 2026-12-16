<?php
/* Template Deck: records what happens to the Docker templates and containers. Runs as root.
 *
 *   php capture.php --scan     one check (cron, every 5 minutes; also after every template save)
 *   php capture.php --watch    stays running: a check within seconds of any template being saved
 *   php capture.php --import   once, at first install: history from Appdata Backup sets and old
 *                              Docker Reports snapshots (also run by --scan when never done)
 *
 * Reads the templates folder, Docker's container list, unRAID's autostart list, the auto-update
 * settings and Appdata Backup's own status files. Writes only to its own database in appdata. */

require_once __DIR__ . '/lib.php';
$opt = getopt('', ['scan', 'watch', 'import']);
if (!is_dir(TD_RUN)) @mkdir(TD_RUN, 0755, true);

if (isset($opt['watch'])) td_watch();
elseif (isset($opt['import'])) { td_locked(fn() => td_import()); }
else td_locked(fn() => td_scan());
exit(0);

// Only one capture at a time (the watcher and cron can both fire).
function td_locked($fn) {
  $lock = fopen(TD_RUN . '/capture.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX)) return;
  try { $fn(); } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function td_scan() {
  $db = td_db();
  if (!td_meta('imported')) td_import();
  $first = !td_meta('initialized');
  $now = time();
  $db->exec('BEGIN IMMEDIATE');
  try {
    // 1. templates: a new version when what matters changed
    $present = [];
    foreach (glob(TD_TEMPLATES . '/my-*.xml') ?: [] as $f) {
      $tpl = td_tpl_of($f);
      if (!$tpl) continue;
      $present[$tpl] = true;
      $xml = @file_get_contents($f);
      if ($xml === false || $xml === '') continue;
      td_take($tpl, $xml, $now, 'scan', $first ? 'first' : 'added', $first ? 'History starts here: Template Deck was installed.' : '');
    }
    $was = td_meta('templates', []);
    if (!$first) foreach (array_diff(array_keys($was), array_keys($present)) as $tpl)
      td_add_event($now, $tpl, 'template_removed', ['note' => 'The template was removed from Add Container\'s list.']);
    td_set_meta('templates', $present);

    // 2. containers: installed / removed, and today's state
    $ctr = td_containers();
    if ($ctr !== null) {
      $wasC = td_meta('containers', []);
      if (!$first) {
        foreach (array_diff(array_keys($ctr), array_keys($wasC)) as $n) td_add_event($now, $n, 'installed', []);
        foreach (array_diff(array_keys($wasC), array_keys($ctr)) as $n) td_add_event($now, $n, 'removed', []);
      }
      td_set_meta('containers', $ctr);
      $day = date('Y-m-d', $now);
      $st = $db->prepare('INSERT INTO days (day, tpl, state) VALUES (:d, :t, :s) ON CONFLICT(day, tpl) DO UPDATE SET state = CASE WHEN days.state = \'running\' THEN \'running\' ELSE excluded.state END');
      foreach ($ctr as $n => $s) { $st->bindValue(':d', $day); $st->bindValue(':t', $n); $st->bindValue(':s', $s === 'running' ? 'running' : 'stopped'); $st->execute(); $st->reset(); }
      td_icons(array_keys($ctr), $now);
    }

    // 3. autostart and auto-update, turned on or off
    foreach (['autostart' => td_autostart(), 'autoupdate' => td_autoupdate()] as $k => $set) {
      if ($set === null) continue;
      $wasS = td_meta($k);
      if (!$first && is_array($wasS)) {
        foreach (array_diff(array_keys($set), array_keys($wasS)) as $n) td_add_event($now, $n, $k, ['on' => true]);
        foreach (array_diff(array_keys($wasS), array_keys($set)) as $n) if ($ctr === null || isset($ctr[$n])) td_add_event($now, $n, $k, ['on' => false]);
      }
      td_set_meta($k, $set);
    }

    td_ab();
    if ($first) td_set_meta('initialized', $now);
    td_set_meta('lastcheck', $now);
    $db->exec('COMMIT');
  } catch (Throwable $e) {
    $db->exec('ROLLBACK');
    td_log('check failed: ' . $e->getMessage());
    return;
  }
  try { td_health($now); } catch (Throwable $e) { td_log('health check failed: ' . $e->getMessage()); }
}

// For "running, but not working": each container's restart count over the last hour, and whether its
// WebUI answered the last checks. The page reads this; nothing is ever restarted or changed.
function td_health($now) {
  $info = td_inspect();
  if ($info === null) return;
  $web = td_probe_webuis($info);
  $was = td_meta('health', []);
  $h = [];
  foreach ($info as $name => $c) {
    $r = array_values(array_filter($was[$name]['r'] ?? [], fn($x) => $x[0] > $now - 3700));
    $r[] = [$now, $c['restarts']];
    $w = $was[$name]['w'] ?? 0;
    if (isset($web[$name])) $w = $web[$name] ? 0 : $w + 1; elseif (!$c['running']) $w = 0;
    $h[$name] = ['r' => array_slice($r, -14), 'w' => $w, 'wts' => isset($web[$name]) ? $now : ($was[$name]['wts'] ?? null)];
  }
  td_set_meta('health', $h);
}

// Each container's icon, from unRAID's own local copy; kept so removed containers still show it.
function td_icons($names, $now) {
  $db = td_db();
  foreach ($names as $n) {
    $f = TD_ICONS . "/$n-icon.png";
    if (!is_file($f) || filesize($f) > 1048576) continue;
    $png = @file_get_contents($f);
    if ($png === false) continue;
    $h = md5($png);
    if ($db->querySingle('SELECT hash FROM icons WHERE tpl = ' . td_q($n)) === $h) continue;
    $st = $db->prepare('INSERT INTO icons (tpl, hash, png, ts) VALUES (:t, :h, :p, :ts) ON CONFLICT(tpl) DO UPDATE SET hash = excluded.hash, png = excluded.png, ts = excluded.ts');
    $st->bindValue(':t', $n); $st->bindValue(':h', $h); $st->bindValue(':p', $png, SQLITE3_BLOB); $st->bindValue(':ts', $now, SQLITE3_INTEGER);
    $st->execute();
  }
}

// --- the first-install import -----------------------------------------------------------------
// Copies of the templates found on this server, oldest first: every Appdata Backup set (each holds
// all the templates as they were that night) and old Docker Reports snapshots. Only changes become
// history, exactly as later checks do. Nothing is imported twice.
function td_import() {
  if (td_meta('imported')) return;
  $sources = [];
  $ab = json_decode(@file_get_contents(TD_AB_CONFIG), true) ?: [];
  $dest = rtrim($ab['destination'] ?? '', '/');
  if ($dest !== '' && is_dir($dest))
    foreach (glob("$dest/ab_*", GLOB_ONLYDIR) ?: [] as $d)
      if (preg_match('/ab_(\d{8})_(\d{6})$/', $d, $m) && ($ts = strtotime("$m[1] $m[2]")))
        $sources[] = [$ts, $d, 'From your Appdata Backup of ' . date('M j', $ts) . '.'];
  $appdata = td_appdata();
  foreach (["$appdata/reports/Docker Reports", "$appdata/reports/DockerReports"] as $dr)
    foreach (glob("$dr/docker_snapshot_*", GLOB_ONLYDIR) ?: [] as $d)
      if (preg_match('/docker_snapshot_(\d{8})$/', $d, $m) && is_dir("$d/xml") && ($ts = strtotime("$m[1] 23:00")))
        $sources[] = [$ts, "$d/xml", 'From an old Docker Reports snapshot of ' . date('M j', $ts) . '.'];
  usort($sources, fn($a, $b) => $a[0] <=> $b[0]);

  $db = td_db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    $n = 0;
    foreach ($sources as [$ts, $dir, $note]) {
      foreach (glob("$dir/my-*.xml") ?: [] as $f) {
        $tpl = td_tpl_of($f);
        if (!$tpl) continue;
        $xml = @file_get_contents($f);
        if ($xml !== false && $xml !== '' && td_take($tpl, $xml, $ts, 'import', 'first', $note)) $n++;
      }
    }
    td_ab_from_syslog();
    td_set_meta('imported', ['ts' => time(), 'sources' => count($sources), 'entries' => $n, 'oldest' => $sources ? $sources[0][0] : null]);
    $db->exec('COMMIT');
    td_log("history imported: $n entries from " . count($sources) . ' backups and snapshots');
  } catch (Throwable $e) {
    $db->exec('ROLLBACK');
    td_log('import failed: ' . $e->getMessage());
  }
}

// --- Appdata Backup: how each night went -----------------------------------------------------------
function td_ab() {
  $db = td_db();
  $put = function ($day, $state, $msg, $size = null, $dur = null) use ($db) {
    // a good backup set always wins over a failure recorded for the same night
    $st = $db->prepare('INSERT INTO ab (day, state, msg, size, duration, ts) VALUES (:d, :s, :m, :z, :u, :t)
      ON CONFLICT(day) DO UPDATE SET
        state = CASE WHEN ab.state = \'ok\' AND excluded.state <> \'ok\' THEN ab.state ELSE excluded.state END,
        msg = CASE WHEN ab.state = \'ok\' AND excluded.state <> \'ok\' THEN ab.msg ELSE excluded.msg END,
        size = COALESCE(excluded.size, ab.size), duration = COALESCE(excluded.duration, ab.duration), ts = excluded.ts');
    $st->bindValue(':d', $day); $st->bindValue(':s', $state); $st->bindValue(':m', $msg);
    $st->bindValue(':z', $size, $size === null ? SQLITE3_NULL : SQLITE3_INTEGER);
    $st->bindValue(':u', $dur, $dur === null ? SQLITE3_NULL : SQLITE3_INTEGER);
    $st->bindValue(':t', time(), SQLITE3_INTEGER);
    $st->execute();
  };
  $status = json_decode(@file_get_contents(TD_AB_STATUS), true) ?: [];
  foreach ($status['sets'] ?? [] as $s)
    if (preg_match('/^(\d{4})(\d{2})(\d{2})_/', $s['date'] ?? '', $m))
      $put("$m[1]-$m[2]-$m[3]", ($s['state'] ?? '') === 'ok' ? 'ok' : 'failed', '', isset($s['size']) ? (int)$s['size'] : null);
  // the last run's log: its night, and the first error in plain words
  $log = @file(TD_AB_LOG, FILE_IGNORE_NEW_LINES) ?: [];
  if ($log && preg_match('/^\[(\d{2})\.(\d{2})\.(\d{4}) (\d{2}:\d{2}:\d{2})\]/', $log[0], $m)) {
    $day = "$m[3]-$m[2]-$m[1]";
    $start = strtotime("$day $m[4]"); $end = null; $err = null;
    foreach ($log as $l) {
      if ($err === null && str_contains($l, '[❌]')) $err = trim(preg_replace('/^\[[^\]]*\]\[[^\]]*\]\[[^\]]*\]\s*/u', '', $l));
      if (preg_match('/^\[(\d{2})\.(\d{2})\.(\d{4}) (\d{2}:\d{2}:\d{2})\].*DONE/u', $l, $e)) $end = strtotime("$e[3]-$e[2]-$e[1] $e[4]");
    }
    if ($err !== null) $put($day, 'failed', $err, null, $end ? $end - $start : null);
    elseif ($end) $put($day, 'ok', '', null, $end - $start);
  }
}
// Before Template Deck was installed: failed scheduled runs still show in the system log.
function td_ab_from_syslog() {
  $db = td_db();
  $now = time();
  foreach (array_reverse(glob('/var/log/syslog*') ?: []) as $f) {
    if (str_ends_with($f, '.gz')) continue;
    foreach (@file($f, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
      if (!str_contains($l, 'appdata.backup/scripts/backup.php scheduled') || !preg_match('/exit status [1-9]/', $l)) continue;
      if (!preg_match('/^([A-Z][a-z]{2})\s+(\d{1,2}) /', $l, $m)) continue;
      $ts = strtotime("$m[1] $m[2] " . date('Y', $now));
      if ($ts > $now + 86400) $ts = strtotime("$m[1] $m[2] " . (date('Y', $now) - 1));
      $st = $db->prepare('INSERT OR IGNORE INTO ab (day, state, msg, ts) VALUES (:d, \'failed\', :m, :t)');
      $st->bindValue(':d', date('Y-m-d', $ts)); $st->bindValue(':m', 'The scheduled backup failed (from the system log).'); $st->bindValue(':t', $now, SQLITE3_INTEGER);
      $st->execute();
    }
  }
}

// --- the watcher ---------------------------------------------------------------------------------
// One process, started at install and boot. inotifywait reports every save, rename or delete in
// the templates folder; a check runs two seconds after the last of a burst (unRAID writes a
// template more than once when you click Apply).
function td_watch() {
  $pidf = TD_RUN . '/watch.pid';
  $pidLock = fopen(TD_RUN . '/watch.lock', 'c');
  if (!$pidLock || !flock($pidLock, LOCK_EX | LOCK_NB)) exit(0);   // already watching
  file_put_contents($pidf, getmypid());
  while (true) {
    if (!is_dir(TD_TEMPLATES)) { sleep(30); continue; }
    $p = popen('inotifywait -q -m -e close_write,moved_to,moved_from,delete,create --format %f ' . escapeshellarg(TD_TEMPLATES) . ' 2>/dev/null', 'r');
    if (!$p) { sleep(30); continue; }
    stream_set_blocking($p, false);
    $due = 0;
    while (!feof($p)) {
      $r = [$p]; $w = $e = null;
      $wait = $due ? max(0, $due - microtime(true)) : 60;
      if (@stream_select($r, $w, $e, (int)$wait, (int)(fmod($wait, 1) * 1e6)) > 0) {
        while (($line = fgets($p)) !== false) if (preg_match('/^my-.+\.xml$/', trim($line))) $due = microtime(true) + 2;
      }
      if ($due && microtime(true) >= $due) { $due = 0; td_locked(fn() => td_scan()); }
    }
    pclose($p);
    sleep(5);
  }
}
