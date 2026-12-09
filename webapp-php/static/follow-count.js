/*
 * ALERT-BUILDER-V3 — the count in the masthead item „Urmărește”: the new postings since the reader's last visit of the Flux tab.
 *
 * It counts the open postings that the saved searches and the followed employers find, published after the day of the last
 * visit (the answer of /flux.json has the day of publication, not the hour, so a posting of the day of the visit is not new).
 * The saved postings (bookmarks) are not in the count. A reader with no saved search and no followed employer sends no
 * request and sees no count. A count of 0 is not shown either.
 *
 * localStorage:
 *   posturi.flux.seen   the time of the last visit of the Flux tab (ISO). The first run stores the current time: the count starts at 0.
 *   posturi.flux.count  {sig, at, pubs}: the last answer (the days of publication of its rows), its time, and the request
 *                       that it answers. One request at most each hour for the same set of keys.
 * The Flux tab (a visible [data-flux-panel]) sets `seen` to now and hides the count: a visit resets it. It sends no request (flux.js does).
 */
(function () {
  'use strict';

  var SEEN = 'posturi.flux.seen';
  var CACHE = 'posturi.flux.count';
  var HOUR = 3600000;
  var badge = document.querySelector('[data-saved-count]');
  if (!badge) return;
  var seq = 0;

  function read(k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } }
  function write(k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* private mode: no count memory */ } }

  /** The day (YYYY-MM-DD) of a time, in Bucharest: the day that the postings use. */
  function day(ms) {
    try { return new Date(ms).toLocaleDateString('sv-SE', { timeZone: 'Europe/Bucharest' }); }
    catch (e) { return new Date(ms).toISOString().slice(0, 10); }
  }

  function seenTime(visit) {
    var now = Date.now();
    var t = Date.parse(read(SEEN) || '');
    if (visit || isNaN(t)) { write(SEEN, new Date(now).toISOString()); return now; }
    return t;
  }

  /** The request of the reader's searches and employers (the same keys as static/flux.js), or ''. */
  function request() {
    var params = new URLSearchParams();
    try { if (window.PosturiSearches) window.PosturiSearches.list().slice(0, 4).forEach(function (r) { params.append('s[]', r.key); }); } catch (e) { /* none */ }
    try { if (window.PosturiEmployers) window.PosturiEmployers.list().slice(0, 10).forEach(function (r) { params.append('e[]', r.slug); }); } catch (e) { /* none */ }
    var qs = params.toString();
    return qs ? '/flux.json?' + qs : '';
  }

  function show(pubs, seen) {
    var d = day(seen);
    var n = pubs.filter(function (p) { return typeof p === 'string' && p > d; }).length;
    if (n < 1) { hide(); return; }   // "with count in brackets, if any": 0 shows nothing
    badge.textContent = '(' + n + ')';
    badge.setAttribute('data-new-count', String(n));
    badge.hidden = false;
  }

  function hide() { badge.hidden = true; badge.removeAttribute('data-new-count'); }

  function run() {
    var visit = !!document.querySelector('[data-flux-panel]:not([hidden])');
    var seen = seenTime(visit);
    var url = request();
    // The Flux tab loads its own /flux.json (static/flux.js): a visit resets `seen` and the count, and sends no request.
    if (visit || !url) { hide(); return; }
    var cached = null;
    try { cached = JSON.parse(read(CACHE) || 'null'); } catch (e) { cached = null; }
    if (cached && cached.sig === url && Array.isArray(cached.pubs) && Date.now() - cached.at < HOUR) { show(cached.pubs, seen); return; }
    var mine = ++seq;
    fetch(url, { method: 'GET', credentials: 'omit', cache: 'no-store', headers: { 'Accept': 'application/json' } })
      .then(function (res) { if (!res.ok) throw new Error('http ' + res.status); return res.json(); })
      .then(function (j) {
        if (mine !== seq || !j || !Array.isArray(j.rows)) return;
        var pubs = j.rows.map(function (r) { return r.published_at; }).filter(Boolean);
        write(CACHE, JSON.stringify({ sig: url, at: Date.now(), pubs: pubs }));
        show(pubs, seenTime(false));
      })
      .catch(function () { /* no count this time; the next page asks again */ });
  }

  document.addEventListener('posturi:searches-changed', run);
  document.addEventListener('posturi:employers-changed', run);
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) run(); });
  run();
})();
