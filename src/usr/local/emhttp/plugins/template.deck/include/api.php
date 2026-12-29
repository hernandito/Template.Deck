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
// Everything but the settings (on the flash drive) reads the history in appdata, which is only
// there while the array runs: answer plainly instead of touching /mnt (see td_storage_ready).
if (!in_array($_GET['a'] ?? ($_POST['action'] ?? ''), ['settings'], true) && !td_storage_ready())
  out(['error' => 'Template Deck needs the array to be started: its history is kept in appdata.', 'notReady' => true], 503);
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
  $forgot = td_forgotten();
  foreach (array_keys($all) as $t) {
    $k = $lc($t);
    if (isset($seen[$k])) continue;
    $seen[$k] = true;
    $cn = $ctrLower[$k] ?? null;
    if (!$cn && !isset($tplLower[$k]) && isset($forgot[$k])) continue;   // removed from the lists; only in All changes
    $list[] = [
      'tpl' => $cn ?? $t, 'name' => $cn ?? name_of($t), 'state' => $cn ? $ctr[$cn] : 'gone',
      'template' => isset($tplLower[$k]), 'auto' => $cn ? isset($auto[$cn]) : false,
      'last' => $last[$k] ?? null, 'icon' => isset($icons[$k]), 'image' => image_of($t),
    ];
  }
  usort($list, fn($x, $y) => strcasecmp($x['name'], $y['name']));
  $imp = td_meta('imported', []);
  out(['containers' => $list, 'lastcheck' => td_meta('lastcheck'), 'since' => $imp['oldest'] ?? td_meta('initialized'), 'installed' => td_meta('initialized'), 'appdata' => td_appdata(),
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
  // one container's history, or all of it; in All changes, q narrows it to the apps whose name matches
  $where = []; $p = [];
  if ($tpl !== '*') {
    if (!td_tpl_ok($tpl)) out(['error' => 'Bad name'], 400);
    $where[] = '(tpl = :t OR lower(tpl) = lower(:t))'; $p[':t'] = $tpl;
  } elseif (($q = trim((string)($_GET['q'] ?? ''))) !== '') {
    $where[] = "(lower(tpl) LIKE :q ESCAPE '\\' OR lower(coalesce(json_extract(data, '$.name'), '')) LIKE :q ESCAPE '\\')";
    $p[':q'] = '%' . addcslashes(strtolower($q), '%_\\') . '%';
  }
  $cond = $where ? ' AND ' . implode(' AND ', $where) : '';
  $rows = td_rows("SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE ts < :b$cond ORDER BY ts DESC, id DESC LIMIT :l", $p + [':b' => $before, ':l' => $limit + 1]);
  $more = count($rows) > $limit;
  $rows = array_slice($rows, 0, $limit);
  // events at the same second as the last one shown must come in the same page
  if ($more && $rows) {
    $edge = end($rows)['ts'];
    $ids = array_column($rows, 'id');
    $extra = td_rows("SELECT id, ts, tpl, kind, version, prev, data FROM events WHERE ts = :e$cond ORDER BY id DESC", $p + [':e' => $edge]);
    foreach ($extra as $x) if (!in_array($x['id'], $ids)) $rows[] = $x;
    $more = (bool)td_rows("SELECT 1 FROM events WHERE ts < :e$cond LIMIT 1", $p + [':e' => $edge]);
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

case 'settings':
  out(td_settings());

case 'backup':
  out(backup_summary());

case 'overview':
  out(overview());

case 'checks':
  // kept for 10 minutes (in RAM), unless templates, appdata folders or containers changed since,
  // or the page asks for a fresh one after an action
  exec('docker ps -a --format "{{.Names}}" 2>/dev/null', $names, $rc);
  $docker = $rc === 0;   // without Docker's list every installed app looks removed, so the page says so
  $key = md5(($docker ? '' : 'off|') . implode(',', $names) . '|' . @filemtime(TD_TEMPLATES) . '|' . @filemtime(td_appdata()));
  $cache = TD_RUN . '/checks.json';
  if (empty($_GET['fresh']) && is_file($cache) && filemtime($cache) > time() - 600) {
    $c = json_decode((string)@file_get_contents($cache), true);
    if (($c['key'] ?? '') === $key) { $c['data']['missing'] = missing_folders(); out($c['data']); }
  }
  $data = checks() + ['docker' => $docker];
  if (!is_dir(TD_RUN)) @mkdir(TD_RUN, 0755, true);
  @file_put_contents($cache, json_encode(['key' => $key, 'data' => $data]));
  out($data);

case 'folder':   // size and contents of one appdata folder (the Cleanup card, on demand)
  $name = (string)($_GET['name'] ?? '');
  $c = cleanup_candidates()[$name] ?? out(['error' => 'Not a folder Template Deck would list.'], 404);
  $path = td_appdata() . "/$name";
  exec('timeout 20 du -sb ' . escapeshellarg($path) . ' 2>/dev/null', $o1);
  exec('timeout 20 find ' . escapeshellarg($path) . ' -xdev -type f 2>/dev/null | wc -l', $o2);
  $top = [];
  foreach (array_slice(scandir($path) ?: [], 2, 8) as $f) $top[] = $f . (is_dir("$path/$f") ? '/' : '');
  out(['name' => $name, 'bytes' => (int)explode("\t", $o1[0] ?? '0')[0], 'files' => (int)($o2[0] ?? 0), 'changed' => @filemtime($path), 'top' => $top, 'docker' => td_containers() !== null] + $c);

case 'icon':
  $tpl = (string)($_GET['tpl'] ?? '');
  // unRAID's own copy first, then the exact name
  $r = td_tpl_ok($tpl) ? td_rows('SELECT png, hash, mime FROM icons WHERE tpl = :t OR lower(tpl) = lower(:t)
    ORDER BY (src IS NULL OR src = \'local\') DESC, tpl = :t DESC LIMIT 1', [':t' => $tpl]) : [];
  if (!$r || !$r[0]['png']) { http_response_code(404); exit; }
  $etag = '"' . $r[0]['hash'] . '"';
  header('ETag: ' . $etag);
  header('Cache-Control: private, max-age=86400, must-revalidate');
  if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
  $svg = $r[0]['mime'] === 'image/svg+xml';
  header('Content-Type: ' . ($svg ? 'image/svg+xml' : 'image/png'));
  header('X-Content-Type-Options: nosniff');
  // an SVG is shown only as an image; opened on its own it can't run anything
  if ($svg) header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
  echo $r[0]['png'];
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
      'webui' => $c['webui'], 'ip' => $c['ip'], 'shell' => $c['shell'], 'icon' => isset($icons[$k]), 'update' => td_has_update($c['image']),
      'edit' => isset($files[$k]) ? '/Docker/UpdateContainer?xmlTemplate=edit:' . rawurlencode($files[$k]) : null,
    ];
  }
  usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
  $count = fn($f) => count(array_filter($list, $f));
  return ['containers' => $list, 'running' => $count(fn($x) => $x['state'] === 'running'), 'stopped' => $count(fn($x) => $x['state'] !== 'running'),
          'amber' => $count(fn($x) => $x['level'] === 'amber'), 'sick' => $count(fn($x) => $x['level'] === 'sick'), 'updates' => $count(fn($x) => $x['update']), 'checked' => td_meta('lastcheck')];
}

// --- Template check ---------------------------------------------------------------------------
// The installed containers' templates (name => norm), matched to containers without case.
function installed_templates() {
  $ctr = td_containers() ?? [];
  $lower = [];
  foreach (array_keys($ctr) as $n) $lower[strtolower($n)] = $n;
  $out = [];
  foreach (glob(TD_TEMPLATES . '/my-*.xml') ?: [] as $f) {
    $t = td_tpl_of($f);
    if (!$t) continue;
    $n = td_norm(@file_get_contents($f));
    if (!$n) continue;
    $cn = $lower[strtolower($t)] ?? $lower[strtolower($n['name'])] ?? null;
    $out[$t] = ['norm' => $n, 'container' => $cn, 'file' => $f];
  }
  return $out;
}
function checks() {
  $tpls = installed_templates();
  // 1. a host port mapped by two containers
  $ports = [];
  foreach ($tpls as $t => $x) {
    if (!$x['container']) continue;
    $net = $x['norm']['fields']['Network'];
    foreach ($x['norm']['config'] as $c) {
      if ($c['type'] !== 'Port') continue;
      $host = $net === 'host' ? $c['target'] : ($net === 'bridge' || $net === '' ? $c['value'] : '');
      if ($host === '' || !ctype_digit($host)) continue;
      $ports[$host . '/' . ($c['mode'] ?: 'tcp')][$x['container']] = true;
    }
  }
  $dupes = [];
  foreach ($ports as $p => $who) if (count($who) > 1) $dupes[] = ['port' => $p, 'containers' => array_keys($who)];
  // 2. a folder that doesn't exist
  $missing = missing_folders($tpls);
  // 3. templates with no container, and the archived ones
  $unused = [];
  foreach ($tpls as $t => $x) if (!$x['container']) $unused[] = template_card($t, $x['norm'], false);
  foreach (td_rows('SELECT tpl, ts, xml FROM archive ORDER BY lower(tpl)') as $r) {
    $n = td_norm(gzuncompress($r['xml']));
    if ($n) $unused[] = template_card($r['tpl'], $n, true, (int)$r['ts']);
  }
  usort($unused, fn($a, $b) => [$a['archived'], strtolower($a['name'])] <=> [$b['archived'], strtolower($b['name'])]);
  // 4. appdata folders no app uses
  $folders = [];
  foreach (cleanup_candidates() as $name => $c) $folders[] = ['name' => $name] + $c;
  return ['ports' => $dupes, 'missing' => $missing, 'unused' => $unused, 'folders' => $folders];
}
// The folders a container maps that don't exist. Cheap, so always checked fresh (folders can vanish at
// any time, the mover removes empty ones), even when the rest of Template check comes from its 10-minute copy.
function missing_folders($tpls = null) {
  $tpls ??= installed_templates();
  $missing = [];
  foreach ($tpls as $t => $x) {
    if (!$x['container']) continue;
    foreach ($x['norm']['config'] as $c)
      if ($c['type'] === 'Path' && str_starts_with($c['value'], '/mnt/') && !file_exists($c['value']))
        $missing[] = ['container' => $x['container'], 'path' => $c['value'], 'target' => $c['target'], 'edit' => edit_url($x['file'])];
  }
  return $missing;
}
function template_card($tpl, $n, $archived, $ts = null) {
  $last = td_db()->querySingle('SELECT max(day) FROM days WHERE lower(tpl) = lower(' . td_q($n['name'] ?: $tpl) . ')');
  $folder = null;
  foreach ($n['config'] as $c) if ($c['type'] === 'Path' && ($f = td_folder_of($c['value'])) !== null) { $folder = $f; break; }
  $ov = '';
  $v = td_last_version($tpl);
  if ($v && ($x = @simplexml_load_string($v['xml'], 'SimpleXMLElement', LIBXML_NONET))) $ov = trim(strip_tags(html_entity_decode((string)$x->Overview, ENT_QUOTES | ENT_HTML5)));
  // its folder only when nothing else uses it (Plex-Debrid maps PlexMediaServer, which Plex uses)
  return ['tpl' => $tpl, 'file' => "my-$tpl.xml", 'name' => $n['name'] ?: $tpl, 'image' => $n['fields']['Repository'], 'archived' => $archived, 'archivedAt' => $ts,
          'overview' => mb_substr(preg_replace('/\s+/', ' ', $ov), 0, 260), 'lastSeen' => $last,
          'folder' => $folder && isset(cleanup_candidates()[$folder]) ? $folder : null, 'version' => $v ? (int)$v['id'] : null];
}

// Appdata folders that nothing points at. Evidence, strongest first, and only the last two are listed:
//   an installed container maps it · a plugin's own files or settings name it · a User Script names it ·
//   it is a git repository · you said keep it (here, or in Appdata Cleanup Plus) · Template Deck's own
//   -> stale: only a template with no container (or an old version of one) maps it · unknown: nothing does
function cleanup_candidates() {
  static $out = null;
  if ($out !== null) return $out;
  $base = td_appdata();
  $dirs = array_values(array_filter(scandir($base) ?: [], fn($d) => $d[0] !== '.' && is_dir("$base/$d") && !is_link("$base/$d")));
  $used = ['template.deck' => true];
  // every container's mounted folders, in one docker call (one call per container took seconds)
  exec('docker ps -aq 2>/dev/null', $ids);
  if ($ids) {
    exec('docker inspect --format "{{range .Mounts}}{{.Source}}\n{{end}}" ' . implode(' ', array_map('escapeshellarg', $ids)) . ' 2>/dev/null', $mounts, $rc);
    if ($rc !== 0) return $out = [];
    foreach ($mounts as $m) if (($f = td_folder_of($m)) !== null) $used[$f] = true;
  }
  $stale = [];
  foreach (installed_templates() as $t => $x)
    foreach ($x['norm']['config'] as $c) if ($c['type'] === 'Path' && ($f = td_folder_of($c['value'])) !== null) { if ($x['container']) $used[$f] = true; else $stale[$f] = $x['norm']['name'] ?: $t; }
  foreach (td_rows('SELECT tpl, xml FROM versions') as $r) {
    $n = td_norm(gzuncompress($r['xml']));
    foreach ($n['config'] ?? [] as $c) if ($c['type'] === 'Path' && ($f = td_folder_of($c['value'])) !== null && !isset($stale[$f])) $stale[$f] = $n['name'] ?: $r['tpl'];
  }
  // plugins (Appdata Cleanup Plus's settings hold your keep list, not real use: counted as "keep")
  $text = '';
  foreach (glob('/var/log/plugins/*.plg') ?: [] as $l) {
    $p = basename($l, '.plg');
    if ($p === 'appdata.cleanup.plus') continue;
    foreach (["/usr/local/emhttp/plugins/$p", "/boot/config/plugins/$p"] as $d) {
      if (!is_dir($d)) continue;
      $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS));
      foreach ($it as $f) if ($f->isFile() && $f->getSize() < 2e6 && preg_match('/\.(php|page|sh|cfg|json|js|ini|conf|plg)$/', $f->getFilename())) $text .= file_get_contents($f->getPathname()) . "\n";
    }
    foreach ($dirs as $d) if (strcasecmp($d, $p) === 0) $used[$d] = true;
  }
  foreach (glob('/boot/config/plugins/user.scripts/scripts/*/script') ?: [] as $s) $text .= file_get_contents($s) . "\n";
  $keep = '';
  foreach (glob('/boot/config/plugins/appdata.cleanup.plus/*') ?: [] as $f) if (is_file($f)) $keep .= file_get_contents($f);
  $mine = td_meta('keepFolders', []);
  $out = [];
  foreach ($dirs as $d) {
    if (isset($used[$d]) || isset($mine[$d]) || is_dir("$base/$d/.git")) continue;
    $re = '#' . preg_quote(basename($base), '#') . '/' . preg_quote($d, '#') . '\b#';
    if (preg_match($re, $text) || preg_match($re, $keep)) continue;
    $out[$d] = isset($stale[$d]) ? ['kind' => 'stale', 'app' => $stale[$d]] : ['kind' => 'unknown', 'app' => null];
  }
  ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
  return $out;
}

