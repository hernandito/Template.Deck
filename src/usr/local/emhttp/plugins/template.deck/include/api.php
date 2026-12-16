<?php
/* Template Deck: the page's data, as JSON.
 *
 *   GET  ?a=list                     containers, their state and last change
 *   GET  ?a=events&tpl=X|*&before=T  history, newest first (60 at a time)
 *   GET  ?a=days                     days with changes (the date strip and its years)
 *   GET  ?a=dayctr&day=YYYY-MM-DD    the containers that existed that day
 *   GET  ?a=version&id=N             one version, readable (masked values hidden)
 *   GET  ?a=xml&id=N                 one version as the .xml file (download)
 *   GET  ?a=versions&tpl=X           a template's versions (for Compare)
 *   GET  ?a=compare&x=N&y=M|now      two versions side by side
 *   GET  ?a=backup                   the Appdata Backup summary
 *   GET  ?a=icon&tpl=X               a container's icon
 *   POST action=check                look for changes now
 *   POST action=restore&id=N         make version N the template again (today's is saved first)
 *   POST action=undo&event=N         put back the version from before restore event N
 * Unraid checks the csrf_token of every POST before this file runs. */

require_once __DIR__ . '/lib.php';
header('Cache-Control: no-store');

function out($d, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json');
  echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}
// Each template's name and image, from its newest version.
function latest_info() {
  static $info = null;
  if ($info === null) {
    $info = [];
    foreach (td_rows('SELECT tpl, xml FROM versions v WHERE id = (SELECT max(id) FROM versions WHERE tpl = v.tpl)') as $r) {
      $n = td_norm(gzuncompress($r['xml']));
      $info[strtolower($r['tpl'])] = ['name' => $n && $n['name'] !== '' ? $n['name'] : $r['tpl'], 'image' => $n['fields']['Repository'] ?? ''];
    }
  }
  return $info;
}
function name_of($tpl) { return latest_info()[strtolower($tpl)]['name'] ?? $tpl; }
function image_of($tpl) { return latest_info()[strtolower($tpl)]['image'] ?? ''; }

