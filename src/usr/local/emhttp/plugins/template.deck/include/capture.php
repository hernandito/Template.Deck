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
// The checks need appdata. At boot (when unRAID installs plugins, before the array starts) and
// while the array is stopped, it isn't there: do nothing then, so nothing is ever written into
// the bare /mnt/user or pool folders. The 5-minute check catches up once the array is started.
elseif (!td_storage_ready()) { td_ensure_watcher(); }
elseif (isset($opt['import'])) { td_locked(fn() => td_import()); }
else { td_locked(fn() => td_scan()); td_ensure_watcher(); td_keep_folder(td_data_dir(), 'Template Deck'); }
td_db_close();
exit(0);

// The 5-minute check also makes sure the watcher runs, so one stopped for any reason
// (an install or update ended it, it crashed) is back within 5 minutes.
function td_ensure_watcher() {
  $l = @fopen(TD_RUN . '/watch.lock', 'ce');
  if (!$l) return;
  $free = flock($l, LOCK_EX | LOCK_NB);
  if ($free) flock($l, LOCK_UN);
  fclose($l);
  if ($free) exec('setsid /usr/bin/php ' . escapeshellarg(__FILE__) . ' --watch > /dev/null 2>&1 < /dev/null &');
}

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
      // throwaway containers started without a name (docker run --rm, build helpers) are not apps:
      // they get one of Docker's made-up names and have no template, so they are left out
      $tplL = array_change_key_case($present);
      foreach (td_rows('SELECT DISTINCT tpl FROM versions') as $r) $tplL[strtolower($r['tpl'])] = true;   // or has had one
      $ctr = array_filter($ctr, fn($n) => !td_docker_made_name($n) || isset($tplL[strtolower($n)]), ARRAY_FILTER_USE_KEY);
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

    // an app removed from the lists comes back by itself when its container or template returns
    if ($forgot = td_forgotten()) {
      $back = array_change_key_case($present + ($ctr ?? []));
      foreach (array_keys($forgot) as $k) if (isset($back[$k])) unset($forgot[$k]);
      td_set_meta('forgotten', $forgot);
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
  td_backfill_days();
  td_prune($now);
  try { td_icon_urls($now); } catch (Throwable $e) { td_log('icon download failed: ' . $e->getMessage()); }
  try { td_health($now); } catch (Throwable $e) { td_log('health check failed: ' . $e->getMessage()); }
}

// "Keep history for" (Options): once a day, when it isn't "forever", what is older than that many years
// goes: changes, day records and backup nights. Each template's newest version always stays, however
// old, so every template keeps a base that new changes are compared with.
function td_prune($now) {
  $years = (int)td_settings()['keep'];
  if (!$years || td_meta('pruned') === date('Y-m-d', $now)) return;
  $cut = (int)strtotime("-$years years", $now);
  $cutDay = date('Y-m-d', $cut);
  $db = td_db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    $db->exec("DELETE FROM versions WHERE ts < $cut AND id NOT IN (
      SELECT (SELECT v2.id FROM versions v2 WHERE v2.tpl = t.tpl ORDER BY v2.ts DESC, v2.id DESC LIMIT 1) FROM (SELECT DISTINCT tpl FROM versions) t)");
    $gone = $db->changes();
    $db->exec("DELETE FROM events WHERE ts < $cut");
    $gone += $db->changes();
    $db->exec('DELETE FROM days WHERE day < ' . td_q($cutDay));
    $db->exec('DELETE FROM ab WHERE day < ' . td_q($cutDay));
    td_set_meta('pruned', date('Y-m-d', $now));
    $db->exec('COMMIT');
    if ($gone) td_log("history older than $years year" . ($years > 1 ? 's' : '') . " removed ($gone entries)");
  } catch (Throwable $e) {
    $db->exec('ROLLBACK');
    td_log('removing old history failed: ' . $e->getMessage());
  }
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

// --- icons ------------------------------------------------------------------------------------
// Every container's and template's icon is kept in the database (appdata), so it shows instantly and
// survives the app being removed. Installed containers: unRAID's own local copy, which always wins.
// Everything else: the image the template's Icon address points at, downloaded once, and again only
// when the template names a different address.
function td_icons($names, $now) {
  $db = td_db();
  foreach ($names as $n) {
    $f = TD_ICONS . "/$n-icon.png";
    if (!is_file($f) || filesize($f) > 1048576) continue;
    $png = @file_get_contents($f);
    if ($png === false) continue;
    $h = md5($png);
    if ($db->querySingle('SELECT hash FROM icons WHERE tpl = ' . td_q($n)) === $h) continue;
    td_icon_put($n, $png, 'image/png', 'local', $now);
  }
}

