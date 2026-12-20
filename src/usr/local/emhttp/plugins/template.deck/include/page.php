<?
/* Template Deck: the page. Drawn only inside the webGUI (TemplateDeck.page); the data comes from
 * include/api.php and is drawn by template-deck.js. */
if (!isset($display)) return;
$tdTheme = in_array($display['theme'] ?? 'white', ['black', 'gray']) ? 'dark' : 'light';
?>
<style>#tdeck { visibility: hidden; }</style>
<link type="text/css" rel="stylesheet" href="<?autov('/plugins/template.deck/template-deck.css')?>">

<div id="tdeck" class="tdk-<?=$tdTheme?>">
  <div class="tdk-body">
    <aside class="tdk-panel tdk-side" aria-label="Containers">
      <header class="tdk-head">
        <img class="tdk-logo" src="<?autov('/plugins/template.deck/templatedeck-logo.png')?>" alt="" aria-hidden="true">
        <h1>Template Deck</h1>
        <button type="button" class="tdk-gear tdk-tr" id="tdk-opts" data-act="opts" aria-label="Options" data-tip="Options"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg></button>
      </header>
      <span class="tdk-qwrap"><input id="tdk-q" class="tdk-search" type="search" placeholder="Search containers" aria-label="Search containers" autocomplete="off"><button type="button" class="tdk-qx" aria-label="Clear the search" tabindex="-1">×</button></span>
      <label class="tdk-hide"><input type="checkbox" id="tdk-hidedel" checked> Hide deleted</label>
      <div class="tdk-chips" role="group" aria-label="Show">
        <button type="button" class="tdk-chip tdk-on tdk-tl" data-f="all" data-tip="Every container (deleted ones too, when Hide deleted is off).">All</button>
        <button type="button" class="tdk-chip" data-f="stopped" data-tip="Only containers that aren't running right now.">Stopped</button>
        <button type="button" class="tdk-chip tdk-tr" data-f="gone" id="tdk-chipgone" disabled data-tip="Only deleted containers and templates with no container. Turn off Hide deleted first.">Deleted</button>
      </div>
      <div class="tdk-list" id="tdk-list" role="listbox" aria-label="Containers"></div>
    </aside>

    <main class="tdk-right">
      <section class="tdk-panel tdk-ov" id="tdk-ov">
        <div class="tdk-ovrow">
          <div class="tdk-stats" id="tdk-stats"></div>
          <span class="tdk-grow"></span>
          <button type="button" class="tdk-btn" id="tdk-ovbtn" aria-expanded="false" aria-controls="tdk-ovbody" hidden>All containers <span class="tdk-chev" aria-hidden="true">▾</span></button>
        </div>
        <div class="tdk-fold" id="tdk-ovbody"><div>
          <div class="tdk-grid" id="tdk-grid"></div>
          <div class="tdk-legend"><span><i class="tdk-sw"></i>Colour: running</span><span><i class="tdk-sw tdk-sw-off"></i>Grey: stopped on purpose</span><span class="tdk-lw"><i class="tdk-sw tdk-sw-amber"></i>Dashed amber ring: stopped, but set to start automatically</span><span class="tdk-lb"><i class="tdk-sw tdk-sw-sick"></i>Red ring and ! badge: running, but not healthy</span><span class="tdk-lu" hidden><i class="tdk-sw tdk-sw-upd"></i>Orange arrow: update available</span></div>
        </div></div>
      </section>
      <section class="tdk-panel tdk-bk" id="tdk-bk" hidden></section>
      <section class="tdk-panel tdk-tlp" id="tdk-tlp" aria-live="polite"><div class="tdk-empty">Loading…</div></section>
      <section class="tdk-panel tdk-tc" id="tdk-tc">
        <button type="button" class="tdk-sum" id="tdk-tcbtn" aria-expanded="false" aria-controls="tdk-checks"><span class="tdk-tw" id="tdk-tcsum"><b class="tdk-tch">Template check</b><span class="tdk-wait">checking…</span></span><span class="tdk-chev" aria-hidden="true">▾</span></button>
        <div class="tdk-fold"><div><div class="tdk-checks" id="tdk-checks"></div></div></div>
      </section>
    </main>
  </div>
  <div class="tdk-shade" id="tdk-shade" hidden><div class="tdk-win" id="tdk-win" role="dialog" aria-modal="true" aria-labelledby="tdk-wh"></div></div>
</div>

<script src="<?autov('/plugins/template.deck/template-deck.js')?>"></script>
