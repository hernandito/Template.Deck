<?php
/* Template Deck: shared code for the capture script (capture.php) and the page's data (api.php).
 *
 * Everything Template Deck knows lives in one SQLite file in appdata (td_db()):
 *   versions  every distinct version of each Docker template (the XML, compressed), stored only
 *             when something that matters changed (td_norm decides what matters)
 *   events    what happened and when: a template changed, was restored, first seen, added or
 *             removed; a container installed or removed; autostart / auto-update turned on or off
 *   days      which containers existed on each day, and whether they ran
 *   icons     each container's icon, so removed ones still show theirs
 *   ab        how each night's Appdata Backup run went
 *   meta      small key/value state (what the last check saw)
 * A template is known by its file name in unRAID's templates folder: my-Plex.xml is "Plex". */

const TD_TEMPLATES = '/boot/config/plugins/dockerMan/templates-user';
const TD_FLASH     = '/boot/config/plugins/template.deck';
const TD_RUN       = '/var/run/template.deck';
const TD_AUTOSTART = '/var/lib/docker/unraid-autostart';
const TD_ICONS     = '/var/lib/docker/unraid/images';
const TD_AB_CONFIG = '/boot/config/plugins/appdata.backup/config.json';
const TD_AB_STATUS = '/boot/config/plugins/appdata.backup/status.json';
const TD_AB_LOG    = '/tmp/appdata.backup/ab.log';
const TD_AB_PLG    = '/var/log/plugins/appdata.backup.plg';

// Appdata Backup counts as in use only while the plugin is installed AND has its settings; settings
// left on the flash drive after removing it don't count
function td_ab_installed() { return file_exists(TD_AB_PLG) && is_file(TD_AB_CONFIG); }

// Template Deck's own options, in the plugin's folder on the flash drive (read on every page by the
// Docker page button, so a small file rather than the database). Only known keys and values are kept.
const TD_SETTINGS = '/boot/config/plugins/template.deck/settings.cfg';
//   dockerbutton  yes|no   a Template Deck button on the Docker page
//   backupstrip   yes|no   the Appdata Backup strip on Template Deck's page
//   keep          0|1|2|5  years of history to keep (0 = forever)
const TD_SETTING_VALUES = ['dockerbutton' => ['yes', 'no'], 'backupstrip' => ['yes', 'no'], 'keep' => ['0', '1', '2', '5']];
function td_settings(array $s = null) {
  $s ??= @parse_ini_file(TD_SETTINGS) ?: [];
  $out = [];
  foreach (TD_SETTING_VALUES as $k => $ok) $out[$k] = in_array((string)($s[$k] ?? ''), $ok, true) ? (string)$s[$k] : $ok[0];
  return $out;
}
function td_save_settings(array $s) {
  $dir = dirname(TD_SETTINGS);
  if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
  if (is_link(TD_SETTINGS)) return false;
  $text = '';
  foreach (td_settings($s) as $k => $v) $text .= "$k=\"$v\"\n";
  $tmp = "$dir/.settings-" . bin2hex(random_bytes(6)) . '.tmp';
  $h = @fopen($tmp, 'xb');
  if (!$h) return false;
  $ok = fwrite($h, $text) === strlen($text) && fflush($h);
  fclose($h);
  if (!$ok || !@rename($tmp, TD_SETTINGS)) { @unlink($tmp); return false; }
  return true;
}

// Writes a template file safely: next to its final place under a new random name that is created
// exclusively (so nothing can be planted for it), then swapped in, in one step, so the template is never
// half written. A link in place of the template is never written through.
function td_write_template($file, $data) {
  if (is_link($file) || dirname($file) !== TD_TEMPLATES) return false;
  $tmp = TD_TEMPLATES . '/.td-' . bin2hex(random_bytes(8)) . '.tmp';
  $h = @fopen($tmp, 'xb');
  if (!$h) return false;
  $ok = fwrite($h, $data) === strlen($data) && fflush($h);
  fclose($h);
  if (!$ok || is_link($tmp) || !@rename($tmp, $file)) { @unlink($tmp); return false; }
  return true;
}