function td_icon_put($tpl, $data, $mime, $src, $now) {
  $st = td_db()->prepare('INSERT INTO icons (tpl, hash, png, ts, src, mime) VALUES (:t, :h, :p, :ts, :s, :m)
    ON CONFLICT(tpl) DO UPDATE SET hash = excluded.hash, png = excluded.png, ts = excluded.ts, src = excluded.src, mime = excluded.mime');
  $st->bindValue(':t', $tpl); $st->bindValue(':h', md5($data)); $st->bindValue(':p', $data, SQLITE3_BLOB);
  $st->bindValue(':ts', $now, SQLITE3_INTEGER); $st->bindValue(':s', $src); $st->bindValue(':m', $mime);
  $st->execute();
}

// Turns a downloaded file into something safe to store: PNG/JPEG/GIF/WebP (and ICO files that hold a
// PNG) become a PNG of at most 128 px; SVG is kept as it is (it is only ever shown as an image).
function td_icon_clean($buf) {
  if (strncmp($buf, "\0\0\1\0", 4) === 0 && ($p = strpos($buf, "\x89PNG")) !== false) $buf = substr($buf, $p);
  $head = ltrim(substr($buf, 0, 512));
  if (stripos($head, '<svg') !== false || (str_starts_with($head, '<?xml') && stripos(substr($buf, 0, 4096), '<svg') !== false))
    return strlen($buf) <= 262144 ? [$buf, 'image/svg+xml'] : null;
  if (!@getimagesizefromstring($buf) || !($im = @imagecreatefromstring($buf))) return null;
  $w = imagesx($im); $h = imagesy($im); $k = min(1, 128 / max($w, $h));
  $out = imagecreatetruecolor(max(1, (int)round($w * $k)), max(1, (int)round($h * $k)));
  imagealphablending($out, false); imagesavealpha($out, true);
  imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
  imagecopyresampled($out, $im, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
  ob_start(); imagepng($out); return [ob_get_clean(), 'image/png'];
}

// All the icons still missing (or whose address changed), downloaded side by side: a few seconds in all.
// An address that fails is tried again a day later, or as soon as the template names a different one.
function td_icon_urls($now) {
  $have = [];   // lower-case name => where its icon came from
  foreach (td_rows('SELECT tpl, src FROM icons') as $r) {
    $k = strtolower($r['tpl']);
    if (!isset($have[$k]) || $r['src'] === null || $r['src'] === 'local') $have[$k] = $r['src'] ?? 'local';
  }
  $tried = td_meta('icon_tries', []);
  $want = [];
  foreach (td_rows('SELECT DISTINCT tpl FROM versions') as $r) {
    $tpl = $r['tpl'];
    $src = $have[strtolower($tpl)] ?? null;
    if ($src === 'local') continue;
    $v = td_last_version($tpl);
    if (!$v || !preg_match('#<Icon>\s*([^<\s]+)\s*</Icon>#i', $v['xml'], $m)) continue;
    $url = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1);
    if (!preg_match('#^https?://#i', $url) || $src === $url) continue;
    if (isset($tried[$tpl]) && $tried[$tpl]['url'] === $url && $tried[$tpl]['ts'] > $now - 86400) continue;
    $want[$tpl] = $url;
    if (count($want) >= 60) break;
  }
  if (!$want) return;
  $mh = curl_multi_init();
  $hs = []; $bufs = [];
  foreach ($want as $tpl => $url) {
    $ch = curl_init($url);
    $bufs[$tpl] = '';
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'Template Deck (unRAID plugin)',
      CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$bufs, $tpl) { $bufs[$tpl] .= $d; return strlen($bufs[$tpl]) > 1048576 ? 0 : strlen($d); }]);
    curl_multi_add_handle($mh, $ch);
    $hs[$tpl] = $ch;
  }
  do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1); } while ($running && $st === CURLM_OK);
  $db = td_db();
  $db->exec('BEGIN IMMEDIATE');
  foreach ($hs as $tpl => $ch) {
    $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? td_icon_clean($bufs[$tpl]) : null;
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
    if ($ok) { td_icon_put($tpl, $ok[0], $ok[1], $want[$tpl], $now); unset($tried[$tpl]); }
    else $tried[$tpl] = ['url' => $want[$tpl], 'ts' => $now];
  }
  td_set_meta('icon_tries', $tried);
  $db->exec('COMMIT');
  curl_multi_close($mh);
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

