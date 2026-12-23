(function () {
  'use strict';
  var el = CA.el, $ = CA.$;
  var list = $('#past-list');

  var STATUS = {
    setup: ['Setting up', 'pill'],
    live: ['Live', 'pill pill-live'],
    paused: ['Paused', 'pill pill-warn'],
    picking: ['Picking leftovers', 'pill pill-warn'],
    finished: ['Finished', 'pill pill-good']
  };

  // One card per auction. The same auction can be saved more than once on a device (the organiser
  // link plus captain links opened while testing); those links are grouped under one card, which
  // opens with the organiser link when there is one.
  function groups() {
    var byId = {}, order = [];
    CA.saved().forEach(function (entry) {
      if (!byId[entry.id]) { byId[entry.id] = { id: entry.id, title: entry.title, organiser: null, captains: [], seen: 0 }; order.push(entry.id); }
      var g = byId[entry.id];
      g.seen = Math.max(g.seen, entry.seen || 0);
      if (entry.role === 'organiser') { if (!g.organiser) g.organiser = entry; }
      else g.captains.push(entry);
      if (!g.title && entry.title) g.title = entry.title;
    });
    return order.map(function (id) {
      var g = byId[id];
      g.primary = g.organiser || g.captains[0];
      return g;
    }).sort(function (a, b) { return b.seen - a.seen; });
  }

  function captainName(entry) { return entry.captain || 'Captain'; }

  function render() {
    CA.clear(list);
    var all = groups();
    if (!all.length) {
      list.appendChild(el('div.card.empty', el('p', 'No auctions on this device yet.'), el('p.mt-3', el('a.btn.btn-primary', { href: './' }, 'Create one'))));
      return;
    }
    all.forEach(function (g) {
      var entry = g.primary;
      var meta = el('div.row.small.muted');
      if (g.organiser) meta.appendChild(el('span.pill.pill-warn', 'Organiser'));
      var pill = g.captains.length ? el('span.pill.pill-accent') : null;
      // Reworded once the auction's own words are known.
      var pillText = function (T) { if (pill) pill.textContent = T(g.captains.length > 1 ? 'Captains: ' : 'Captain: ') + g.captains.map(captainName).join(', '); };
      pillText(String);
      if (pill) meta.appendChild(pill);
      var title = el('h3', g.title || g.id);
      var actions = el('div.row');
      var others = el('div.row.tiny.muted', { hidden: true });
      var item = el('div.past-item', el('div.stack', title, meta, others), actions);
      list.appendChild(item);

      CA.api('summary', { id: entry.id, key: entry.key }).then(function (data) {
        var s = data.summary;
        var T = CA.wordsFor(s);
        pillText(T);
        title.textContent = s.title;
        var status = STATUS[s.status] || [s.status, 'pill'];
        meta.appendChild(el('span', { class: status[1] }, status[0]));
        meta.appendChild(el('span', s.players + T(' players · ') + s.captains + T(s.item_sale ? ' captains' : ' teams')));
        var when = s.finished_at ? 'Finished ' : s.started_at ? 'Started ' : 'Created ';
        meta.appendChild(el('span', when + CA.dateTime(s.finished_at || s.started_at || s.created_at)));
        CA.remember({ id: entry.id, key: entry.key, role: s.role, title: s.title, captain: s.captain, seen: entry.seen });
        var page = s.status === 'setup' && s.role === 'organiser' ? 'setup.php' : 'room.php';
        actions.appendChild(el('a.btn.btn-sm.btn-primary', { href: CA.link(page, entry.id, entry.key) }, s.status === 'finished' ? T('Final teams') : 'Open'));
        if (s.status !== 'setup') actions.appendChild(el('a.btn.btn-sm', { href: CA.link('results.php', entry.id, entry.key) }, 'Results'));
        actions.appendChild(forget(g));
        // Captain views saved alongside the main link stay one click away.
        var extra = g.captains.filter(function (c) { return c !== entry; });
        if (extra.length) {
          others.hidden = false;
          others.appendChild(el('span', 'Open as:'));
          extra.forEach(function (c) { others.appendChild(el('a', { href: CA.link('room.php', c.id, c.key) }, captainName(c))); });
        }
      }).catch(function (error) {
        meta.appendChild(el('span.pill', error.status === 403 || error.status === 404 ? 'Link no longer valid' : 'Could not load'));
        actions.appendChild(forget(g));
      });
    });
  }

  function forget(g) {
    return el('button.btn.btn-sm.btn-ghost', { type: 'button', title: 'Remove from this list', 'aria-label': 'Remove from this list', onclick: function () {
      if (!window.confirm('Remove this auction from this device? The auction itself is not deleted.')) return;
      (g.organiser ? [g.organiser] : []).concat(g.captains).forEach(function (e) { CA.forget(e.id, e.key); });
      render();
    } }, CA.svg(CA.icons.trash, 16));
  }

  $('#add-form').addEventListener('submit', function (event) {
    event.preventDefault();
    var parsed = CA.parseLink($('#add-link').value);
    if (!parsed) { CA.toast('That does not look like an auction link.', 'bad'); return; }
    CA.api('summary', { id: parsed.id, key: parsed.key }).then(function (data) {
      CA.remember({ id: parsed.id, key: parsed.key, role: data.summary.role, title: data.summary.title, captain: data.summary.captain });
      $('#add-link').value = '';
      CA.toast('Added', 'good');
      render();
    }).catch(function (error) { CA.toast(error.message, 'bad'); });
  });

  render();
})();