// --- Appdata Backup, summarised ---------------------------------------------------------------
function backup_summary() {
  if (!td_ab_installed() || td_settings()['backupstrip'] === 'no') return ['installed' => false];   // not used, or hidden in Options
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
  // the latest good run in detail, from its own folder: when it ran, apps saved and skipped, the flash
  $run = null;
  if ($good) {
    $log = @file($good['dir'] . '/backup.log', FILE_IGNORE_NEW_LINES) ?: [];
    // times exactly as the log writes them (the server's local time), and the seconds between them
    $start = null; $end = null; $skipped = [];
    foreach ($log as $l) {
      if (preg_match('/^\[(\d\d)\.(\d\d)\.(\d{4}) (\d\d:\d\d):(\d\d)\]/', $l, $m)) { $t = ["$m[3]-$m[2]-$m[1] $m[4]:$m[5]", $m[4]]; $start ??= $t; $end = $t; }
      if (preg_match('/^\[[^\]]+\]\[[^\]]+\]\[([^\]]+)\] .*Skipping\./u', $l, $m)) $skipped[$m[1]] = true;
    }
    $secs = $start && $end ? (new DateTime($end[0], new DateTimeZone('UTC')))->getTimestamp() - (new DateTime($start[0], new DateTimeZone('UTC')))->getTimestamp() : null;
    $run = ['from' => $start[1] ?? null, 'to' => $end[1] ?? null, 'secs' => $secs, 'apps' => count(glob($good['dir'] . '/*.tar*') ?: []),
      'flash' => (bool)glob($good['dir'] . '/*boot-backup*'), 'skipped' => array_keys($skipped)];
  }
  $kept = array_sum(array_map(fn($s) => (int)($s['size'] ?? 0), $sets));
  return [
    'installed' => true, 'destination' => $dest, 'mounted' => $mounted,
    'free' => $mounted ? @disk_free_space($dest) : null, 'sets' => array_map(fn($s) => array_diff_key($s, ['dir' => 1]), $sets),
    'keepMin' => (int)($cfg['keepMinBackups'] ?? 0), 'olderThan' => (int)($cfg['deleteBackupsOlderThan'] ?? 0),
    'squares' => $squares, 'good' => $good ? array_diff_key($good, ['dir' => 1]) + ['duration' => $nights[$good['day']]['duration'] ?? null] : null,
    'failedRun' => $failedRun, 'lastMsg' => $lastMsg, 'apps' => $apps, 'biggest' => array_slice($big, 0, 5),
    'run' => $run, 'keptBytes' => $kept,
    'log' => array_slice(@file(TD_AB_LOG, FILE_IGNORE_NEW_LINES) ?: [], 0, 400),
  ];
}

