/* Player pool flyer: a read-only, shareable page of every player, opened with the flyer key
   (or any auction link). Refreshes by itself while the auction runs. */
(function () {
  'use strict';
  var el = CA.el, $ = CA.$, $$ = CA.$$;
  var params = CA.linkParams();
  var pool = null;
  var filter = 'all';
  var timer = null;

  function fail(message) {
    var box = $('#load-error');
    box.textContent = message;
    box.hidden = false;
    $('#flyer').hidden = true;
  }

  if (!params.id || !params.key) {
    fail('This page needs the list link from the organiser.');
    return;
  }

  var STATUS_TEXT = { setup: 'Starting soon', live: 'Live now', paused: 'Paused', finished: 'Draft complete' };

  function load() {
    clearTimeout(timer);
    CA.Pool.load(params.id, params.key).then(function (data) {
      pool = data;
      render();
      if (data.status !== 'finished') timer = setTimeout(load, document.hidden ? 30000 : 10000);
    }).catch(function (error) {
      if (error.status === 403 || error.status === 404 || error.status === 409 || !pool) { fail(error.message); return; }
      timer = setTimeout(load, 15000);
    });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden && pool && pool.status !== 'finished') load(); });

  function render() {
    CA.setWords(pool);
    var T = CA.T;
    $('#flyer').hidden = false;
    document.title = pool.title + ' · ' + T('Player pool') + ' · Captain Auction';
    $('#flyer-title').textContent = pool.title;

    var counts = CA.Pool.counts(pool);
    var stats = CA.clear($('#flyer-stats'));
    var status = el('span.flyer-stat.flyer-stat-' + pool.status, T(STATUS_TEXT[pool.status] || pool.status));
    stats.appendChild(status);
    stats.appendChild(el('span.flyer-stat', el('b', counts.total), T(' players')));
    if (pool.status !== 'setup') stats.appendChild(el('span.flyer-stat', el('b', counts.available), ' available'));
    stats.appendChild(pool.item_sale ? el('span.flyer-stat', el('b', pool.captains.length), T(' captains'))
      : el('span.flyer-stat', el('b', pool.captains.length), T(' teams of '), el('b', pool.team_size)));
    stats.appendChild(el('span.flyer-stat', pool.mode === 'sealed' ? 'Sealed bids' : 'Live bidding'));

    $$('#flyer-filter [data-filter]').forEach(function (b) {
      var f = b.getAttribute('data-filter');
      b.setAttribute('aria-pressed', f === filter ? 'true' : 'false');
      var n = f === 'available' ? counts.available : f === 'drafted' ? counts.drafted : counts.total;
      b.textContent = CA.Pool.filterText(f, n);
    });

    // The flyer gets the name and game ID, or the same details captains see if the organiser chose that.
    tools.update(pool);
    var grid = CA.clear($('#flyer-grid'));
    var opened = CA.Pool.openNames(grid);
    var caps = CA.Pool.captainsById(pool);
    var found = CA.Pool.filter(pool, $('#flyer-search').value, filter);
    var shown = tools.apply(found);
    shown.forEach(function (p) { grid.appendChild(CA.Pool.card(pool, p, { captains: caps, open: !!opened[p.name] })); });
    $('#flyer-shown').textContent = shown.length < pool.players.length ? 'Showing ' + shown.length + ' of ' + pool.players.length : '';
    if (!shown.length) {
      grid.appendChild(el('p.empty', found.length ? T('No players match your filters.')
        : $('#flyer-search').value.trim() ? T('No players match that search.') : T('No players here.')));
    }

    $('#flyer-foot').textContent = T('This list is in A to Z order unless you sort it. The order players come up in the auction stays random.') +
      (pool.status === 'finished' ? '' : ' This page updates by itself.');
  }

  var tools = CA.Pool.tools({
    sort: $('#flyer-sort'), dir: $('#flyer-dir'), filtersBtn: $('#flyer-filters-btn'), reset: $('#flyer-reset'), box: $('#flyer-filters'),
    prefix: 'flyer',
    storageKey: function () { return 'ca-flyer-view-' + params.id; },
    onChange: function () { if (pool) render(); }
  });
  $('#flyer-search').addEventListener('input', function () { if (pool) render(); });
  $$('#flyer-filter [data-filter]').forEach(function (b) {
    b.addEventListener('click', function () { filter = b.getAttribute('data-filter'); if (pool) render(); });
  });
  $('#flyer-copy').addEventListener('click', function () { CA.copy(location.href, 'Flyer link'); });
  $('#flyer-print').addEventListener('click', function () { window.print(); });
  load();
})();