// Apps removed from Template Deck's lists (their template was deleted, or "Remove from list"): they stay
// only in All changes. Keyed by lower-case name; an app that comes back (container or template) is
// taken off this list again by the next check.
function td_forgotten() { return td_meta('forgotten', []); }
function td_forget(array $names) {
  $f = td_forgotten();
  foreach ($names as $n) if ($n !== '' && $n !== null) $f[strtolower($n)] = time();
  td_set_meta('forgotten', $f);
}

// Where the database lives: appdata/template.deck. When the appdata share stays on one pool,
// use that pool's path directly so a check never has to go through the user-share layer.
function td_data_dir() {
  if (PHP_SAPI === 'cli' && getenv('TD_DATA')) return rtrim(getenv('TD_DATA'), '/');   // tests only
  return td_appdata() . '/template.deck';
}
// The appdata folder itself (also where the old Docker Reports snapshots are).
function td_appdata() {
  $docker = @parse_ini_file('/boot/config/docker.cfg') ?: [];
  $base = rtrim($docker['DOCKER_APP_CONFIG_PATH'] ?? '/mnt/user/appdata', '/');
  if (preg_match('#^/mnt/user0?/([^/]+)(/.*)?$#', $base, $m)) {
    $share = @parse_ini_file("/boot/config/shares/{$m[1]}.cfg") ?: [];
    $pool = $share['shareCachePool'] ?? '';
    if ($pool && in_array($share['shareUseCache'] ?? '', ['only', 'prefer'], true) && is_dir("/mnt/$pool/{$m[1]}"))
      $base = "/mnt/$pool/{$m[1]}" . ($m[2] ?? '');
  }
  return $base;
}

// The appdata folder name a path belongs to ("/mnt/user/appdata/plex/config" -> "plex"), through any
// pool, disk or user-share path of the appdata share this server really uses; null when outside it.
function td_folder_of($path) {
  static $re = null;
  if ($re === null) {
    $base = td_appdata();
    $re = '#^' . (preg_match('#^/mnt/[^/]+/(.+)$#', $base, $m) ? '/mnt/[^/]+/' . preg_quote($m[1], '#') : preg_quote($base, '#')) . '/([^/]+)#';
  }
  return preg_match($re, (string)$path, $m) ? $m[1] : null;
}

