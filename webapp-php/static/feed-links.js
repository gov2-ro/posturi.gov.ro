/*
 * The links of the subscription block (partials/follow_block.php), kept in step with the address bar, and the
 * buttons that copy a link. One file for the list (pages/list.php) and the alert builder (pages/alerts_builder.php).
 * Plain script, no dependency; the block works without it (the server renders the hrefs).
 */
(function () {
  'use strict';

  /**
   * Export links follow the active filters.
   *
   * The block sits outside #results, so the list never re-renders it on a filter change. Without this the RSS,
   * Atom and iCal hrefs keep the query string of the last full page load, and subscribing after narrowing the
   * filters hands the reader a feed of the old search, silently. `page`, `sort` and `title` are dropped for the
   * same reason feed_url() drops them on the server.
   *
   * sync({ hrefs: false }) leaves the hrefs as the server rendered them (the alert builder, whose block is re-rendered
   * with each result and whose filters are not the whole query string) and only prepares the copy buttons.
   */
  function sync(opts) {
    var hrefs = !(opts && opts.hrefs === false);
    // Looked up on every call: a history restore replaces the body, and a NodeList kept from init would
    // point at detached links.
    var feedLinks  = document.querySelectorAll('[data-feed]');
    var gcalLink   = document.querySelector('[data-gcal]');
    var webcalLink = document.querySelector('[data-webcal]');
    if (hrefs) syncHrefs(feedLinks, gcalLink, webcalLink);
    syncCopy();
  }

  function syncHrefs(feedLinks, gcalLink, webcalLink) {
    var params = new URLSearchParams(location.search);
    params.delete('page');
    params.delete('sort');
    params.delete('title');   // old calendar links; feed_url() drops it too
    // The filter form serialises an emptied search box as `q=`; an empty value selects nothing, so keep it
    // out of subscription URLs.
    Array.from(params.keys()).forEach(function (k) {
      if (params.getAll(k).every(function (v) { return v === ''; })) params.delete(k);
    });
    var qs = params.toString();
    feedLinks.forEach(function (a) {
      a.setAttribute('href', '/' + a.dataset.feed + (qs ? '?' + qs : ''));
    });

    var icsAbs = location.origin + '/posturi.ics' + (qs ? '?' + qs : '');
    if (gcalLink) {
      gcalLink.setAttribute('href',
        'https://calendar.google.com/calendar/u/0/r/settings/addbyurl?url=' + encodeURIComponent(icsAbs));
    }
    if (webcalLink) webcalLink.setAttribute('href', icsAbs.replace(/^https?:/, 'webcal:'));
  }

  function syncCopy() {
    // Copy buttons need script (the clipboard), so they ship hidden. A copied address is stale once the
    // filters move: clear the notice and the manual fallback rather than leave an old URL on screen.
    document.querySelectorAll('[data-copy]').forEach(function (b) { b.hidden = false; });
    var fb = document.getElementById('feed-copy-fallback');
    var st = document.getElementById('feed-copy-status');
    if (fb) fb.hidden = true;
    if (st) st.textContent = '';
  }

  // Copy a subscription link. The URL is the one in the link's current href (so it carries the encoded
  // filters exactly as the reader will request them), made absolute. If the clipboard is unavailable or
  // refuses, the same URL is shown selected.
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest && ev.target.closest('[data-copy]');
    if (!btn) return;
    var link = document.querySelector('[data-feed="' + btn.dataset.copy + '"]');
    if (!link) return;
    var url = location.origin + link.getAttribute('href');
    var status = document.getElementById('feed-copy-status');
    var fb = document.getElementById('feed-copy-fallback');
    var input = document.getElementById('feed-copy-url');
    function showUrl() {
      if (!input || !fb) return;
      input.value = url;
      fb.hidden = false;
      input.focus();
      input.select();
      if (status) status.textContent = 'Nu am putut copia automat; adresa este selectată mai jos.';
    }
    try {
      if (!navigator.clipboard || !navigator.clipboard.writeText) { showUrl(); return; }
      navigator.clipboard.writeText(url).then(function () {
        if (fb) fb.hidden = true;
        if (status) status.textContent = 'Link copiat: ' + link.textContent.trim() + '.';
      }, showUrl);
    } catch (err) { showUrl(); }
  });

  window.PosturiFeedLinks = { sync: sync };
})();
