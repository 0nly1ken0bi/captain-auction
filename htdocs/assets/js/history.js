(function () {
  'use strict';
  var el = CA.el, $ = CA.$;
  var list = $('#past-list');

  var STATUS = {
    setup: ['Setting up', 'pill'],
    live: ['Live', 'pill pill-live'],
    paused: ['Paused', 'pill pill-warn'],
    finished: ['Finished', 'pill pill-good']
  };

  function render() {
    CA.clear(list);
    var saved = CA.saved();
    if (!saved.length) {
      list.appendChild(el('div.card.empty', el('p', 'No auctions on this device yet.'), el('p.mt-3', el('a.btn.btn-primary', { href: './' }, 'Create one'))));
      return;
    }
    saved.forEach(function (entry) {
      var meta = el('div.row.small.muted', entry.role === 'organiser' ? el('span.pill.pill-warn', 'Organiser') : el('span.pill.pill-accent', 'Captain' + (entry.captain ? ': ' + entry.captain : '')));
      var title = el('h3', entry.title || entry.id);
      var actions = el('div.row');
      var item = el('div.past-item', el('div.stack', title, meta), actions);
      list.appendChild(item);

      CA.api('summary', { id: entry.id, key: entry.key }).then(function (data) {
        var s = data.summary;
        title.textContent = s.title;
        var status = STATUS[s.status] || [s.status, 'pill'];
        meta.appendChild(el('span', { class: status[1] }, status[0]));
        meta.appendChild(el('span', s.players + ' players · ' + s.captains + ' teams'));
        meta.appendChild(el('span', CA.dateTime(s.finished_at || s.started_at || s.created_at)));
        CA.remember({ id: entry.id, key: entry.key, role: s.role, title: s.title, captain: s.captain });
        var page = s.status === 'setup' && s.role === 'organiser' ? 'setup.php' : 'room.php';
        actions.appendChild(el('a.btn.btn-sm.btn-primary', { href: CA.link(page, entry.id, entry.key) }, s.status === 'finished' ? 'Final teams' : 'Open'));
        if (s.status !== 'setup') actions.appendChild(el('a.btn.btn-sm', { href: CA.link('results.php', entry.id, entry.key) }, 'Results'));
        actions.appendChild(forget(entry));
      }).catch(function (error) {
        meta.appendChild(el('span.pill', error.status === 403 || error.status === 404 ? 'Link no longer valid' : 'Could not load'));
        actions.appendChild(forget(entry));
      });
    });
  }

  function forget(entry) {
    return el('button.btn.btn-sm.btn-ghost', { type: 'button', title: 'Remove from this list', 'aria-label': 'Remove from this list', onclick: function () {
      if (!window.confirm('Remove this auction from this device? The auction itself is not deleted.')) return;
      CA.forget(entry.id, entry.key);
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
