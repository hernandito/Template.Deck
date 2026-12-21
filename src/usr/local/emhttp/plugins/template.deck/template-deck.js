/* Template Deck: draws the page from include/api.php.
 * Side menu: All changes, then the containers (deleted ones on top when shown). Right: the backup
 * strip and one vertical timeline, of every container (All changes) or of the one picked. */
(function () {
  'use strict';
  const root = document.getElementById('tdeck');
  if (!root) return;
  const API = '/plugins/template.deck/include/api.php';
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---- tooltips: anything with data-tip; drawn above everything, kept on screen ----
  // tdk-tb puts it below, tdk-tl / tdk-tr line it up with the left / right edge
  const tipEl = document.createElement('div');
  tipEl.className = 'tdk-tipx'; tipEl.setAttribute('role', 'tooltip');
  root.appendChild(tipEl);
  // A tooltip waits half a second, so passing the mouse over things doesn't flash them; once one is
  // showing, moving to the next shows it at once (for a moment after it hides, too).
  const TIP_DELAY = 500, TIP_WARM = 400;
  let tipFor = null, tipPending = null, tipTimer = 0, tipWarmUntil = 0;
  const hideTip = () => {
    clearTimeout(tipTimer); tipPending = null;
    if (tipFor) tipWarmUntil = Date.now() + TIP_WARM;
    tipFor = null; tipEl.classList.remove('tdk-show');
  };
  const queueTip = (el) => {
    clearTimeout(tipTimer); tipPending = el;
    const wait = tipFor || Date.now() < tipWarmUntil ? 0 : TIP_DELAY;
    tipTimer = setTimeout(() => { tipPending = null; if (el.isConnected && el.dataset.tip) showTip(el); }, wait);
  };
  const showTip = (el) => {
    tipFor = el; tipEl.textContent = el.dataset.tip;
    const r = el.getBoundingClientRect(), t = tipEl.getBoundingClientRect();
    let top = el.classList.contains('tdk-tb') ? r.bottom + 8 : r.top - t.height - 8;
    if (top < 4) top = r.bottom + 8;
    if (top + t.height > innerHeight - 4) top = r.top - t.height - 8;
    let left = el.classList.contains('tdk-tl') ? r.left : el.classList.contains('tdk-tr') ? r.right - t.width : r.left + r.width / 2 - t.width / 2;
    left = Math.max(6, Math.min(left, innerWidth - t.width - 6));
    tipEl.style.left = left + 'px'; tipEl.style.top = top + 'px';
    tipEl.classList.add('tdk-show');
  };
  root.addEventListener('mouseover', (e) => {
    const el = e.target.closest('[data-tip]');
    if (el && el.dataset.tip) { if (el !== tipFor && el !== tipPending) queueTip(el); }
    else if (tipFor || tipPending) hideTip();
  });
  root.addEventListener('mouseleave', hideTip);
  root.addEventListener('focusin', (e) => { const el = e.target.closest('[data-tip]'); if (el && el.matches(':focus-visible') && el.dataset.tip) showTip(el); });
  root.addEventListener('focusout', hideTip);
  root.addEventListener('click', hideTip, true);
  addEventListener('scroll', hideTip, true);
  // the arrow between an old and a new value (➔: heavier than →, so it can be seen)
  const ARR = '<span class="tdk-to" aria-label="to">➔</span>';
  const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const pad = (n) => String(n).padStart(2, '0');
  const dayOf = (ts) => { const d = new Date(ts * 1000); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; };
  const hm = (ts) => { const d = new Date(ts * 1000); return `${pad(d.getHours())}:${pad(d.getMinutes())}`; };
  const today = () => dayOf(Date.now() / 1000);
  const dayLabel = (day, long) => {
    const [y, m, d] = day.split('-').map(Number);
    const s = `${MON[m - 1]} ${d}` + (y !== new Date().getFullYear() ? `, ${y}` : '');
    if (!long) return s;
    if (day === today()) return 'Today · ' + s;
    if (day === dayOf(Date.now() / 1000 - 86400)) return 'Yesterday · ' + s;
    return s;
  };
  const when = (ts) => { if (!ts) return ''; const d = dayOf(ts); return d === today() ? 'today ' + hm(ts) : dayLabel(d); };
  const size = (b) => { if (b == null) return '—'; const u = ['B', 'KB', 'MB', 'GB', 'TB']; let i = 0; while (b >= 1000 && i < 4) { b /= 1000; i++; } return (i ? b.toFixed(b < 10 ? 1 : 0) : b) + ' ' + u[i]; };
  const dur = (s) => s == null ? '' : s < 3600 ? Math.round(s / 60) + ' m' : Math.floor(s / 3600) + ' h ' + Math.round((s % 3600) / 60) + ' m';
  const plural = (n, one, many) => `${n} ${n === 1 ? one : (many || one + 's')}`;
  const get = async (q) => { const r = await fetch(API + '?' + q, { cache: 'no-store' }); if (!r.ok) throw new Error((await r.json().catch(() => ({}))).error || 'The server didn\'t answer.'); return r.json(); };
  const post = async (fields) => {
    const body = new URLSearchParams(fields);
    body.append('csrf_token', typeof csrf_token !== 'undefined' ? csrf_token : '');
    const r = await fetch(API, { method: 'POST', body });
    const j = await r.json().catch(() => ({}));
    if (!r.ok || j.error) throw new Error(j.error || 'That didn\'t work.');
    return j;
  };

  // ---- state ----
  let list = [], info = {}, sel = '*', filt = 'all', q = '', hideDel = true, ov = null;
  const ovOf = (name) => ov && ov.containers.find((x) => x.name.toLowerCase() === String(name).toLowerCase());
  let events = [], more = false, loading = false, days = [], year = null, backup = null, evQ = '';   // evQ: the All changes search
  const byKey = () => { const m = {}; list.forEach((c) => { m[c.tpl.toLowerCase()] = c; }); return m; };

  // ---- icons: the container's own, else its first letter ----
  const av = (c, cls = '') => {
    const name = typeof c === 'string' ? c : c.name;
    const it = typeof c === 'string' ? byKey()[c.toLowerCase()] : c;
    const letter = esc((name || '?')[0].toUpperCase());
    // a name the side list doesn't know (e.g. an app whose folder is left over) still gets its icon if one is kept
    const key = it ? (it.icon ? it.tpl : null) : (typeof c === 'string' ? c : null);
    if (key) return `<span class="tdk-av tdk-has-img ${cls}"><img src="${API}?a=icon&amp;tpl=${encodeURIComponent(key)}" alt="" loading="lazy" onerror="this.parentNode.classList.remove('tdk-has-img');this.replaceWith(document.createTextNode('${letter}'))"></span>`;
    return `<span class="tdk-av ${cls}">${letter}</span>`;
  };
  // All changes: a soft tile with an asterisk ("everything")
  const allSvg = '<span class="tdk-allch" aria-hidden="true">🞺</span>';   // the All changes symbol (its own font, loaded in page.php)
  const allIcon = `<span class="tdk-av tdk-allic">${allSvg}</span>`;

  // ---- side menu ----
  function renderList() {
    const match = (c) => !q || c.name.toLowerCase().includes(q);
    const live = list.filter((c) => c.state !== 'gone' && match(c) && (filt === 'all' || (filt === 'stopped' && c.state !== 'running')));
    const gone = hideDel ? [] : list.filter((c) => c.state === 'gone' && match(c) && (filt === 'all' || filt === 'gone'));
    const liveShown = filt === 'gone' ? [] : live;
    const row = (c) => `<div class="tdk-row${c.tpl === sel ? ' tdk-sel' : ''}${c.state === 'gone' ? ' tdk-gone' : ''}" role="option" tabindex="0" aria-selected="${c.tpl === sel}" data-sel="${esc(c.tpl)}"${c.state === 'gone' ? ` title="${c.template ? 'No container: only its template is left' : 'Deleted: its last settings are kept here'}"` : ovOf(c.name)?.level === 'sick' ? ` title="${esc(ovOf(c.name).why.join(' '))}"` : ''}>
      ${av(c, c.state === 'stopped' ? 'tdk-grey' : ovOf(c.name)?.level === 'sick' ? 'tdk-sick' : '')}<span class="tdk-nm">${esc(c.name)}</span><span class="tdk-when">${c.last ? esc(dayLabel(dayOf(c.last))) : ''}</span></div>`;
    const recent = list.filter((c) => c.last && c.last > Date.now() / 1000 - 30 * 86400).length;
    $('tdk-list').innerHTML =
      `<div class="tdk-row tdk-all${sel === '*' ? ' tdk-sel' : ''}" role="option" tabindex="0" aria-selected="${sel === '*'}" data-sel="*">${allIcon}<span class="tdk-nm">All changes</span>${recent ? `<span class="tdk-pill tdk-p-gray" title="Containers changed in the last 30 days">${recent}</span>` : '<span></span>'}</div>` +
      (gone.length ? `<div class="tdk-grp">Deleted · ${gone.length}</div>` + gone.map(row).join('') + (liveShown.length ? `<div class="tdk-divider"></div><div class="tdk-grp">Containers · ${liveShown.length}</div>` : '') : '') +
      liveShown.map(row).join('') + (gone.length + liveShown.length ? '' : '<div class="tdk-empty">No container matches.</div>');
  }
  // the big numbers at the top: running, stopped, (should be running), unhealthy, last change
  const stat = (n, label, cls = '', tip = '') => `<div class="tdk-st ${cls}"${tip ? ` data-tip="${esc(tip)}"` : ''}><b>${n}</b><span>${label}</span></div>`;
  function renderHead() {
    const lastC = list.reduce((a, c) => (c.last && (!a || c.last > a.last) ? c : a), null);
    let h = '';
    if (ov && !ov.error) {
      h += stat(ov.running, 'running', 'tdk-st-ok');
      h += stat(ov.stopped, 'stopped');
      if (ov.amber) h += stat(ov.amber, 'should be running', 'tdk-st-warn', 'Stopped, but set to start automatically.');
      h += stat(ov.sick, 'unhealthy', ov.sick ? 'tdk-st-bad' : '', 'Running, but its own health check fails, it keeps restarting, or its WebUI doesn\'t answer.');
      if (ov.updates) h += stat(ov.updates, ov.updates === 1 ? 'update' : 'updates', 'tdk-st-upd', 'Containers with a newer image ready, from unRAID\'s own update check. Open All containers and click one to update it.');
    } else h += stat(list.filter((c) => c.state !== 'gone').length, 'containers');
    h += `<div class="tdk-st tdk-st-last"><b>${lastC ? esc(when(lastC.last)) : '—'}</b><span>last change${lastC ? ' · ' + esc(lastC.name) : ''}</span></div>`;
    $('tdk-stats').innerHTML = h;
  }

  // ---- the backup strip ----
  function renderBackup() {
    const bk = $('tdk-bk'), b = backup;
    if (!b || !b.installed) { bk.hidden = true; return; }
    bk.hidden = false;
    const sq = b.squares.map((s) => `<i class="tdk-tb ${s.state === 'failed' ? 'tdk-f' : s.state === 'ok' ? '' : 'tdk-n'}" data-tip="${esc(dayLabel(s.day))} · ${s.state === 'ok' ? 'ok' + (s.size ? ' · ' + size(s.size) : '') : s.state === 'failed' ? 'failed' + (s.msg ? ' · ' + esc(s.msg.slice(0, 90)) : '') : 'no backup recorded'}"></i>`).join('');
    let line;
    if (!b.mounted) line = `<b class="tdk-bad">The backup drive isn't mounted</b> · ${esc(b.destination)}`;
    else if (b.failedRun) line = `<b class="tdk-bad">${b.failedRun === 1 ? 'Last night\'s backup failed' : `No good backup for ${b.failedRun} nights`}</b> · ${esc(plain(b.lastMsg) || 'see Details')}`;
    else line = 'Last night\'s backup went fine';
    // the second row: the latest good run, and what the backup drive keeps
    const r = b.run, tile = (big, small, tip = '', cls = '') => `<div class="tdk-bt ${cls}"${tip ? ` data-tip="${esc(tip)}"` : ''}><b>${big}</b><span>${small}</span></div>`;
    const drive = (b.destination.match(/^\/mnt\/[^/]+\/([^/]+)/) || [])[1] || b.destination;
    const days = b.sets.map((s) => s.day).sort();
    let tiles = '';
    if (b.good) {
      tiles += tile(esc(dayLabel(b.good.day)), 'last good');
      if (r && r.secs != null) tiles += tile(esc(dur(r.secs)), `${esc(r.from)} ${ARR} ${esc(r.to)}`);
      if (b.good.size) tiles += tile(size(b.good.size), `${r ? r.apps : b.apps} apps${r && r.flash ? ' + flash' : ''}`);
      if (r) tiles += tile(r.skipped.length, r.skipped.length === 1 ? 'app skipped' : 'apps skipped', r.skipped.length ? 'Nothing to back up: ' + r.skipped.join(', ') + '.' : 'Every app was backed up.');
    }
    if (b.mounted && b.sets.length) tiles += `<div class="tdk-bt tdk-bkept" data-tip="${esc(`${plural(b.sets.length, 'set')} from ${dayLabel(days[0])} to ${dayLabel(days[days.length - 1])}. Appdata Backup keeps at least ${b.keepMin} sets and deletes sets older than ${b.olderThan} days.`)}"><b class="tdk-bkh">Kept on ${esc(drive)}</b><span>${plural(b.sets.length, 'set')} · ${size(b.keptBytes)}${b.free != null ? ' · ' + size(b.free) + ' free' : ''}</span></div>`;
    bk.innerHTML = `<span class="tdk-lbl">Appdata backup</span><span class="tdk-line">${line}</span>
      <span class="tdk-r"><span class="tdk-sq" aria-label="The backup sets kept, one square per night">${sq}</span>
      <button type="button" class="tdk-btn tdk-sm tdk-tr tdk-tb" data-act="bkdetails" data-tip="The full summary: biggest apps, the sets kept on the backup drive, and last night's log.">Details</button></span>
      ${tiles ? `<div class="tdk-bkst">${tiles}</div>` : ''}`;
  }
  // Appdata Backup's own error lines, in fewer words
  const plain = (m) => !m ? '' : /drive|Destination is unavailable/i.test(m) ? 'the backup drive wasn\'t available'
    : /tar verification failed/i.test(m) ? `the files of ${(m.match(/appdata\/([^/]+)/) || [])[1] || 'one app'} changed during the backup` : m.length > 90 ? m.slice(0, 90) + '…' : m;

  // ---- the timeline ----
  const KIND = {
    change: 'Template changed', first: 'First seen', added: 'Template saved', restored: 'Restored', template_removed: 'Template removed', template_deleted: 'Template deleted', forgotten: 'Removed from the list',
    installed: 'Container installed', removed: 'Container removed', autostart: 'Autostart', autoupdate: 'Auto-update',
    archived: 'Template archived', unarchived: 'Template back in the list',
  };
  // "Path changed", "Paths changed", "Image tag changed", "Port added"…; "Settings changed" when mixed
  const NOUN = { Image: ['Image tag', 'Image tag'], 'Extra parameters': ['Extra parameters', 'Extra parameters'], 'Post arguments': ['Post arguments', 'Post arguments'] };
  function changeTitle(cs) {
    if (!cs || !cs.length) return 'Template changed';
    const base = (l) => l.replace(/^(Added|Removed) /, '').replace(/ mode$/, '').replace(/^./, (x) => x.toUpperCase());
    const nouns = [...new Set(cs.map((c) => base(c.label)))];
    if (nouns.length > 1) return 'Settings changed';
    const n = nouns[0], many = cs.length > 1;
    const word = NOUN[n] ? NOUN[n][many ? 1 : 0] : many ? n + 's' : n;
    const kinds = [...new Set(cs.map((c) => c.kind))];
    return `${word} ${kinds.length === 1 && kinds[0] === 'add' ? 'added' : kinds.length === 1 && kinds[0] === 'remove' ? 'removed' : 'changed'}`;
  }
  const headline = (e) => e.kind === 'autostart' || e.kind === 'autoupdate' ? `${KIND[e.kind]} turned ${e.data.on ? 'on' : 'off'}`
    : e.kind === 'change' ? changeTitle(e.data.changes) : (KIND[e.kind] || e.kind);
  const val = (s) => s === '' || s == null ? '<span class="tdk-arr">(empty)</span>' : `<code>${esc(s)}</code>`;
  const or = (s, cls) => s === '' || s == null ? '<span class="tdk-arr">(empty)</span>' : `<span class="${cls}">${esc(s)}</span>`;
  const changeList = (cs) => !cs || !cs.length ? '' : '<ul class="tdk-ch">' + cs.map((c) => {
    const what = c.what ? `<code>${esc(c.what)}</code> ` : '';
    const body = c.kind === 'add' ? `${what}${ARR}${or(c.new, 'tdk-new')}`
      : c.kind === 'remove' ? `<span class="tdk-old">${c.what ? esc(c.what) + ARR : ''}${esc(c.old)}</span>`
      : `${what}${or(c.old, 'tdk-old')}${ARR}${or(c.new, 'tdk-new')}`;
    return `<li><span class="tdk-pill tdk-p-blue">${esc(c.label)}</span><span class="tdk-what">${body}</span></li>`;
  }).join('') + '</ul>';
  const newest = {};   // tpl -> newest version id (no Restore button on what is already the template)
  function evButtons(e) {
    if (!e.version) return '';
    // the newest version is already the template: Compare and Restore stay visible but can't be used
    const isNow = newest[e.tpl.toLowerCase()] === e.version;
    const dis = isNow ? ' disabled' : '';
    return `<div class="tdk-btns">
      <button type="button" class="tdk-btn tdk-sm tdk-tl" data-act="view" data-v="${e.version}" data-tip="Shows the whole template as it was after this change: ports, paths, variables and extra parameters.">View this version</button>
      <span data-tip="${isNow ? 'This is the current template.' : 'Shows this version and today\'s side by side. Rows that differ are highlighted.'}"><button type="button" class="tdk-btn tdk-sm" data-act="cmp" data-v="${e.version}" data-tpl="${esc(e.tpl)}"${dis}>Compare with today</button></span>
      <a class="tdk-btn tdk-sm" href="${API}?a=xml&amp;id=${e.version}" download data-tip="Saves this version as an .xml file straight away.">Download .xml</a>
      ${e.kind === 'restored' && e.prev ? `<button type="button" class="tdk-btn tdk-sm" data-act="undo" data-ev="${e.id}" data-tpl="${esc(e.tpl)}" data-tip="Puts back the version from before this restore. Logged here as another entry.">Undo restore</button>`
        : `<span data-tip="${isNow ? 'This is the current template.' : 'Makes this the template again (today\'s is saved first), then opens unRAID\'s edit page for you to apply.'}"><button type="button" class="tdk-btn tdk-sm" data-act="restore" data-v="${e.version}" data-tpl="${esc(e.tpl)}" data-ts="${e.ts}"${dis}>Restore this version</button></span>`}
    </div>`;
  }
  function evBody(e, all) {
    const who = all ? `<button type="button" class="tdk-who" data-sel="${esc(e.tpl)}">${av(e.tpl)}${esc(e.name)}</button>` : '';
    let body = '';
    if (e.kind === 'restored') body += `<div class="tdk-restored">↺ ${e.data.undo ? 'Undid a restore: back to' : 'Back to'} the version of ${esc(dayLabel(dayOf(e.data.to)))}, ${esc(hm(e.data.to))}.</div>`;
    body += changeList(e.data.changes);
    if (e.kind === 'change' && (!e.data.changes || !e.data.changes.length)) body += '<div class="tdk-notep">Only details that don\'t affect the container changed.</div>';
    if (e.data.note) body += `<div class="tdk-notep">${esc(e.data.note)}</div>`;
    return `<div class="tdk-top"><span class="tdk-t">${hm(e.ts)}</span>${who}<span class="tdk-h">${esc(headline(e))}</span></div>${body}${evButtons(e)}`;
  }
  function renderTimeline() {
    const all = sel === '*';
    const c = all ? null : byKey()[sel.toLowerCase()];
    Object.keys(newest).forEach((k) => delete newest[k]);
    events.forEach((e) => { const k = e.tpl.toLowerCase(); if (e.version && !(k in newest)) newest[k] = e.version; });
    // group by day; in All changes the many "first seen" of one day become one entry
    const groups = [];
    events.forEach((e) => { const d = dayOf(e.ts); let g = groups[groups.length - 1]; if (!g || g.day !== d) groups.push(g = { day: d, evs: [] }); g.evs.push(e); });
    const installedDay = info.installed ? dayOf(info.installed) : null;
    const otherNames = (d) => { const x = days.find((y) => y.day === d); return x ? x.names.filter((n) => !c || n.toLowerCase() !== c.name.toLowerCase()) : []; };
    let html = '';
    groups.forEach((g) => {
      const real = g.evs.filter((e) => e.kind !== 'first');
      const firsts = g.evs.filter((e) => e.kind === 'first');
      // the date band: the date, then "Containers on this day" as a second line that opens inside it
      const dc = days.find((y) => y.day === g.day);
      // days before installation come from that night's backup log or Docker Reports snapshot
      const early = installedDay && g.day < installedDay;
      const acc = dc && dc.ctr ? `<div class="tdk-acc tdk-dayacc" data-dayctr="${g.day}"><button type="button" aria-expanded="false"${early ? ' data-tip="From your Appdata Backup log or Docker Reports snapshot of that day."' : ''}><b>Containers on this day</b> (${dc.ctr} · ${dc.run} running${early ? ', from your backups' : ''})</button><div class="tdk-fold"><div><div class="tdk-inner"></div></div></div></div>` : '';
      html += `<li data-day="${g.day}"><div class="tdk-dh"><div class="tdk-dl"><b>${esc(dayLabel(g.day, true))}</b><span class="tdk-n">${all && real.length ? plural(real.length, 'change') : ''}</span></div>${acc}</div>`;
      real.forEach((e) => { html += `<div class="tdk-ev">${evBody(e, all)}</div>`; });
      // the first time templates were recorded: on the oldest day this is where the history starts
      if (firsts.length && all) {
        const oldest = !more && g === groups[groups.length - 1];
        const src = (firsts[0].data.note || '').match(/^From (.+?)\.?$/);
        const where = src ? `in ${src[1]}` : 'when Template Deck was installed';
        html += `<div class="tdk-ev"><div class="tdk-start"><div class="tdk-top"><span class="tdk-t">${hm(firsts[0].ts)}</span><span class="tdk-h">${oldest ? 'History starts here' : plural(firsts.length, 'new template')}</span></div>
          <div class="tdk-notep">${plural(firsts.length, 'template')} found ${esc(where)}.${oldest ? ' Every change after this is recorded; nothing earlier can be recovered.' : ''}</div>
          <div class="tdk-tiles">${firsts.slice().sort((a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' })).map((e) => `<button type="button" class="tdk-tile" data-sel="${esc(e.tpl)}" data-tip="Open ${esc(e.name)}'s history">${av(e.tpl)}<span class="tdk-tn">${esc(e.name)}</span></button>`).join('')}</div></div></div>`;
      } else firsts.forEach((e) => { html += `<div class="tdk-ev">${evBody(e, all)}</div>`; });
      if (!all && otherNames(g.day).length) html += `<div class="tdk-acc" data-also="${g.day}"><button type="button" aria-expanded="false"><span class="tdk-car">▸</span> Also changed this day: <b>${esc(otherNames(g.day).join(', '))}</b></button><div class="tdk-fold"><div><div class="tdk-inner"></div></div></div></div>`;
      html += '</li>';
    });
    if (more) html += `<li class="tdk-more"><button type="button" class="tdk-btn tdk-sm" data-act="more">Show older</button></li>`;
    if (!groups.length) html = `<li><div class="tdk-empty">${all && evQ ? `No changes for an app matching “${esc(evQ)}”.` : 'Nothing recorded yet.'}</div></li>`;

    const head = all
      ? `<div class="tdk-thead"><span class="tdk-av tdk-lg tdk-allic">${allSvg}</span><div class="tdk-grow"><h3>All changes</h3><div class="tdk-meta">Every template change, newest first · click a name to open its own history</div></div><span class="tdk-qwrap tdk-evqw"><input type="search" id="tdk-evq" class="tdk-evq" placeholder="Search changes…" aria-label="Search all changes by app name" autocomplete="off" value="${esc(evQ)}" data-tip="Finds every change of the apps whose name matches, including apps no longer in the lists."><button type="button" class="tdk-qx" aria-label="Clear the search" tabindex="-1">×</button></span></div>`
      : `<div class="tdk-thead">${av(c || sel, 'tdk-lg' + (c && c.state !== 'running' ? ' tdk-grey' : ''))}<div class="tdk-grow"><h3 class="tdk-c">${esc(c ? c.name : sel)}</h3><div class="tdk-meta">${state(c)}${c && c.image ? `<code>${esc(c.image)}</code>` : ''}</div></div>
          <div class="tdk-btns">${c && c.state !== 'gone' ? `<button type="button" class="tdk-btn tdk-tr" data-act="pop" data-c="${esc(c.name)}" data-tip="Start, stop, WebUI, logs, console and edit for this container.">Actions</button>` : ''}${goneInstall(c)}</div></div>`;
    $('tdk-tlp').innerHTML = head + (all ? strip() : '') + `<ol class="tdk-tline${all ? '' : ' tdk-one'}" id="tdk-tline">${html}</ol>`;
    setupStrip();
  }
  // a deleted container whose template is still there (or archived here): install it again
  const unusedOf = (tpl) => checks && checks.unused ? checks.unused.find((x) => x.tpl.toLowerCase() === String(tpl).toLowerCase()) : null;
  // a deleted container: Install + Delete template while its template exists (on the flash drive or
  // archived here); once the template is gone, Remove from list. Both leave the history in All changes.
  const goneInstall = (c) => {
    if (!c || c.state !== 'gone') return '';
    const u = unusedOf(c.tpl);
    if (!c.template && !u) return `<button type="button" class="tdk-btn tdk-danger tdk-tr" data-act="forgetask" data-t="${esc(c.tpl)}" data-tip="Takes it out of Template Deck's lists, after a warning. Its history stays in All changes.">Remove from list</button>`;
    const t = esc(u ? u.tpl : c.tpl);
    return `<button type="button" class="tdk-btn tdk-tr" data-act="reinst" data-t="${t}" data-tip="Opens unRAID's Add Container page with this template filled in${u && u.archived ? ' (it goes back in Add Container\'s list first)' : ''}. Review or edit it there; nothing is installed until you click Apply.">Install</button>`
      + `<button type="button" class="tdk-btn tdk-danger tdk-tr" data-act="deltpl" data-t="${t}" data-tip="Deletes the template, after a warning. The app leaves Template Deck's lists; its history stays in All changes.">Delete template</button>`;
  };
  const state = (c) => !c ? '' : c.state === 'running' ? '<span class="tdk-pill tdk-p-ok">running</span>' : c.state === 'stopped' ? '<span class="tdk-pill tdk-p-gray">stopped</span>'
    : c.template ? '<span class="tdk-pill tdk-p-warn">no container · template only</span>' : '<span class="tdk-pill tdk-p-bad">deleted</span>';

  // the date strip: days with changes, newest first, one year at a time
  // The date strip scrolls sideways without a scrollbar: ‹ › appear at an end only when there is more
  // that way (newest days are on the left), the edges fade, and the mouse wheel scrolls it sideways.
  function setupStrip() {
    const s = $('tdk-strip');
    if (!s) return;
    const v = s.parentElement;
    const upd = () => {
      v.classList.toggle('tdk-canl', s.scrollLeft > 2);
      v.classList.toggle('tdk-canr', s.scrollLeft < s.scrollWidth - s.clientWidth - 2);
    };
    s.addEventListener('scroll', upd, { passive: true });
    // a day only partly in view is faded out, so no square shows cut off at an end
    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver((es) => es.forEach((e) => e.target.classList.toggle('tdk-part', e.intersectionRatio < 0.98)), { root: s, threshold: [0, 0.98, 1] });
      s.querySelectorAll('.tdk-day, .tdk-m').forEach((el) => io.observe(el));
    }
    s.addEventListener('wheel', (e) => {
      if (s.scrollWidth <= s.clientWidth || Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return;
      e.preventDefault(); s.scrollBy({ left: e.deltaY, behavior: 'auto' });
    }, { passive: false });
    upd();
  }
  const stripStep = (dir) => { const s = $('tdk-strip'); if (s) s.scrollBy({ left: dir * Math.max(120, s.clientWidth * 0.75), behavior: 'smooth' }); };
  addEventListener('resize', () => { const s = $('tdk-strip'); if (s) s.dispatchEvent(new Event('scroll')); });
  function strip() {
    const ds = days.filter((d) => d.n > 0 || d.first > 0);
    if (!ds.length) return '';
    const years = [...new Set(ds.map((d) => d.day.slice(0, 4)))];
    if (!year || !years.includes(year)) year = years[0];
    const shown = ds.filter((d) => d.day.startsWith(year));
    let lastM = '', h = '';
    shown.forEach((d) => {
      const m = MON[Number(d.day.slice(5, 7)) - 1];
      if (m !== lastM) { h += `<span class="tdk-m">${m}</span>`; lastM = m; }
      const tip = `${dayLabel(d.day)} · ${d.names.length ? d.names.join(', ') : ''}${d.first ? (d.names.length ? ' · ' : '') + 'history starts (' + plural(d.first, 'template') + ')' : ''}`;
      h += `<button type="button" class="tdk-day tdk-tb" data-day="${d.day}" data-tip="${esc(tip)}">${Number(d.day.slice(8))}${d.n > 1 ? `<sup>${d.n}</sup>` : ''}</button>`;
    });
    return `<div class="tdk-stripw">${years.length > 1 ? `<select class="tdk-year" id="tdk-year" aria-label="Year">${years.map((y) => `<option${y === year ? ' selected' : ''}>${y}</option>`).join('')}</select>` : ''}<div class="tdk-stripv"><button type="button" class="tdk-sarr tdk-sl" data-act="stripl" aria-label="Newer days" tabindex="-1">‹</button><div class="tdk-strip" id="tdk-strip" aria-label="Days with changes">${h}</div><button type="button" class="tdk-sarr tdk-sr" data-act="stripr" aria-label="Older days" tabindex="-1">›</button></div></div>`;
  }

  async function loadEvents(reset) {
    if (loading) return;
    loading = true;
    try {
      const before = !reset && events.length ? events[events.length - 1].ts : '';
      const j = await get(`a=events&tpl=${encodeURIComponent(sel)}${sel === '*' && evQ ? '&q=' + encodeURIComponent(evQ) : ''}${before ? '&before=' + before : ''}`);
      events = reset ? j.events : events.concat(j.events);
      more = j.more;
    } catch (e) { toast(e.message); }
    loading = false;
  }
  // A date in the strip: the timeline glides there from where it is now (to newer days as well as
  // older ones). It's only redrawn when older entries had to be loaded first, since a redraw jumps to the top.
  async function jumpTo(day) {
    const had = events.length;
    while (!events.some((e) => dayOf(e.ts) <= day) && more) await loadEvents(false);
    if (events.length !== had) renderTimeline();
    const tl = $('tdk-tline');
    const li = root.querySelector(`#tdk-tline > li[data-day="${day}"]`) || [...root.querySelectorAll('#tdk-tline > li[data-day]')].find((x) => x.dataset.day <= day);
    root.querySelectorAll('.tdk-day').forEach((b) => b.classList.toggle('tdk-on', b.dataset.day === day));
    if (li && tl) tl.scrollTo({ top: Math.max(0, li.offsetTop - 4), behavior: 'smooth' });
  }
  // replays the ease-in on something just redrawn by a click (not by the background refresh)
  const play = (el) => { if (!el) return; el.classList.remove('tdk-anim'); void el.offsetWidth; el.classList.add('tdk-anim'); };
  async function select(tpl) {
    sel = tpl;
    renderList();
    const p = $('tdk-tlp');
    p.classList.add('tdk-busy');   // the old history dims while the new one loads
    try { await loadEvents(true); renderTimeline(); } finally { p.classList.remove('tdk-busy'); }
    play(p);
  }

  // ---- windows ----
  const shade = $('tdk-shade'), win = $('tdk-win');
  let lastFocus = null;
  function openWin(html, wide) { lastFocus = document.activeElement; win.className = 'tdk-win' + (wide ? ' tdk-wide' : ''); win.innerHTML = html; shade.hidden = false; (win.querySelector('.tdk-go:not([disabled])') || win.querySelector('[data-close]') || win).focus(); }
  function closeWin() { shade.hidden = true; win.innerHTML = ''; if (lastFocus) lastFocus.focus(); }
  function toast(t) { const d = document.createElement('div'); d.className = 'tdk-toast'; d.setAttribute('role', 'status'); d.textContent = t; root.append(d); setTimeout(() => d.remove(), 3200); }
  const SECTIONS = [['Port', 'Ports'], ['Path', 'Paths'], ['Variable', 'Variables'], ['Label', 'Labels'], ['Device', 'Devices']];
  async function viewWin(id) {
    const v = await get('a=version&id=' + id);
    const n = v.norm, c = Object.values(n.config);
    const F = { Repository: 'Image', Network: 'Network', MyIP: 'Fixed IP', WebUI: 'WebUI', Privileged: 'Privileged', ExtraParams: 'Extra parameters', PostArgs: 'Post arguments', CPUset: 'CPU pinning', Shell: 'Console shell', ExtraNetworks: 'Extra networks' };
    // three columns for every section, same widths throughout: name · the container side · this server's side
    const cols = '<colgroup><col class="tdk-c1"><col class="tdk-c2"><col class="tdk-c3"></colgroup>';
    const HEAD = { Port: ['Container port', 'Host port'], Path: ['Container path', 'Host path'], Variable: ['Variable', 'Value'], Label: ['Label', 'Value'], Device: ['Device', 'Host device'] };
    const gen = Object.entries(F).filter(([k]) => n.fields[k]).map(([k, l]) => `<tr><td>${l}</td><td colspan="2"><code>${esc(n.fields[k])}</code></td></tr>`).join('');
    const sec = SECTIONS.map(([t, l]) => {
      const rows = c.filter((x) => x.type === t);
      if (!rows.length) return '';
      const [h2, h3] = HEAD[t] || ['Key', 'Value'];
      return `<div class="tdk-secl">${l}</div><table class="tdk-kv tdk-kv3">${cols}<tr class="tdk-kvh"><th>Name</th><th>${h2}</th><th>${h3}</th></tr>`
        + rows.map((x) => `<tr><td>${esc(x.name || x.target)}</td><td>${x.name && x.name !== x.target ? `<code>${esc(x.target)}</code>` : ''}</td><td>${val(x.value)}${x.mode && t !== 'Variable' ? ` <span class="tdk-mode">${esc(x.mode)}</span>` : ''}</td></tr>`).join('') + '</table>';
    }).join('');
    openWin(`<h4 id="tdk-wh">${esc(n.name || v.tpl)} <span style="color:var(--tdk-muted);font-weight:500">· ${esc(dayLabel(dayOf(v.ts)))}, ${hm(v.ts)}</span></h4>
      <div class="tdk-sub">Read only: the template as it was, the way unRAID's edit page lists it. Hidden values (passwords, keys) stay hidden.</div>
      <div class="tdk-secl">General</div><table class="tdk-kv tdk-kv3">${cols}${gen}</table>${sec}
      <div class="tdk-wbtns"><a class="tdk-btn" href="${API}?a=xml&amp;id=${v.id}" download>Download .xml</a><button type="button" class="tdk-btn" data-close>Close</button></div>`, false);
  }
  async function cmpWin(id, tpl, against) {
    const [vs, cmp] = await Promise.all([get('a=versions&tpl=' + encodeURIComponent(tpl)), get(`a=compare&x=${id}&y=${against || 'now'}`)]);
    const opt = (sel, nowOpt) => (nowOpt ? `<option value="now"${sel === 'now' ? ' selected' : ''}>Today (current)</option>` : '') + vs.versions.map((v) => `<option value="${v.id}"${String(v.id) === String(sel) ? ' selected' : ''}>${esc(dayLabel(dayOf(v.ts)))}, ${hm(v.ts)}</option>`).join('');
    const only = win.dataset.only !== 'no';
    const rows = cmp.rows.filter((r) => r[3] || !only);
    openWin(`<h4 id="tdk-wh">${esc(byKey()[tpl.toLowerCase()]?.name || tpl)}: compare</h4><div class="tdk-sub">Rows that differ are highlighted. Pick any two versions.</div>
      <div class="tdk-btns" style="margin-bottom:8px;align-items:center"><select class="tdk-dd" id="tdk-cx" aria-label="Left version">${opt(id)}</select><span style="color:var(--tdk-muted)">vs</span><select class="tdk-dd" id="tdk-cy" aria-label="Right version">${opt(against || 'now', true)}</select></div>
      <div style="overflow-x:auto"><table class="tdk-kv tdk-cmp"><tr><th>Setting</th><th>${esc(dayLabel(dayOf(cmp.x.ts)))}</th><th>${against && against !== 'now' ? esc(dayLabel(dayOf(cmp.y.ts))) : 'Today'}</th></tr>
      ${rows.length ? rows.map((r) => `<tr class="${r[3] ? 'tdk-d' : ''}"><td>${esc(r[0])}</td><td>${r[1] == null ? '<span class="tdk-arr">(none)</span>' : val(r[1])}</td><td>${r[2] == null ? '<span class="tdk-arr">(none)</span>' : val(r[2])}</td></tr>`).join('') : '<tr><td colspan="3">These two versions are the same.</td></tr>'}</table></div>
      <div class="tdk-wbtns"><label style="font-size:12.5px;display:flex;gap:6px;align-items:center;margin-right:auto"><input type="checkbox" id="tdk-only"${only ? ' checked' : ''}> Only show differences</label><button type="button" class="tdk-btn" data-close>Close</button></div>`, true);
    win.dataset.cmp = JSON.stringify([tpl]);
    const re = () => cmpWin($('tdk-cx').value, tpl, $('tdk-cy').value);
    $('tdk-cx').onchange = re; $('tdk-cy').onchange = re;
    $('tdk-only').onchange = (e) => { win.dataset.only = e.target.checked ? 'yes' : 'no'; re(); };
  }
  function restoreWin(id, tpl, ts) {
    const name = byKey()[tpl.toLowerCase()]?.name || tpl;
    const live = byKey()[tpl.toLowerCase()]?.state;
    openWin(`<h4 id="tdk-wh">Restore <span class="tdk-fn">${esc(name)}</span> to the ${esc(dayLabel(dayOf(ts)))}, ${hm(ts)} version?</h4>
      <p>Today's template is saved first, so this shows up in the history with an <b>Undo restore</b> button.</p>
      <ol class="tdk-steps"><li>Saves today's template in Template Deck.</li><li>Puts the ${esc(dayLabel(dayOf(ts)))} version in place on the flash drive.</li><li>Opens unRAID's edit page for ${esc(name)}: <b>you</b> click Apply to recreate the container.</li></ol>
      ${live === 'running' || live === 'stopped' ? `<p class="tdk-warnline">${esc(name)} keeps running unchanged until you click Apply there.</p>` : '<p class="tdk-warnline">There is no container right now: Apply on the edit page creates it.</p>'}
      <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-go" data-do="restore" data-v="${id}">Restore and open Edit</button></div>`);
  }
  function undoWin(ev, tpl) {
    const name = byKey()[tpl.toLowerCase()]?.name || tpl;
    openWin(`<h4 id="tdk-wh">Undo the restore of <span class="tdk-fn">${esc(name)}</span>?</h4>
      <p>The template goes back to the version it had just before the restore. This is recorded in the history too.</p>
      <p class="tdk-warnline">Then open unRAID's edit page and click Apply for the container to use it.</p>
      <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-go" data-do="undo" data-ev="${ev}">Undo and open Edit</button></div>`);
  }
  async function doRestore(fields) {
    win.querySelectorAll('button').forEach((b) => { b.disabled = true; });
    try {
      const j = await post(fields);
      closeWin();
      toast(j.same ? 'That version is already the template. Opening the edit page…' : 'Restored. Opening unRAID\'s edit page…');
      await refresh();
      setTimeout(() => { location.href = j.edit; }, 900);
    } catch (e) { closeWin(); toast(e.message); }
  }
  function backupWin() {
    const b = backup;
    if (!b) return;
    const maxB = b.biggest.length ? b.biggest[0][1] : 1;
    const logs = (b.log || []).map((l) => `<span class="${l.includes('[❌]') ? 'tdk-e' : l.includes('[⚠️]') ? 'tdk-w' : ''}">${esc(l)}</span>`).join('\n');
    const sets = b.sets.map((s) => `<tr><td>${esc(dayLabel(s.day))}</td><td>${s.ok ? '<span class="tdk-pill tdk-p-ok">ok</span>' : '<span class="tdk-pill tdk-p-bad">failed</span>'}</td><td>${size(s.size)}</td></tr>`).join('');
    openWin(`<h4 id="tdk-wh">Appdata Backup</h4><div class="tdk-sub">From the Appdata Backup plugin. Read only: Template Deck never changes its settings or backups.</div>
      ${b.good ? `<p>Last good backup: <b>${esc(dayLabel(b.good.day))}</b>${b.good.size ? ', ' + size(b.good.size) : ''}${b.good.duration ? ', took ' + dur(b.good.duration) : ''}. ${b.apps} apps in the newest set.</p>` : '<p>No good backup found.</p>'}
      ${b.failedRun ? `<p class="tdk-warnline">${b.failedRun === 1 ? 'Last night failed' : b.failedRun + ' nights in a row failed'}. Last night: ${esc(plain(b.lastMsg))}.</p>${b.lastMsg ? `<p style="font-size:12px;color:var(--tdk-muted)">${esc(b.lastMsg)}</p>` : ''}` : ''}
      ${b.biggest.length ? `<div class="tdk-secl">Biggest in the newest set</div><ul class="tdk-bars">${b.biggest.map(([n, s]) => `<li><span>${esc(n)}</span><span class="tdk-bar"><i style="width:${Math.max(3, Math.round(s / maxB * 100))}%"></i></span><span class="tdk-num">${size(s)}</span></li>`).join('')}</ul>` : ''}
      <div class="tdk-secl">Sets on ${esc(b.destination)}${b.free != null ? ' · ' + size(b.free) + ' free' : ''}</div>
      <table class="tdk-kv"><tr><th>Night</th><th>Result</th><th>Size</th></tr>${sets}</table>
      <p style="font-size:12.5px;color:var(--tdk-muted);margin-top:6px">Keeps at least ${b.keepMin} sets; deletes sets older than ${b.olderThan} days. It skips that clean-up after a run with errors.</p>
      ${logs ? `<div class="tdk-secl">Last run's log</div><pre class="tdk-log">${logs}</pre>` : ''}
      <div class="tdk-wbtns"><a class="tdk-btn" href="/Settings/AB.Main" data-tip="Opens the Appdata Backup plugin's own page.">Open Appdata Backup</a><button type="button" class="tdk-btn" data-close>Close</button></div>`, true);
  }

  // ---- the container strip and its popup (Phase 2) ----
  const ago = (ts) => { if (!ts) return ''; let s = Date.now() / 1000 - ts; if (s < 3600) return Math.max(1, Math.round(s / 60)) + ' minutes'; s /= 3600; if (s < 48) return Math.round(s) + ' hours'; return Math.round(s / 24) + ' days'; };
  const webuiOf = (c) => c.webui ? c.webui.replace('[IP]', c.ip || location.hostname) : '';
  function renderOverview() {
    const box = $('tdk-ov');
    // the strip always shows (it holds the numbers); only the container grid needs Docker
    renderHead();
    if (!ov || ov.error) { $('tdk-ovbtn').hidden = true; box.classList.remove('tdk-open'); return; }
    $('tdk-ovbtn').hidden = false;
    // the legend explains a ring only while some container has it
    root.querySelector('.tdk-legend .tdk-lw').hidden = !ov.amber;
    root.querySelector('.tdk-legend .tdk-lb').hidden = !ov.sick;
    root.querySelector('.tdk-legend .tdk-lu').hidden = !ov.updates;
    let open = false;
    try { open = localStorage.getItem('tdk-ov-open') === '1'; } catch (e) { /* private window */ }
    box.classList.toggle('tdk-open', open);
    $('tdk-ovbtn').setAttribute('aria-expanded', open);
    $('tdk-grid').innerHTML = ov.containers.map((c) => {
      const cls = (c.level === 'sick' ? 'tdk-sick' : c.level === 'amber' ? 'tdk-off tdk-amber' : c.state !== 'running' ? 'tdk-off' : '') + (c.update ? ' tdk-upd' : '');
      const tip = c.name + (c.level === 'ok' ? (c.state === 'running' ? '' : ' · stopped') : ' · ' + c.why[0].replace(/\.$/, '')) + (c.update ? ' · update available' : '');
      const inner = c.icon ? `<img src="${API}?a=icon&amp;tpl=${encodeURIComponent(c.name)}" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'tdk-ltr',textContent:'${esc(c.name[0].toUpperCase())}'}))">` : `<span class="tdk-ltr">${esc(c.name[0].toUpperCase())}</span>`;
      return `<button type="button" class="tdk-ico ${cls}" data-act="pop" data-c="${esc(c.name)}" data-tip="${esc(tip)}" aria-label="${esc(c.name)}">${inner}</button>`;
    }).join('');
  }
  function popWin(name) {
    const c = ovOf(name);
    if (!c) { toast('That container no longer exists.'); return; }
    const run = c.state === 'running', web = webuiOf(c);
    const pill = c.level === 'sick' ? `<span class="tdk-pill tdk-p-bad">${run ? 'running · not healthy' : 'not working'}</span>`
      : run ? `<span class="tdk-pill tdk-p-ok">running · up ${ago(c.since)}</span>`
      : c.level === 'amber' ? '<span class="tdk-pill tdk-p-warn">stopped · set to start automatically</span>' : '<span class="tdk-pill tdk-p-gray">stopped</span>';
    const why = c.why.length ? `<div class="tdk-why tdk-${c.level === 'sick' ? 'sick' : 'amber'}"><b>${c.level === 'sick' ? (run ? 'Running, but not working.' : 'Not working.') : 'Should be running.'}</b><ul>${c.why.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>
      <div style="color:var(--tdk-muted);margin-top:4px">${c.level === 'sick' ? 'Look at its logs first, then try Restart.' : 'Start it, or turn off its autostart if it should stay stopped.'}</div></div>` : '';
    // small line icons, one per action
    const ic = (d) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${d}</svg>`;
    const I = {
      start: ic('<path d="M7 4.5v15l12-7.5z"/>'), stop: ic('<rect x="6" y="6" width="12" height="12" rx="1.5"/>'),
      restart: ic('<path d="M20 12a8 8 0 1 1-2.3-5.7L20 8.5"/><path d="M20 3.5v5h-5"/>'),
      web: ic('<path d="M14 4h6v6"/><path d="M20 4l-9 9"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>'),
      logs: ic('<path d="M6 3h9l4 4v14H6z"/><path d="M9 11h7M9 15h7M9 7h4"/>'),
      console: ic('<path d="M5 8l4 4-4 4"/><path d="M12 17h7"/>'),
      history: ic('<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>'),
      edit: ic('<path d="M15 5l4 4L8 20H4v-4z"/>'),
      remove: ic('<path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/>'),
    };
    const b = (attr, icon, label, tip, cls = '', dis = false) => `<span data-tip="${esc(tip)}"><button type="button" class="tdk-btn ${cls}" ${attr}${dis ? ' disabled' : ''}>${icon}${label}</button></span>`;
    const a = (href, icon, label, tip, ext) => `<span data-tip="${esc(tip)}"><a class="tdk-btn" href="${esc(href)}"${ext ? ' target="_blank" rel="noopener"' : ''}>${icon}${label}</a></span>`;
    openWin(`<div class="tdk-cpop"><div class="tdk-ct">${av(c.name, 'tdk-xl' + (run ? '' : ' tdk-grey'))}<div class="tdk-ctx"><b id="tdk-wh">${esc(c.name)}</b>${pill}
      <div class="tdk-cimg">${esc(c.image)}</div></div></div>${why}${c.update ? `<div class="tdk-upbox"><span><b>Update available.</b> A newer image of ${esc(c.name)} is ready.</span>
        ${b(`data-act="cupd" data-c="${esc(c.name)}"`, ic('<path d="M12 19V5"/><path d="M6 11l6-6 6 6"/>'), 'Update', 'Updates the container with unRAID\'s own update, after a confirmation. It restarts with the new image.', 'tdk-upbtn')}</div>` : ''}
      <div class="tdk-acts">
        <span class="tdk-al">Run</span>${run
          ? b(`data-act="cact" data-a="stop" data-c="${esc(c.name)}"`, I.stop, 'Stop', 'Stops the container.') + b(`data-act="cact" data-a="restart" data-c="${esc(c.name)}"`, I.restart, 'Restart', 'Stops it and starts it again.')
          : b(`data-act="cact" data-a="start" data-c="${esc(c.name)}"`, I.start, 'Start', 'Starts the container.') + b('', I.restart, 'Restart', 'Start the container first.', '', true)}
        <span class="tdk-al">Open</span>
          ${web && run ? a(web, I.web, 'WebUI', 'Opens the app\'s web page in a new tab.', true) : b('', I.web, 'WebUI', web ? 'Start the container first.' : 'This container has no WebUI.', '', true)}
          ${b(`data-act="logs" data-c="${esc(c.name)}"`, I.logs, 'Logs', 'Opens unRAID\'s log window for this container.')}
        <span></span>
          ${b(`data-act="console" data-c="${esc(c.name)}" data-sh="${esc(c.shell)}"`, I.console, 'Console', run ? 'Opens unRAID\'s console window inside this container.' : 'Start the container first.', '', !run)}
          ${b(`data-sel="${esc(c.tpl)}"`, I.history, 'History', 'Shows this container\'s template history.')}
        <span class="tdk-al">Manage</span>
          ${c.edit ? a(c.edit, I.edit, 'Edit', 'Opens unRAID\'s edit page for this container in a new tab.', true) : b('', I.edit, 'Edit', 'Its template is missing, so unRAID can\'t edit it.', '', true)}
          ${b(`data-act="rmask" data-c="${esc(c.name)}"`, I.remove, 'Remove…', 'Removes the container after a confirmation. Its template is kept.', 'tdk-danger')}
      </div>
      <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Close</button></div></div>`);
  }
  // unRAID's own container actions (the same request its Docker page sends)
  async function dockerAction(action, c, image) {
    const body = new URLSearchParams({ action, container: c.id, name: c.name, image: image || '', csrf_token: typeof csrf_token !== 'undefined' ? csrf_token : '' });
    const r = await fetch('/plugins/dynamix.docker.manager/include/Events.php', { method: 'POST', body });
    const j = await r.json().catch(() => ({}));
    if (!r.ok || (j.success !== true && j.success !== undefined && j.success !== '')) throw new Error(typeof j.success === 'string' && j.success ? j.success : (j.error || 'unRAID didn\'t do that.'));
  }
  async function refreshOverview() { try { ov = await get('a=overview'); } catch (e) { ov = null; } renderOverview(); renderList(); }
  // unRAID calls this by name when its update window finishes
  window.tdkAfterUpdate = function () { refreshOverview(); };

  // ---- Template check (Phase 3) ----
  let checks = null;
  function renderChecks() {
    const box = $('tdk-tc');
    if (checks && checks.error) { box.hidden = true; return; }
    box.hidden = false;
    // the bar shows from the start; its summary fades in once the check is done
    if (!checks) { $('tdk-tcsum').innerHTML = '<b class="tdk-tch">Template check</b><span class="tdk-wait">checking…</span>'; return; }
    let open = false;
    try { open = localStorage.getItem('tdk-tc-open') === '1'; } catch (e) { /* private window */ }
    box.classList.toggle('tdk-open', open);
    $('tdk-tcbtn').setAttribute('aria-expanded', open);
    const probs = checks.ports.length + checks.missing.length;
    const off = checks.docker === false;   // Docker isn't running: installed apps look removed too
    const offNote = off ? '<p class="tdk-warnline">Docker isn\'t running, so apps that are still installed are listed here too.</p>' : '';
    const inList = checks.unused.filter((u) => !u.archived), arch = checks.unused.filter((u) => u.archived);
    $('tdk-tcsum').innerHTML = `<b class="tdk-tch">Template check</b><span class="tdk-tcres">${probs ? `<b class="tdk-r">${plural(probs, 'problem')}</b>` : 'no problems'} · ${plural(checks.unused.length, 'template')} with no container · ${plural(checks.folders.length, 'appdata folder')} no app uses${off ? ' · Docker isn\'t running' : ''}</span>`;
    const dupNames = {};
    checks.unused.forEach((u) => { dupNames[u.name.toLowerCase()] = (dupNames[u.name.toLowerCase()] || 0) + 1; });
    const label = (u) => esc(u.name) + (dupNames[u.name.toLowerCase()] > 1 ? ` (${esc(u.file)})` : '');
    const stale = checks.folders.filter((f) => f.kind === 'stale'), unk = checks.folders.filter((f) => f.kind !== 'stale');
    $('tdk-checks').innerHTML = (probs ?
      `<section class="tdk-card tdk-wide"><h4>Problems in your templates <span class="tdk-cnt${probs ? ' tdk-bad' : ''}">${probs}</span></h4><div class="tdk-probs">
        <div><div class="tdk-sub2" style="color:var(--tdk-warn)">Port used twice</div><p>Only one of the two can run at a time. unRAID doesn't warn about this when you add a container.</p>
          ${checks.ports.length ? checks.ports.map((p) => `<div class="tdk-it"><span><span class="tdk-fn">${esc(p.containers.join(' ↔ '))}</span><small>host port ${esc(p.port)} in each</small></span><span data-tip="Opens unRAID's edit page for ${esc(p.containers[1])} so you can change its port." class="tdk-tr"><button type="button" class="tdk-btn tdk-sm" data-act="editctr" data-c="${esc(p.containers[1])}">Edit</button></span></div>`).join('') : '<div class="tdk-it"><span class="tdk-none">None: every container has its own ports.</span></div>'}</div>
        <div><div class="tdk-sub2" style="color:var(--tdk-bad)">Folder that doesn't exist</div><p>Docker would create it empty at start, so the app looks like it lost its data, or writes to the wrong place.</p>
          ${checks.missing.length ? checks.missing.map((m) => `<div class="tdk-it"><span><span class="tdk-fn">${esc(m.container)}</span><small>${esc(m.path)} ${ARR} ${esc(m.target)}</small></span><span class="tdk-btns"><span data-tip="Restarts the container: Docker creates a missing folder when a container starts, empty. Nothing else changes." class="tdk-tr"><button type="button" class="tdk-btn tdk-sm" data-act="mrestart" data-c="${esc(m.container)}" data-p="${esc(m.path)}">Restart</button></span><span data-tip="Opens unRAID's edit page so you can fix or remove this path." class="tdk-tr"><a class="tdk-btn tdk-sm" href="${esc(m.edit)}">Edit</a></span></span></div>`).join('') : '<div class="tdk-it"><span class="tdk-none">None: every folder your containers use exists.</span></div>'}</div>
      </div></section>` : '') +
      `<section class="tdk-card"><h4>Templates with no container <span class="tdk-cnt">${checks.unused.length}</span></h4>
        <p>Saved templates for apps that aren't installed, plus the ones you archived.</p>${offNote}
        <select class="tdk-pickdd" id="tdk-tsel" aria-label="Pick a template"><option value="" selected disabled>Pick a template…</option>
          ${inList.length ? `<optgroup label="In Add Container's list (${inList.length})">${inList.map((u) => `<option value="${esc(u.tpl)}">${label(u)}</option>`).join('')}</optgroup>` : ''}
          ${arch.length ? `<optgroup label="Archived (${arch.length})">${arch.map((u) => `<option value="${esc(u.tpl)}">${label(u)}</option>`).join('')}</optgroup>` : ''}</select>
        <div class="tdk-pick" id="tdk-tpick"></div></section>
      <section class="tdk-card"><h4>Cleanup Appdata <span class="tdk-cnt">${checks.folders.length}</span></h4>
        <p>Folders in appdata that no container, plugin or script points at. Plugin and script folders are never listed.</p>${offNote}
        <select class="tdk-pickdd" id="tdk-asel" aria-label="Pick a folder"><option value="" selected disabled>Pick a folder…</option>
          ${stale.length ? `<optgroup label="${off ? 'Used by a saved template' : 'Left by a removed app'} (${stale.length})">${stale.map((f) => `<option value="${esc(f.name)}">${esc(f.name)}</option>`).join('')}</optgroup>` : ''}
          ${unk.length ? `<optgroup label="Nothing points at it (${unk.length})">${unk.map((f) => `<option value="${esc(f.name)}">${esc(f.name)}</option>`).join('')}</optgroup>` : ''}</select>
        <div class="tdk-pick" id="tdk-apick"></div></section>`;
  }
  function tpick(tpl) {
    const u = checks.unused.find((x) => x.tpl === tpl);
    if (!u) { $('tdk-tpick').innerHTML = ''; return; }
    const b = (attr, text, tip, cls = '') => `<span data-tip="${esc(tip)}"><button type="button" class="tdk-btn tdk-sm ${cls}" ${attr}>${text}</button></span>`;
    $('tdk-tpick').innerHTML = `<div class="tdk-pt">${av(u.tpl, 'tdk-lg')}<div><b>${esc(u.name)}</b><span style="font-size:12px;color:var(--tdk-muted)">${u.archived ? 'archived · kept only in Template Deck' : 'in Add Container\'s list'} · ${esc(u.file)}</span></div></div>
      ${u.overview ? `<div style="font-size:12.5px">${esc(u.overview)}</div>` : ''}
      <dl><dt>Image</dt><dd><code>${esc(u.image)}</code></dd><dt>Last running</dt><dd>${u.lastSeen ? esc(dayLabel(u.lastSeen)) : 'not since Template Deck was installed'}</dd><dt>Its folder</dt><dd>${u.folder ? `appdata/${esc(u.folder)} <span style="color:var(--tdk-muted)">(see Cleanup Appdata)</span>` : 'none left'}</dd></dl>
      <div class="tdk-btns">${u.archived
        ? b(`data-act="tpl" data-a="unarchive" data-t="${esc(u.tpl)}"`, 'Restore', 'Puts the template back in Add Container\'s list (as a file on the flash drive). The container isn\'t created.')
          + b(`data-act="reinst" data-t="${esc(u.tpl)}"`, 'Reinstall', 'Restores the template and opens unRAID\'s Add Container page with it filled in. You click Apply and watch unRAID\'s own progress.')
          + (u.version ? b(`data-act="view" data-v="${u.version}"`, 'View', 'Shows the full template.') : '')
          + b(`data-act="deltpl" data-t="${esc(u.tpl)}"`, 'Delete template', 'Deletes the template, after a warning. The app leaves Template Deck\'s lists; its history stays in All changes.', 'tdk-danger')
        : b(`data-act="tpl" data-a="archive" data-t="${esc(u.tpl)}"`, 'Archive', 'Removes the template file from the flash drive, so it leaves Add Container\'s list. Template Deck keeps it (with its icon) and can put it back any time.')
          + b(`data-act="reinst" data-t="${esc(u.tpl)}"`, 'Reinstall', 'Opens unRAID\'s Add Container page with this template filled in. You click Apply and watch unRAID\'s own progress.')
          + (u.version ? b(`data-act="view" data-v="${u.version}"`, 'View', 'Shows the full template.') + `<span data-tip="Saves the template as an .xml file."><a class="tdk-btn tdk-sm" href="${API}?a=xml&amp;id=${u.version}" download>Download .xml</a></span>` : '')
          + b(`data-act="deltpl" data-t="${esc(u.tpl)}"`, 'Delete template', 'Deletes the template file from the flash drive, after a warning. The app leaves Template Deck\'s lists; its history stays in All changes.', 'tdk-danger')}</div>`;
  }
  async function apick(name) {
    const f = checks.folders.find((x) => x.name === name);
    if (!f) { $('tdk-apick').innerHTML = ''; return; }
    $('tdk-apick').innerHTML = '<div class="tdk-notep">Measuring…</div>';
    const d = await get('a=folder&name=' + encodeURIComponent(name)).catch((e) => ({ error: e.message }));
    if (d.error) { $('tdk-apick').innerHTML = `<div class="tdk-notep">${esc(d.error)}</div>`; return; }
    const why = d.docker === false ? `${d.kind === 'stale' ? `Mapped by <b>${esc(d.app)}</b>. ` : ''}Docker isn't running, so Template Deck can't tell whether an installed app uses it.`
      : d.kind === 'stale' ? `Mapped by <b>${esc(d.app)}</b>, which is no longer installed.` : 'Nothing points at it: no container, plugin or script.';
    $('tdk-apick').innerHTML = `<div class="tdk-pt">${av(d.app || d.name, 'tdk-lg')}<div><b>${esc(d.name)}</b><span style="font-size:12px;color:var(--tdk-muted)">${esc(info.appdata || '/mnt/user/appdata')}/${esc(d.name)}</span></div></div>
      <div style="font-size:12.5px">${why}</div><dl><dt>Size</dt><dd>${size(d.bytes)} · ${d.files.toLocaleString()} files</dd><dt>Last changed</dt><dd>${d.changed ? esc(dayLabel(dayOf(d.changed))) : '—'}</dd></dl>
      <div class="tdk-btns"><span data-tip="Hides this folder from the list. Nothing is deleted."><button type="button" class="tdk-btn tdk-sm" data-act="keepf" data-n="${esc(d.name)}">Keep it</button></span>
        <span data-tip="Opens a warning window first. Deleting can't be undone."><button type="button" class="tdk-btn tdk-sm" data-act="delf" data-n="${esc(d.name)}">Delete…</button></span></div>`;
    $('tdk-apick').dataset.info = JSON.stringify(d);
  }
  // fresh: after an action, so the server works it out again instead of using its 10-minute copy
  async function refreshChecks(fresh) {
    try { checks = await get('a=checks' + (fresh ? '&fresh=1' : '')); } catch (e) { checks = { error: e.message }; }
    renderChecks();
    // a deleted container's heading may now offer Edit / Install (archived templates are only known from here)
    if (sel !== '*' && byKey()[sel.toLowerCase()]?.state === 'gone') renderTimeline();
  }

  // ---- loading ----
  // Every request starts at once and each part is drawn as soon as its own answer arrives: the list
  // and history first (fast), the container states and the backup strip when they're in.
  async function refresh() {
    const pOv = get('a=overview').catch(() => null);
    const pBk = get('a=backup').catch(() => null);
    const pCk = refreshChecks();
    const ovDone = pOv.then((o) => { ov = o; renderOverview(); if (list.length) renderList(); });
    const bkDone = pBk.then((b) => { backup = b; renderBackup(); });
    try {
      const [l, d] = await Promise.all([get('a=list'), get('a=days')]);
      list = l.containers; info = l; days = d.days;
      renderHead(); renderList();
      await loadEvents(true);
      renderTimeline();
    } catch (e) { $('tdk-tlp').innerHTML = `<div class="tdk-empty">${esc(e.message)}</div>`; }
    await Promise.all([ovDone, bkDone, pCk]);
  }

  // ---- clicks ----
  // the × inside a search box empties it (and updates what it searched), keeping the cursor there
  root.addEventListener('click', (e) => {
    const x = e.target.closest('.tdk-qx');
    if (!x) return;
    const i = x.parentElement.querySelector('input');
    i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); i.focus();
  });
  root.addEventListener('click', async (e) => {
    const t = e.target;
    if (t === shade || t.closest('[data-close]')) { closeWin(); return; }
    const s = t.closest('[data-sel]');
    if (s && !t.closest('.tdk-win')) { select(s.dataset.sel); return; }
    if (s && t.closest('.tdk-win')) { closeWin(); select(s.dataset.sel); return; }
    const day = t.closest('.tdk-day');
    if (day) { jumpTo(day.dataset.day); return; }
    const acc = t.closest('.tdk-acc > button');
    if (acc) {
      const a = acc.parentElement, open = a.classList.toggle('tdk-open');
      acc.setAttribute('aria-expanded', open);
      const inner = a.querySelector('.tdk-inner');
      if (open && a.dataset.dayctr && !inner.dataset.done) {
        inner.dataset.done = 1; inner.textContent = 'Loading…';
        const j = await get('a=dayctr&day=' + a.dataset.dayctr).catch(() => ({ containers: [] }));
        inner.innerHTML = j.containers.length ? `<div class="tdk-notep" style="margin-top:0">${plural(j.containers.length, 'container')} · ${j.containers.filter((x) => x.state === 'running').length} running</div><div class="tdk-icons-day">${j.containers.map((x) => `<button type="button" class="tdk-who" data-sel="${esc(x.tpl)}" data-tip="${esc(x.name)}${x.state === 'running' ? '' : ' · stopped'}">${av(x.tpl, x.state === 'running' ? '' : 'tdk-grey')}</button>`).join('')}</div>` : 'Not recorded for this day.';
      }
      if (open && a.dataset.also && !inner.dataset.done) {
        inner.dataset.done = 1; inner.textContent = 'Loading…';
        const j = await get('a=events&day=' + a.dataset.also).catch(() => ({ events: [] }));
        const others = j.events.filter((x) => x.tpl.toLowerCase() !== sel.toLowerCase());
        // each: {icon} Name  hh:mm, the headline beside it, then what changed indented under the name
        inner.innerHTML = others.map((x) => `<div class="tdk-aev"><div class="tdk-aevh">${av(x.tpl)}<button type="button" class="tdk-aevn" data-sel="${esc(x.tpl)}" data-tip="Open ${esc(x.name)}'s history">${esc(x.name)}</button><span class="tdk-aevt">${hm(x.ts)}</span><span class="tdk-aevk">${esc(headline(x))}</span></div>
          <div class="tdk-aevb">${changeList(x.data.changes)}${x.data.note ? `<div class="tdk-notep">${esc(x.data.note)}</div>` : ''}</div></div>`).join('') || '<div class="tdk-notep">Nothing else changed.</div>';
      }
      return;
    }
    const b = t.closest('[data-act],[data-do]');
    if (!b) return;
    try {
      if (b.dataset.do === 'restore') doRestore({ action: 'restore', id: b.dataset.v });
      else if (b.dataset.do === 'undo') doRestore({ action: 'undo', event: b.dataset.ev });
      else if (b.dataset.act === 'view') await viewWin(b.dataset.v);
      else if (b.dataset.act === 'cmp') { win.dataset.only = 'yes'; await cmpWin(b.dataset.v, b.dataset.tpl); }
      else if (b.dataset.act === 'restore') restoreWin(b.dataset.v, b.dataset.tpl, Number(b.dataset.ts));
      else if (b.dataset.act === 'undo') undoWin(b.dataset.ev, b.dataset.tpl);
      else if (b.dataset.act === 'bkdetails') backupWin();
      else if (b.dataset.act === 'pop') {
        // open at once, then ask Docker: the state shown may be up to a minute old (stopped elsewhere)
        const name = b.dataset.c, was = ovOf(name)?.state;
        popWin(name);
        await refreshOverview();
        if (!shade.hidden && win.querySelector('.tdk-cpop') && $('tdk-wh')?.textContent === ovOf(name)?.name && ovOf(name)?.state !== was) popWin(name);
      }
      else if (b.dataset.act === 'editctr') { const c = ovOf(b.dataset.c); if (c && c.edit) location.href = c.edit; else toast('Its template is missing, so unRAID can\'t edit it.'); }
      else if (b.dataset.act === 'tpl') {
        const t = b.dataset.t, a = b.dataset.a;
        b.disabled = true;
        await post({ action: a, tpl: t });
        toast(a === 'archive' ? 'Archived. It\'s no longer in Add Container\'s list.' : 'Restored to Add Container\'s list.');
        await refreshChecks(true); await refresh();
        $('tdk-tc').classList.add('tdk-open');
        if ($('tdk-tsel')) { $('tdk-tsel').value = t; tpick(t); }
      }
      else if (b.dataset.act === 'reinst') {
        const u = unusedOf(b.dataset.t) || { tpl: b.dataset.t, name: byKey()[b.dataset.t.toLowerCase()]?.name || b.dataset.t, archived: false };
        openWin(`<h4 id="tdk-wh">Reinstall ${esc(u.name)}?</h4><p>${u.archived ? 'The template goes back in Add Container\'s list, then ' : ''}unRAID's <b>Add Container</b> page opens with it filled in. You review it and click Apply; unRAID shows its own progress while it pulls the image and creates the container.</p>
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-go" data-do="reinst" data-t="${esc(u.tpl)}">Open Add Container</button></div>`);
      }
      else if (b.dataset.do === 'reinst') { const j = await post({ action: 'reinstall', tpl: b.dataset.t }); location.href = j.url; }
      else if (b.dataset.act === 'deltpl' || b.dataset.act === 'forgetask') {
        // both take the app out of every list; its history stays in All changes, where search finds it
        const del = b.dataset.act === 'deltpl', t = b.dataset.t;
        const name = byKey()[t.toLowerCase()]?.name || unusedOf(t)?.name || t;
        const u = unusedOf(t), archived = u && u.archived;
        openWin(`<div class="tdk-warnhead"><span class="tdk-warnic" aria-hidden="true">!</span><h4 id="tdk-wh">${del ? `Delete the ${esc(name)} template?` : `Remove ${esc(name)} from the list?`}</h4></div>
          <p>${del ? (archived ? `The copy of its template kept in Template Deck is deleted.` : `The file <code>my-${esc(t)}.xml</code> is deleted from the flash drive, so ${esc(name)} leaves unRAID's Add Container list.`) + ' ' : ''}${esc(name)} no longer appears anywhere in Template Deck: not in the side list, not in Template check.</p>
          ${checks && checks.docker === false ? `<p class="tdk-warnline">Docker isn't running, so ${esc(name)} may still be installed.</p>` : ''}
          <div class="tdk-keepbox"><b>What stays</b><ul><li>Its entries in <b>All changes</b>, with every version (View and Download still work). Search for “${esc(name)}” there to find them.</li><li>Its appdata folder: it isn't touched.</li><li>If you install it again, it comes back by itself.</li></ul></div>
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-bad" data-do="${del ? 'deltpl' : 'forget'}" data-t="${esc(t)}">${del ? 'Delete template' : 'Remove from list'}</button></div>`);
      }
      else if (b.dataset.do === 'deltpl' || b.dataset.do === 'forget') {
        b.disabled = true;
        const del = b.dataset.do === 'deltpl';
        try {
          await post({ action: del ? 'deltemplate' : 'forget', tpl: b.dataset.t });
          closeWin(); toast(del ? 'Template deleted. Its history is in All changes.' : 'Removed from the list. Its history is in All changes.');
          if (sel.toLowerCase() === b.dataset.t.toLowerCase()) sel = '*';
        } catch (err) { closeWin(); toast(err.message); }
        await refreshChecks(true); await refresh();
      }
      else if (b.dataset.act === 'stripl' || b.dataset.act === 'stripr') stripStep(b.dataset.act === 'stripl' ? -1 : 1);
      else if (b.dataset.act === 'opts') {
        const s = await get('a=settings');
        const keep = [['0', 'Forever'], ['1', '1 year'], ['2', '2 years'], ['5', '5 years']].map(([v, t]) => `<option value="${v}"${s.keep === v ? ' selected' : ''}>${t}</option>`).join('');
        openWin(`<h4 id="tdk-wh">Options</h4>
          <div class="tdk-opt"><span><b>Keep history for</b><small>Older changes are removed once a day. Each template's newest version always stays, so new changes can still be compared with it.</small></span><select class="tdk-dd" id="tdk-optkeep" aria-label="Keep history for">${keep}</select></div>
          <label class="tdk-opt"><input type="checkbox" id="tdk-optbk"${s.backupstrip === 'yes' ? ' checked' : ''}><span><b>Appdata Backup strip</b><small>How last night's Appdata Backup went, above the history. Shown only when the Appdata Backup plugin is installed.</small></span></label>
          <label class="tdk-opt"><input type="checkbox" id="tdk-optdb"${s.dockerbutton === 'yes' ? ' checked' : ''}><span><b>Template Deck button on the Docker page</b><small>Adds a Template Deck button after Add Container, at the bottom of unRAID's Docker page. Nothing else on that page is changed.</small></span></label>
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-go" data-do="saveopts">Save</button></div>`);
      }
      else if (b.dataset.do === 'saveopts') {
        b.disabled = true;
        try {
          await post({ action: 'settings', keep: $('tdk-optkeep').value, backupstrip: $('tdk-optbk').checked ? 'yes' : 'no', dockerbutton: $('tdk-optdb').checked ? 'yes' : 'no' });
          closeWin(); toast('Saved.');
          backup = await get('a=backup').catch(() => null); renderBackup();
        } catch (err) { b.disabled = false; toast(err.message); }
      }
      else if (b.dataset.act === 'mrestart') {
        // a folder that doesn't exist: restarting the container makes Docker create it (empty)
        const name = b.dataset.c, path = b.dataset.p;
        if (!ov) await refreshOverview();
        const c = ovOf(name);
        if (!c) { toast(`${name} isn't a container any more.`); return; }
        const act = c.state === 'running' ? 'restart' : 'start';
        openWin(`<h4 id="tdk-wh">${act === 'restart' ? 'Restarting' : 'Starting'} ${esc(c.name)}…</h4>
          <p class="tdk-progress"><span class="tdk-spin" aria-hidden="true"></span>Docker creates <code>${esc(path)}</code> as the container starts.</p>
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" disabled>Done</button></div>`);
        let msg;
        try {
          await dockerAction(act, c);
          await refreshChecks(true);
          const still = checks && checks.missing && checks.missing.some((m) => m.container === name && m.path === path);
          msg = still ? `<p class="tdk-warnline">${esc(c.name)} ${act === 'restart' ? 'restarted' : 'started'}, but <code>${esc(path)}</code> still doesn't exist. Use Edit to check the path.</p>`
            : `<p><b>${esc(c.name)} ${act === 'restart' ? 'restarted' : 'started'}.</b> <code>${esc(path)}</code> exists now (empty), so the problem is cleared.</p>`;
        } catch (err) { msg = `<p class="tdk-warnline">${esc(c.name)}: ${esc(err.message)}</p>`; }
        if (!shade.hidden && win.querySelector('.tdk-progress')) openWin(`<h4 id="tdk-wh">${esc(c.name)}</h4>${msg}<div class="tdk-wbtns"><button type="button" class="tdk-btn tdk-go" data-close>Done</button></div>`);
        await refreshOverview();
        $('tdk-tc').classList.add('tdk-open');
      }
      else if (b.dataset.act === 'keepf') { await post({ action: 'keepfolder', name: b.dataset.n }); toast('Kept. It won\'t be listed again.'); await refreshChecks(true); $('tdk-tc').classList.add('tdk-open'); }
      else if (b.dataset.act === 'delf') {
        const d = JSON.parse($('tdk-apick').dataset.info || '{}');
        openWin(`<h4 id="tdk-wh" style="color:var(--tdk-bad)">Delete appdata/${esc(d.name)}?</h4>
          <p>This <b>permanently deletes</b> the folder <code>${esc(d.name)}</code> in appdata and everything in it (${size(d.bytes)}, ${d.files.toLocaleString()} files). It can't be undone.</p>
          ${d.docker === false ? `<p class="tdk-warnline">Docker isn't running, so ${d.app ? esc(d.app) : 'an app that uses this folder'} may still be installed.</p>` : ''}
          <p class="tdk-warnline">If this folder belongs to a plugin, script or container you still use, that will break.</p>
          ${d.top && d.top.length ? `<div class="tdk-secl">Inside</div><table class="tdk-kv">${d.top.map((x) => `<tr><td><code>${esc(x)}</code></td></tr>`).join('')}</table>` : ''}
          ${backup && backup.good ? `<p style="margin-top:10px;font-size:12.5px;color:var(--tdk-muted)">Your last good appdata backup: ${esc(dayLabel(backup.good.day))}.</p>` : ''}
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-bad" data-do="delf" data-n="${esc(d.name)}"${d.docker === false ? ' data-nodocker="1"' : ''}>Delete for good</button></div>`);
      }
      else if (b.dataset.do === 'delf') {
        win.querySelectorAll('button').forEach((x) => { x.disabled = true; });
        try { await post({ action: 'delfolder', name: b.dataset.n, ...(b.dataset.nodocker ? { nodocker: 1 } : {}) }); closeWin(); toast('Deleted.'); } catch (err) { closeWin(); toast(err.message); }
        await refreshChecks(true); $('tdk-tc').classList.add('tdk-open');
      }
      else if (b.dataset.act === 'cupd') {
        // unRAID's own update: the same question and the same progress window as the Docker page
        const n = b.dataset.c;
        if (typeof openDocker !== 'function') { toast('Update it from unRAID\'s Docker page.'); return; }
        closeWin();
        const go = () => openDocker('update_container ' + encodeURIComponent(n), 'Update container: ' + n, '', 'tdkAfterUpdate');
        if (typeof swal === 'function') swal({ title: 'Are you sure?', text: 'Update container: ' + esc(n), type: 'warning', html: true, showCancelButton: true, closeOnConfirm: false, confirmButtonText: 'Yes, update it!', cancelButtonText: 'Cancel' }, go);
        else go();
      }
      else if (b.dataset.act === 'logs') { if (typeof openTerminal === 'function') openTerminal('docker', b.dataset.c, '.log'); else toast('Open the logs from unRAID\'s Docker page.'); }
      else if (b.dataset.act === 'console') { if (typeof openTerminal === 'function') openTerminal('docker', b.dataset.c, b.dataset.sh || 'sh'); else toast('Open the console from unRAID\'s Docker page.'); }
      else if (b.dataset.act === 'cact') {
        const c = ovOf(b.dataset.c), a = b.dataset.a;
        win.querySelectorAll('button').forEach((x) => { x.disabled = true; });
        b.textContent = { start: 'Starting…', stop: 'Stopping…', restart: 'Restarting…' }[a];
        try { await dockerAction(a, c); toast(`${c.name} ${{ start: 'started', stop: 'stopped', restart: 'restarted' }[a]}.`); }
        catch (err) { toast(`${c.name}: ${err.message}`); }
        // wait (up to ~12 s) until Docker reports the new state, so the buttons match it
        const want = a === 'stop' ? (s) => s !== 'running' : (s) => s === 'running';
        for (let i = 0; i < 12; i++) {
          await refreshOverview();
          if (want(ovOf(c.name)?.state)) break;
          await new Promise((r) => setTimeout(r, 1000));
        }
        popWin(c.name);
      }
      else if (b.dataset.act === 'rmask') {
        const c = ovOf(b.dataset.c);
        openWin(`<h4 id="tdk-wh">Remove the <span class="tdk-fn">${esc(c.name)}</span> container?</h4>
          <p>The container is removed. Its template stays, so it can be put back from Add Container (or from its history here). Its appdata folder isn't touched.</p>
          <label style="font-size:13px;display:flex;gap:7px;align-items:center"><input type="checkbox" id="tdk-rmimg"> Also remove its image (<code>${esc(c.image)}</code>)</label>
          <div class="tdk-wbtns"><button type="button" class="tdk-btn" data-close>Cancel</button><button type="button" class="tdk-btn tdk-bad" data-do="rm" data-c="${esc(c.name)}">Remove container</button></div>`);
      }
      else if (b.dataset.do === 'rm') {
        const c = ovOf(b.dataset.c), img = $('tdk-rmimg')?.checked;
        win.querySelectorAll('button').forEach((x) => { x.disabled = true; });
        try { await dockerAction(img ? 'remove_all' : 'remove_container', c, img ? c.image : ''); closeWin(); toast(`${c.name} removed.`); }
        catch (err) { closeWin(); toast(`${c.name}: ${err.message}`); }
        await post({ action: 'check' }).catch(() => {});
        await refresh();
      }
      else if (b.dataset.act === 'more') { await loadEvents(false); renderTimeline(); }
    } catch (err) { toast(err.message); }
  });
  root.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !shade.hidden) { e.preventDefault(); closeWin(); return; }
    const r = e.target.closest('.tdk-row');
    if (r && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); select(r.dataset.sel); }
  });
  root.addEventListener('change', (e) => { if (e.target.id === 'tdk-year') { year = e.target.value; const first = days.find((d) => d.day.startsWith(year)); if (first) jumpTo(first.day); } });
  $('tdk-q').addEventListener('input', (e) => { q = e.target.value.trim().toLowerCase(); renderList(); play($('tdk-list')); });
  // All changes search: asks the server (so older entries are found too), a moment after typing stops;
  // the box is redrawn with the timeline, so the cursor is put back where it was
  let evqTimer = 0;
  root.addEventListener('input', (e) => {
    if (e.target.id !== 'tdk-evq') return;
    clearTimeout(evqTimer);
    const v = e.target.value.trim();
    evqTimer = setTimeout(async () => {
      if (v === evQ) return;
      evQ = v;
      const box = $('tdk-evq'), pos = box ? box.selectionStart : v.length;
      await loadEvents(true); renderTimeline();
      const nb = $('tdk-evq');
      if (nb) { nb.focus(); nb.setSelectionRange(pos, pos); }
    }, 300);
  });
  $('tdk-tcbtn').addEventListener('click', () => {
    const open = $('tdk-tc').classList.toggle('tdk-open');
    $('tdk-tcbtn').setAttribute('aria-expanded', open);
    try { localStorage.setItem('tdk-tc-open', open ? '1' : '0'); } catch (e) { /* private window */ }
  });
  root.addEventListener('change', (e) => {
    if (e.target.id === 'tdk-tsel') tpick(e.target.value);
    if (e.target.id === 'tdk-asel') apick(e.target.value);
  });
  $('tdk-ovbtn').addEventListener('click', () => {
    const open = $('tdk-ov').classList.toggle('tdk-open');
    $('tdk-ovbtn').setAttribute('aria-expanded', open);
    try { localStorage.setItem('tdk-ov-open', open ? '1' : '0'); } catch (e) { /* private window */ }
  });
  $('tdk-hidedel').addEventListener('change', (e) => {
    hideDel = e.target.checked; $('tdk-chipgone').disabled = hideDel;
    if (hideDel && filt === 'gone') filt = 'all';
    root.querySelectorAll('.tdk-chip').forEach((x) => x.classList.toggle('tdk-on', x.dataset.f === filt));
    renderList(); play($('tdk-list'));
  });
  root.querySelectorAll('.tdk-chip').forEach((c) => c.addEventListener('click', () => { if (c.disabled) return; filt = c.dataset.f; root.querySelectorAll('.tdk-chip').forEach((x) => x.classList.toggle('tdk-on', x === c)); renderList(); play($('tdk-list')); }));
  // opening (or reloading) the page runs a fresh check in the background, so a reload is all it takes
  // to be current; the page shows what it already knows first, then updates if anything changed
  async function checkOnOpen() {
    const sig = (cs) => JSON.stringify(cs.map((c) => [c.tpl, c.last, c.state, c.icon]));
    const was = sig(list);
    try { await post({ action: 'check' }); } catch (e) { return; }
    const l = await get('a=list').catch(() => null);
    if (l && sig(l.containers) !== was) await refresh();
    else await refreshOverview();
  }
  // a save made elsewhere shows up here without reloading the page
  setInterval(async () => {
    if (document.hidden || !shade.hidden) return;
    try {
      const l = await get('a=list');
      if (l.lastcheck !== info.lastcheck || l.containers.length !== list.length) { const keep = $('tdk-tline')?.scrollTop; await refresh(); if ($('tdk-tline') && keep) $('tdk-tline').scrollTop = keep; }
      else await refreshOverview();   // containers start and stop without any template changing
    } catch (e) { /* next time */ }
  }, 60000);

  // the page fills exactly the space between where it starts and unRAID's footer, whatever the
  // header, theme or window height, so the Template check bar always shows at the bottom
  function fitHeight() {
    if (innerWidth <= 900) { root.style.height = ''; return; }   // narrow screens scroll the whole page
    const top = root.getBoundingClientRect().top + scrollY;
    const foot = document.getElementById('footer');
    const fh = foot && getComputedStyle(foot).position === 'fixed' ? foot.offsetHeight : 0;
    root.style.height = Math.max(480, Math.floor(innerHeight - top - fh - 12)) + 'px';
  }
  fitHeight();
  addEventListener('resize', fitHeight);
  addEventListener('load', fitHeight);

  refresh().then(checkOnOpen);
})();
