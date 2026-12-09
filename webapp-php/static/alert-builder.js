/*
 * ALERT-BUILDER-UI — /alerte/nou/. The page works without this file (a GET form and plain links). With it:
 *  - a change of a filter swaps the right column (#ab-result), and a sample query swaps the whole region (#ab-main):
 *    the HTMX attributes are in pages/alerts_builder.php; the server decides what goes back (the id of the target);
 *  - no empty parameter in a request or in the address bar;
 *  - the × of a chip clears its control and sends the form;
 *  - after each swap the follow block is ready again: the copy buttons, the bookmark, the label of the email form.
 */
(function () {
  'use strict';

  function root() { return document.querySelector('[data-alert-builder]'); }
  function form() { return document.querySelector('[data-ab-form]'); }

  // Same rule as the list: a key is dropped only when every value it carries is empty.
  document.body.addEventListener('htmx:configRequest', function (ev) {
    var fd = ev.detail.formData;
    if (!fd || ev.detail.verb !== 'get' || !root()) return;
    var keys = {};
    fd.forEach(function (v, k) {
      var empty = typeof v === 'string' && v.trim() === '';
      keys[k] = (keys[k] === undefined ? true : keys[k]) && empty;
    });
    Object.keys(keys).forEach(function (k) { if (keys[k]) delete ev.detail.parameters[k]; });
  });

  // A chip removes its filter: clear the control and send the form. Without script the chip is a link.
  document.addEventListener('click', function (ev) {
    var chip = ev.target.closest && ev.target.closest('[data-ab-summary] [data-chip-param]');
    var f = form();
    if (!chip || !f || ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var param = chip.dataset.chipParam;
    var value = chip.dataset.chipValue;
    var esc = param.replace(/"/g, '\\"');
    var fields = f.querySelectorAll('[name="' + esc + '"], [name="' + esc + '[]"]');
    if (!fields.length) return;   // no control for it: follow the link
    ev.preventDefault();
    fields.forEach(function (el) {
      if (el.type === 'hidden') { if (el.value === value) el.parentNode.removeChild(el); }   // an exclusion of an example
      else if (el.type === 'checkbox' || el.type === 'radio') { if (el.value === value) el.checked = false; }
      else el.value = '';
    });
    htmx.trigger(f, 'submit');
  });

  // The follow block comes from the server with each result: the hrefs and the key are right. What needs script:
  // the copy buttons, the state of the bookmark, and the label that the email form sends with the key.
  function ready() {
    if (!root()) return;
    if (window.PosturiFeedLinks) window.PosturiFeedLinks.sync({ hrefs: false });
    var api = window.PosturiSearches;
    if (api) api.sync();
    var mail = document.querySelector('[data-follow-email]');
    if (mail && api && api.defaultLabel && mail.elements.nume) {
      var saved = api.get ? api.get(mail.elements.cheie.value) : null;
      mail.elements.nume.value = saved ? saved.label : api.defaultLabel();
    }
  }

  document.body.addEventListener('htmx:afterSettle', ready);
  document.body.addEventListener('htmx:historyRestore', ready);
  window.addEventListener('popstate', ready);
  document.addEventListener('DOMContentLoaded', ready);
  ready();
})();
