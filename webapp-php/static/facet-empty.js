/* ALERT-BUILDER (phase 3): the toggle "Arată și opțiunile fără anunțuri" of the filter list.
 * The server renders the options that no posting matches, hidden by a class. This script sets
 * `data-show-empty` on <html> and keeps the choice in localStorage. It adds no URL parameter. */
(function () {
  var KEY = 'posturi.facets.empty', root = document.documentElement;
  function stored() { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return false; } }
  function apply(on) {
    if (on) root.setAttribute('data-show-empty', ''); else root.removeAttribute('data-show-empty');
    document.querySelectorAll('[data-empty-toggle]').forEach(function (b) { b.checked = on; });
    // The control does nothing without this script, so it stays hidden until here.
    document.querySelectorAll('[data-empty-toggle-wrap]').forEach(function (w) { w.hidden = false; });
  }
  apply(stored());
  // Capture phase and stopPropagation: the filter form reloads on every `change`; this one is not a filter.
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || !t.matches || !t.matches('[data-empty-toggle]')) return;
    ev.stopPropagation();
    try { localStorage.setItem(KEY, t.checked ? '1' : '0'); } catch (e) {}
    apply(t.checked);
  }, true);
  // An HTMX swap replaces #facet-list, and the new toggle starts unchecked.
  document.body.addEventListener('htmx:afterSettle', function () { apply(stored()); });
})();
