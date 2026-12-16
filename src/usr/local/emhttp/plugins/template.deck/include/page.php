<?
/* Template Deck: the page. Drawn only inside the webGUI (TemplateDeck.page); the data comes from
 * include/api.php and is drawn by template-deck.js. */
if (!isset($display)) return;
$tdTheme = in_array($display['theme'] ?? 'white', ['black', 'gray']) ? 'dark' : 'light';
?>
<style>#td { visibility: hidden; }</style>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap">
<link type="text/css" rel="stylesheet" href="<?autov('/plugins/template.deck/template-deck.css')?>">

<div id="td" class="td-<?=$tdTheme?>">
  <div class="td-body">
    <header class="td-head">
      <span class="td-logo" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 7h8M8 11h8M8 15h5"/></svg></span>
      <h1>Template Deck</h1>
    </header>

    <aside class="td-panel td-side" aria-label="Containers">
      <input id="td-q" class="td-search" type="search" placeholder="Search containers" aria-label="Search containers" autocomplete="off">
      <label class="td-hide"><input type="checkbox" id="td-hidedel" checked> Hide deleted</label>
      <div class="td-chips" role="group" aria-label="Show">
        <button type="button" class="td-chip td-on td-tl" data-f="all" data-tip="Every container (deleted ones too, when Hide deleted is off).">All</button>
        <button type="button" class="td-chip" data-f="stopped" data-tip="Only containers that aren't running right now.">Stopped</button>
        <button type="button" class="td-chip td-tr" data-f="gone" id="td-chipgone" disabled data-tip="Only deleted containers and templates with no container. Turn off Hide deleted first.">Deleted</button>
      </div>
      <div class="td-list" id="td-list" role="listbox" aria-label="Containers"></div>
    </aside>

    <main class="td-right">
      <section class="td-panel td-ov" id="td-ov">
        <div class="td-ovrow">
          <button type="button" class="td-sum" id="td-ovbtn" aria-expanded="false" aria-controls="td-grid" hidden><span class="td-tw" id="td-ovsum"></span><span class="td-chev" aria-hidden="true">▾</span></button>
          <span class="td-grow"></span>
          <div class="td-stat"><b id="td-n">—</b><span>containers</span></div>
          <div class="td-stat"><b id="td-lastc">—</b><span id="td-lastc-s">last change</span></div>
          <button type="button" class="td-btn td-tr" id="td-check" data-tip="Look for template changes now. Changes are also caught automatically within seconds of a save.">Check now</button>
        </div>
        <div class="td-grid" id="td-grid"></div>
        <div class="td-legend"><span>Colour: running</span><span>Grey: stopped on purpose</span><span class="td-lw">Amber ring: stopped, but set to start automatically</span><span class="td-lb">Red ring: running, but not healthy</span></div>
      </section>
      <section class="td-panel td-bk" id="td-bk" hidden></section>
      <section class="td-panel td-tlp" id="td-tlp" aria-live="polite"><div class="td-empty">Loading…</div></section>
      <section class="td-panel td-tc" id="td-tc" hidden>
        <button type="button" class="td-sum" id="td-tcbtn" aria-expanded="false" aria-controls="td-checks"><span class="td-tw" id="td-tcsum"><b class="td-tch">Template check</b></span><span class="td-chev" aria-hidden="true">▾</span></button>
        <div class="td-checks" id="td-checks"></div>
      </section>
    </main>
  </div>
  <div class="td-shade" id="td-shade" hidden><div class="td-win" id="td-win" role="dialog" aria-modal="true" aria-labelledby="td-wh"></div></div>
</div>

<script src="<?autov('/plugins/template.deck/template-deck.js')?>"></script>