// --- the few things that change anything ----------------------------------------------------------
function post_action($action) {
  $capture = escapeshellarg(__DIR__ . '/capture.php');
  if ($action === 'check') { exec("php $capture --scan 2>&1"); out(['ok' => true]); }
  if ($action === 'settings') {
    $s = td_settings();
    foreach (array_keys(TD_SETTING_VALUES) as $k) if (isset($_POST[$k])) $s[$k] = (string)$_POST[$k];   // unknown values fall back to the default
    if (!td_save_settings($s)) out(['error' => 'Could not save the settings to the flash drive.'], 500);
    td_set_meta('pruned', '');   // a new "Keep history for" applies at the next check
    out(['ok' => true] + td_settings($s));
  }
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
      if (!td_write_template($file, $v['xml'])) out(['error' => 'Could not write the template to the flash drive.'], 500);
      $now = time();
      $vid = td_add_version($tpl, $now, $hash, $v['xml'], 'restore');
      $changes = $cur ? td_diff(td_norm($cur['xml']), $norm) : [];
      td_add_event($now, $tpl, 'restored', ['name' => $norm['name'], 'changes' => $changes, 'to' => (int)$v['ts'], 'undo' => $undo], $vid, $cur ? (int)$cur['id'] : null);
      $tpls = td_meta('templates', []); $tpls[$tpl] = true; td_set_meta('templates', $tpls);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    out(['ok' => true, 'edit' => edit_url($file)]);
  }
  if (in_array($action, ['archive', 'unarchive', 'reinstall', 'delforever', 'deltemplate', 'forget'], true)) {
    $tpl = (string)($_POST['tpl'] ?? '');
    if (!td_tpl_ok($tpl)) out(['error' => 'Bad name.'], 400);
    $file = td_tpl_file($tpl);
    $arch = td_rows('SELECT xml FROM archive WHERE tpl = :t', [':t' => $tpl]);
    $lock = fopen(TD_RUN . '/capture.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) out(['error' => 'Busy, try again.'], 503);
    try {
      $now = time();
      if ($action === 'archive') {
        if (!is_file($file)) out(['error' => 'That template is no longer in Add Container\'s list.'], 404);
        $n = td_norm(@file_get_contents($file));
        foreach (array_keys(td_containers() ?? []) as $c) if (strcasecmp($c, $tpl) === 0 || ($n && strcasecmp($c, $n['name']) === 0)) out(['error' => "$c still exists, so its template stays."], 409);
        $xml = file_get_contents($file);
        td_take($tpl, $xml, $now, 'scan');   // its newest version is in the history first
        $st = td_db()->prepare('INSERT INTO archive (tpl, ts, xml) VALUES (:t, :ts, :x) ON CONFLICT(tpl) DO UPDATE SET ts = excluded.ts, xml = excluded.xml');
        $st->bindValue(':t', $tpl); $st->bindValue(':ts', $now, SQLITE3_INTEGER); $st->bindValue(':x', gzcompress($xml, 9), SQLITE3_BLOB); $st->execute();
        if (!@unlink($file)) { td_db()->exec('DELETE FROM archive WHERE tpl = ' . td_q($tpl)); out(['error' => 'Could not remove it from the flash drive.'], 500); }
        td_add_event($now, $tpl, 'archived', ['name' => $n['name'] ?? $tpl, 'note' => 'Moved out of Add Container\'s list. Kept here, with its icon.']);
        $t = td_meta('templates', []); unset($t[$tpl]); td_set_meta('templates', $t);
        out(['ok' => true]);
      }
      // delete a template whose container is gone: the file leaves the flash drive; its history stays here,
      // so any version can still be restored
      // Delete template (a file on the flash drive, or a copy archived here; "delforever" does the same now),
      // and Remove from list (its template is already gone). Either way the app leaves every list;
      // its history stays in All changes, with the deletion logged.
      if ($action === 'deltemplate' || $action === 'delforever' || $action === 'forget') {
        // Remove from list never deletes a template: while one exists, that's Delete template's job
        if ($action === 'forget' && (is_file($file) || $arch)) out(['error' => 'It still has a template. Use Delete template instead.'], 409);
        $xml = is_file($file) ? file_get_contents($file) : ($arch ? gzuncompress($arch[0]['xml']) : null);
        $n = $xml !== null ? td_norm($xml) : null;
        $name = $n['name'] ?? (td_last_version($tpl) ? (td_norm(td_last_version($tpl)['xml'])['name'] ?? $tpl) : $tpl);
        foreach (array_keys(td_containers() ?? []) as $c) if (strcasecmp($c, $tpl) === 0 || strcasecmp($c, $name) === 0) out(['error' => "$c still exists, so it stays."], 409);
        if ($action !== 'forget' && $xml === null) out(['error' => 'That template is no longer on the flash drive.'], 404);
        if ($xml !== null) td_take($tpl, $xml, $now, 'scan');   // its newest version is in the history first
        if (is_file($file) && !@unlink($file)) out(['error' => 'Could not remove it from the flash drive.'], 500);
        if ($arch) td_db()->exec('DELETE FROM archive WHERE tpl = ' . td_q($tpl));
        $what = $xml !== null ? 'Template deleted' : 'Removed from the list';
        td_add_event($now, $tpl, $xml !== null ? 'template_deleted' : 'forgotten', ['name' => $name, 'note' => "$what with Template Deck. It no longer appears in Template Deck's lists; its history stays here in All changes."]);
        $t = td_meta('templates', []); unset($t[$tpl]); td_set_meta('templates', $t);
        td_forget([$tpl, $name]);
        out(['ok' => true]);
      }
      if (!$arch) {
        if ($action === 'reinstall' && is_file($file)) out(['ok' => true, 'url' => '/Docker/AddContainer?xmlTemplate=user:' . rawurlencode($file)]);
        out(['error' => 'That template isn\'t in the archive.'], 404);
      }
      $xml = gzuncompress($arch[0]['xml']);
      // unarchive or reinstall: put the file back (never over one that is already there)
      if (is_file($file)) out(['error' => 'A template with that name is already in Add Container\'s list.'], 409);
      if (!td_write_template($file, $xml)) out(['error' => 'Could not write the template to the flash drive.'], 500);
      td_db()->exec('DELETE FROM archive WHERE tpl = ' . td_q($tpl));
      $n = td_norm($xml);
      td_add_event($now, $tpl, 'unarchived', ['name' => $n['name'] ?? $tpl, 'note' => 'Back in Add Container\'s list.']);
      $t = td_meta('templates', []); $t[$tpl] = true; td_set_meta('templates', $t);
      out(['ok' => true, 'url' => $action === 'reinstall' ? '/Docker/AddContainer?xmlTemplate=user:' . rawurlencode($file) : null]);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
  }
  if ($action === 'keepfolder' || $action === 'delfolder') {
    $name = (string)($_POST['name'] ?? '');
    // the page sends nodocker once its warning has said that Docker isn't running
    if ($action === 'delfolder' && empty($_POST['nodocker']) && td_containers() === null) out(['error' => 'Docker stopped running after this window opened. Nothing was deleted; pick the folder again.'], 409);
    if (!isset(cleanup_candidates()[$name])) out(['error' => 'Template Deck no longer lists that folder, so it was left alone.'], 409);
    if ($action === 'keepfolder') { $k = td_meta('keepFolders', []); $k[$name] = time(); td_set_meta('keepFolders', $k); out(['ok' => true]); }
    $base = realpath(td_appdata());
    $path = "$base/$name";
    if (is_link($path) || realpath($path) === false || dirname(realpath($path)) !== $base) out(['error' => 'That folder isn\'t directly inside appdata, so it was left alone.'], 409);
    // refuse while a program still has files open in it (fuser answers 0 when something uses it)
    exec('fuser -s -m ' . escapeshellarg($path) . ' 2>/dev/null', $o, $rc);
    if ($rc === 0) out(['error' => 'Something is still using that folder (a container or program has files open in it), so it was left alone.'], 409);
    // delete inside out; links are removed, never followed; stays on this one file system
    $dev = stat($path)['dev'];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    $failed = 0;
    foreach ($it as $f) {
      $p = $f->getPathname();
      if (is_link($p)) { @unlink($p) || $failed++; continue; }
      if (@lstat($p)['dev'] !== $dev) { $failed++; continue; }
      $f->isDir() ? (@rmdir($p) || $failed++) : (@unlink($p) || $failed++);
    }
    if (!$failed) @rmdir($path) || $failed++;
    td_log("appdata folder $name deleted from Template Deck" . ($failed ? " ($failed items could not be removed)" : ''));
    out($failed ? ['error' => "Deleted, except $failed items that couldn't be removed (still in use?)."] : ['ok' => true]);
  }
  out(['error' => 'Unknown action'], 400);
}
function edit_url($file) { return '/Docker/UpdateContainer?xmlTemplate=edit:' . rawurlencode($file); }