// "Containers on this day" for the days before installation, from what the server kept: each Appdata
// Backup set's log names every container it handled ("Stopping X" = it was running, "No stopping needed
// for X: Not started" = it was stopped), and each Docker Reports snapshot holds the templates of the
// containers that existed plus the list of those not running. Days recorded live are never touched.
function td_backfill_days() {
  if (td_meta('days_backfilled')) return;
  $since = (int)(td_meta('initialized') ?: time());
  $before = date('Y-m-d', $since);
  $found = [];   // day => [name => running|stopped]
  $ab = json_decode(@file_get_contents(TD_AB_CONFIG), true) ?: [];
  $dest = rtrim($ab['destination'] ?? '', '/');
  if ($dest !== '' && is_dir($dest))
    foreach (glob("$dest/ab_*", GLOB_ONLYDIR) ?: [] as $d) {
      if (!preg_match('/ab_(\d{8})_\d{6}/', basename($d), $m)) continue;
      $day = date('Y-m-d', strtotime($m[1]));
      $log = @file_get_contents("$d/backup.log");
      if ($log === false) continue;
      preg_match_all('/\]\[([^\]\/]+)\] (Stopping|No stopping needed for) \1\b/u', $log, $mm, PREG_SET_ORDER);
      foreach ($mm as $x) $found[$day][$x[1]] = $x[2] === 'Stopping' ? 'running' : 'stopped';
    }
  $appdata = td_appdata();
  foreach (["$appdata/reports/Docker Reports", "$appdata/reports/DockerReports"] as $dr)
    foreach (glob("$dr/docker_snapshot_*", GLOB_ONLYDIR) ?: [] as $d) {
      if (!preg_match('/docker_snapshot_(\d{8})$/', $d, $m) || !is_dir("$d/xml")) continue;
      $day = date('Y-m-d', strtotime($m[1]));
      $txt = @file_get_contents("$d/docker_snapshot_$m[1].txt") ?: '';
      preg_match_all('/^• (\S+) \(/mu', $txt, $sm);
      $stopped = array_flip($sm[1] ?? []);
      foreach (glob("$d/xml/*.xml") ?: [] as $f) {
        if (!preg_match('#<Name>([^<]+)</Name>#', (string)@file_get_contents($f), $nm)) continue;
        $n = html_entity_decode(trim($nm[1]), ENT_QUOTES | ENT_XML1);
        $found[$day][$n] ??= isset($stopped[$n]) ? 'stopped' : 'running';
      }
    }
  $db = td_db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    $st = $db->prepare('INSERT OR IGNORE INTO days (day, tpl, state) VALUES (:d, :t, :s)');
    $n = 0;
    foreach ($found as $day => $list) {
      if ($day >= $before) continue;
      foreach ($list as $name => $s) { $st->bindValue(':d', $day); $st->bindValue(':t', $name); $st->bindValue(':s', $s); $st->execute(); $st->reset(); $n++; }
    }
    td_set_meta('days_backfilled', ['ts' => time(), 'days' => count($found), 'rows' => $n]);
    $db->exec('COMMIT');
  } catch (Throwable $e) {
    $db->exec('ROLLBACK');
    td_log('filling in earlier days failed: ' . $e->getMessage());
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
  // 'e': the lock isn't passed on to inotifywait, so a helper left behind by a stopped watcher
  // can't hold it and keep every new watcher from starting
  $pidLock = fopen(TD_RUN . '/watch.lock', 'ce');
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
      if ($due && microtime(true) >= $due) {
        $due = 0;
        // only while appdata is really there, and never holding the database open in between
        if (td_storage_ready()) { try { td_locked(fn() => td_scan()); } catch (Throwable $e) { /* the next save or check retries */ } }
        td_db_close();
      }
    }
    pclose($p);
    sleep(5);
  }
}