// Is appdata really there? Only with the array started and the appdata folder on a mounted disk,
// pool or user share. Before that (at boot, while plugins install, or with the array stopped)
// /mnt/user and the pool folders are bare folders in RAM: anything created there would keep
// unRAID from mounting its user shares on /mnt/user ("not empty"), so no shares and no Docker.
function td_storage_ready() {
  if (PHP_SAPI === 'cli' && getenv('TD_DATA')) return true;   // tests only
  $var = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
  if (($var['mdState'] ?? '') !== 'STARTED') return false;
  $base = td_appdata();
  return is_dir($base) && td_on_mount($base);
}
// Is $path on a mounted disk, pool or user share under /mnt (not on the RAM root filesystem)?
function td_on_mount($path) {
  $best = ''; $type = '';
  foreach (@file('/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
    $f = explode(' ', $l);
    if (count($f) < 3) continue;
    $mp = str_replace('\040', ' ', $f[1]);
    if ($mp !== '/' && str_starts_with(rtrim($path, '/') . '/', rtrim($mp, '/') . '/') && strlen($mp) > strlen($best)) { $best = $mp; $type = $f[2]; }
  }
  return str_starts_with($best, '/mnt/') && !in_array($type, ['rootfs', 'tmpfs', 'ramfs'], true);
}

// The database. Never opened while appdata isn't really there (see td_storage_ready), and only
// its own folder is ever created, inside an appdata folder that already exists.
$TD_DB = null;
function td_db() {
  global $TD_DB;
  if ($TD_DB) return $TD_DB;
  if (!td_storage_ready()) throw new RuntimeException('Template Deck is waiting for the array to start: its history is in appdata, which is only there while the array runs.');
  $dir = td_data_dir();
  // Templates hold passwords and API keys: only root may read this folder and the database in it
  if (!is_dir($dir) && !@mkdir($dir, 0700)) throw new RuntimeException("Could not create $dir.");
  if ((@fileperms($dir) & 0777) !== 0700) @chmod($dir, 0700);
  $db = $TD_DB = new SQLite3("$dir/template.deck.db");
  foreach (['', '-wal', '-shm'] as $x)
    if (is_file($f = "$dir/template.deck.db$x") && (@fileperms($f) & 0777) !== 0600) @chmod($f, 0600);
  $db->busyTimeout(15000);
  $db->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA foreign_keys=OFF;');
  $db->exec('
    CREATE TABLE IF NOT EXISTS versions (id INTEGER PRIMARY KEY, tpl TEXT NOT NULL, ts INTEGER NOT NULL, hash TEXT NOT NULL, xml BLOB NOT NULL, source TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS versions_tpl ON versions (tpl, ts);
    CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, tpl TEXT NOT NULL, kind TEXT NOT NULL, version INTEGER, prev INTEGER, data TEXT);
    CREATE INDEX IF NOT EXISTS events_ts ON events (ts);
    CREATE INDEX IF NOT EXISTS events_tpl ON events (tpl, ts);
    CREATE TABLE IF NOT EXISTS days (day TEXT NOT NULL, tpl TEXT NOT NULL, state TEXT NOT NULL, PRIMARY KEY (day, tpl));
    CREATE TABLE IF NOT EXISTS icons (tpl TEXT PRIMARY KEY, hash TEXT, png BLOB, ts INTEGER);
    CREATE TABLE IF NOT EXISTS ab (day TEXT PRIMARY KEY, state TEXT, msg TEXT, size INTEGER, duration INTEGER, ts INTEGER);
    CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
    CREATE TABLE IF NOT EXISTS archive (tpl TEXT PRIMARY KEY, ts INTEGER NOT NULL, xml BLOB NOT NULL);
  ');
  // icons: where each came from ('local' = unRAID's own copy, else the template's Icon address) and its type
  $cols = [];
  $r = $db->query('PRAGMA table_info(icons)');
  while ($c = $r->fetchArray(SQLITE3_ASSOC)) $cols[$c['name']] = true;
  if (!isset($cols['src'])) $db->exec('ALTER TABLE icons ADD COLUMN src TEXT');
  if (!isset($cols['mime'])) $db->exec('ALTER TABLE icons ADD COLUMN mime TEXT');
  return $db;
}
// Close the database, so a long-running process (the watcher) never holds a file open in appdata
// between checks: that would keep unRAID from unmounting the pool or share when the array stops.
function td_db_close() {
  global $TD_DB;
  if ($TD_DB) { @$TD_DB->close(); $TD_DB = null; }
}

function td_meta($k, $default = null) {
  $v = td_db()->querySingle('SELECT v FROM meta WHERE k = ' . td_q($k));
  return $v === null ? $default : json_decode($v, true);
}
function td_set_meta($k, $v) {
  $st = td_db()->prepare('INSERT INTO meta (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
  $st->bindValue(':k', $k); $st->bindValue(':v', json_encode($v)); $st->execute();
}
function td_q($s) { return "'" . SQLite3::escapeString((string)$s) . "'"; }
function td_rows($sql, $bind = []) {
  $st = td_db()->prepare($sql);
  foreach ($bind as $k => $v) $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
  $r = $st->execute(); $out = [];
  while ($row = $r->fetchArray(SQLITE3_ASSOC)) $out[] = $row;
  return $out;
}

// "my-Plex.xml" -> "Plex". Only names unRAID itself would write are accepted.
function td_tpl_of($file) {
  $b = basename($file);
  return preg_match('/^my-(.+)\.xml$/', $b, $m) && td_tpl_ok($m[1]) ? $m[1] : null;
}
function td_tpl_ok($t) { return is_string($t) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._ +-]{0,100}$/', $t) && !str_contains($t, '..'); }
function td_tpl_file($tpl) { return TD_TEMPLATES . "/my-$tpl.xml"; }

// --- what a template says --------------------------------------------------------------------
// The settings that matter, in a stable shape. Ignored on purpose: the date it was installed, its
// description, support and donation links, category: they change on every save or with every
// template update from CA, and say nothing about how the container runs.
const TD_FIELDS = [
  'Repository' => 'Image', 'Network' => 'Network', 'MyIP' => 'Fixed IP', 'Privileged' => 'Privileged',
  'WebUI' => 'WebUI', 'ExtraParams' => 'Extra parameters', 'PostArgs' => 'Post arguments',
  'CPUset' => 'CPU pinning', 'Shell' => 'Console shell', 'ExtraNetworks' => 'Extra networks', 'Icon' => 'Icon',
];
function td_norm($xml) {
  $prev = libxml_use_internal_errors(true);
  $x = simplexml_load_string((string)$xml, 'SimpleXMLElement', LIBXML_NONET);
  libxml_use_internal_errors($prev);
  if (!$x) return null;
  // unRAID writes some characters twice-encoded (&amp;gt; for >): shown the way its edit page shows them
  $t = fn($s) => trim(html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  $n = ['name' => $t($x->Name), 'fields' => [], 'config' => []];
  foreach (TD_FIELDS as $tag => $_) $n['fields'][$tag] = $t($x->$tag);
  foreach ($x->Config as $c) {
    $type = (string)$c['Type'];
    $target = $t($c['Target']);
    $key = $type . '|' . ($target !== '' ? $target : $t($c['Name']));
    $n['config'][$key] = [
      'type' => $type, 'target' => $target, 'name' => $t($c['Name']),
      'value' => $t($c), 'mode' => trim((string)$c['Mode']), 'mask' => strtolower((string)$c['Mask']) === 'true',
    ];
  }
  ksort($n['config']);
  return $n;
}
function td_hash($norm) { return sha1(json_encode($norm)); }

// What changed from one version to the next, as a list the page shows line by line.
// Masked values (passwords, API keys) are never included, only that they changed.
const TD_TYPES = ['Path' => 'Path', 'Port' => 'Port', 'Variable' => 'Variable', 'Label' => 'Label', 'Device' => 'Device'];
function td_diff($a, $b) {
  $out = [];
  if (($a['name'] ?? '') !== ($b['name'] ?? '')) $out[] = ['label' => 'Name', 'kind' => 'change', 'old' => $a['name'] ?? '', 'new' => $b['name'] ?? ''];
  foreach (TD_FIELDS as $tag => $label) {
    $o = $a['fields'][$tag] ?? ''; $nw = $b['fields'][$tag] ?? '';
    if ($o === $nw) continue;
    $out[] = ['label' => $label, 'kind' => $o === '' ? 'add' : ($nw === '' ? 'remove' : 'change'), 'old' => $o, 'new' => $nw];
  }
  $keys = array_unique(array_merge(array_keys($a['config'] ?? []), array_keys($b['config'] ?? [])));
  sort($keys);
  foreach ($keys as $k) {
    $o = $a['config'][$k] ?? null; $nw = $b['config'][$k] ?? null;
    $c = $nw ?? $o;
    $label = TD_TYPES[$c['type']] ?? ($c['type'] ?: 'Setting');
    $what = $c['type'] === 'Variable' || $c['type'] === 'Label' ? ($c['target'] ?: $c['name']) : ($c['target'] ?: $c['name']);
    $mask = ($o['mask'] ?? false) || ($nw['mask'] ?? false);
    if (!$o) { $out[] = ['label' => "Added " . strtolower($label), 'kind' => 'add', 'what' => $what, 'new' => $mask ? '••••' : $nw['value'], 'mode' => $nw['mode']]; continue; }
    if (!$nw) { $out[] = ['label' => "Removed " . strtolower($label), 'kind' => 'remove', 'what' => $what, 'old' => $mask ? '••••' : $o['value']]; continue; }
    if ($o['value'] !== $nw['value'])
      $out[] = ['label' => $label, 'kind' => 'change', 'what' => $what, 'old' => $mask ? '••••' : $o['value'], 'new' => $mask ? '•••• (changed)' : $nw['value']];
    if ($o['mode'] !== $nw['mode'])
      $out[] = ['label' => "$label mode", 'kind' => 'change', 'what' => $what, 'old' => $o['mode'], 'new' => $nw['mode']];
  }
  return $out;
}

// --- reading and writing the history ------------------------------------------------------------
function td_last_version($tpl) {
  $r = td_rows('SELECT id, ts, hash, xml FROM versions WHERE tpl = :t ORDER BY ts DESC, id DESC LIMIT 1', [':t' => $tpl]);
  if (!$r) return null;
  $r[0]['xml'] = gzuncompress($r[0]['xml']);
  return $r[0];
}
function td_version($id) {
  $r = td_rows('SELECT id, tpl, ts, hash, xml, source FROM versions WHERE id = :i', [':i' => (int)$id]);
  if (!$r) return null;
  $r[0]['xml'] = gzuncompress($r[0]['xml']);
  return $r[0];
}
function td_add_version($tpl, $ts, $hash, $xml, $source) {
  $st = td_db()->prepare('INSERT INTO versions (tpl, ts, hash, xml, source) VALUES (:t, :ts, :h, :x, :s)');
  $st->bindValue(':t', $tpl); $st->bindValue(':ts', $ts, SQLITE3_INTEGER); $st->bindValue(':h', $hash);
  $st->bindValue(':x', gzcompress($xml, 9), SQLITE3_BLOB); $st->bindValue(':s', $source);
  $st->execute();
  return td_db()->lastInsertRowID();
}
function td_add_event($ts, $tpl, $kind, $data = [], $version = null, $prev = null) {
  $st = td_db()->prepare('INSERT INTO events (ts, tpl, kind, version, prev, data) VALUES (:ts, :t, :k, :v, :p, :d)');
  $st->bindValue(':ts', $ts, SQLITE3_INTEGER); $st->bindValue(':t', $tpl); $st->bindValue(':k', $kind);
  $st->bindValue(':v', $version, $version === null ? SQLITE3_NULL : SQLITE3_INTEGER);
  $st->bindValue(':p', $prev, $prev === null ? SQLITE3_NULL : SQLITE3_INTEGER);
  $st->bindValue(':d', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
  $st->execute();
}

// One template file seen at $ts: stores a new version (and its event) when what matters changed.
// Returns the event kind it recorded, or null when nothing changed.
function td_take($tpl, $xml, $ts, $source, $firstKind = 'added', $note = '') {
  $norm = td_norm($xml);
  if (!$norm) return null;
  $hash = td_hash($norm);
  $last = td_last_version($tpl);
  if ($last && $last['hash'] === $hash) return null;
  $vid = td_add_version($tpl, $ts, $hash, $xml, $source);
  if (!$last) { td_add_event($ts, $tpl, $firstKind, ['name' => $norm['name'], 'note' => $note], $vid); return $firstKind; }
  $changes = td_diff(td_norm($last['xml']) ?? ['fields' => [], 'config' => []], $norm);
  td_add_event($ts, $tpl, 'change', ['name' => $norm['name'], 'changes' => $changes, 'note' => $source === 'import' ? $note : ''], $vid, (int)$last['id']);
  return 'change';
}

// The containers Docker knows: name => running | stopped (one docker call).
function td_containers() {
  $out = [];
  exec('docker ps -a --format "{{.Names}}\t{{.State}}" 2>/dev/null', $lines, $rc);
  if ($rc !== 0) return null;   // Docker not running: say nothing about containers
  foreach ($lines as $l) {
    [$n, $s] = array_pad(explode("\t", $l, 2), 2, '');
    if ($n !== '') $out[$n] = $s === 'running' ? 'running' : ($s === 'restarting' ? 'restarting' : 'stopped');
  }
  return $out;
}
function td_autostart() {
  $out = [];
  foreach (@file(TD_AUTOSTART, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    $n = trim(strtok($l, " \t"));
    if ($n !== '') $out[$n] = true;
  }
  return $out;
}
function td_autoupdate() {
  foreach (['/boot/config/plugins/ca.update.applications/DockerUpdateSettings.json', '/boot/config/plugins/community.applications/DockerUpdateSettings.json'] as $f) {
    if (!is_file($f)) continue;
    $j = json_decode(@file_get_contents($f), true) ?: [];
    $out = [];
    foreach ($j['containers'] ?? [] as $n => $c) if (!empty($c['update'])) $out[$n] = true;
    return $out;
  }
  return null;
}

// Every container's live details, in one docker call: name => state, health, restarts, image,
// WebUI (with [PORT:x] resolved to the host port), console shell and fixed IP.
function td_inspect() {
  exec('docker ps -aq 2>/dev/null', $ids, $rc);
  if ($rc !== 0) return null;
  if (!$ids) return [];
  $json = shell_exec('docker inspect ' . implode(' ', array_map('escapeshellarg', $ids)) . ' 2>/dev/null');
  $out = [];
  foreach (json_decode((string)$json, true) ?: [] as $c) {
    $name = ltrim($c['Name'] ?? '', '/');
    if ($name === '') continue;
    $st = $c['State'] ?? [];
    $labels = $c['Config']['Labels'] ?? [];
    $net = $c['HostConfig']['NetworkMode'] ?? '';
    $ports = $c['NetworkSettings']['Ports'] ?? [];
    $web = (string)($labels['net.unraid.docker.webui'] ?? '');
    if ($web !== '') $web = preg_replace_callback('/\[PORT:(\d+)\]/', function ($m) use ($ports) {
      foreach (["$m[1]/tcp", "$m[1]/udp"] as $p) if (!empty($ports[$p][0]['HostPort'])) return $ports[$p][0]['HostPort'];
      return $m[1];
    }, $web);
    $ip = '';
    if (!in_array($net, ['bridge', 'host', 'default', 'none'], true) && !str_starts_with($net, 'container:'))
      foreach ($c['NetworkSettings']['Networks'] ?? [] as $n) if (!empty($n['IPAddress'])) { $ip = $n['IPAddress']; break; }
    $out[$name] = [
      'id' => substr($c['Id'] ?? '', 0, 12), 'status' => $st['Status'] ?? '', 'running' => !empty($st['Running']), 'restarting' => !empty($st['Restarting']),
      'exit' => (int)($st['ExitCode'] ?? 0), 'started' => strtotime($st['StartedAt'] ?? '') ?: null, 'finished' => strtotime($st['FinishedAt'] ?? '') ?: null,
      'health' => $st['Health']['Status'] ?? '', 'streak' => (int)($st['Health']['FailingStreak'] ?? 0),
      'restarts' => (int)($c['RestartCount'] ?? 0), 'image' => $c['Config']['Image'] ?? '', 'webui' => $web,
      'shell' => (string)($labels['net.unraid.docker.shell'] ?? '') ?: 'sh', 'ip' => $ip, 'network' => $net,
    ];
  }
  return $out;
}

// A name Docker made up for a container started without --name: adjective_surname, with a digit
// added when that one is taken (romantic_cannon, jolly_lamarr2)
function td_docker_made_name($n) { return (bool)preg_match('/^[a-z]+_[a-z]+\d?$/', $n); }

// Images with an update waiting, from unRAID's own update check (the one its Docker page shows).
// Keys are written the way unRAID writes them: repo with "library/" for official images, and a tag.
define('TD_UPDATE_STATUS', '/var/lib/docker/unraid-update-status.json');
function td_image_key($image) {
  $image = trim($image);
  if ($image === '' || str_starts_with($image, 'sha256:')) return '';
  if (strpos($image, '/') === false) $image = "library/$image";
  if (!preg_match('@^(.+/)*([^/:]+)(:[^:/]*)*$@', $image, $m)) return $image . ':latest';
  $tag = str_replace(':', '', $m[3] ?? '');
  return ($m[1] ?? '') . $m[2] . ':' . ($tag !== '' ? $tag : 'latest');
}
function td_has_update($image) {
  static $st = null;
  $st ??= is_file(TD_UPDATE_STATUS) ? (json_decode((string)@file_get_contents(TD_UPDATE_STATUS), true) ?: []) : [];
  $k = td_image_key($image);
  return $k !== '' && ($st[$k]['status'] ?? '') === 'false';
}

// Does each running container's WebUI answer? Checked by the 5-minute check, all at once, 4 seconds each.
// A container's own address, or this server's, is all it ever contacts.
function td_probe_webuis($info) {
  $mh = curl_multi_init(); $hs = [];
  foreach ($info as $name => $c) {
    if (!$c['running'] || $c['webui'] === '') continue;
    $url = str_replace('[IP]', $c['ip'] ?: '127.0.0.1', $c['webui']);
    if (!preg_match('#^https?://(127\.0\.0\.1|localhost|\d+\.\d+\.\d+\.\d+|\[[0-9a-f:]+\])(:\d+)?(/|$)#i', $url)) continue;
    $h = curl_init($url);
    curl_setopt_array($h, [CURLOPT_NOBODY => false, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3,
      CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RANGE => '0-0', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
    curl_multi_add_handle($mh, $h);
    $hs[$name] = $h;
  }
  do { $s = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run && $s === CURLM_OK);
  $out = [];
  foreach ($hs as $name => $h) {
    $code = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    $out[$name] = $code > 0;   // any HTTP answer (even a login page or 404) means it is up
    curl_multi_remove_handle($mh, $h);
    if (PHP_MAJOR_VERSION < 8) curl_close($h);
  }
  curl_multi_close($mh);
  return $out;
}

// Plain-words lines for the server log (the capture script runs in the background).
function td_log($msg) { @exec('logger -t template.deck ' . escapeshellarg($msg)); }

// --- keep this plugin's appdata folder out of appdata cleanup tools ------------------------------
// Appdata cleanup plugins list appdata folders no Docker container uses, and a plugin's own folder
// looks exactly like that. When one of them is installed (now or later), this puts our folder in its
// keep list: Appdata Cleanup Plus and Appdata Cleanup NG. Called at install and by the regular
// background check, so a cleanup plugin installed later learns about our folder within minutes. It
// only ever adds our own entry (again, if it was removed): it never changes or removes anyone
// else's, writes under the tool's own lock, and leaves a list it can't read untouched.
function td_keep_folder($dir, $label) {
  $dir = rtrim((string)$dir, '/');
  if (!preg_match('#^/mnt/([^/]+)/(.+)$#', $dir, $m) || str_contains($dir, '..')) return;
  // the share path (/mnt/user/appdata/x), the way both tools key folders that are on a pool
  $share = in_array($m[1], ['user', 'user0'], true) || preg_match('/^(disk\d+|disks|remotes|addons|rootshare)$/', $m[1]) ? $dir : "/mnt/user/$m[2]";
  $note = "Kept by the $label plugin: its data lives here";
  // Appdata Cleanup Plus: ignored-paths.json, {"/mnt/user/appdata/x": {path, ignoredAt, name,
  // sourceSummary, targetSummary}}, locked by ignored-paths.json.lock
  $acp = '/boot/config/plugins/appdata.cleanup.plus';
  if (is_file('/var/log/plugins/appdata.cleanup.plus.plg') && is_dir($acp))
    td_keep_list("$acp/ignored-paths.json", "$acp/ignored-paths.json.lock", function ($raw) use ($share, $note) {
      $list = trim($raw) === '' ? [] : json_decode($raw, true);
      if (!is_array($list) || isset($list[$share])) return null;   // can't read it, or already kept
      $list[$share] = ['path' => $share, 'ignoredAt' => date('c'), 'name' => basename($share), 'sourceSummary' => $note, 'targetSummary' => ''];
      return json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    });
  // Appdata Cleanup NG: ignore.list, one /mnt/user/... path per line, locked by ignore.lock
  $ng = '/boot/config/plugins/appdata.cleanup.ng';
  if (is_file('/var/log/plugins/appdata.cleanup.ng.plg') && is_dir($ng))
    td_keep_list("$ng/ignore.list", "$ng/ignore.lock", function ($raw) use ($share) {
      $lines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $raw))), 'strlen'));
      if (in_array($share, array_map(fn($l) => rtrim($l, '/'), $lines), true)) return null;   // already kept
      $lines[] = $share;
      return implode("\n", $lines) . "\n";
    });
}
// Change a cleanup tool's keep list under its own lock: $change gets the file's text and returns the
// new text (or null to leave it alone), written to a temporary file and renamed into place, so the
// tool never sees it half-written.
function td_keep_list($file, $lockFile, $change) {
  $lock = @fopen($lockFile, 'c+');
  if (!$lock) return;
  if (!flock($lock, LOCK_EX)) { fclose($lock); return; }
  try {
    $raw = is_file($file) ? @file_get_contents($file) : '';
    if ($raw === false) return;
    $new = $change($raw);
    if ($new === null) return;
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $new) !== strlen($new)) { @unlink($tmp); return; }
    @chmod($tmp, is_file($file) ? (fileperms($file) & 0777) : 0600);
    if (!@rename($tmp, $file)) @unlink($tmp);
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
}
