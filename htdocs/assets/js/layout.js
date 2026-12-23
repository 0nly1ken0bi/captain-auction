// Page layout for the auction room: each person picks how their own screen is laid out.
// A layout is a 3x3 grid split into slots (a preset). Each block of the room (the player up for bids with the
// bid box, the player list, the activity feed, the teams) goes in one slot. Blocks can be swapped between slots,
// or left off the page in the tray (except the player up for bids). Changing preset keeps the blocks in the
// same order. Saved in this browser only, separately for the organiser and for captains. On a phone the blocks
// stack one under another, top-left first.
(function () {
  'use strict';
  var T = function (s) { return CA.T ? CA.T(s) : s; };

  // Blocks in the order they fill a new preset's slots.
  var PRIORITY = ['stage', 'list', 'teams', 'feed'];
  var NAMES = { stage: 'Player up for bids', list: 'Player list', teams: 'Teams', feed: 'Activity' };

  // Slots are [row, column, rows tall, columns wide] on a 3x3 grid, listed in fill order (first = most important).
  var PRESETS = [
    { id: 'classic', slots: [[1, 1, 1, 2], [2, 1, 1, 2], [1, 3, 3, 1], [3, 1, 1, 2]] },
    { id: 'list-right', slots: [[1, 1, 1, 1], [1, 2, 3, 2], [2, 1, 1, 1], [3, 1, 1, 1]] },
    { id: 'stage-top', slots: [[1, 1, 1, 3], [2, 1, 2, 2], [2, 3, 1, 1], [3, 3, 1, 1]] },
    { id: 'list-bottom', slots: [[1, 1, 1, 1], [2, 1, 2, 3], [1, 2, 1, 1], [1, 3, 1, 1]] },
    { id: 'big-left', slots: [[1, 1, 2, 2], [1, 3, 3, 1], [3, 1, 1, 1], [3, 2, 1, 1]] },
    { id: 'corner', slots: [[1, 1, 2, 2], [1, 3, 2, 1], [3, 1, 1, 2], [3, 3, 1, 1]] },
    { id: 'three-a', slots: [[1, 1, 2, 2], [1, 3, 3, 1], [3, 1, 1, 2]] },
    { id: 'three-b', slots: [[1, 1, 1, 3], [2, 1, 2, 2], [2, 3, 2, 1]] },
    { id: 'three-c', slots: [[1, 2, 1, 2], [1, 1, 3, 1], [2, 2, 2, 2]] },
    { id: 'columns', slots: [[1, 1, 3, 1], [1, 2, 3, 1], [1, 3, 3, 1]] },
    { id: 'two-side', slots: [[1, 1, 3, 2], [1, 3, 3, 1]] },
    { id: 'two-stack', slots: [[1, 1, 2, 3], [3, 1, 1, 3]] },
    { id: 'solo', slots: [[1, 1, 3, 3]] }
  ];
  // Used when a saved layout has more slots than blocks on the page right now (the player list is off, say).
  var FALLBACK = { 1: 'solo', 2: 'two-side', 3: 'three-a', 4: 'classic' };

  var role = 'captain';
  var room = null;
  var card = null;
  var picked = null;      // the block picked up by a tap, waiting for the slot it goes to
  var observer = null;
  var current = null;     // what is on the page now: { preset, place }

  function byId(id) {
    for (var i = 0; i < PRESETS.length; i++) if (PRESETS[i].id === id) return PRESETS[i];
    return null;
  }
  function storeKey() { return 'ca-layout-' + role; }
  function load() {
    try { var v = JSON.parse(localStorage.getItem(storeKey()) || 'null'); return v && typeof v === 'object' ? v : null; } catch (e) { return null; }
  }
  function save(presetId, place) {
    try { localStorage.setItem(storeKey(), JSON.stringify({ p: presetId, place: place })); } catch (e) { /* not remembered, still works now */ }
  }

  function panels() { return room ? Array.prototype.slice.call(room.querySelectorAll(':scope > [data-panel]')) : []; }
  // Blocks the room is showing right now (the room hides the player list when it is off), in fill order.
  function available() {
    var on = {};
    panels().forEach(function (p) { if (!p.hidden) on[p.getAttribute('data-panel')] = 1; });
    return PRIORITY.filter(function (id) { return on[id]; });
  }

  function fill(preset, order, avail) {
    var seen = {}, out = [];
    order.concat(avail).forEach(function (id) {
      if (out.length < preset.slots.length && avail.indexOf(id) >= 0 && !seen[id]) { seen[id] = 1; out.push(id); }
    });
    return out;
  }

  // The saved choice, made to fit the blocks on the page right now.
  function resolve() {
    var avail = available();
    var saved = load() || {};
    var preset = byId(saved.p) || byId('classic');
    var place = Array.isArray(saved.place) ? saved.place.filter(function (id, i, a) { return avail.indexOf(id) >= 0 && a.indexOf(id) === i; }) : null;
    if (!place) place = fill(preset, [], avail);
    // The player up for bids is always on the page.
    if (place.indexOf('stage') < 0 && avail.indexOf('stage') >= 0) place.unshift('stage');
    if (place.length > preset.slots.length) place = place.slice(0, preset.slots.length);
    if (place.length < preset.slots.length) {
      // Saved choice has free slots: fill them only if it was never set up (no saved list), else use a smaller preset.
      if (!Array.isArray(saved.place)) place = fill(preset, place, avail);
      if (place.length < preset.slots.length) preset = byId(FALLBACK[Math.max(1, place.length)]);
    }
    return { preset: preset, place: place };
  }

  function readingOrder(preset) {
    return preset.slots.map(function (s, i) { return { i: i, k: s[0] * 10 + s[1] }; })
      .sort(function (a, b) { return a.k - b.k; })
      .map(function (o) { return o.i; });
  }

  function apply() {
    if (!room) return;
    current = resolve();
    var preset = current.preset, place = current.place;
    var order = readingOrder(preset);
    panels().forEach(function (p) {
      var id = p.getAttribute('data-panel');
      var at = place.indexOf(id);
      p.classList.toggle('panel-off', at < 0);
      if (at < 0) return;
      var s = preset.slots[at];
      p.style.setProperty('--gr', s[0] + ' / span ' + s[2]);
      p.style.setProperty('--gc', s[1] + ' / span ' + s[3]);
      p.style.order = String(order.indexOf(at));
    });
    room.setAttribute('data-layout', preset.id);
    sizeGrid();
    if (card && !card.hidden) renderCard();
  }

  // On a computer the grid fills the window under the header, and each block scrolls inside its own slot.
  // The player up for bids is never cut short: if the window is too short for it plus the other rows, the grid
  // grows past the window and the page scrolls.
  // Each row also gets a floor: the rows the player up for bids spans share its full height between them, the
  // others get MIN_ROW. Without it the rows split evenly, and a player up for bids spanning two rows was cut short
  // (the bid box ran under the next block) as soon as the bid box came in.
  var MIN_ROW = 220;
  var GAP = 16;
  function sizeGrid() {
    if (!room) return;
    var top = room.getBoundingClientRect().top + window.scrollY;
    var h = Math.max(560, window.innerHeight - Math.min(top, 260) - GAP);
    var rows = [MIN_ROW, MIN_ROW, MIN_ROW];
    var focus = room.querySelector('[data-panel="stage"]');
    if (focus && current) {
      var need = 0, kids = focus.children;
      for (var i = 0; i < kids.length; i++) if (!kids[i].hidden) need += kids[i].offsetHeight + (need ? GAP : 0);
      var s = current.preset.slots[current.place.indexOf('stage')];
      if (s) {
        var each = Math.max(MIN_ROW, Math.ceil((need - (s[2] - 1) * GAP) / s[2]));
        for (var r = s[0] - 1; r < s[0] - 1 + s[2]; r++) rows[r] = each;
      }
    }
    h = Math.max(h, rows[0] + rows[1] + rows[2] + 2 * GAP);
    room.style.setProperty('--grid-h', Math.ceil(h) + 'px');
    room.style.setProperty('--grid-rows', rows.map(function (px) { return 'minmax(' + px + 'px, 1fr)'; }).join(' '));
  }

  // ------------------------------------------------------------ the layout picker

  function svgEl(tag, attrs) {
    var n = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    return n;
  }
  function icon() {
    var s = svgEl('svg', { viewBox: '0 0 24 24', width: '16', height: '16', 'aria-hidden': 'true' });
    s.appendChild(svgEl('path', { fill: 'currentColor', d: 'M3 3h11v8H3zM16 3h5v18h-5zM3 13h5v8H3zM10 13h4v8h-4z' }));
    return s;
  }
  function node(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function place(elm, s) {
    elm.style.gridRow = s[0] + ' / span ' + s[2];
    elm.style.gridColumn = s[1] + ' / span ' + s[3];
  }

  function choosePreset(preset) {
    var avail = available();
    if (preset.slots.length > avail.length) return;
    var placeNow = fill(preset, current.place, avail);
    if (placeNow.indexOf('stage') < 0) { placeNow.pop(); placeNow.unshift('stage'); }
    save(preset.id, placeNow);
    picked = null;
    apply();
  }

  // Move a block: onto another slot (they swap) or into the tray (off the page).
  function move(id, toSlot) {
    var p = current.place.slice();
    var from = p.indexOf(id);
    if (toSlot === 'tray') {
      if (from < 0) return;
      if (id === 'stage') { CA.toast(T('The player up for bids always stays on the page.'), 'bad'); return; }
      // A slot can't be left empty, so the page switches to a layout with one slot less.
      p.splice(from, 1);
      save(FALLBACK[p.length], p);
      apply();
      return;
    }
    var other = p[toSlot];
    if (from === toSlot) return;
    if (from >= 0) { p[from] = other; p[toSlot] = id; }
    else {
      if (other === 'stage') { CA.toast(T('The player up for bids always stays on the page.'), 'bad'); return; }
      p[toSlot] = id;
    }
    save(current.preset.id, p);
    apply();
  }

  function tapBlock(id, slot) {
    if (picked === null) { picked = id; renderCard(); return; }
    if (picked === id) { picked = null; renderCard(); return; }
    var what = picked;
    picked = null;
    if (slot === 'tray') {
      // Tapped a tray block after a placed one: swap them.
      var at = current.place.indexOf(what);
      if (at >= 0) move(id, at); else renderCard();
    } else {
      move(what, slot);
    }
  }

  function dragBits(elm, id, slot) {
    elm.draggable = true;
    elm.addEventListener('dragstart', function (e) { e.dataTransfer.setData('text/plain', id); e.dataTransfer.effectAllowed = 'move'; elm.classList.add('dragging'); });
    elm.addEventListener('dragend', function () { elm.classList.remove('dragging'); });
    elm.addEventListener('dragover', function (e) { e.preventDefault(); elm.classList.add('drop-on'); });
    elm.addEventListener('dragleave', function () { elm.classList.remove('drop-on'); });
    elm.addEventListener('drop', function (e) {
      e.preventDefault();
      elm.classList.remove('drop-on');
      var from = e.dataTransfer.getData('text/plain');
      if (!from || from === id) return;
      picked = null;
      if (slot === 'tray') {
        var at = current.place.indexOf(from);
        if (at >= 0) move(id, at);       // dropped a placed block on a tray block: swap them
      } else move(from, slot);
    });
    elm.addEventListener('click', function () { tapBlock(id, slot); });
  }

  function renderCard() {
    if (!card) return;
    var avail = available();
    var body = card.querySelector('#layout-body');
    body.textContent = '';

    // Preset tiles, like small maps of the page.
    var tiles = node('div', 'layout-presets');
    tiles.setAttribute('role', 'group');
    tiles.setAttribute('aria-label', T('Layouts'));
    PRESETS.forEach(function (preset, i) {
      var n = preset.slots.length;
      var b = node('button', 'layout-preset');
      b.type = 'button';
      var on = current.preset.id === preset.id;
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      var label = T('Layout') + ' ' + (i + 1) + ': ' + n + ' ' + T(n === 1 ? 'block' : 'blocks');
      b.setAttribute('aria-label', label);
      if (n > avail.length) {
        b.disabled = true;
        b.title = T('Needs') + ' ' + n + ' ' + T('blocks') + '; ' + T('your page has') + ' ' + avail.length;
      } else b.title = label;
      var mini = node('span', 'mini-grid');
      preset.slots.forEach(function (s, k) {
        var cell = node('i', k === 0 ? 'lead' : '');
        place(cell, s);
        mini.appendChild(cell);
      });
      b.appendChild(mini);
      b.addEventListener('click', function () { choosePreset(preset); });
      tiles.appendChild(b);
    });
    body.appendChild(tiles);

    // The chosen layout, bigger, with the block in each slot.
    body.appendChild(node('p', 'small muted', T('Drag a block onto another to swap them, or tap one and then the other.')));
    var board = node('div', 'layout-board');
    current.preset.slots.forEach(function (s, k) {
      var id = current.place[k];
      var slot = node('button', 'layout-slot' + (id === 'stage' ? ' lead' : '') + (picked === id ? ' picked' : ''), T(NAMES[id] || ''));
      slot.type = 'button';
      slot.setAttribute('aria-pressed', picked === id ? 'true' : 'false');
      place(slot, s);
      dragBits(slot, id, k);
      board.appendChild(slot);
    });
    body.appendChild(board);

    // Blocks left off the page.
    var spare = avail.filter(function (id) { return current.place.indexOf(id) < 0; });
    var tray = node('div', 'layout-tray');
    tray.appendChild(node('span', 'small muted', T('Not on your page:')));
    if (!spare.length) tray.appendChild(node('span', 'small muted', T('nothing (drag a block here to take it off)')));
    spare.forEach(function (id) {
      var chip = node('button', 'layout-chip' + (picked === id ? ' picked' : ''), T(NAMES[id]));
      chip.type = 'button';
      chip.setAttribute('aria-pressed', picked === id ? 'true' : 'false');
      dragBits(chip, id, 'tray');
      tray.appendChild(chip);
    });
    // Dropping a placed block on the empty part of the tray takes it off the page.
    tray.addEventListener('dragover', function (e) { e.preventDefault(); });
    tray.addEventListener('drop', function (e) {
      if (e.target !== tray && !e.target.classList.contains('muted')) return;
      e.preventDefault();
      var from = e.dataTransfer.getData('text/plain');
      if (from) move(from, 'tray');
    });
    body.appendChild(tray);
    if (picked && current.place.indexOf(picked) >= 0 && picked !== 'stage') {
      var off = node('button', 'btn btn-sm', T('Take') + ' ' + T(NAMES[picked]) + ' ' + T('off the page'));
      off.type = 'button';
      off.addEventListener('click', function () { var id = picked; picked = null; move(id, 'tray'); });
      body.appendChild(off);
    }
  }

  function toggle(open) {
    if (!card) return;
    card.hidden = open === undefined ? !card.hidden : !open;
    picked = null;
    if (!card.hidden) renderCard();
    var btn = document.querySelector('.btn-layout');
    if (btn) btn.setAttribute('aria-expanded', card.hidden ? 'false' : 'true');
  }

  function button() {
    var b = node('button', 'btn btn-sm btn-layout');
    b.type = 'button';
    b.setAttribute('aria-controls', 'layout-card');
    b.setAttribute('aria-expanded', card && !card.hidden ? 'true' : 'false');
    b.title = T('Choose how your page is laid out (only on your screen)');
    b.appendChild(icon());
    b.appendChild(document.createTextNode(' ' + T('Layout')));
    b.addEventListener('click', function () { toggle(); });
    return b;
  }

  function init(opts) {
    role = opts && opts.role === 'organiser' ? 'organiser' : 'captain';
    room = document.getElementById('room-live');
    card = document.getElementById('layout-card');
    if (!room) return;
    room.classList.add('room-grid');
    document.body.classList.add('has-room-grid');
    if (card) {
      card.querySelector('#layout-done').addEventListener('click', function () { toggle(false); });
      card.querySelector('#layout-reset').addEventListener('click', function () {
        try { localStorage.removeItem(storeKey()); } catch (e) { /* nothing saved */ }
        picked = null;
        apply();
      });
    }
    // The room shows and hides blocks (the player list) as the auction moves on: re-fit the layout each time.
    if (window.MutationObserver) {
      observer = new MutationObserver(apply);
      panels().forEach(function (p) { observer.observe(p, { attributes: true, attributeFilter: ['hidden'] }); });
    }
    window.addEventListener('resize', sizeGrid);
    // The player up for bids changes height as bidding moves on (the bid box comes and goes): re-measure.
    var focus = room.querySelector('[data-panel="stage"]');
    if (focus && window.ResizeObserver) {
      var ro = new ResizeObserver(function () { sizeGrid(); });
      Array.prototype.forEach.call(focus.children, function (k) { ro.observe(k); });
    }
    apply();
  }

  window.CA = window.CA || {};
  CA.Layout = { init: init, apply: apply, button: button, toggle: toggle, PRESETS: PRESETS };
})();