$a = $_GET['a'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') post_action($_POST['action'] ?? '');

switch ($a) {
case 'list':
  $ctr = td_containers() ?? (td_meta('containers', []) ?: []);
  $tpls = td_meta('templates', []);
  $auto = td_autostart();
  $all = [];
  foreach (td_rows('SELECT DISTINCT tpl FROM versions UNION SELECT DISTINCT tpl FROM events') as $r) $all[$r['tpl']] = true;
  foreach ($ctr as $n => $_) $all[$n] = true;
  // a container and its template file usually share the name, but not always in the same case
  // (container Calibre-Web, file my-calibre-web.xml): everything is matched without case
  $lc = fn($s) => strtolower($s);
  $last = []; $icons = []; $tplLower = []; $ctrLower = [];
  foreach (td_rows("SELECT tpl, max(ts) AS ts FROM events WHERE kind <> 'first' GROUP BY tpl") as $r) $last[$lc($r['tpl'])] = max($last[$lc($r['tpl'])] ?? 0, (int)$r['ts']);
  foreach (td_rows('SELECT tpl FROM icons') as $r) $icons[$lc($r['tpl'])] = true;
  foreach (array_keys($tpls) as $t) $tplLower[$lc($t)] = true;
  foreach (array_keys($ctr) as $n) $ctrLower[$lc($n)] = $n;
  $list = []; $seen = [];
  foreach (array_keys($all) as $t) {
    $k = $lc($t);
    if (isset($seen[$k])) continue;
    $seen[$k] = true;
    $cn = $ctrLower[$k] ?? null;
    $list[] = [
      'tpl' => $cn ?? $t, 'name' => $cn ?? name_of($t), 'state' => $cn ? $ctr[$cn] : 'gone',
      'template' => isset($tplLower[$k]), 'auto' => $cn ? isset($auto[$cn]) : false,
      'last' => $last[$k] ?? null, 'icon' => isset($icons[$k]), 'image' => image_of($t),
    ];
  }
  usort($list, fn($x, $y) => strcasecmp($x['name'], $y['name']));
  $imp = td_meta('imported', []);
  out(['containers' => $list, 'lastcheck' => td_meta('lastcheck'), 'since' => $imp['oldest'] ?? td_meta('initialized'), 'installed' => td_meta('initialized'),
       'watching' => is_file(TD_RUN . '/watch.pid') && posix_kill((int)@file_get_contents(TD_RUN . '/watch.pid'), 0)]);

case 'events':
  if (isset($_GET['day'])) {   // every change on one day (the "Also changed this day" accordion)
    $day = (string)$_GET['day'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) out(['error' => 'Bad date'], 400);
    $rows = td_rows("SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE date(ts, 'unixepoch', 'localtime') = :d AND kind <> 'first' ORDER BY ts DESC, id DESC", [':d' => $day]);
    foreach ($rows as &$r) { $r['data'] = json_decode($r['data'], true) ?: []; $r['name'] = $r['data']['name'] ?? name_of($r['tpl']); foreach (['id', 'ts', 'version', 'prev'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; }
    unset($r);
    out(['events' => $rows, 'more' => false]);
  }
  $tpl = (string)($_GET['tpl'] ?? '*');
  $before = (int)($_GET['before'] ?? PHP_INT_MAX);
  $limit = 60;
  if ($tpl === '*') {
    $rows = td_rows('SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE ts < :b ORDER BY ts DESC, id DESC LIMIT :l', [':b' => $before, ':l' => $limit + 1]);
  } else {
    if (!td_tpl_ok($tpl)) out(['error' => 'Bad name'], 400);
    $rows = td_rows('SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE (tpl = :t OR lower(tpl) = lower(:t)) AND ts < :b ORDER BY ts DESC, id DESC LIMIT :l', [':t' => $tpl, ':b' => $before, ':l' => $limit + 1]);
  }
  $more = count($rows) > $limit;
  $rows = array_slice($rows, 0, $limit);
  // events at the same second as the last one shown must come in the same page
  if ($more && $rows) {
    $edge = end($rows)['ts'];
    $ids = array_column($rows, 'id');
    $extra = td_rows('SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE ts = :e' . ($tpl === '*' ? '' : ' AND (tpl = :t OR lower(tpl) = lower(:t))') . ' ORDER BY id DESC', $tpl === '*' ? [':e' => $edge] : [':e' => $edge, ':t' => $tpl]);
    foreach ($extra as $x) if (!in_array($x['id'], $ids)) $rows[] = $x;
    $more = (bool)td_db()->querySingle('SELECT 1 FROM events WHERE ts < ' . (int)$edge . ($tpl === '*' ? '' : ' AND lower(tpl) = lower(' . td_q($tpl) . ')') . ' LIMIT 1');
  }
  foreach ($rows as &$r) { $r['data'] = json_decode($r['data'], true) ?: []; $r['name'] = $r['data']['name'] ?? name_of($r['tpl']); foreach (['id', 'ts', 'version', 'prev'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; }
  unset($r);
  out(['events' => $rows, 'more' => $more]);

case 'days':
  $days = [];
  foreach (td_rows("SELECT date(ts, 'unixepoch', 'localtime') AS day, kind, tpl, data FROM events ORDER BY ts DESC") as $r) {
    $d = &$days[$r['day']];
    $d ??= ['day' => $r['day'], 'n' => 0, 'names' => [], 'first' => 0];
    if ($r['kind'] === 'first') { $d['first']++; continue; }
    $d['n']++;
    $nm = (json_decode($r['data'], true) ?: [])['name'] ?? $r['tpl'];
    if (!in_array($nm, $d['names'])) $d['names'][] = $nm;
  }
  unset($d);
  // how many containers existed, and ran, on each recorded day
  foreach (td_rows("SELECT day, count(*) AS n, sum(state = 'running') AS run FROM days GROUP BY day") as $r)
    if (isset($days[$r['day']])) { $days[$r['day']]['ctr'] = (int)$r['n']; $days[$r['day']]['run'] = (int)$r['run']; }
  out(['days' => array_values($days)]);

case 'dayctr':
  $day = (string)($_GET['day'] ?? '');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) out(['error' => 'Bad date'], 400);
  $rows = td_rows('SELECT tpl, state FROM days WHERE day = :d ORDER BY lower(tpl)', [':d' => $day]);
  out(['containers' => array_map(fn($r) => ['tpl' => $r['tpl'], 'name' => $r['tpl'], 'state' => $r['state']], $rows)]);

case 'version':
  $v = td_version($_GET['id'] ?? 0) ?? out(['error' => 'Not found'], 404);
  $n = td_norm($v['xml']);
  foreach ($n['config'] as &$c) if ($c['mask']) $c['value'] = $c['value'] === '' ? '' : '••••';
  unset($c);
  out(['id' => (int)$v['id'], 'tpl' => $v['tpl'], 'ts' => (int)$v['ts'], 'source' => $v['source'], 'norm' => $n]);

case 'xml':
  $v = td_version($_GET['id'] ?? 0) ?? out(['error' => 'Not found'], 404);
  header('Content-Type: application/xml');
  header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $v['tpl']) . '_' . date('Y-m-d_Hi', $v['ts']) . '.xml"');
  echo $v['xml'];
  exit;

case 'versions':
  $tpl = (string)($_GET['tpl'] ?? '');
  if (!td_tpl_ok($tpl)) out(['error' => 'Bad name'], 400);
  out(['versions' => array_map(fn($r) => ['id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'source' => $r['source']],
    td_rows('SELECT id, ts, source FROM versions WHERE tpl = :t ORDER BY ts DESC, id DESC', [':t' => $tpl]))]);

case 'compare':
  $x = td_version($_GET['x'] ?? 0) ?? out(['error' => 'Not found'], 404);
  $y = ($_GET['y'] ?? '') === 'now' ? td_last_version($x['tpl']) : td_version($_GET['y'] ?? 0);
  if (!$y) out(['error' => 'Not found'], 404);
  $a = td_norm($x['xml']); $b = td_norm($y['xml']);
  $rows = [];
  foreach (TD_FIELDS as $tag => $label) $rows[] = [$label, $a['fields'][$tag] ?? '', $b['fields'][$tag] ?? ''];
  $keys = array_unique(array_merge(array_keys($a['config']), array_keys($b['config'])));
  sort($keys);
  foreach ($keys as $k) {
    $c = $b['config'][$k] ?? $a['config'][$k];
    $label = (TD_TYPES[$c['type']] ?? $c['type']) . ' ' . ($c['target'] ?: $c['name']);
    $va = isset($a['config'][$k]) ? ($a['config'][$k]['mask'] ? '••••' : $a['config'][$k]['value']) : null;
    $vb = isset($b['config'][$k]) ? ($b['config'][$k]['mask'] ? '••••' : $b['config'][$k]['value']) : null;
    $differs = ($a['config'][$k]['value'] ?? null) !== ($b['config'][$k]['value'] ?? null) || ($a['config'][$k]['mode'] ?? null) !== ($b['config'][$k]['mode'] ?? null);
    $rows[] = [$label, $va, $vb, $differs];
  }
  foreach ($rows as &$r) if (!isset($r[3])) $r[3] = $r[1] !== $r[2];
  unset($r);
  out(['x' => ['id' => (int)$x['id'], 'ts' => (int)$x['ts']], 'y' => ['id' => (int)$y['id'], 'ts' => (int)$y['ts']], 'rows' => $rows]);

case 'backup':
  out(backup_summary());

case 'overview':
  out(overview());

case 'icon':
  $tpl = (string)($_GET['tpl'] ?? '');
  $png = td_tpl_ok($tpl) ? td_db()->querySingle('SELECT png FROM icons WHERE tpl = ' . td_q($tpl) . ' OR lower(tpl) = lower(' . td_q($tpl) . ') LIMIT 1') : null;
  if (!$png) { http_response_code(404); exit; }
  header('Content-Type: image/png');
  header('Cache-Control: max-age=3600');
  header('X-Content-Type-Options: nosniff');
  echo $png;
  exit;
}
out(['error' => 'Unknown request'], 400);

// --- the containers right now: state, and anything wrong in plain words ------------------------------
function overview() {
  $info = td_inspect();
  if ($info === null) return ['error' => 'Docker isn\'t running.'];
  $auto = td_autostart();
  $health = td_meta('health', []);
  $files = [];
  foreach (glob(TD_TEMPLATES . '/my-*.xml') ?: [] as $f) if ($t = td_tpl_of($f)) $files[strtolower($t)] = $f;
  $hist = [];
  foreach (td_rows('SELECT DISTINCT tpl FROM versions') as $r) $hist[strtolower($r['tpl'])] = $r['tpl'];
  $icons = [];
  foreach (td_rows('SELECT tpl FROM icons') as $r) $icons[strtolower($r['tpl'])] = true;
  $now = time(); $list = [];
  foreach ($info as $name => $c) {
    $k = strtolower($name);
    $why = []; $level = 'ok';
    if ($c['running']) {
      if ($c['health'] === 'unhealthy') { $why[] = "Its own health check has failed " . ($c['streak'] > 1 ? "$c[streak] times in a row" : 'its last test') . '.'; $level = 'sick'; }
      $r = $health[$name]['r'] ?? [];
      $delta = $r ? end($r)[1] - $r[0][1] : 0;
      if ($delta >= 3) { $why[] = "It restarted $delta times in the last hour."; $level = 'sick'; }
      if (($health[$name]['w'] ?? 0) >= 2) {
        preg_match('#:(\d+)#', str_replace('[IP]', 'x', $c['webui']), $p);
        $why[] = 'Its WebUI' . ($p ? " (port $p[1])" : '') . ' isn\'t answering.'; $level = 'sick';
      }
    } elseif ($c['restarting'] || $c['status'] === 'restarting') { $why[] = 'It keeps restarting: it starts, then stops again.'; $level = 'sick'; }
    else {
      if (isset($auto[$name])) { $why[] = 'It\'s stopped, but set to start automatically.'; $level = 'amber'; }
      if ($c['exit'] !== 0 && $c['exit'] !== 137 && $c['exit'] !== 143 && $c['finished']) $why[] = "It stopped with an error (exit code $c[exit]) on " . date('M j, H:i', $c['finished']) . '.';
    }
    $state = $c['running'] ? 'running' : ($c['status'] === 'paused' ? 'paused' : ($c['restarting'] ? 'restarting' : 'stopped'));
    $list[] = [
      'name' => $name, 'tpl' => $hist[$k] ?? $name, 'id' => $c['id'], 'state' => $state, 'auto' => isset($auto[$name]),
      'level' => $level, 'why' => $why, 'since' => $c['running'] ? $c['started'] : $c['finished'], 'image' => $c['image'],
      'webui' => $c['webui'], 'ip' => $c['ip'], 'shell' => $c['shell'], 'icon' => isset($icons[$k]),
      'edit' => isset($files[$k]) ? '/Docker/UpdateContainer?xmlTemplate=edit:' . rawurlencode($files[$k]) : null,
    ];
  }
  usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
  $count = fn($f) => count(array_filter($list, $f));
  return ['containers' => $list, 'running' => $count(fn($x) => $x['state'] === 'running'), 'stopped' => $count(fn($x) => $x['state'] !== 'running'),
          'amber' => $count(fn($x) => $x['level'] === 'amber'), 'sick' => $count(fn($x) => $x['level'] === 'sick'), 'checked' => td_meta('lastcheck')];
}

// --- Appdata Backup, summarised ---------------------------------------------------------------
function backup_summary() {
  if (!is_file(TD_AB_CONFIG)) return ['installed' => false];
  $cfg = json_decode(@file_get_contents(TD_AB_CONFIG), true) ?: [];
  $status = json_decode(@file_get_contents(TD_AB_STATUS), true) ?: [];
  $dest = rtrim($cfg['destination'] ?? '', '/');
  $sizes = [];
  foreach ($status['sets'] ?? [] as $s) $sizes[$s['date']] = (int)($s['size'] ?? 0);
  $sets = [];
  $mounted = $dest !== '' && is_dir($dest);
  if ($mounted) foreach (glob("$dest/ab_*", GLOB_ONLYDIR) ?: [] as $d)
    if (preg_match('/ab_(\d{8})_(\d{6})(-failed)?$/', $d, $m))
      $sets[] = ['day' => date('Y-m-d', strtotime($m[1])), 'ok' => empty($m[3]), 'size' => $sizes["$m[1]_$m[2]"] ?? null, 'dir' => $d];
  usort($sets, fn($a, $b) => strcmp($b['day'], $a['day']));
  $nights = [];
  foreach (td_rows('SELECT day, state, msg, size, duration FROM ab ORDER BY day DESC LIMIT 60') as $r) $nights[$r['day']] = $r;
  // one square per set kept (what can still be restored), counting back from last night
  $n = max(1, min(14, count($sets) ?: (int)($cfg['keepMinBackups'] ?? 7)));
  $squares = [];
  for ($i = $n - 1; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i day"));
    $r = $nights[$day] ?? null;
    $squares[] = ['day' => $day, 'state' => $r['state'] ?? 'none', 'msg' => $r['msg'] ?? '', 'size' => isset($r['size']) ? (int)$r['size'] : null];
  }
  // the latest good set, and the run of failed nights since
  $good = null;
  foreach ($sets as $s) if ($s['ok']) { $good = $s; break; }
  $failedRun = 0; $lastMsg = '';
  foreach ($nights as $day => $r) { if ($r['state'] !== 'failed') break; $failedRun++; if ($lastMsg === '') $lastMsg = $r['msg']; }
  $latest = $sets[0] ?? null;
  $big = [];
  if ($latest) {
    foreach (glob($latest['dir'] . '/*.tar*') ?: [] as $f) $big[] = [preg_replace('/\.tar(\.\w+)?$/', '', basename($f)), filesize($f)];
    usort($big, fn($a, $b) => $b[1] <=> $a[1]);
  }
  $apps = $latest ? count(glob($latest['dir'] . '/*.tar*') ?: []) : 0;
  return [
    'installed' => true, 'destination' => $dest, 'mounted' => $mounted,
    'free' => $mounted ? @disk_free_space($dest) : null, 'sets' => array_map(fn($s) => array_diff_key($s, ['dir' => 1]), $sets),
    'keepMin' => (int)($cfg['keepMinBackups'] ?? 0), 'olderThan' => (int)($cfg['deleteBackupsOlderThan'] ?? 0),
    'squares' => $squares, 'good' => $good ? array_diff_key($good, ['dir' => 1]) + ['duration' => $nights[$good['day']]['duration'] ?? null] : null,
    'failedRun' => $failedRun, 'lastMsg' => $lastMsg, 'apps' => $apps, 'biggest' => array_slice($big, 0, 5),
    'log' => array_slice(@file(TD_AB_LOG, FILE_IGNORE_NEW_LINES) ?: [], 0, 400),
  ];
}

// --- the few things that change anything ----------------------------------------------------------
function post_action($action) {
  $capture = escapeshellarg(__DIR__ . '/capture.php');
  if ($action === 'check') { exec("php $capture --scan 2>&1"); out(['ok' => true]); }
  if ($action === 'restore' || $action === 'undo') {
    if ($action === 'undo') {
      $ev = td_rows("SELECT tpl, prev FROM events WHERE id = :i AND kind = 'restored'", [':i' => (int)($_POST['event'] ?? 0)]);
      if (!$ev || !$ev[0]['prev']) out(['error' => 'Nothing to undo.'], 404);
      $id = (int)$ev[0]['prev']; $undo = true;
    } else { $id = (int)($_POST['id'] ?? 0); $undo = false; }
    $v = td_version($id) ?? out(['error' => 'That version no longer exists.'], 404);
    $tpl = $v['tpl'];
    if (!td_tpl_ok($tpl) || !td_norm($v['xml'])) out(['error' => 'That version can\'t be restored.'], 400);
    exec("php $capture --scan 2>&1");   // today's template is in the history before it is replaced
    $lock = fopen(TD_RUN . '/capture.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) out(['error' => 'Busy, try again.'], 503);
    try {
      $cur = td_last_version($tpl);
      $norm = td_norm($v['xml']); $hash = td_hash($norm);
      $file = td_tpl_file($tpl);
      if ($cur && $cur['hash'] === $hash && is_file($file)) out(['ok' => true, 'same' => true, 'edit' => edit_url($file)]);
      // write next to it, then swap in one step, so the template is never half written
      $tmp = TD_TEMPLATES . '/.td-' . bin2hex(random_bytes(6)) . '.tmp';
      if (@file_put_contents($tmp, $v['xml']) !== strlen($v['xml']) || !@rename($tmp, $file)) { @unlink($tmp); out(['error' => 'Could not write the template to the flash drive.'], 500); }
      $now = time();
      $vid = td_add_version($tpl, $now, $hash, $v['xml'], 'restore');
      $changes = $cur ? td_diff(td_norm($cur['xml']), $norm) : [];
      td_add_event($now, $tpl, 'restored', ['name' => $norm['name'], 'changes' => $changes, 'to' => (int)$v['ts'], 'undo' => $undo], $vid, $cur ? (int)$cur['id'] : null);
      $tpls = td_meta('templates', []); $tpls[$tpl] = true; td_set_meta('templates', $tpls);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    out(['ok' => true, 'edit' => edit_url($file)]);
  }
  out(['error' => 'Unknown action'], 400);
}
function edit_url($file) { return '/Docker/UpdateContainer?xmlTemplate=edit:' . rawurlencode($file); }
