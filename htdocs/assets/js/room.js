(function () {
  'use strict';
  var el = CA.el, $ = CA.$, $$ = CA.$$;
  var params = CA.linkParams();

  var S = null;              // latest full state from the server
  var version = 0;
  var pollTimer = null;
  var failures = 0;
  var seenOpenLots = {};     // lot ids this browser saw while bidding was open (only those get the SOLD moment)
  var shownResults = {};
  var lastTopKey = '';
  var rosterCounts = {};
  var bidding = false;
  var pinRestored = false;
  var bidDraft = { lot: null, value: '' }; // the amount in the bid box, kept across bid-card redraws
  var armed = null;          // the bid button waiting for its second tap ({ key, at, until }), kept across bid-card redraws
  var CONFIRM_MS = 3000;     // how long that button waits
  var DOUBLE_CLICK_MS = 300; // a second tap this fast is a double-click, not a confirmation

  function fail(message) {
    var box = $('#load-error');
    box.textContent = message;
    box.hidden = false;
  }

  if (!params.id || !params.key) {
    fail('This page needs your private auction link. Ask the organiser for it, or open it from Past auctions.');
    return;
  }

  // ------------------------------------------------------------ polling

  // The free host counts every request against a daily limit. With live updates on (Pusher), the
  // server announces each change and the room fetches only then, plus a slow check every 30 s in case
  // an announcement was missed. Without them it polls: never from a hidden tab, every 10 s while
  // nothing can move, and not at all once it has sat unchanged for 10 minutes (a tap picks it up again).
  var IDLE_MS = 10 * 60 * 1000;
  var SAFETY_MS = 30000;
  var lastChange = Date.now();
  var idle = false;

  function pollDelay() {
    if (!S) return 2000;
    var status = S.auction.status;
    if (status === 'finished') return 0;
    if (live.on) return SAFETY_MS;
    // Paused on a tie with the wheel on: the organiser may spin it any moment, and everyone should see it spin.
    if (status === 'paused' && S.lot && S.lot.tie && S.auction.settings && S.auction.settings.tie_wheel) return 2000;
    if (status === 'setup' || status === 'paused') return 10000;
    return 2000;
  }

  function schedule(delay) {
    clearTimeout(pollTimer);
    if (document.hidden || idle) return;
    if (delay === undefined) delay = pollDelay();
    if (delay > 0) pollTimer = setTimeout(poll, delay);
  }

  // Idle stops the checks. With live updates on, announcements still arrive, so no note is needed.
  function setIdle(on) {
    idle = on;
    var note = $('#idle-note');
    if (note) note.hidden = !(on && !live.on);
    if (!on) lastChange = Date.now();
  }

  // ------------------------------------------------------------ live updates (Pusher WebSocket)
  // A minimal client for Pusher's public protocol (v7): connect, subscribe to this auction's channel,
  // answer pings, reconnect with backoff. Messages carry only { v }: the new version number.

  var live = { on: false, ws: null, info: null, retry: 0, retryTimer: null, quietTimer: null, gaveUp: false };

  function liveStart(info) {
    if (!info || live.gaveUp || !window.WebSocket) return;
    if (live.info && live.info.channel === info.channel && live.ws) return;
    live.info = info;
    liveConnect();
  }

  function liveConnect() {
    clearTimeout(live.retryTimer);
    if (!live.info || (S && S.auction.status === 'finished')) return;
    var url = 'wss://ws-' + live.info.cluster + '.pusher.com/app/' + encodeURIComponent(live.info.key) +
      '?protocol=7&client=captain-auction&version=1.0&flash=false';
    var ws;
    try { ws = new WebSocket(url); } catch (e) { liveRetry(); return; }
    live.ws = ws;
    var timeoutSecs = 120;

    function send(event, data) {
      if (ws.readyState === 1) ws.send(JSON.stringify({ event: event, data: data || {} }));
    }
    // No message for a while: ping; still nothing 30 s later: treat the connection as dead.
    function quiet() {
      clearTimeout(live.quietTimer);
      live.quietTimer = setTimeout(function () {
        send('pusher:ping');
        live.quietTimer = setTimeout(function () { try { ws.close(); } catch (e) {} }, 30000);
      }, timeoutSecs * 1000);
    }

    ws.onmessage = function (msg) {
      quiet();
      var m;
      try { m = JSON.parse(msg.data); } catch (e) { return; }
      var data = m.data;
      if (typeof data === 'string') { try { data = JSON.parse(data); } catch (e) { data = {}; } }
      if (m.event === 'pusher:connection_established') {
        if (data && data.activity_timeout) timeoutSecs = Math.max(30, Math.min(120, data.activity_timeout));
        send('pusher:subscribe', { channel: live.info.channel });
      } else if (m.event === 'pusher_internal:subscription_succeeded') {
        live.retry = 0;
        liveSetOn(true);
        schedule(50);   // catch anything announced before the subscription was in place
      } else if (m.event === 'pusher:ping') {
        send('pusher:pong');
      } else if (m.event === 'pusher:error') {
        // 4000-4099: the app or key is wrong or the account refused us; don't keep trying.
        if (data && data.code >= 4000 && data.code < 4100) live.gaveUp = true;
      } else if (m.event === 'changed' && data && data.v > version) {
        lastChange = Date.now();
        if (idle) { idle = false; }
        if (!document.hidden) schedule(30);   // hidden tabs fetch once when shown again
      }
    };
    ws.onclose = function (e) {
      clearTimeout(live.quietTimer);
      if (live.ws === ws) live.ws = null;
      if (e && e.code >= 4000 && e.code < 4100) live.gaveUp = true;
      liveSetOn(false);
      liveRetry(e && e.code >= 4200 && e.code < 4300 ? 1000 : 0);
    };
    ws.onerror = function () { /* onclose follows */ };
  }

  function liveRetry(fixedMs) {
    if (live.gaveUp || !live.info) return;
    live.retry++;
    var wait = fixedMs || Math.min(60000, 3000 * Math.pow(2, live.retry - 1));
    live.retryTimer = setTimeout(liveConnect, wait);
  }

  // Going off: polling takes over at once. Coming on: polling drops to the slow safety check.
  function liveSetOn(on) {
    if (live.on === on) return;
    live.on = on;
    setIdle(idle);
    schedule();
  }

  function wake() {
    if (!idle) return;
    setIdle(false);
    schedule(50);
  }

  function poll() {
    CA.api('state', { id: params.id, key: params.key, query: { v: version } }).then(function (data) {
      failures = 0;
      setOffline(false);
      if (data.live) liveStart(data.live);
      if (data.changed) { lastChange = Date.now(); apply(data); }
      if (S && S.auction.status === 'finished' && live.info) {   // nothing more will change
        live.gaveUp = true;
        clearTimeout(live.retryTimer);
        if (live.ws) try { live.ws.close(); } catch (e) {}
      }
      else if (Date.now() - lastChange > IDLE_MS && S && S.auction.status !== 'finished') setIdle(true);
      schedule();
    }).catch(function (error) {
      if (error.status === 403 || error.status === 404) {
        fail(error.message);
        $('#room').hidden = true;
        return;
      }
      failures++;
      setOffline(true);
      schedule(Math.min(15000, 1500 * Math.pow(1.6, failures)));
    });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { clearTimeout(pollTimer); return; }
    setIdle(false);
    schedule(50);
  });
  document.body.appendChild(el('button.idle-note#idle-note', { type: 'button', hidden: true, onclick: wake },
    el('strong', 'Live updates paused'),
    el('span', 'Nothing changed for 10 minutes. Tap anywhere to carry on.')));
  // Any tap or key press wakes an idle room (the note itself is one big button).
  document.addEventListener('pointerdown', wake, true);
  document.addEventListener('keydown', wake, true);

  // ------------------------------------------------------------ helpers

  var T = CA.T;   // the page's own text in this auction's words (never names)

  function captain(id) {
    if (!S || id === null || id === undefined) return null;
    for (var i = 0; i < S.captains.length; i++) if (S.captains[i].id === id) return S.captains[i];
    return null;
  }
  function me() { return S && S.me.role === 'captain' ? captain(S.me.captain_id) : null; }
  function isOrganiser() { return S && S.me.role === 'organiser'; }
  function teamStyle(c) { return c ? { '--team': c.color } : null; }
  function settings() { return S.auction.settings; }

  function remaining() {
    var lot = S.lot;
    if (S.auction.status === 'paused') return S.auction.paused_remaining_ms || 0;
    if (lot && lot.status === 'open') return Math.max(0, lot.ends_at - CA.serverNow());
    if (S.auction.next_lot_at) return Math.max(0, S.auction.next_lot_at - CA.serverNow());
    return 0;
  }

  function lotTotalMs() {
    var lot = S.lot, st = settings();
    if (!lot) return 1;
    if (lot.mode === 'sealed') return st.sealed_seconds * 1000;
    return (lot.top_bid === null ? st.opening_seconds : Math.max(st.reset_seconds, 1)) * 1000;
  }

  function setOffline(off) {
    var pill = $('#offline-pill');
    if (pill) pill.hidden = !off;
  }

  // ------------------------------------------------------------ apply a new state

  function apply(data) {
    var first = S === null;
    S = data;
    version = data.version;
    CA.setWords(settings());

    if (S.auction.status === 'setup' && isOrganiser()) {
      location.replace(CA.link('setup.php', params.id, params.key));
      return;
    }
    if (first) {
      var mine = me();
      CA.remember({ id: params.id, key: params.key, role: S.me.role, title: S.auction.title, captain: mine ? mine.name : null });
      document.title = S.auction.title + ' · Captain Auction';
      $('#room').hidden = false;
      // Each person's own page layout (saved in their browser, organiser and captains separately).
      if (CA.Layout) CA.Layout.init({ role: S.me.role });
    }

    if (S.lot && S.lot.status === 'open') seenOpenLots[S.lot.id] = true;

    // Captains always keep their list loaded, so a starred player on the block gets marked even with the drawer shut.
    if (poolOpen || pickShown() || (me() && settings().player_list)) refreshPool(false);
    renderHead();
    // Pinned last time: open the list again once (closing it afterwards sticks until the next visit).
    if (!pinRestored && poolPinned && !poolOpen && settings().player_list && !pickShown() && S.auction.status !== 'finished') openPool(true);
    if (settings().player_list && !pickShown()) pinRestored = true;
    applyPin();
    renderOrgBar();
    if (S.auction.status === 'finished') {
      renderFinished();
    } else {
      $('#room-live').hidden = false;
      $('#room-finished').hidden = true;
      renderStage();
      renderPick();
      renderBid();
      renderTeams($('#teams'), true);
      renderFeed();
    }
    maybeShowResult();
  }

  // ------------------------------------------------------------ header

  function renderHead() {
    $('#room-title').textContent = S.auction.title;
    var meta = CA.clear($('#room-meta'));
    var status = S.auction.status;
    if (status === 'live') meta.appendChild(el('span.pill.pill-live', 'Live'));
    if (status === 'paused') meta.appendChild(el('span.pill.pill-warn', 'Paused'));
    if (status === 'picking') meta.appendChild(el('span.pill.pill-warn', T('Picking leftover players')));
    if (status === 'finished') meta.appendChild(el('span.pill.pill-good', 'Finished'));
    if (status === 'setup') meta.appendChild(el('span.pill', 'Not started'));
    meta.appendChild(el('span.pill', S.auction.mode === 'sealed' ? 'Sealed bids' : 'Live bidding'));
    if (status !== 'setup') meta.appendChild(el('span.pill', 'Round ' + S.auction.round));
    meta.appendChild(el('span.pill.pill-warn#offline-pill', { hidden: true }, 'Reconnecting...'));

    var actions = CA.clear($('#room-actions'));
    var mine = me();
    // The organiser chose "Always show the player list": each screen can still hide it or bring it back.
    if (listAvailable()) {
      actions.appendChild(el('button.btn.btn-sm.btn-list-page', {
        type: 'button', 'aria-pressed': listHidden ? 'false' : 'true', 'aria-controls': 'pick-card', onclick: toggleListOnPage,
        title: listHidden ? 'Show the player list on the page, under the auction' : 'Hide the player list from the page'
      }, CA.svg(CA.icons.list, 16), T(listHidden ? ' List on page: off' : ' List on page: on')));
    }
    // Before the start a captain picks from the list right on the page, so the drawer button waits for the start.
    // From the start it is always there, also while the list is on the page.
    if (settings().player_list && !pickSetup()) {
      actions.appendChild(el('button.btn.btn-sm.btn-players', {
        type: 'button', 'aria-controls': 'pool-drawer', 'aria-expanded': poolOpen ? 'true' : 'false', onclick: function () { openPool(true); }
      }, CA.svg(CA.icons.list, 16), T(' Players')));
    } else if (poolOpen) {
      openPool(false);
    }
    if (CA.Layout && status !== 'finished') actions.appendChild(CA.Layout.button());
    else if (CA.Layout) CA.Layout.toggle(false);
    if (mine) {
      actions.appendChild(el('span.pill.pill-accent', { style: teamStyle(mine) }, el('span.swatch', { style: teamStyle(mine) }), ' ' + mine.name));
    } else if (isOrganiser()) {
      actions.appendChild(el('span.pill.pill-warn', 'Organiser'));
      var open = !$('#links-card').hidden;
      actions.appendChild(el('button.btn.btn-sm', { type: 'button', 'aria-expanded': open ? 'true' : 'false', 'aria-controls': 'links-card', onclick: toggleLinks },
        CA.svg(CA.icons.copy, 16), T(open ? ' Hide captain links' : ' Show captain links')));
    }
  }

  // ------------------------------------------------------------ captain links (organiser, any status)

  function toggleLinks() {
    var card = $('#links-card');
    card.hidden = !card.hidden;
    if (!card.hidden) renderLinks();
    renderHead();
  }

  function renderLinks() {
    var list = CA.clear($('#link-list'));
    var all = [];
    S.captains.forEach(function (c) {
      if (!c.key) return;
      var url = CA.link('room.php', params.id, c.key);
      all.push(c.name + ' (' + c.team + '): ' + url);
      list.appendChild(el('div.link-row',
        el('div.who', el('span.swatch', { style: teamStyle(c) }), el('span', c.name)),
        el('div.url', { title: url }, url),
        el('button.btn.btn-sm', { type: 'button', onclick: function () { CA.copy(url, c.name + "'s link"); } }, CA.svg(CA.icons.copy, 16), ' Copy')));
    });
    if (all.length > 1) {
      list.appendChild(el('div.row',
        el('button.btn.btn-sm', { type: 'button', onclick: function () { CA.copy(all.join('\n'), T('All captain links')); } }, CA.svg(CA.icons.copy, 16), T(' Copy all captain links'))));
    }
  }

  // ------------------------------------------------------------ player list drawer (organiser opt-in)

  var poolOpen = false;
  var pool = null;          // last list from the server
  var poolKey = '';         // what the list was fetched for: only refetch when a player's standing can have changed
  var poolLoading = false;
  var poolFilter = 'available';
  var poolReturnFocus = null;

  // Starred players: the captain's own shortlist, picked on their player list (before the start, and during the
  // auction while the list is kept on the page) and saved on the server, so it follows them to any device.
  // The live drawer lists only these players.
  var starSaves = 0;                  // saves in flight: a refresh must not undo a tap that is still saving
  var starQueue = Promise.resolve();  // saves go out one at a time, each with the latest list
  function starSet() {
    var set = {};
    ((pool && pool.starred) || []).forEach(function (n) { set[n] = 1; });
    return set;
  }
  function toggleStar(name) {
    if (!pool || !pool.starred) return;
    var at = pool.starred.indexOf(name);
    if (at >= 0) pool.starred.splice(at, 1); else pool.starred.push(name);
    renderPick();
    // During the auction the Players panel lists the starred players, and the player on the block shows a star.
    if (poolOpen) renderPool();
    markStarredLot();
    // The list was rebuilt: put focus back on the same star.
    $$('#pick-list .pcard-star').forEach(function (b) {
      if (b.parentNode.querySelector('.pcard-name').textContent === name) b.focus();
    });
    starSaves++;
    starQueue = starQueue.then(function () {
      return CA.api('stars', { id: params.id, key: params.key, body: { names: pool.starred.slice() } });
    }).catch(function (error) {
      CA.toast(error.message || 'Your stars could not be saved. Try again.', 'bad');
      refreshPool(true);
    }).then(function () { starSaves--; });
  }

  function poolStateKey() {
    var lot = S.lot;
    return [S.auction.status, S.auction.round, JSON.stringify(S.counts), lot ? lot.id + lot.status : ''].join('|');
  }

  // Pinned: the list stays open beside the auction (below it on a phone) so a captain can watch both while
  // bidding. No dim backdrop, the page stays usable, and only the close button shuts it. Remembered per browser.
  var PIN_KEY = 'ca-pool-pinned';
  var poolPinned = false;
  try { poolPinned = localStorage.getItem(PIN_KEY) === '1'; } catch (e) { /* storage off: not pinned */ }

  // "Always show the player list" (pool_always): while the auction runs, the pick list from before the start
  // stays on the page under the auction, and the auction stays pinned at the top while it scrolls.
  // Each screen can hide it with the "List on page" switch in the header (remembered in this browser, per auction).
  var LIST_KEY = 'ca-list-hidden-' + params.id;
  var listHidden = false;
  try { listHidden = localStorage.getItem(LIST_KEY) === '1'; } catch (e) { /* storage off: shown */ }
  function listAvailable() {
    return !!(S && settings().player_list && settings().pool_always && (S.auction.status === 'live' || S.auction.status === 'paused'));
  }
  function poolAlways() { return listAvailable() && !listHidden; }
  function toggleListOnPage() {
    listHidden = !listHidden;
    try { localStorage.setItem(LIST_KEY, listHidden ? '1' : '0'); } catch (e) { /* not remembered, still works now */ }
    renderHead();
    applyPin();
    renderPick();
    if (!listHidden) refreshPool(false);
    var btn = $('.btn-list-page');
    if (btn) btn.focus();
  }
  function pinnedNow() { return poolPinned; }

  function applyPin() {
    var drawer = $('#pool-drawer');
    var pinned = pinnedNow() && poolOpen;
    document.body.classList.toggle('pool-always', poolAlways());
    $('#pool-scrim').hidden = !poolOpen || pinned;
    drawer.classList.toggle('pinned', pinned);
    drawer.setAttribute('role', pinned ? 'complementary' : 'dialog');
    if (pinned) drawer.removeAttribute('aria-modal'); else drawer.setAttribute('aria-modal', 'true');
    document.body.classList.toggle('drawer-lock', poolOpen && !pinned);
    document.body.classList.toggle('drawer-pinned', pinned);
    var pin = $('#pool-pin');
    pin.setAttribute('aria-pressed', poolPinned ? 'true' : 'false');
    pin.setAttribute('aria-label', T(poolPinned ? 'Unpin the player list' : 'Pin the player list open'));
    pin.title = poolPinned ? 'Pinned: the list stays open while you bid. Press to unpin.' : 'Pin open: the list stays beside the auction while you bid';
  }

  function setPinned(on) {
    poolPinned = on;
    try { localStorage.setItem(PIN_KEY, on ? '1' : '0'); } catch (e) { /* not remembered, still works now */ }
    applyPin();
  }

  function openPool(open) {
    var drawer = $('#pool-drawer');
    poolOpen = open;
    drawer.classList.toggle('open', open);
    drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
    if (open) drawer.removeAttribute('inert'); else drawer.setAttribute('inert', '');
    applyPin();
    if (open) poolReturnFocus = document.activeElement;
    if (S) renderHead();
    if (open) {
      if (!pinnedNow()) $('#pool-close').focus();
      renderPool();
      refreshPool(true);
    } else {
      // The header is rebuilt above, so the old Players button is gone: focus the new one.
      var back = (poolReturnFocus && poolReturnFocus.isConnected) ? poolReturnFocus : $('.btn-players');
      if (back && back.focus) back.focus();
    }
  }

  function refreshPool(force) {
    var key = poolStateKey();
    if (poolLoading || (!force && pool && key === poolKey)) return;
    poolLoading = true;
    CA.Pool.load(params.id, params.key).then(function (data) {
      if (starSaves && pool && pool.starred) data.starred = pool.starred;
      pool = data;
      poolKey = key;
      renderPool();
      renderPick();
      markStarredLot();
    }).catch(function (error) {
      if (!pool) {
        CA.clear($('#pool-list')).appendChild(el('p.empty', error.message));
        CA.clear($('#pick-list')).appendChild(el('p.empty', error.message));
      }
    }).then(function () { poolLoading = false; });
  }

  function renderPool() {
    var opened = CA.Pool.openNames($('#pool-list'));
    var list = CA.clear($('#pool-list'));
    if (!pool) { list.appendChild(el('p.empty', T('Loading players...'))); return; }
    $('#pool-title').textContent = pool.title;
    // Captains see only the players they starred before the start; the organiser sees everyone.
    var mine = me();
    var starred = starSet();
    var onlyStarred = !!mine;
    // Plus the captain's own drafted players, starred or not: that is where they find their Discord and other details.
    var view = onlyStarred ? { players: pool.players.filter(function (p) { return starred[p.name] || p.captain === mine.id; }), captains: pool.captains } : pool;
    var counts = CA.Pool.counts(view);
    $('#pool-eyebrow').textContent = T(onlyStarred ? '★ Your starred players' : 'Player pool');
    var starCount = mine ? view.players.filter(function (p) { return starred[p.name]; }).length : 0;
    $('#pool-counts').textContent = onlyStarred
      ? starCount + ' starred · ' + counts.available + ' still available · ' + counts.drafted + T(' drafted')
      : counts.total + T(' players · ') + counts.available + ' available · ' + counts.drafted + T(' drafted');
    $$('#pool-filter [data-filter]').forEach(function (b) {
      var f = b.getAttribute('data-filter');
      b.setAttribute('aria-pressed', f === poolFilter ? 'true' : 'false');
      var n = f === 'available' ? counts.available : f === 'drafted' ? counts.drafted : counts.total;
      b.textContent = CA.Pool.filterText(f, n);
    });
    var shown = CA.Pool.filter(view, $('#pool-search').value, poolFilter);
    var caps = CA.Pool.captainsById(pool);
    var onBlock = S && S.lot && S.lot.status === 'open' ? S.lot.player.name : null;
    shown.forEach(function (p) {
      var card = CA.Pool.card(pool, p, { captains: caps, myCaptain: mine ? mine.id : undefined, open: !!opened[p.name], starMark: !!(mine && starred[p.name]) });
      if (p.name === onBlock) card.classList.add('pcard-onblock');
      list.appendChild(card);
    });
    if (!shown.length) {
      // With the list kept on the page, captains can still star players there; otherwise stars were picked before the start.
      var emptyText = onlyStarred && !view.players.length
        ? (settings().pool_always ? 'No starred players yet. Tap ☆ next to a name on the player list on the page.'
          : 'You did not star any players before the auction started. Stars are picked on your captain link before the start.')
        : $('#pool-search').value.trim() ? 'No players match that search.'
        : poolFilter === 'drafted' ? 'None of these players have been drafted yet.' : 'No players left here.';
      list.appendChild(el('p.empty', T(emptyText)));
    }
    if (poolFilter === 'available' && view.players.length && S && S.auction.status !== 'finished') {
      list.appendChild(el('p.tiny.muted.center.pool-hint', T('Listed A to Z. The order players come up in stays random.')));
    }
    if (mine && view.players.length) {
      list.appendChild(el('p.tiny.muted.center.pool-hint', T('Tap a player for their details. Discord and other contact details unlock for the players you draft.')));
    }
    var url = CA.Pool.flyerUrl(params.id, pool.flyer);
    $('#pool-foot').hidden = !url;
    if (url) $('#pool-flyer-open').href = url;
  }

  // ------------------------------------------------------------ pick list (captain, before the start)

  var pickFilter = 'all';

  // Before the start: captains star who they want. With "always show the player list" on, the same list
  // stays on the page while the auction runs, for the organiser too (captains can keep starring; the organiser sees no stars).
  function pickSetup() {
    return !!(S && S.auction.status === 'setup' && settings().player_list && me());
  }
  function pickShown() { return pickSetup() || poolAlways(); }

  var pickMode = null;  // 'setup' or 'live': the headings and filter buttons only change when this does

  function renderPick() {
    var card = $('#pick-card');
    card.hidden = !pickShown();
    if (card.hidden) return;
    var live = !pickSetup();
    var mine = me();
    if (pickMode !== (live ? 'live' : 'setup')) {
      pickMode = live ? 'live' : 'setup';
      $('#pick-title').textContent = T(live ? 'Players' : 'Pick the players you want');
      if (live) {
        $('#pick-sub').textContent = T(mine
          ? 'Every player, and who has been drafted so far. Tap ☆ to star a player you want, or ★ to remove it. Only you can see your stars. Tap a player for their details.'
          : 'Every player, and who has been drafted so far. Tap a player for their details.');
        if (pickFilter === 'all') pickFilter = 'available';
      }
      $('#pick-filter [data-filter="available"]').hidden = !live;
      $('#pick-filter [data-filter="starred"]').hidden = live && !mine;
      if (!mine && pickFilter === 'starred') pickFilter = 'available';
    }
    var list = $('#pick-list');
    if (!pool) {
      if (!list.firstChild) list.appendChild(el('p.empty', T('Loading players...')));
      refreshPool(false);
      return;
    }
    var starred = starSet();
    var starCount = pool.starred ? pool.starred.length : 0;
    var counts = CA.Pool.counts(pool);
    $('#pick-count').hidden = live && !mine;
    $('#pick-count').textContent = '★ ' + starCount + ' starred';
    $$('#pick-filter [data-filter]').forEach(function (b) {
      var f = b.getAttribute('data-filter');
      b.setAttribute('aria-pressed', f === pickFilter ? 'true' : 'false');
      b.textContent = CA.Pool.filterText(f, f === 'starred' ? starCount : f === 'available' ? counts.available : pool.players.length);
    });
    pickTools.update(pool);
    var opened = CA.Pool.openNames(list);
    CA.clear(list);
    var caps = CA.Pool.captainsById(pool);
    var found = CA.Pool.filter(pool, $('#pick-search').value, pickFilter, starred);
    var shown = pickTools.apply(found);
    var onBlock = live && S.lot && S.lot.status === 'open' ? S.lot.player.name : null;
    shown.forEach(function (p) {
      // Captains can star and unstar at any time until the end; the organiser sees the list without stars.
      var card = mine
        ? CA.Pool.card(pool, p, { captains: caps, myCaptain: mine.id, starred: !!starred[p.name], onStar: toggleStar, open: !!opened[p.name] })
        : CA.Pool.card(pool, p, { captains: caps, open: !!opened[p.name] });
      if (p.name === onBlock) card.classList.add('pcard-onblock');
      list.appendChild(card);
    });
    $('#pick-shown').textContent = shown.length < pool.players.length ? 'Showing ' + shown.length + ' of ' + pool.players.length : '';
    if (!shown.length) {
      list.appendChild(el('p.empty', found.length ? T('No players match your filters.')
        : $('#pick-search').value.trim() ? T('No players match that search.')
        : pickFilter === 'available' ? T('No players left to bid on.')
        : T('No starred players yet. Tap ☆ next to a name.')));
    }
  }

  // Each viewer's own sorting and filters: any column they can see. Remembered in their browser, per link.
  var pickTools = CA.Pool.tools({
    sort: $('#pick-sort'), dir: $('#pick-dir'), filtersBtn: $('#pick-filters-btn'), reset: $('#pick-reset'), box: $('#pick-filters'),
    prefix: 'pick',
    storageKey: function () { return 'ca-pick-' + params.id + '-' + (me() ? me().id : 'org'); },
    onChange: function () { renderPick(); }
  });

  $('#pick-search').addEventListener('input', renderPick);
  $$('#pick-filter [data-filter]').forEach(function (b) {
    b.addEventListener('click', function () { pickFilter = b.getAttribute('data-filter'); renderPick(); });
  });

  $('#pool-close').addEventListener('click', function () { openPool(false); });
  $('#pool-scrim').addEventListener('click', function () { if (!pinnedNow()) openPool(false); });
  document.addEventListener('keydown', function (e) { if (poolOpen && !pinnedNow() && e.key === 'Escape') openPool(false); });
  $('#pool-pin').addEventListener('click', function () { setPinned(!poolPinned); });
  $('#pool-search').addEventListener('input', renderPool);
  $$('#pool-filter [data-filter]').forEach(function (b) {
    b.addEventListener('click', function () { poolFilter = b.getAttribute('data-filter'); renderPool(); });
  });
  $('#pool-flyer-copy').addEventListener('click', function () {
    if (pool && pool.flyer) CA.copy(CA.Pool.flyerUrl(params.id, pool.flyer), 'Flyer link');
  });

  // ------------------------------------------------------------ organiser controls

  function renderOrgBar() {
    var bar = $('#org-bar');
    var picking = S.auction.status === 'picking';
    var running = S.auction.status === 'live' || S.auction.status === 'paused' || picking;
    bar.hidden = !isOrganiser() || !running;
    if (!isOrganiser()) $('#links-card').hidden = true;
    if (bar.hidden) return;
    // While captains pick the leftovers, only Finish is left (it hands out whoever nobody picked).
    $$('[data-op]', bar).forEach(function (b) { if (b.getAttribute('data-op') !== 'finish') b.hidden = picking; });
    if (picking) return;
    var lotOpen = S.lot && S.lot.status === 'open';
    var paused = S.auction.status === 'paused';
    var anySold = S.captains.some(function (c) { return c.roster.some(function (p) { return !p.free; }); });
    $('[data-op="pause"]', bar).hidden = paused;
    $('[data-op="resume"]', bar).hidden = !paused;
    $('[data-op="sell"]', bar).disabled = !lotOpen;
    $('[data-op="skip"]', bar).disabled = !lotOpen;
    $('[data-op="undo"]', bar).disabled = !anySold;
    var reject = $('[data-op="reject"]', bar);
    reject.hidden = !settings().allow_reject || S.auction.mode !== 'live';
    reject.disabled = !(lotOpen && S.lot.mode === 'live' && S.lot.top_captain !== null);
  }

  var CONFIRM = {
    sell: 'Close bidding now? The player goes to the current top bid (or back to the queue if nobody bid).',
    skip: 'Send this player to the back of the queue? Any bids on them are dropped.',
    reject: 'Reject the current top bid? The bid before it becomes the top bid again. Every captain sees this in the activity feed and it stays in the history.',
    undo: 'Undo the most recent sale? The tokens are refunded and that player comes up again next.',
    finish: 'Finish the auction now? Players still waiting are handed out free to teams with open spots, the rest stay undrafted. This cannot be undone.'
  };

  $$('#org-bar [data-op]').forEach(function (button) {
    button.addEventListener('click', function () {
      var op = button.getAttribute('data-op');
      var question = CONFIRM[op];
      if (op === 'finish' && !settings().free_fill) question = 'Finish the auction now? Players still waiting stay unsold. This cannot be undone.';
      else if (op === 'finish' && S.auction.status === 'picking') question = 'Finish now? The players nobody has picked yet are handed out free to teams with open spots, fewest players first. This cannot be undone.';
      else if (op === 'finish' && settings().pick_leftovers) question = 'End the bidding now? Captains with open spots then pick the players still waiting, most tokens left first. This cannot be undone.';
      if (op === 'sell' && S.lot && S.lot.tie) question = 'Sell now? The tie goes to whichever of the tied captains bid first.';
      if (question && !window.confirm(T(question))) return;
      CA.busy(button, CA.api('control', { id: params.id, key: params.key, body: { op: op } }).then(function (data) {
        apply(data);
        schedule();
      })).catch(function (error) { CA.toast(error.message, 'bad'); });
    });
  });

  // ------------------------------------------------------------ stage (current player / waiting)

  var R = 54, CIRC = 2 * Math.PI * R;

  function clockNode() {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 120 120');
    svg.setAttribute('aria-hidden', 'true');
    [['track', CIRC], ['ring', CIRC]].forEach(function (item) {
      var c = document.createElementNS(ns, 'circle');
      c.setAttribute('cx', '60'); c.setAttribute('cy', '60'); c.setAttribute('r', String(R));
      c.setAttribute('fill', 'none'); c.setAttribute('stroke-width', '9');
      c.setAttribute('class', item[0]);
      if (item[0] === 'ring') { c.setAttribute('stroke-dasharray', String(CIRC)); c.setAttribute('stroke-dashoffset', '0'); }
      svg.appendChild(c);
    });
    return el('div.clock#clock', svg, el('div.clock-num', el('div', el('span#clock-secs', '--'), el('small', 'SEC'))));
  }

  function renderStage() {
    var stage = CA.clear($('#stage'));
    var lot = S.lot;
    var status = S.auction.status;
    playWheel(lot);

    if (status === 'setup') {
      var me0 = me();
      var readyCount = S.captains.filter(function (c) { return c.ready; }).length;
      var box = el('div.waiting', el('h2', 'Waiting for the organiser'), el('p', 'The auction has not started yet. This page updates by itself.'));
      if (me0) {
        box.appendChild(el('button.btn.btn-lg' + (me0.ready ? '' : '.btn-good'), {
          type: 'button', disabled: bidding,
          onclick: function () { setReady(!me0.ready, this); }
        }, me0.ready ? 'Not ready after all' : "I'm ready"));
        box.appendChild(el('p.small.muted.mt-3', me0.ready ? 'The organiser can see you are ready.' : 'Press this so the organiser knows you are here and ready to start.'));
      }
      box.appendChild(el('p.small.mt-3', readyCount + ' of ' + S.captains.length + T(' captains ready')));
      box.appendChild(el('div.sealed-status', S.captains.map(function (c) {
        var chip = el('span.sealed-chip', { style: teamStyle(c) }, el('i'), c.name);
        if (c.ready) chip.classList.add('done');
        return chip;
      })));
      stage.appendChild(box);
      return;
    }

    if (status === 'picking') {
      stage.classList.remove('stage-starred');
      renderPicking(stage);
      return;
    }

    if (S.auction.final_round) stage.appendChild(finalRoundBanner());

    if (lot && lot.status === 'open') {
      var lotMin = typeof lot.min_bid === 'number' ? lot.min_bid : settings().min_bid;
      var info = el('div',
        el('div.player-lot', T('Player ') + lot.no + (S.auction.round > 1 ? ' · Round ' + S.auction.round : '')),
        el('h2.player-name', lot.player.name, el('span.lot-star#lot-star', { hidden: true, title: T('You starred this player') }, '★ On your list')),
        lot.player.fields.length ? el('dl.player-fields', lot.player.fields.map(function (f) {
          return el('div.player-field', el('dt', f[0]), el('dd', f[1]));
        })) : null,
        lotMin > settings().min_bid ? el('p.notice.notice-warn.small.mt-2', T('Higher minimum for this player: ') + CA.num(lotMin) +
          T(' tokens (it applies while a captain with an open spot can still bid that much).')) : null);
      stage.appendChild(el('div.stage-grid', info, clockNode()));

      if (lot.mode === 'live') {
        var top = captain(lot.top_captain);
        var mine = me();
        var box = el('div.top-bid#top-bid', { style: teamStyle(top) },
          el('div', el('div.tiny.muted', top ? 'Top bid' : 'Opening bid'),
            el('div.top-bid-amount', CA.num(top ? lot.top_bid : lotMin), el('small', 'tokens'))),
          top ? el('div.top-bid-who', el('span.swatch', { style: teamStyle(top) }), el('span', top.team), el('span.muted.small', '(' + top.name + ')'))
              : el('div.muted', 'No bids yet. Minimum ' + CA.num(lotMin) + '.'));
        if (top && mine && top.id === mine.id) box.classList.add('mine');
        var topKey = lot.id + ':' + lot.top_bid;
        if (lastTopKey && lastTopKey !== topKey && top) box.classList.add('bump');
        lastTopKey = topKey;
        stage.appendChild(box);
      } else {
        var eligible = S.captains.filter(function (c) { return c.roster.length < settings().team_size; });
        stage.appendChild(el('div.top-bid',
          el('div', el('div.tiny.muted', 'Sealed bids'), el('div.top-bid-amount', lot.decided.length + ' / ' + eligible.length, el('small', 'decided'))),
          el('div.sealed-status', eligible.map(function (c) {
            var chip = el('span.sealed-chip', { style: teamStyle(c) }, el('i'), c.name);
            if (lot.decided.indexOf(c.id) >= 0) chip.classList.add('done');
            return chip;
          }))));
        if (lot.tie) stage.appendChild(tieBanner(lot.tie));
      }
      markStarredLot();
      tick();
      return;
    }
    stage.classList.remove('stage-starred');

    // Between players
    var waitingTitle = 'Next player coming up';
    var sub = S.counts.queued + ' players waiting in this round.';
    if (status === 'paused') { waitingTitle = 'Paused'; sub = 'The organiser paused the auction. It will carry on from here.'; }
    else if (!lot) { waitingTitle = 'Get ready'; sub = 'Players come up in a random order. ' + S.counts.total + ' players in the pool.'; }
    stage.appendChild(el('div.waiting',
      el('p.eyebrow', status === 'paused' ? 'On hold' : 'Up next'),
      el('h2', T(waitingTitle)),
      el('p', T(sub)),
      status === 'paused' ? null : el('div.big-count#next-count', '')));
    tick();
  }

  // A later round with no sales yet ends the auction if it stays that way, so every screen says so before it happens.
  function finalRoundBanner() {
    var st = settings();
    var after = !st.free_fill ? 'The players still left then stay unsold.'
      : st.pick_leftovers ? 'Captains with open spots then pick the players still left, most tokens left first.'
      : 'The players still left are then handed out free to teams with open spots.';
    return el('div.notice.notice-warn.final-banner', { role: 'status' },
      el('b', T('Last round unless someone is bought. ')),
      T('If nobody is bought in this round, the auction ends after it. ' + after));
  }

  // The end with pick_leftovers on: captains with open spots pick the players nobody bought, one at a time, most tokens
  // left first. The captain whose turn it is gets Pick buttons; the organiser can pick for them or press Finish.
  function renderPicking(stage) {
    var p = S.picking || { turn: null, order: [], players: [] };
    var turn = captain(p.turn);
    var mine = me();
    var myTurn = !!(mine && turn && mine.id === turn.id);
    var canPick = !!turn && (myTurn || isOrganiser());
    var how = 'Captains with open spots pick the players nobody bought, one at a time, most tokens left first.';
    if (isOrganiser()) how += ' You can pick for the captain whose turn it is, or press Finish to hand out the rest automatically.';
    var box = el('div.waiting.picking',
      el('p.eyebrow', T('Leftover players')),
      el('h2', myTurn ? 'Your pick' : turn ? turn.name + ' is picking' : 'Picking is over'),
      el('p', T(myTurn ? 'Pick one player for your team. Then it is the next captain\'s turn.' : how)));
    if (p.order.length) {
      box.appendChild(el('div.sealed-status', p.order.map(function (id, i) {
        var c = captain(id);
        var chip = el('span.sealed-chip', { style: teamStyle(c) }, el('i'), (i + 1) + '. ' + (c ? c.name : '?'));
        if (i === 0) chip.classList.add('done');
        return chip;
      })));
    }
    var list = el('ul.leftover-list');
    p.players.forEach(function (pl) {
      list.appendChild(el('li.leftover',
        el('div.grow',
          el('b', pl.name),
          pl.sub ? el('span.pill.leftover-sub', T('Happy to sub')) : null,
          pl.fields.length ? el('div.tiny.muted', pl.fields.map(function (f) { return f[0] + ': ' + f[1]; }).join(' · ')) : null),
        canPick ? el('button.btn.btn-sm.btn-primary', {
          type: 'button', disabled: bidding,
          onclick: function () { pickLeftover(pl, turn, this); }
        }, myTurn ? 'Pick' : 'Pick for ' + turn.name) : null));
    });
    box.appendChild(list);
    stage.appendChild(box);
  }

  function pickLeftover(player, turn, button) {
    var question = me() ? 'Pick ' + player.name + T(' for your team? This cannot be undone.')
      : 'Pick ' + player.name + ' for ' + turn.name + T('? This cannot be undone.');
    if (!window.confirm(question)) return;
    bidding = true;
    CA.busy(button, CA.api('pick', { id: params.id, key: params.key, body: { player: player.id } }).then(function (data) {
      bidding = false;
      apply(data);
      schedule();
    })).catch(function (error) {
      bidding = false;
      CA.toast(error.message, 'bad');
      schedule(100);
    });
  }

  // Sealed bids tied at the top with the tie pause on. Captains only learn that it is tied (and whether they are in it);
  // the organiser sees who, how much, and what each control does.
  function tieBanner(tie) {
    var box = el('div.tie-banner', { role: 'status' }, el('b', 'Tie for the top bid'));
    if (isOrganiser()) {
      var names = tie.captains.map(function (id) { var c = captain(id); return c ? c.name : '?'; }).join(', ');
      box.appendChild(el('p', names + ' all bid ' + CA.num(tie.amount) + '.'));
      box.appendChild(el('p.small', 'Sell now: the first of them to bid wins. Skip: the player goes to the back of the queue. Resume: bidding reopens with the clock reset so they can change their bids (the clock then runs out, nobody wins early).'));
      if (settings().tie_wheel) {
        box.appendChild(el('p.small', 'Spin the wheel: all ' + tie.captains.length + ' tied captains go on a wheel. It picks one at random and they win for ' + CA.num(tie.amount) + '. Everyone watches it spin.'));
        box.appendChild(el('button.btn.btn-good.mt-2#wheel-btn', {
          type: 'button',
          onclick: function () {
            var button = this;
            if (!window.confirm(T('Spin the wheel? One of the ' + tie.captains.length + ' tied captains is picked at random and wins for ' + CA.num(tie.amount) + '. This cannot be changed after.'))) return;
            CA.busy(button, CA.api('control', { id: params.id, key: params.key, body: { op: 'wheel' } }).then(function (data) {
              apply(data);
              schedule();
            })).catch(function (error) { CA.toast(error.message, 'bad'); });
          }
        }, 'Spin the wheel'));
      }
    } else if (tie.me) {
      box.appendChild(el('p', 'Your bid is tied for the top. The organiser will settle it' + (settings().tie_wheel ? ', maybe with a spin of the wheel' : '') + '. If they resume, you can change your bid.'));
    } else {
      box.appendChild(el('p', 'The organiser will settle it.'));
    }
    return box;
  }

  // The tie wheel: the server already picked the winner. Every screen shows the tied captains on a wheel that spins and
  // lands on them, timed from the server's clock so everyone sees it land together. Shown once per spin, over the whole page.
  var wheelShown = null;
  var WHEEL_FALLBACK = ['#7c5cff', '#ff4d6d', '#20c997', '#ffb020', '#38bdf8', '#f472b6', '#a3e635', '#fb923c'];
  function playWheel(lot) {
    var w = lot && lot.wheel;
    if (!w || !w.captains || w.captains.length < 2) return;
    var key = lot.id + ':' + w.at;
    var end = w.at + w.ms;
    var now = CA.serverNow();
    if (wheelShown === key || now >= end) return;
    wheelShown = key;

    var ids = w.captains;
    var n = ids.length;
    var seg = 360 / n;
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '-100 -100 200 200');
    svg.setAttribute('class', 'wheel-svg');
    svg.setAttribute('aria-hidden', 'true');
    var spin = document.createElementNS(ns, 'g');
    var font = n <= 6 ? 11 : n <= 12 ? 8 : n <= 20 ? 6 : 4.5;
    var maxChars = n <= 12 ? 14 : 10;
    function point(deg, r) { var rad = (deg - 90) * Math.PI / 180; return (r * Math.cos(rad)).toFixed(2) + ' ' + (r * Math.sin(rad)).toFixed(2); }
    ids.forEach(function (id, i) {
      var c = captain(id);
      var from = i * seg, to = (i + 1) * seg;
      var path = document.createElementNS(ns, 'path');
      path.setAttribute('d', 'M0 0 L' + point(from, 96) + ' A96 96 0 ' + (seg > 180 ? 1 : 0) + ' 1 ' + point(to, 96) + ' Z');
      path.setAttribute('fill', (c && c.color) || WHEEL_FALLBACK[i % WHEEL_FALLBACK.length]);
      path.setAttribute('class', 'wheel-seg');
      spin.appendChild(path);
      var name = c ? c.name : '?';
      if (name.length > maxChars) name = name.slice(0, maxChars - 1) + '…';
      var text = document.createElementNS(ns, 'text');
      var mid = from + seg / 2;
      text.setAttribute('transform', 'rotate(' + (mid - 90) + ') translate(56 0)');
      text.setAttribute('text-anchor', 'middle');
      text.setAttribute('dominant-baseline', 'middle');
      text.setAttribute('font-size', String(font));
      text.setAttribute('class', 'wheel-label');
      text.textContent = name;
      spin.appendChild(text);
    });
    var hub = document.createElementNS(ns, 'circle');
    hub.setAttribute('r', '12'); hub.setAttribute('class', 'wheel-hub');
    svg.appendChild(spin);
    svg.appendChild(hub);

    var winner = captain(w.winner);
    var result = el('p.wheel-result', { 'aria-live': 'polite' }, '');
    var scrim = el('div.wheel-scrim', { role: 'dialog', 'aria-modal': 'true', 'aria-label': T('Tie wheel') },
      el('div.wheel-card',
        el('p.eyebrow', T('Tie for the top bid')),
        el('h2', lot.player ? lot.player.name : ''),
        el('p.muted.small', n + T(' captains on the wheel. The winner gets the player for ') + CA.num(lot.top_bid || 0) + ' tokens.'),
        el('div.wheel-wrap', el('div.wheel-pointer'), svg),
        result));
    document.body.appendChild(scrim);

    // Land the winner's slice under the pointer at the top, a little off centre so it doesn't look staged.
    var at = ids.indexOf(w.winner);
    var jitter = (Math.random() - 0.5) * seg * 0.6;
    var turn = 360 * Math.max(4, Math.min(8, 3 + Math.round(n / 4))) - (at * seg + seg / 2) - jitter;
    var hold = 2500;
    var spinMs = Math.max(0, end - hold - now);
    function landed() {
      result.textContent = (winner ? winner.name : '?') + T(' wins ') + (lot.player ? lot.player.name : '') + T(' for ') + CA.num(lot.top_bid || 0) + ' tokens';
      scrim.classList.add('done');
    }
    if (spinMs < 400) {
      spin.style.transform = 'rotate(' + turn + 'deg)';
      landed();
    } else {
      spin.style.transition = 'transform ' + spinMs + 'ms cubic-bezier(0.2, 0.55, 0.15, 1)';
      requestAnimationFrame(function () { requestAnimationFrame(function () { spin.style.transform = 'rotate(' + turn + 'deg)'; }); });
      setTimeout(landed, spinMs + 50);
    }
    function close() { if (scrim.parentNode) scrim.parentNode.removeChild(scrim); }
    setTimeout(close, Math.max(0, end - CA.serverNow()) + 800);
    scrim.addEventListener('click', function () { if (scrim.classList.contains('done')) close(); });
  }

  // A captain's starred player on the block: a badge by the name, a gold stage, and one toast per lot.
  var starToastFor = null;
  function markStarredLot() {
    var stage = $('#stage');
    var badge = $('#lot-star');
    var lot = S && S.lot;
    var hit = !!(lot && lot.status === 'open' && me() && pool && pool.starred && starSet()[lot.player.name]);
    stage.classList.toggle('stage-starred', hit);
    if (badge) badge.hidden = !hit;
    if (hit && starToastFor !== lot.id) {
      starToastFor = lot.id;
      CA.toast('★ ' + lot.player.name + T(', one of your starred players, is up now'), 'good');
    }
  }

  // ------------------------------------------------------------ countdown (runs locally between polls)

  var forcedPollFor = null;
  function tick() {
    if (!S || S.auction.status === 'finished') return;
    var ms = remaining();
    var secs = Math.ceil(ms / 1000);
    var lot = S.lot;
    var clock = $('#clock');
    if (clock && lot && lot.status === 'open') {
      var fraction = Math.max(0, Math.min(1, ms / lotTotalMs()));
      $('#clock-secs').textContent = S.auction.status === 'paused' ? '||' : String(secs);
      $('.ring', clock).setAttribute('stroke-dashoffset', String(CIRC * (1 - fraction)));
      clock.classList.toggle('hurry', secs <= 10 && secs > 3);
      clock.classList.toggle('last', secs <= 3 && S.auction.status !== 'paused');
    }
    var next = $('#next-count');
    if (next) next.textContent = ms > 0 ? String(secs) : '...';
    // When the clock runs out, ask the server straight away instead of waiting for the next poll.
    var key = (lot ? lot.id + lot.status : 'n') + ':' + S.auction.next_lot_at;
    if (S.auction.status === 'live' && ms <= 0 && forcedPollFor !== key) {
      forcedPollFor = key;
      schedule(250);
    }
  }
  setInterval(tick, 200);

  // ------------------------------------------------------------ bidding

  function renderBid() {
    var card = $('#bid-card');
    var mine = me();
    var lot = S.lot;
    if (!mine || !lot || lot.status !== 'open' || S.auction.status !== 'live') {
      card.hidden = true;
      CA.clear(card);
      return;
    }
    var st = settings();
    var full = mine.roster.length >= st.team_size;
    // Keep what the captain is typing if the card is re-rendered by a poll.
    var typing = $('#bid-amount', card);
    var hadFocus = !!typing && document.activeElement === typing;
    if (bidDraft.lot !== lot.id) bidDraft = { lot: lot.id, value: '' };
    CA.clear(card);
    card.hidden = false;

    // Title, then the numbers that matter as chips that wrap cleanly on a phone.
    var facts = el('div.bid-facts',
      el('span.bid-fact', 'You have ', el('b', CA.num(mine.tokens))),
      el('span.bid-fact', el('b', mine.roster.length + '/' + st.team_size), T(' players')));
    card.appendChild(el('h2.section-title', lot.mode === 'sealed' ? 'Your sealed bid' : 'Place a bid'));
    card.appendChild(facts);

    if (full) {
      card.appendChild(el('p.muted', T('Your team is full. Sit back and watch the rest of the draft.')));
      return;
    }

    // The server holds back the minimum bid for each of the captain's other open slots.
    // The organiser may also cap one bid at a % of the captain's starting tokens; an overdraft can go past that cap.
    var normal = typeof mine.max_bid === 'number' ? mine.max_bid : mine.tokens;
    var cap = typeof mine.overdraft_max === 'number' ? Math.max(normal, mine.overdraft_max) : normal;
    var reserveMax = typeof mine.reserve_max === 'number' ? mine.reserve_max : normal;
    var reserve = mine.tokens - reserveMax;
    if (cap < st.min_bid) {
      card.appendChild(el('p.muted', 'You don\'t have enough tokens left to bid.' + (st.free_fill ? T(' Any open slots will be filled with free players at the end.') : '')));
      return;
    }
    if (mine.cap !== null && mine.cap !== undefined && normal < reserveMax) {
      facts.appendChild(el('span.bid-fact', { title: st.max_bid_pct + '% of your starting tokens' }, 'Max bid ', el('b', CA.num(normal))));
    } else if (reserve > 0) {
      facts.appendChild(el('span.bid-fact', { title: CA.num(reserve) + ' kept back for your other open slots' }, 'Max bid ', el('b', CA.num(normal))));
    }
    if (cap > normal) {
      facts.appendChild(el('span.bid-fact.bid-fact-warn', 'Overdraft up to ', el('b', CA.num(cap)), ' · ' + (st.overdraft_max - mine.overdrafts_used) + ' left'));
      if (st.overdraft_penalty) card.appendChild(el('p.tiny.muted.bid-penalty', 'Going over the max bid costs: ' + st.overdraft_penalty));
    }

    var status = el('div.bid-status#bid-status');
    var input = el('input.input.input-lg#bid-amount', { type: 'number', inputmode: 'numeric', min: st.min_bid, max: cap, step: 1, 'aria-label': 'Bid amount' });

    input.value = bidDraft.value;
    input.addEventListener('input', function () { bidDraft.value = input.value; disarm(); });

    // Step buttons: change the amount in the box, nothing is sent until Place bid. An empty box counts from `from`.
    // Steps stay between the lowest allowed bid and the max bid; only typing can go into an overdraft.
    // With step_zero on, the minus buttons can go all the way down to 0 (the plus buttons still start at the lowest bid):
    // a minus first stops at the lowest bid, and the next minus from there goes to 0
    // (+50 then -10 with a 25 minimum used to land on 15).
    function stepButtons(from, lowest, blocked) {
      return el('div.bid-steps', { role: 'group', 'aria-label': 'Change the amount' }, [-100, -50, -10, 10, 50, 100].map(function (delta) {
        var size = Math.abs(delta);
        return el('button.btn.bid-step' + (delta > 0 ? '.bid-step-up' : ''), {
          type: 'button', disabled: blocked,
          'aria-label': (delta > 0 ? 'Add ' : 'Take off ') + size,
          onclick: function () {
            var now = parseInt(input.value, 10);
            if (isNaN(now)) now = from;
            var next = Math.max(lowest, Math.min(now + delta, Math.max(normal, now)));
            if (delta < 0 && st.step_zero && now <= lowest) next = 0;
            input.value = String(next);
            bidDraft.value = input.value;
            disarm();
          }
        }, (delta > 0 ? '+' : '\u2212') + size);
      }));
    }

    // Bids that are easy to regret need a second tap on the same button within 3 seconds: Max bid, lowering
    // your own sealed bid, passing once you have one, and going into an overdraft. The clock
    // stays in view and nothing is sent without it.
    var myBid = typeof lot.my_bid === 'number' ? lot.my_bid : null;
    // The first bid starts at this player's minimum (the higher minimum for some players, set by the organiser).
    var lotMin = typeof lot.min_bid === 'number' ? lot.min_bid : st.min_bid;
    var lowest = lot.mode === 'live' && lot.top_bid !== null ? lot.top_bid + st.increment : lotMin;
    var faces = [];
    var overdraftNote = false;
    var baseStatus = ['', ''];

    /** What the second tap confirms, or '' if the bid can go straight out (the server explains one it won't take). */
    function question(amount) {
      if (amount === null) return myBid === null ? '' : 'Tap again to pass and cancel your bid of ' + CA.num(myBid);
      if (!(amount >= lowest) || amount > cap) return '';
      if (myBid !== null && amount < myBid) return 'Tap again to replace ' + CA.num(myBid) + ' with ' + CA.num(amount);
      if (amount > normal) return 'Tap again to bid ' + CA.num(amount) + ' (overdraft)';
      return '';
    }

    /** A bid button. `amountOf` gives the amount it sends (null = pass). */
    function bidButton(slot, spec, attrs, label, amountOf, alwaysAsk) {
      attrs.type = 'button';
      attrs.onclick = press;
      var button = el('button.btn' + spec, attrs, label);
      function ask() {
        var amount = amountOf();
        return question(amount) || (alwaysAsk ? 'Tap again to bid ' + CA.num(amount) : '');
      }
      function isArmed(text) {
        return !!text && !button.disabled && !!armed && armed.key === lot.id + ':' + slot + ':' + text && Date.now() < armed.until;
      }
      function press() {
        if (button.disabled || bidding) return;
        var text = ask();
        if (text && !isArmed(text)) {
          armed = { key: lot.id + ':' + slot + ':' + text, at: Date.now(), until: Date.now() + CONFIRM_MS };
          refreshButtons();
          setTimeout(refreshButtons, CONFIRM_MS + 20);
          return;
        }
        if (text && Date.now() - armed.at < DOUBLE_CLICK_MS) return;
        var amount = amountOf();
        disarm();
        if (lot.mode === 'live') placeBid(lot.id, amount); else placeSealed(lot.id, amount, amount === null);
      }
      faces.push(function () {
        var text = ask();
        var on = isArmed(text);
        button.classList.toggle('armed', on);
        button.textContent = on ? text : label;
        return on ? amountOf() : 0;
      });
      button.press = press;
      return button;
    }

    function refreshButtons() {
      var amount = faces.reduce(function (sum, face) { return sum + face(); }, 0); // only one can be armed
      if (amount > normal) {
        var over = CA.num(amount - (mine.cap || 0));
        overdraftNote = true;
        setStatus('This goes ' + over + ' over your max bid. If you win, it uses one of your overdrafts and ' + over + ' of your ' +
          CA.num(mine.overdraft_left) + ' overdraft tokens.' + (st.overdraft_penalty ? ' Penalty: ' + st.overdraft_penalty : ''), 'warn');
      } else if (overdraftNote) {
        overdraftNote = false;
        setStatus(baseStatus[0], baseStatus[1]);
      }
    }

    function disarm() { armed = null; refreshButtons(); }
    function typedAmount() { return parseInt(input.value, 10); }

    // One button for the most the rules allow (the organiser's % cap and the tokens kept back for the other
    // open slots, worked out by the server). It never uses an overdraft.
    function maxButton(blocked) {
      return bidButton('max', '.btn-max', {
        disabled: blocked || bidding,
        title: CA.T('The most the organiser\'s rules let you bid on this player. It never uses an overdraft.')
      }, 'Max bid · ' + CA.num(normal), function () { return normal; }, true);
    }

    var placeButton;
    if (lot.mode === 'live') {
      var holding = lot.top_captain === mine.id;
      placeButton = bidButton('custom', '.btn-lg', { disabled: holding || bidding }, 'Place bid', typedAmount);
      card.appendChild(el('div.bid-panel',
        el('div.bid-quick', [lowest, lowest + st.increment, lowest + st.increment * 4].map(function (amount, i) {
          var over = amount > normal && amount <= cap;
          return bidButton('quick' + i, i === 0 ? '.btn-primary' : '', {
            disabled: holding || amount > cap || bidding,
            title: over ? 'Goes over your max bid: uses an overdraft if you win' : ''
          }, CA.num(amount) + (over ? ' (overdraft)' : ''), function () { return amount; });
        })),
        maxButton(holding || normal < lowest),
        stepButtons(lot.top_bid || 0, lowest, holding || normal < lowest),
        el('div.bid-custom', input, placeButton),
        status));
      input.placeholder = lowest > cap ? 'Not enough tokens' : CA.num(lowest) + ' to ' + CA.num(cap);
      if (holding) baseStatus = ['You hold the top bid.', 'good'];
      else if (lowest > cap) baseStatus = ['The next bid (' + CA.num(lowest) + ') is more than you can spend on this player.', 'bad'];
    } else {
      var passed = lot.my_passed;
      input.placeholder = CA.num(lowest) + ' to ' + CA.num(cap);
      placeButton = bidButton('custom', '.btn-primary.btn-lg', { disabled: bidding }, 'Place bid', typedAmount);
      card.appendChild(el('div.bid-panel',
        stepButtons(myBid || 0, lowest, normal < lowest),
        el('div.bid-custom', input, placeButton),
        maxButton(myBid === normal || normal < lowest),
        bidButton('pass', '.btn-pass', { disabled: bidding || passed }, passed ? 'You passed' : T('Pass on this player'), function () { return null; }),
        status));
      if (myBid !== null) baseStatus = ['Your hidden bid: ' + CA.num(myBid) + T(' tokens. Place another to replace it until the clock runs out or every captain has decided.'), 'good'];
      else if (passed) baseStatus = [T('You passed. You can still bid until the clock runs out or every captain has decided.'), ''];
      else baseStatus = ['Only the organiser can see your amount before the reveal. Highest bid wins; ' +
        (st.tie_pause ? (st.tie_wheel ? 'a tie pauses the auction for the organiser to settle, maybe with a spin of the wheel.' : 'a tie pauses the auction for the organiser to settle.') : 'a tie goes to whoever bid first.'), ''];
    }
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.repeat) placeButton.press(); });
    setStatus(baseStatus[0], baseStatus[1]);
    // Still waiting for the second tap from before this redraw (a poll can rebuild the card in between).
    if (armed && Date.now() < armed.until) {
      refreshButtons();
      setTimeout(refreshButtons, armed.until - Date.now() + 20);
    }
    if (hadFocus) input.focus();

    function setStatus(text, kind) { status.textContent = text; status.className = 'bid-status' + (kind ? ' ' + kind : ''); }
  }

  function setReady(ready, button) {
    bidding = true;
    CA.busy(button, CA.api('ready', { id: params.id, key: params.key, body: { ready: ready } }).then(function (data) {
      bidding = false;
      apply(data);
      schedule();
    })).catch(function (error) {
      bidding = false;
      CA.toast(error.message, 'bad');
      schedule(100);
    });
  }

  function bidError(message) {
    var status = $('#bid-status');
    if (status) { status.textContent = message; status.className = 'bid-status bad'; }
    CA.toast(message, 'bad');
  }

  // Every bid names the player (lot) it is for, so one that arrives late can't count for the next player.
  function placeBid(lotId, amount) {
    if (!(amount > 0)) { bidError('Enter a whole number of tokens.'); return; }
    bidding = true;
    CA.api('bid', { id: params.id, key: params.key, body: { lot: lotId, amount: amount } }).then(function (data) {
      bidding = false;
      bidDraft.value = '';
      apply(data);
      schedule();
    }).catch(function (error) {
      bidding = false;
      bidError(error.message);
      schedule(100);
    });
  }

  function placeSealed(lotId, amount, pass) {
    if (!pass && !(amount > 0)) { bidError('Enter a whole number of tokens.'); return; }
    bidding = true;
    CA.api('sealed', { id: params.id, key: params.key, body: pass ? { lot: lotId, pass: true } : { lot: lotId, amount: amount } }).then(function (data) {
      bidding = false;
      bidDraft.value = '';
      CA.toast(pass ? 'You passed' : 'Sealed bid saved', 'good');
      apply(data);
      schedule();
    }).catch(function (error) {
      bidding = false;
      bidError(error.message);
      schedule(100);
    });
  }

  // ------------------------------------------------------------ teams

  function renderTeams(container, live) {
    CA.clear(container);
    var st = settings();
    var mine = me();
    // On a captain's own link their team always comes first; everyone else keeps the organiser's order.
    var ordered = mine ? [mine].concat(S.captains.filter(function (c) { return c.id !== mine.id; })) : S.captains;
    ordered.forEach(function (c) {
      var list = el('ul.roster');
      c.roster.forEach(function (p) {
        var item = el('li', el('span', p.name), el('span.price', { title: p.overdraft ? CA.num(p.overdraft) + ' over the cap (overdraft)' : '' },
          p.free ? 'free' : CA.num(p.price) + (p.overdraft ? ' (OD)' : '')));
        if (live && rosterCounts[c.id] !== undefined && c.roster.length > rosterCounts[c.id] && p === c.roster[c.roster.length - 1]) item.classList.add('fresh');
        list.appendChild(item);
      });
      // Bidders buying items may have room for dozens, so they get one line instead of a row for each.
      if (!st.item_sale) for (var i = c.roster.length; i < st.team_size; i++) list.appendChild(el('li.slot', el('span', 'Open slot')));
      else if (live && c.roster.length < st.team_size) list.appendChild(el('li.slot', el('span', 'Room for ' + (st.team_size - c.roster.length) + ' more')));
      else if (!c.roster.length) list.appendChild(el('li.slot', el('span', T('No players'))));
      rosterCounts[c.id] = c.roster.length;
      var start = c.start || st.start_tokens;
      var spent = start - c.tokens;
      var notes = [];
      if (c.bonus) notes.push('+' + CA.num(c.bonus) + ' bonus tokens');
      if (st.overdraft_max > 0 && st.max_bid_pct > 0 && c.overdraft_budget > 0) {
        notes.push('Overdraft: ' + c.overdrafts_used + '/' + st.overdraft_max + ' used, ' + CA.num(c.overdraft_left) + ' of ' + CA.num(c.overdraft_budget) + ' left');
      }
      var penalty = c.overdrafts_used > 0 && st.overdraft_penalty
        ? el('div.small.team-penalty', 'Penalty' + (c.overdrafts_used > 1 ? ' ×' + c.overdrafts_used : '') + ': ' + st.overdraft_penalty) : null;
      var team = el('div.team', { style: teamStyle(c) },
        el('div.team-head',
          el('div.grow', el('div.team-name', c.team), el('div.team-captain', c.name),
            c.info ? el('div.team-info', S.auction.captain_label ? S.auction.captain_label + ' ' : '', el('b', c.info)) : null),
          el('div.team-tokens', CA.num(c.tokens), el('small', live ? 'TOKENS LEFT' : 'SPENT ' + CA.num(spent)))),
        el('div.team-bar', el('i', { style: { width: Math.max(0, Math.min(100, c.tokens / start * 100)) + '%' } })),
        notes.length ? el('div.tiny.muted.team-note', notes.join(' · ')) : null,
        penalty,
        list);
      if (mine && mine.id === c.id) team.classList.add('me');
      container.appendChild(team);
    });
    var left = $('#pool-left');
    if (left && S.counts) left.textContent = S.counts.drafted + T(' drafted · ') + (S.counts.queued + S.counts.unsold) + ' to go' + (S.counts.setaside ? ' · ' + S.counts.setaside + ' subs waiting' : '');
  }

  // ------------------------------------------------------------ feed

  function eventText(e) {
    var c = captain(e.captain);
    var who = c ? c.name : 'Someone';
    var team = c ? c.team : '';
    switch (e.type) {
      case 'start': return 'Auction started: ' + (e.note || '');
      case 'bid': return who + ' bid ' + CA.num(e.amount) + ' on ' + e.player;
      // Only the organiser is sent the amount.
      case 'sealed': return who + ' locked in a sealed bid' + (e.amount ? ' of ' + CA.num(e.amount) : '') + ' on ' + e.player;
      case 'pass': return who + ' passed on ' + e.player;
      // Captains with passes hidden: a sealed bid and a pass look the same.
      case 'decided': return who + ' made their choice on ' + e.player;
      // Only the organiser is sent the amount and who tied.
      case 'tie': return 'Tie for the top bid on ' + e.player + (e.amount ? ' at ' + CA.num(e.amount) : '') + (e.note ? ' (' + e.note + ')' : '') + '. Paused for the organiser to settle it';
      case 'wheel': return 'The wheel picked ' + who + ' for ' + e.player + (e.note ? ' (on the wheel: ' + e.note + ')' : '');
      case 'sold': return e.player + T(' joins ') + team + ' for ' + CA.num(e.amount);
      case 'unsold': return e.player + ' got no bids and goes to the back of the queue';
      case 'skip': return e.player + ' was skipped to the back of the queue';
      case 'pause': return 'Auction paused';
      case 'resume': return 'Auction resumed';
      case 'undo': return 'Sale of ' + e.player + ' was undone' + (e.amount ? ', ' + CA.num(e.amount) + ' tokens back to ' + team : '');
      case 'free': return e.player + T(' joins ') + team + ' for free';
      case 'undrafted': return e.player + T(' was not drafted');
      case 'round': return e.note || ('Round ' + e.round + ' begins');
      case 'finish': return e.note || 'Auction finished';
      case 'reject': return 'The organiser rejected ' + who + '\'s bid of ' + CA.num(e.amount) + ' on ' + e.player;
      case 'overdraft': return who + ' used an overdraft (' + CA.num(e.amount) + ' over the cap) on ' + e.player + (e.note ? ' · ' + e.note : '');
      case 'setaside': return e.note || 'Willing subs set aside for the end';
      case 'picking': return e.note || T('Bidding is over: captains pick the leftover players');
      case 'pick': return team + T(' picked ') + e.player + (e.note ? ' (' + e.note.toLowerCase() + ')' : '');
      default: return e.note || e.type;
    }
  }

  function renderFeed() {
    var feed = CA.clear($('#feed'));
    S.feed.forEach(function (e) {
      var c = captain(e.captain);
      var cls = e.type === 'sold' || e.type === 'free' || e.type === 'pick' ? 'li.sold' : (['start', 'pause', 'resume', 'round', 'finish', 'skip', 'unsold', 'undo', 'undrafted', 'reject', 'overdraft', 'setaside', 'tie', 'wheel', 'picking'].indexOf(e.type) >= 0 ? 'li.sys' : 'li');
      // What happened to a player stays at the left edge; the bids and pauses on the way there sit indented under it.
      if (['bid', 'sealed', 'pass', 'decided', 'pause', 'resume', 'reject', 'tie', 'wheel'].indexOf(e.type) >= 0) cls += '.sub';
      feed.appendChild(el(cls, { style: teamStyle(c) }, el('span.dot'), el('span', eventText(e)), el('span.when', CA.timeOfDay(e.at))));
    });
    if (!S.feed.length) feed.appendChild(el('li.sys', 'Nothing yet.'));
  }

  // ------------------------------------------------------------ SOLD moment

  var overlayTimer = null;
  function maybeShowResult() {
    var lot = S.lot;
    if (!lot || lot.status === 'open' || !seenOpenLots[lot.id] || shownResults[lot.id]) return;
    if (lot.status !== 'sold' && lot.status !== 'unsold') return;
    shownResults[lot.id] = true;
    var winner = lot.status === 'sold' ? captain(lot.top_captain) : null;
    var overlay = CA.clear($('#sold-overlay'));
    var card = el('div.sold-card', { style: teamStyle(winner), role: 'alert' });
    if (winner) {
      card.appendChild(el('div.sold-word', 'Sold!'));
      card.appendChild(el('div.sold-player', lot.player.name));
      card.appendChild(el('div.sold-detail', 'to ', el('b', winner.team), ' for ' + CA.num(lot.top_bid) + ' tokens'));
    } else {
      card.classList.add('unsold');
      card.appendChild(el('div.sold-word', 'No sale'));
      card.appendChild(el('div.sold-player', lot.player.name));
      card.appendChild(el('div.sold-detail', 'Back of the queue for another round.'));
    }
    if (lot.mode === 'sealed' && lot.bids && lot.bids.length) {
      card.appendChild(el('ul.feed.mt-3', lot.bids.map(function (b) {
        var c = captain(b.captain);
        return el('li', { style: teamStyle(c) }, el('span.dot'), el('span', c ? c.name : '?'), el('span.when', b.amount === null ? 'passed' : CA.num(b.amount)));
      })));
    }
    if (winner && document.documentElement.getAttribute('data-theme') !== 'light') card.appendChild(confetti(winner.color));
    overlay.appendChild(card);
    overlay.hidden = false;
    clearTimeout(overlayTimer);
    var hold = Math.max(2200, Math.min(4500, settings().intermission_seconds * 1000 - 500));
    overlayTimer = setTimeout(function () { overlay.hidden = true; }, lot.mode === 'sealed' ? hold + 1000 : hold);
  }
  $('#sold-overlay').addEventListener('click', function () { this.hidden = true; });

  function confetti(color) {
    var box = el('div.confetti', { 'aria-hidden': 'true' });
    var colors = [color, color, 'var(--ink)', 'var(--warn)', 'var(--accent-2)', 'var(--accent)'];
    for (var i = 0; i < 46; i++) {
      box.appendChild(el('i', { style: {
        left: Math.random() * 100 + '%',
        '--c': colors[i % colors.length],
        '--d': (1.4 + Math.random() * 1.6).toFixed(2) + 's',
        'animation-delay': (Math.random() * 0.4).toFixed(2) + 's'
      } }));
    }
    return box;
  }

  // ------------------------------------------------------------ finished

  function renderFinished() {
    $('#room-live').hidden = true;
    $('#room-finished').hidden = false;
    $('#bid-card').hidden = true;
    $('#finish-title').textContent = S.auction.title;
    var spent = S.captains.reduce(function (sum, c) { return sum + ((c.start || settings().start_tokens) - c.tokens); }, 0);
    $('#finish-sub').textContent = S.counts.drafted + T(' players drafted to ') + S.captains.length + T(settings().item_sale ? ' captains' : ' teams') + ' · ' + CA.num(spent) + ' tokens spent' + (S.counts.undrafted ? ' · ' + S.counts.undrafted + T(' undrafted') : '');
    var actions = CA.clear($('#finish-actions'));
    actions.appendChild(el('a.btn.btn-primary', { href: CA.link('results.php', params.id, params.key) }, CA.svg(CA.icons.download, 16), ' Full results and downloads'));
    actions.appendChild(el('a.btn', { href: 'history.php' }, 'Past auctions'));
    renderTeams($('#final-teams'), false);
  }

  poll();
})();
