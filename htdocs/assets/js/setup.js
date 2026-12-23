(function () {
  'use strict';
  var el = CA.el, $ = CA.$, $$ = CA.$$;
  var T = CA.T;   // the page's own text in this auction's words (never names)
  var params = CA.linkParams();

  var MAX_PLAYERS = 500;
  var MAX_CAPTAINS = 32;
  var MAX_COLUMNS = 30;

  var state = {
    title: '',
    mode: 'live',
    settings: {},
    labels: [],
    rows: [],
    nameIndex: 0,
    visible: [],
    captains: [],
    removeCaptains: true,
    captainRows: {},   // list rows of captains, kept because saving takes captains off the list
    saved: null,
    step: 0,
    reached: 0
  };

  // ------------------------------------------------------------ load

  function fail(message) {
    $('#setup-title').textContent = 'Setup';
    var box = $('#load-error');
    box.textContent = message;
    box.hidden = false;
  }

  if (!params.id || !params.key) {
    fail('This page needs your organiser link. Open it from the link you got when you created the auction, or from Past auctions.');
    return;
  }

  CA.api('setup', { id: params.id, key: params.key }).then(function (data) {
    var setup = data.setup;
    if (setup.status !== 'setup') {
      location.replace(CA.link('room.php', params.id, params.key));
      return;
    }
    CA.remember({ id: params.id, key: params.key, role: 'organiser', title: setup.title });
    state.title = setup.title;
    state.mode = setup.mode === 'sealed' ? 'sealed' : 'live';
    state.settings = setup.settings || {};
    state.labels = (setup.columns && setup.columns.labels) || [];
    state.nameIndex = (setup.columns && setup.columns.name_index) || 0;
    state.visible = (setup.columns && setup.columns.visible) || [];
    state.idIndex = setup.columns && typeof setup.columns.id_index === 'number' ? setup.columns.id_index : guessIdColumn();
    state.rows = (setup.players || []).map(function (p) { return pad(p.cells || []); });
    state.captains = (setup.captains || []).map(captainFromServer);
    if (setup.captains && setup.captains.length) state.saved = setup;
    $('#setup-title').textContent = setup.title;
    document.title = setup.title + ' · Setup · Captain Auction';
    if (!state.settings.words) state.settings.words = {};
    CA.setWords(state.settings);
    renderKind();
    $('#wizard-nav').hidden = false;
    $('#wizard-foot').hidden = false;
    state.reached = state.rows.length ? (state.captains.length >= 2 ? 4 : 2) : 0;
    go(0);
    renderQuickLinks();
    var del = $('#delete-btn');
    del.hidden = false;
    del.title = 'Delete this auction and everything in it for good. Auctions that never start are deleted automatically 30 days after they were created.';
    del.addEventListener('click', function () { CA.deleteAuction(params.id, params.key, state.title, del); });
  }).catch(function (error) { fail(error.message); });

  function captainFromServer(c) {
    return { id: c.id, name: c.name, team: c.team, color: c.color, bonus: c.bonus || 0, overdraft: c.overdraft || 0, info: c.info || '' };
  }

  function wholeNumber(value) {
    var n = parseInt(value, 10);
    return isNaN(n) || n < 0 ? 0 : n;
  }

  function pad(cells) {
    var out = cells.slice(0, Math.max(1, state.labels.length));
    while (out.length < state.labels.length) out.push('');
    return out;
  }

  // ------------------------------------------------------------ players or items, and the words for them

  function isItems() { return state.settings.item_sale === 1; }

  /** Rewords the page. Team names we filled in ourselves ("Team Ana") follow the new word. */
  function applyWords() {
    var before = T('Team') + ' ';
    CA.setWords(state.settings);
    state.captains.forEach(function (c) { if (c.name && c.team === before + c.name) c.team = T('Team') + ' ' + c.name; });
    renderKind();
    renderPlayers();
    renderQuickLinks();
  }

  function renderKind() {
    var kind = isItems() ? 1 : 0;
    $$('#kind-switch button').forEach(function (card) {
      card.setAttribute('aria-pressed', Number(card.getAttribute('data-kind')) === kind ? 'true' : 'false');
    });
    $$('[data-word]').forEach(function (input) {
      var key = input.getAttribute('data-word');
      input.placeholder = CA.WORDS[kind][key];
      if (document.activeElement !== input) input.value = state.settings.words[key] || '';
    });
    $('#sample-link').href = kind ? 'assets/sample-items.csv' : 'assets/sample-players.csv';
    // Only people can captain a team or be a substitute.
    $('#remove-captains-label').hidden = !!kind;
    optCard('subs').hidden = !!kind;
    optCard('capinfo').hidden = !!kind;
  }

  $$('#kind-switch button').forEach(function (card) {
    card.addEventListener('click', function () {
      state.settings.item_sale = Number(card.getAttribute('data-kind'));
      applyWords();
    });
  });
  $$('[data-word]').forEach(function (input) {
    input.addEventListener('input', function () {
      state.settings.words[input.getAttribute('data-word')] = input.value.trim();
      applyWords();
      rulesNote();
    });
  });

  // ------------------------------------------------------------ steps

  var panels = $$('[data-panel]');
  var navButtons = $$('#wizard-nav button');

  function go(step) {
    state.step = step;
    state.reached = Math.max(state.reached, step);
    panels.forEach(function (p) { p.hidden = Number(p.getAttribute('data-panel')) !== step; });
    navButtons.forEach(function (b) {
      var n = Number(b.getAttribute('data-step'));
      if (n === step) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
      b.classList.toggle('done', n < step && n <= state.reached);
      b.disabled = n > state.reached;
    });
    $('#back-btn').style.visibility = step === 0 ? 'hidden' : 'visible';
    $('#next-btn').hidden = step === 4;
    [renderPlayers, renderColumns, renderCaptains, renderRules, renderLinks][step]();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  navButtons.forEach(function (b) {
    b.addEventListener('click', function () {
      var n = Number(b.getAttribute('data-step'));
      if (n <= state.reached) tryGo(n);
    });
  });
  $('#back-btn').addEventListener('click', function () { if (state.step > 0) go(state.step - 1); });
  $('#next-btn').addEventListener('click', function () { tryGo(state.step + 1); });

  function tryGo(target) {
    if (target > state.step) {
      for (var s = state.step; s < target; s++) {
        var problem = check(s);
        if (problem) { CA.toast(problem, 'bad'); go(s); return; }
      }
    }
    if (target === 4) {
      var button = $('#next-btn');
      CA.busy(button, save()).then(function () { go(4); }).catch(function (error) { CA.toast(error.message, 'bad'); });
      return;
    }
    go(target);
  }

  function check(step) {
    if (step === 0 && !state.rows.length) {
      // Pasted text that was never loaded with its button still counts.
      if ($('#csv-paste').value.trim()) loadCsv($('#csv-paste').value);
      if (!state.rows.length) return T('Upload a player list first.');
    }
    if (step === 1 && !(state.nameIndex >= 0 && state.nameIndex < state.labels.length)) return T('Choose the column with the player names.');
    if (step === 2) {
      readCaptains();
      if (state.captains.length < 2) return T('Add at least two captains.');
      if (state.captains.some(function (c) { return !c.name; })) return T('Every captain needs a name.');
      if (poolRows().length === 0) return T('Everyone on your list is a captain, so there is nobody to bid on. Add more players.');
    }
    if (step === 3) {
      readSettings();
      var bad = !rulesReady ? [] : $$('[data-setting]').filter(function (input) {
        return !inactive(input) && !(Number(input.value) >= Number(input.min || 1));
      });
      if (['player', 'captain', 'team'].some(function (key) { return state.settings.words[key + 's'] && !state.settings.words[key]; })) {
        showTab('advanced');
        return 'Under Use your own words, fill in the box for one as well as more than one.';
      }
      if (bad.length) return 'Check the highlighted boxes. A number is missing or too low.';
    }
    return '';
  }

  // ------------------------------------------------------------ step 1: players

  $('#drop-icon').appendChild(CA.svg(CA.icons.upload, 34));
  var dropzone = $('#dropzone');
  var fileInput = $('#csv-file');

  ['dragenter', 'dragover'].forEach(function (type) {
    dropzone.addEventListener(type, function (e) { e.preventDefault(); dropzone.classList.add('over'); });
  });
  ['dragleave', 'drop'].forEach(function (type) {
    dropzone.addEventListener(type, function (e) { e.preventDefault(); dropzone.classList.remove('over'); });
  });
  dropzone.addEventListener('drop', function (e) {
    var file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
    if (file) readFile(file);
  });
  fileInput.addEventListener('change', function () {
    if (fileInput.files[0]) readFile(fileInput.files[0]);
    fileInput.value = '';
  });
  $('#paste-btn').addEventListener('click', function () { loadCsv($('#csv-paste').value); });
  // Pasting loads the list straight away (the button stays for typed or edited text).
  $('#csv-paste').addEventListener('paste', function () {
    setTimeout(function () {
      if ($('#csv-paste').value.trim()) loadCsv($('#csv-paste').value);
    }, 0);
  });
  $('#clear-players').addEventListener('click', function () {
    state.rows = []; state.labels = []; state.visible = []; state.nameIndex = 0;
    renderPlayers();
  });

  function readFile(file) {
    if (file.size > 3 * 1024 * 1024) { CA.toast('That file is too big (3 MB max).', 'bad'); return; }
    var reader = new FileReader();
    reader.onload = function () { loadCsv(String(reader.result || '')); };
    reader.onerror = function () { CA.toast('Could not read that file.', 'bad'); };
    reader.readAsText(file);
  }

  function loadCsv(text) {
    var rows = CSV.parse(text);
    if (rows.length < 2) { CA.toast(T('Your list needs a row of column titles and at least one player below it.'), 'bad'); return; }
    var header = rows[0].slice(0, MAX_COLUMNS);
    state.labels = header.map(CSV.label);
    var body = rows.slice(1).map(pad);
    if (body.length > MAX_PLAYERS) {
      CA.toast('Your list is too long. Only the first ' + MAX_PLAYERS + T(' players were added.'), 'bad');
      body = body.slice(0, MAX_PLAYERS);
    }
    state.rows = body;
    state.nameIndex = guessNameColumn();
    state.visible = guessVisible();
    state.idIndex = guessIdColumn();
    // A new list: look the captains up again.
    state.captainRows = {};
    state.settings.captain_column = guessCaptainColumn();
    state.captains.forEach(function (c) { c.info = undefined; });
    CA.toast(body.length + T(' players loaded'), 'good');
    renderPlayers();
  }

  // ------------------------------------------------------------ privacy: spot personal columns

  var SENSITIVE_LABEL = /e-?mail|phone|mobile|whats ?app|telephone|\btel\b|address|post ?code|zip|birth|\bdob\b|\bage\b|real name|full name|first name|last name|surname|given name|family name/i;
  var EMAIL_VALUE = /^[^\s@]+@[^\s@]+\.[a-z]{2,}$/i;
  var PHONE_VALUE = /^\+?[\d\s().-]{8,}$/;

  /** Columns that look like they hold emails, phone numbers, real names, ages or addresses (never the name column). */
  function sensitiveColumns() {
    return state.labels.map(function (label, i) { return i; }).filter(function (i) {
      if (i === state.nameIndex) return false;
      if (SENSITIVE_LABEL.test(state.labels[i])) return true;
      var sample = state.rows.slice(0, 40).map(function (r) { return (r[i] || '').trim(); }).filter(Boolean);
      if (!sample.length) return false;
      var emails = sample.filter(function (v) { return EMAIL_VALUE.test(v); }).length;
      var phones = sample.filter(function (v) { return PHONE_VALUE.test(v) && v.replace(/\D/g, '').length >= 8; }).length;
      return emails >= sample.length / 2 || phones >= sample.length / 2;
    });
  }

  function checkSensitive() {
    var box = $('#sensitive-warn');
    var cols = state.rows.length ? sensitiveColumns() : [];
    box.hidden = !cols.length;
    if (!cols.length) { CA.clear(box); return; }
    var names = cols.map(function (i) { return '"' + state.labels[i] + '"'; }).join(', ');
    var remove = el('button.btn.btn-sm', { type: 'button' }, cols.length === 1 ? 'Remove this column' : 'Remove these columns');
    remove.addEventListener('click', function () {
      dropColumns(cols);
      CA.toast('Removed ' + cols.length + ' column' + (cols.length === 1 ? '' : 's') + '. Nothing from ' + (cols.length === 1 ? 'it' : 'them') + ' will be saved.', 'good');
      renderPlayers();
    });
    CA.clear(box).appendChild(el('div.stack',
      el('div', el('b', 'Your list seems to include personal details: '), names + '. You don\'t need these for the auction, and they would be saved with it.'),
      el('div.row', remove, el('span.tiny', 'or delete them from your file and upload it again.'))));
  }

  /** Removes columns from the loaded list before anything is uploaded. */
  function dropColumns(drop) {
    var keep = state.labels.map(function (l, i) { return i; }).filter(function (i) { return drop.indexOf(i) < 0; });
    var remap = {};
    keep.forEach(function (oldIndex, newIndex) { remap[oldIndex] = newIndex; });
    state.labels = keep.map(function (i) { return state.labels[i]; });
    state.rows = state.rows.map(function (r) { return keep.map(function (i) { return r[i] === undefined ? '' : r[i]; }); });
    state.nameIndex = remap[state.nameIndex] !== undefined ? remap[state.nameIndex] : 0;
    state.visible = state.visible.filter(function (i) { return remap[i] !== undefined; }).map(function (i) { return remap[i]; });
    state.idIndex = remap[state.idIndex] !== undefined ? remap[state.idIndex] : -1;
    var info = state.settings.captain_column;
    state.settings.captain_column = remap[info] !== undefined ? remap[info] : -1;
    state.captainRows = {};
  }

  /** Same rule as guess_id_column() in engine.php: "ING Player ID", "Game ID", "UID", never Discord or contact columns. */
  function guessIdColumn() {
    for (var i = 0; i < state.labels.length; i++) {
      var l = state.labels[i];
      if (i !== state.nameIndex && /\bid\b|\buid\b/i.test(l) && !/discord|e-?mail|phone|captain/i.test(l)) return i;
    }
    return -1;
  }

  function guessNameColumn() {
    var scores = state.labels.map(function (label, i) {
      var l = label.toLowerCase();
      var s = 0;
      if (/in.?game|\bign\b|player name|gamer ?tag|nickname/.test(l)) s += 6;
      if (/user ?name|\bname\b/.test(l)) s += 3;
      if (isItems() && /\b(item|title|product)\b/.test(l)) s += 3;
      if (/discord|email|e-mail|timestamp|id\b|rank|team|captain|note/.test(l)) s -= 4;
      var filled = state.rows.filter(function (r) { return (r[i] || '').trim(); }).length;
      if (filled < state.rows.length * 0.8) s -= 2;
      return s;
    });
    var best = 0;
    scores.forEach(function (s, i) { if (s > scores[best]) best = i; });
    return best;
  }

  function guessVisible() {
    var out = [];
    state.labels.forEach(function (label, i) {
      if (i === state.nameIndex) return;
      if (/timestamp|time stamp|email|e-mail|captain|phone/i.test(label)) return;
      out.push(i);
    });
    return out;
  }

  function renderPlayers() {
    var preview = $('#players-preview');
    preview.hidden = !state.rows.length;
    checkSensitive();
    if (!state.rows.length) return;
    $('#players-count').textContent = state.rows.length + T(' players, ') + state.labels.length + ' columns';
    var table = CA.clear($('#preview-table'));
    table.appendChild(el('thead', el('tr', state.labels.map(function (l) { return el('th', { title: l }, l); }))));
    table.appendChild(el('tbody', state.rows.slice(0, 50).map(function (r) {
      return el('tr', r.map(function (c) { return el('td', { title: c }, c); }));
    })));
    if (state.rows.length > 50) {
      table.appendChild(el('tfoot', el('tr', el('td.muted', { colspan: state.labels.length }, '...and ' + (state.rows.length - 50) + ' more'))));
    }
  }

  // ------------------------------------------------------------ step 2: columns

  $('#name-col').addEventListener('change', function () {
    state.nameIndex = Number(this.value);
    state.visible = state.visible.filter(function (i) { return i !== state.nameIndex; });
    if (state.idIndex === state.nameIndex) state.idIndex = -1;
    renderColumns();
  });

  $('#id-col').addEventListener('change', function () {
    state.idIndex = Number(this.value);
    renderColumns();
  });

  function sampleFor(index) {
    var values = [];
    for (var r = 0; r < state.rows.length && values.length < 3; r++) {
      var v = (state.rows[r][index] || '').trim();
      if (v) values.push(v);
    }
    return values.join(' · ') || '(empty)';
  }

  function renderColumns() {
    var select = CA.clear($('#name-col'));
    state.labels.forEach(function (label, i) {
      select.appendChild(el('option', { value: i, selected: i === state.nameIndex }, label + ' (e.g. ' + (state.rows[0] ? state.rows[0][i] || '' : '') + ')'));
    });
    var idSelect = CA.clear($('#id-col'));
    idSelect.appendChild(el('option', { value: -1, selected: state.idIndex < 0 }, 'None (only show names)'));
    state.labels.forEach(function (label, i) {
      if (i === state.nameIndex) return;
      idSelect.appendChild(el('option', { value: i, selected: i === state.idIndex }, label + ' (e.g. ' + (state.rows[0] ? state.rows[0][i] || '' : '') + ')'));
    });
    var list = CA.clear($('#col-list'));
    state.labels.forEach(function (label, i) {
      var isName = i === state.nameIndex;
      var box = el('input', { type: 'checkbox', checked: isName || state.visible.indexOf(i) >= 0, disabled: isName, 'aria-label': 'Show ' + label });
      box.addEventListener('change', function () {
        if (box.checked) { if (state.visible.indexOf(i) < 0) state.visible.push(i); }
        else state.visible = state.visible.filter(function (x) { return x !== i; });
      });
      var item = el('label.col-item', box,
        el('div.grow', el('b', label), el('div.col-sample', sampleFor(i))),
        isName ? el('span.pill.pill-accent', 'Name') : null,
        i === state.idIndex ? el('span.pill', { title: T('When you share the player list, every captain and the public flyer see this column') }, isItems() ? 'ID' : 'Game ID') : null);
      if (isName) item.classList.add('is-name');
      list.appendChild(item);
    });
  }

  // ------------------------------------------------------------ step 3: captains

  $('#add-captain').appendChild(CA.svg(CA.icons.plus));
  $('#add-captain').appendChild(document.createTextNode(T(' Add captain')));
  $('#add-captain').addEventListener('click', function () {
    readCaptains();
    if (state.captains.length >= MAX_CAPTAINS) { CA.toast('Up to ' + MAX_CAPTAINS + T(' captains.'), 'bad'); return; }
    state.captains.push({ name: '', team: '', bonus: 0, overdraft: 0 });
    renderCaptains();
    var inputs = $$('#captain-list input[data-field="name"]');
    if (inputs.length) inputs[inputs.length - 1].focus();
  });
  $('#remove-captains').addEventListener('change', function () { state.removeCaptains = this.checked; });

  function captainColumn() {
    for (var i = 0; i < state.labels.length; i++) if (/captain/i.test(state.labels[i])) return i;
    return -1;
  }

  function suggestedCaptains() {
    var col = captainColumn();
    if (col < 0 || isItems()) return [];
    var taken = state.captains.map(function (c) { return c.name.toLowerCase(); });
    return state.rows.filter(function (r) { return /^\s*(y|yes|true|1|x)\b/i.test(r[col] || ''); })
      .map(function (r) { return (r[state.nameIndex] || '').trim(); })
      .filter(function (n) { return n && taken.indexOf(n.toLowerCase()) < 0; });
  }

  function readCaptains() {
    var rows = $$('#captain-list .captain-row');
    if (!rows.length && state.step !== 2) return;
    state.captains = rows.map(function (row, i) {
      var prev = state.captains[i] || {};
      var name = $('[data-field="name"]', row).value.trim();
      return {
        id: prev.id,
        color: prev.color,
        name: name,
        team: $('[data-field="team"]', row).value.trim(),
        // Set on the rules step's Advanced tab.
        bonus: prev.bonus || 0,
        overdraft: prev.overdraft || 0,
        // A different person needs looking up again.
        info: prev.name === name ? prev.info : undefined
      };
    });
  }

  function renderCaptains() {
    var suggestions = suggestedCaptains();
    $('#suggest-box').hidden = !suggestions.length;
    var box = CA.clear($('#suggest'));
    suggestions.forEach(function (name) {
      box.appendChild(el('button', { type: 'button', onclick: function () {
        readCaptains();
        if (state.captains.length >= MAX_CAPTAINS) return;
        var blank = state.captains.filter(function (c) { return !c.name; })[0];
        if (blank) blank.name = name; else state.captains.push({ name: name, team: '' });
        renderCaptains();
      } }, '+ ' + name));
    });

    var list = CA.clear($('#captain-list'));
    if (!state.captains.length) state.captains = [{ name: '', team: '' }, { name: '', team: '' }];
    state.captains.forEach(function (c, i) {
      var remove = el('button.btn.btn-sm.btn-ghost', { type: 'button', 'aria-label': T('Remove captain'), title: 'Remove', onclick: function () {
        readCaptains();
        state.captains.splice(i, 1);
        renderCaptains();
      } }, CA.svg(CA.icons.trash, 16));
      list.appendChild(el('div.captain-row', { style: c.color ? { '--team': c.color } : null },
        el('span.swatch'),
        el('div.inputs',
          el('input.input', { 'data-field': 'name', maxlength: 60, placeholder: T('Captain ') + (i + 1) + ' name', value: c.name || '', 'aria-label': T('Captain name') }),
          el('input.input', { 'data-field': 'team', maxlength: 60, placeholder: T('Team name (optional)'), value: c.team || '', 'aria-label': T('Team name') }),
          remove)));
    });
  }

  // ---- The detail shown next to each captain (usually their rank).

  function captainRow(name) {
    var key = name.toLowerCase();
    return state.rows.filter(function (r) { return (r[state.nameIndex] || '').trim().toLowerCase() === key; })[0] || state.captainRows[key];
  }

  /** The column most likely to hold a rank ("Current Rank" before "Peak Rank"), or -1. */
  function guessCaptainColumn() {
    var ranks = state.labels.map(function (l, i) { return i; }).filter(function (i) {
      return i !== state.nameIndex && /\brank|\btier\b|\bdivision\b|\belo\b|\bmmr\b|\brating\b/i.test(state.labels[i]);
    });
    var current = ranks.filter(function (i) { return /current|now|season/i.test(state.labels[i]); });
    return current.length ? current[0] : (ranks.length ? ranks[0] : -1);
  }

  /** Fills in captains from the list. Keeps what the organiser typed, unless `all` (a different column was picked). */
  function fillCaptainInfo(all) {
    var col = state.settings.captain_column;
    if (!(col >= 0)) return;
    state.captains.forEach(function (c) {
      if (!all && c.info !== undefined) return;
      var row = c.name ? captainRow(c.name) : null;
      c.info = row ? (row[col] || '').trim().slice(0, 80) : '';
    });
  }

  function poolRows() {
    if (!state.removeCaptains || isItems()) return state.rows;
    var names = state.captains.map(function (c) { return c.name.toLowerCase(); }).filter(Boolean);
    return state.rows.filter(function (r) { return names.indexOf((r[state.nameIndex] || '').trim().toLowerCase()) < 0; });
  }

  // ------------------------------------------------------------ step 4: rules

  $$('#mode-cards .mode-card').forEach(function (card) {
    card.addEventListener('click', function () {
      readSettings();
      state.mode = card.getAttribute('data-mode');
      renderRules();
    });
  });
  $$('[data-setting]').forEach(function (input) { input.addEventListener('input', function () { readSettings(); rulesNote(); }); });

  // Basic / Advanced tabs on the rules step.
  function showTab(name) {
    ['basic', 'advanced'].forEach(function (t) {
      $('#tab-btn-' + t).setAttribute('aria-selected', t === name ? 'true' : 'false');
      $('#tab-' + t).hidden = t !== name;
    });
  }
  $('#tab-btn-basic').addEventListener('click', function () { showTab('basic'); });
  $('#tab-btn-advanced').addEventListener('click', function () { showTab('advanced'); });

  // ---- Settings file: the rules and options as a small JSON file, so the next auction can load them in one go.
  // Columns are saved by their header text, so a new CSV with the same headers picks the same ones.
  // Per-captain amounts (bonus, overdraft, rank) are not saved: the captains change from one auction to the next.
  var SETTINGS_FILE = { app: 'captain-auction', type: 'settings', version: 1 };
  var FILE_SKIP = ['sub_column', 'captain_column', 'floor_column'];

  function labelAt(i) { return typeof i === 'number' && i >= 0 && i < state.labels.length ? state.labels[i] : null; }
  function indexOfLabel(label) {
    if (typeof label !== 'string') return -1;
    var want = label.trim().toLowerCase();
    for (var i = 0; i < state.labels.length; i++) if ((state.labels[i] || '').trim().toLowerCase() === want) return i;
    return -1;
  }

  $('#settings-download').addEventListener('click', function () {
    readSettings();
    var st = state.settings;
    var out = {};
    Object.keys(st).forEach(function (key) {
      if (FILE_SKIP.indexOf(key) < 0 && typeof st[key] === 'number') out[key] = st[key];
    });
    out.overdraft_penalty = st.overdraft_penalty || '';
    out.floor_value = st.floor_value || '';
    out.words = st.words || {};
    var file = {
      app: SETTINGS_FILE.app, type: SETTINGS_FILE.type, version: SETTINGS_FILE.version,
      saved_at: new Date().toISOString(),
      mode: state.mode,
      settings: out,
      columns: {
        id: labelAt(state.idIndex),
        visible: state.visible.map(labelAt).filter(Boolean),
        sub: labelAt(st.sub_column),
        captain: labelAt(st.captain_column),
        floor: labelAt(st.floor_column)
      }
    };
    CA.download(CA.slug(state.title || 'auction') + '-settings.json', JSON.stringify(file, null, 2), 'application/json');
  });

  $('#settings-load').addEventListener('click', function () { $('#settings-file').click(); });
  $('#settings-file').addEventListener('change', function () {
    var input = this;
    var picked = input.files && input.files[0];
    input.value = '';   // the same file can be picked again later
    if (!picked) return;
    if (picked.size > 100000) { CA.toast('That file is too big to be a settings file.', 'bad'); return; }
    var reader = new FileReader();
    reader.onload = function () {
      var file;
      try { file = JSON.parse(String(reader.result)); } catch (e) { file = null; }
      if (!file || file.app !== SETTINGS_FILE.app || file.type !== SETTINGS_FILE.type || !file.settings || typeof file.settings !== 'object') {
        CA.toast('That isn\'t a Captain Auction settings file.', 'bad');
        return;
      }
      applySettingsFile(file);
    };
    reader.onerror = function () { CA.toast('That file could not be read.', 'bad'); };
    reader.readAsText(picked);
  });

  function applySettingsFile(file) {
    var st = state.settings;
    var given = file.settings;
    // Only settings this page knows, as whole numbers; the server checks every limit again on save.
    Object.keys(st).forEach(function (key) {
      if (FILE_SKIP.indexOf(key) < 0 && typeof st[key] === 'number' && typeof given[key] === 'number' && isFinite(given[key])) st[key] = Math.round(given[key]);
    });
    ['tie_pause', 'tie_wheel', 'hide_passes', 'step_zero', 'pool_always', 'flyer_details', 'end_on_dry_round', 'pick_leftovers'].forEach(function (key) {
      if (typeof given[key] === 'number') st[key] = given[key] ? 1 : 0;
    });
    if (typeof given.overdraft_penalty === 'string') st.overdraft_penalty = given.overdraft_penalty.slice(0, 200);
    st.floor_value = typeof given.floor_value === 'string' ? given.floor_value.slice(0, 80) : '';
    if (given.words && typeof given.words === 'object') {
      var words = {};
      Object.keys(CA.WORDS[0]).forEach(function (key) { if (typeof given.words[key] === 'string') words[key] = given.words[key].slice(0, 24); });
      st.words = words;
    }
    if (file.mode === 'live' || file.mode === 'sealed') state.mode = file.mode;

    var missing = [];
    var cols = file.columns || {};
    if (Array.isArray(cols.visible)) {
      var visible = [];
      cols.visible.forEach(function (label) {
        var i = indexOfLabel(label);
        if (i >= 0 && i !== state.nameIndex && visible.indexOf(i) < 0) visible.push(i); else if (i < 0) missing.push(label);
      });
      state.visible = visible.sort(function (a, b) { return a - b; });
    }
    if (cols.id) { var idAt = indexOfLabel(cols.id); if (idAt >= 0) state.idIndex = idAt; else missing.push(cols.id); }
    st.sub_column = cols.sub ? indexOfLabel(cols.sub) : -1;
    if (cols.sub && st.sub_column < 0) missing.push(cols.sub);
    st.captain_column = cols.captain ? indexOfLabel(cols.captain) : -1;
    if (cols.captain && st.captain_column < 0) missing.push(cols.captain);
    st.floor_column = cols.floor ? indexOfLabel(cols.floor) : -1;
    if (cols.floor && st.floor_column < 0) missing.push(cols.floor);
    if (st.captain_info && st.captain_column >= 0) fillCaptainInfo(true);

    // Work the option switches out again from the loaded settings, then redraw everything that shows them.
    adv = null;
    applyWords();
    renderRules();
    CA.toast(missing.length
      ? 'Settings loaded. These columns are not in this list, so they were skipped: ' + missing.join(', ') + '.'
      : 'Settings loaded.', missing.length ? undefined : 'good');
  }

  // ---- Advanced options: each is its own card with an on/off switch.

  var OPTIONS = ['cap', 'overdraft', 'bonus', 'subs', 'keep', 'keepgoing', 'leftoverpick', 'floor', 'spend', 'stepzero', 'tie', 'tiewheel', 'hidepass', 'pool', 'poolalways', 'flyerdetails', 'capinfo', 'words', 'reject'];
  var SEALED_ONLY = ['tie', 'tiewheel', 'hidepass'];
  var adv = null;          // which options are switched on
  var rulesReady = false;  // the rules form has been filled at least once

  /** Work out which options are on from the saved settings (first visit only). */
  function getAdv() {
    if (adv) return adv;
    var st = state.settings;
    adv = {
      cap: st.max_bid_pct > 0,
      overdraft: st.max_bid_pct > 0 && st.overdraft_max > 0,
      bonus: state.captains.some(function (c) { return c.bonus > 0; }),
      subs: typeof st.sub_column === 'number' && st.sub_column >= 0,
      keep: st.free_fill === 0,
      keepgoing: st.end_on_dry_round === 0,
      leftoverpick: !!st.pick_leftovers,
      floor: typeof st.floor_column === 'number' && st.floor_column >= 0,
      spend: st.hold_back === 0,
      pool: !!st.player_list,
      capinfo: !!st.captain_info,
      words: Object.keys(st.words || {}).some(function (key) { return st.words[key]; }),
      reject: !!st.allow_reject,
      stepzero: !!st.step_zero,
      tie: !!st.tie_pause,
      tiewheel: !!st.tie_pause && !!st.tie_wheel,
      hidepass: st.hide_passes !== 0,   // on unless switched off
      poolalways: !!st.pool_always,
      flyerdetails: !!st.flyer_details
    };
    return adv;
  }

  function bonusOf(c) { return getAdv().bonus ? (c.bonus || 0) : 0; }

  // Overdraft needs a max bid to go over. Substitutes fill empty spots at the end, so they need the free hand-out.
  // The always-open list and flyer details need the list shared. Tie pause and hidden passes only mean something with sealed bids.
  // The tie wheel is a button on the tie pause, so it needs the tie pause. Picking leftovers replaces the free hand-out, so it needs it too.
  function optLocked(key) {
    return (key === 'overdraft' && !getAdv().cap) || (key === 'tiewheel' && !getAdv().tie) || (key === 'subs' && (getAdv().keep || isItems())) || (key === 'capinfo' && isItems()) ||
      (key === 'leftoverpick' && getAdv().keep) ||
      ((key === 'poolalways' || key === 'flyerdetails') && !getAdv().pool) || (SEALED_ONLY.indexOf(key) >= 0 && state.mode !== 'sealed');
  }
  function optOn(key) { return getAdv()[key] && !optLocked(key); }

  function optCard(key) { return $('.opt-card[data-opt="' + key + '"]'); }

  // Switching an option on fills a sensible starting value; switching off keeps nothing active.
  $$('[data-opt-toggle]').forEach(function (box) {
    box.addEventListener('change', function () {
      readSettings();
      var key = box.getAttribute('data-opt-toggle');
      var a = getAdv();
      a[key] = box.checked;
      if (key === 'cap' && !box.checked) a.overdraft = false;
      if (key === 'tie' && !box.checked) a.tiewheel = false;
      if (key === 'words' && !box.checked) { state.settings.words = {}; applyWords(); }
      if (key === 'capinfo' && box.checked) {
        if (!(state.settings.captain_column >= 0)) state.settings.captain_column = guessCaptainColumn();
        state.captains.forEach(function (c) { if (!c.info) c.info = undefined; });
      }
      if (box.checked) {
        var pct = $('[data-setting="max_bid_pct"]');
        var times = $('[data-setting="overdraft_max"]');
        if (key === 'cap' && !(parseInt(pct.value, 10) >= 1)) pct.value = 25;
        if (key === 'overdraft' && !(parseInt(times.value, 10) >= 1)) times.value = 1;
        var floorBid = $('[data-setting="floor_bid"]');
        if (key === 'floor' && !(parseInt(floorBid.value, 10) > (state.settings.min_bid || 1))) floorBid.value = (state.settings.min_bid || 1) * 2;
      }
      renderOptions();
      readSettings();
      rulesNote();
      if (box.checked) {
        var focus = $('.opt-body input, .opt-body select', optCard(key));
        if (focus) focus.focus();
      }
    });
  });

  function renderOptions() {
    var a = getAdv();
    OPTIONS.forEach(function (key) {
      var card = optCard(key);
      var locked = optLocked(key);
      var on = optOn(key);
      var box = $('[data-opt-toggle]', card);
      box.checked = on;
      box.disabled = locked;
      card.classList.toggle('on', on);
      card.classList.toggle('locked', locked);
      $('.opt-body', card).hidden = !on;
    });
    $('#od-needs').hidden = a.cap;
    $('#sub-needs').hidden = !a.keep;
    $('#leftoverpick-needs').hidden = !a.keep;
    $('#poolalways-needs').hidden = a.pool;
    $('#flyerdetails-needs').hidden = a.pool;
    $('#tiewheel-needs').hidden = a.tie;
    SEALED_ONLY.forEach(function (key) { optCard(key).hidden = state.mode !== 'sealed'; });
    captainTable($('#bonus-list'), 'bonus', 'Bonus tokens');
    captainTable($('#od-list'), 'overdraft', 'Tokens they can go over by');
    if (optOn('capinfo')) renderCaptainInfo();
  }

  function renderCaptainInfo() {
    fillCaptainInfo(false);
    var col = state.settings.captain_column;
    var select = CA.clear($('#capinfo-col'));
    state.labels.forEach(function (label, i) {
      if (i !== state.nameIndex) select.appendChild(el('option', { value: i, selected: i === col }, label));
    });
    select.appendChild(el('option', { value: -1, selected: !(col >= 0) }, 'None, I\'ll type it in'));
    $('#capinfo-head').textContent = col >= 0 ? state.labels[col] : 'What to show';
    var body = CA.clear($('#capinfo-list'));
    state.captains.forEach(function (c) {
      var input = el('input.input', { type: 'text', maxlength: 80, value: c.info || '', 'aria-label': 'What to show for ' + (c.name || T('captain')) });
      input.addEventListener('input', function () { c.info = input.value.trim(); optionNotes(); });
      body.appendChild(el('tr',
        el('td', el('span.swatch', { style: c.color ? { '--team': c.color } : null }), c.name || '(no name)'),
        el('td', input)));
    });
  }

  $('#capinfo-col').addEventListener('change', function () {
    state.settings.captain_column = Number(this.value);
    fillCaptainInfo(true);
    renderCaptainInfo();
    optionNotes();
  });

  /** One row per captain with a number box for `field`. */
  function captainTable(body, field, label) {
    CA.clear(body);
    state.captains.forEach(function (c) {
      var input = el('input.input', { type: 'number', inputmode: 'numeric', min: 0, value: c[field] || 0, 'aria-label': label + ' for ' + (c.name || T('captain')) });
      input.addEventListener('input', function () { c[field] = wholeNumber(input.value); rulesNote(); });
      body.appendChild(el('tr',
        el('td', el('span.swatch', { style: c.color ? { '--team': c.color } : null }), c.name || '(no name)'),
        el('td.num', input)));
    });
  }

  /** How many advanced options are switched on, shown as a badge on the Advanced tab. */
  function advancedBadge() {
    var n = OPTIONS.filter(optOn).length;
    var badge = $('#advanced-badge');
    badge.hidden = !n;
    badge.textContent = n ? n + ' on' : '';
  }

  $('#overdraft-penalty').addEventListener('input', function () { readSettings(); rulesNote(); });
  $('#sub-col').addEventListener('change', function () { readSettings(); rulesNote(); });
  $('#floor-col').addEventListener('change', function () { readSettings(); rulesNote(); });
  $('#floor-value').addEventListener('input', function () { readSettings(); rulesNote(); });

  /** An input whose option card is switched off (or whose mode isn't picked) doesn't count. */
  function inactive(input) {
    var only = input.closest('[data-only]');
    var body = input.closest('.opt-body');
    return (only && only.hidden) || (body && body.hidden);
  }

  function readSettings() {
    // Until the rules form has been shown, the saved settings stand as they are.
    if (!rulesReady) return;
    var st = state.settings;
    var a = getAdv();
    $$('[data-setting]').forEach(function (input) {
      var v = parseInt(input.value, 10);
      if (!isNaN(v)) st[input.getAttribute('data-setting')] = v;
      input.classList.toggle('bad', !inactive(input) && !(v >= Number(input.min || 1)));
    });
    var overdraftOn = optOn('overdraft');
    if (!a.cap) st.max_bid_pct = 0;
    if (!overdraftOn) st.overdraft_max = 0;
    st.overdraft_penalty = overdraftOn ? $('#overdraft-penalty').value.trim() : '';
    var subValue = $('#sub-col').value;
    st.sub_column = optOn('subs') && subValue !== '' ? Number(subValue) : -1;
    st.allow_reject = a.reject ? 1 : 0;
    st.player_list = a.pool ? 1 : 0;
    st.captain_info = optOn('capinfo') ? 1 : 0;
    st.free_fill = a.keep ? 0 : 1;
    st.end_on_dry_round = a.keepgoing ? 0 : 1;
    st.pick_leftovers = optOn('leftoverpick') ? 1 : 0;
    var floorOn = optOn('floor');
    var floorCol = $('#floor-col').value;
    st.floor_column = floorOn && floorCol !== '' ? Number(floorCol) : -1;
    st.floor_value = floorOn ? $('#floor-value').value.trim() : '';
    if (!floorOn) st.floor_bid = 0;
    st.hold_back = a.spend ? 0 : 1;
    st.step_zero = a.stepzero ? 1 : 0;
    st.pool_always = optOn('poolalways') ? 1 : 0;
    st.flyer_details = optOn('flyerdetails') ? 1 : 0;
    // Kept as chosen while live bidding is picked, so switching modes back and forth doesn't lose them (they do nothing in live).
    st.tie_pause = a.tie ? 1 : 0;
    st.tie_wheel = a.tie && a.tiewheel ? 1 : 0;
    st.hide_passes = a.hidepass ? 1 : 0;
  }

  /** The column most likely to hold "willing to be a substitute" answers, or -1. */
  function guessSubColumn() {
    for (var i = 0; i < state.labels.length; i++) if (i !== state.nameIndex && /\bsub(stitute)?s?\b|reserve|backup|bench/i.test(state.labels[i])) return i;
    return -1;
  }

  /** The column most likely to hold a rank (what a higher minimum is usually set by), or the first detail column. */
  function guessFloorColumn() {
    var first = -1;
    for (var i = 0; i < state.labels.length; i++) {
      if (i === state.nameIndex) continue;
      if (first < 0) first = i;
      if (/\brank|tier|level|division|league/i.test(state.labels[i])) return i;
    }
    return first;
  }

  function isYes(value) { return /^\s*(y|true\b|1\b|✓|✔)/i.test(value || ''); }

  function renderRules() {
    $$('#mode-cards .mode-card').forEach(function (card) {
      card.setAttribute('aria-pressed', card.getAttribute('data-mode') === state.mode ? 'true' : 'false');
    });
    $$('[data-only]').forEach(function (f) { f.hidden = f.getAttribute('data-only') !== state.mode; });
    $$('[data-setting]').forEach(function (input) {
      var v = state.settings[input.getAttribute('data-setting')];
      if (v !== undefined) input.value = v;
    });
    var sub = state.settings.sub_column;
    if (typeof sub !== 'number' || sub >= state.labels.length || sub === state.nameIndex) sub = -1;
    var select = CA.clear($('#sub-col'));
    if (sub < 0) sub = guessSubColumn();
    state.labels.forEach(function (label, i) {
      if (i === state.nameIndex) return;
      select.appendChild(el('option', { value: i, selected: i === sub }, label));
    });
    $('#overdraft-penalty').value = state.settings.overdraft_penalty || '';
    var floorCol = state.settings.floor_column;
    if (typeof floorCol !== 'number' || floorCol >= state.labels.length || floorCol === state.nameIndex) floorCol = -1;
    if (floorCol < 0) floorCol = guessFloorColumn();
    var floorSelect = CA.clear($('#floor-col'));
    state.labels.forEach(function (label, i) {
      if (i !== state.nameIndex) floorSelect.appendChild(el('option', { value: i, selected: i === floorCol }, label));
    });
    $('#floor-value').value = state.settings.floor_value || '';
    if (!(state.settings.floor_bid > (state.settings.min_bid || 1))) $('[data-setting="floor_bid"]').value = (state.settings.min_bid || 1) * 2;
    var infoCol = state.settings.captain_column;
    if (typeof infoCol !== 'number' || infoCol >= state.labels.length || infoCol === state.nameIndex) state.settings.captain_column = -1;
    getAdv();
    if (!(state.settings.max_bid_pct >= 1)) $('[data-setting="max_bid_pct"]').value = 25;
    if (!(state.settings.overdraft_max >= 1)) $('[data-setting="overdraft_max"]').value = 1;
    rulesReady = true;
    renderOptions();
    readSettings();
    rulesNote();
  }

  function rulesNote() {
    var teams = state.captains.length;
    var size = state.settings.team_size || 0;
    var pool = poolRows().length;
    var slots = teams * size;
    var count = function (n, word) { return CA.num(n) + ' ' + T(word + (n === 1 ? '' : 's')); };
    var start = state.settings.start_tokens || 0;
    var leftFree = state.settings.free_fill !== 0;
    var text;
    if (isItems()) {
      text = count(teams, 'captain') + ' can win up to ' + count(size, 'player') + ' each (' + CA.num(slots) + ' in total), and you have ' + count(pool, 'player') + '. ';
      text += pool > slots ? 'At least ' + count(pool - slots, 'player') + ' won\'t be sold.' : T('There\'s room for every player.');
      text += T(leftFree ? ' Players nobody bids on are given away free at the end. If you don\'t want that, turn on Leave unsold players unsold under Advanced.'
        : ' Players nobody bids on stay unsold.');
    } else {
      text = count(teams, 'team') + ' of ' + count(size, 'player') + ' make ' + count(slots, 'spot') + ', and you have ' + count(pool, 'player') + '. ';
      if (pool > slots) text += count(pool - slots, 'player') + T(' won\'t get a team.');
      else if (pool < slots) text += T('That\'s not enough to fill every team: ') + count(slots - pool, 'spot') + ' will stay empty.';
      else text += T(leftFree ? 'Every player gets a team.' : 'That\'s exactly enough to fill every team.');
      if (!leftFree) text += T(' Players nobody bids on stay undrafted.');
      text += T(' Captains can spend about ') + count(size ? Math.floor(start / size) : 0, 'token') + T(' per player.');
    }
    var bonuses = state.captains.filter(function (c) { return bonusOf(c) > 0; });
    if (bonuses.length) {
      text += ' With bonus tokens, ' + bonuses.map(function (c) { return c.name + ' starts with ' + CA.num(start + bonusOf(c)); }).join(', ') + '.';
    }
    $('#rules-note').textContent = text;
    optionNotes();
  }

  /** The short live line under each switched-on option. */
  function optionNotes() {
    var st = state.settings;
    var start = st.start_tokens || 0;
    var pct = st.max_bid_pct || 0;
    var capText = '';
    if (pct > 0) {
      var capFor = function (c) { return Math.max(st.min_bid || 1, Math.floor((start + bonusOf(c)) * pct / 100)); };
      capText = 'Highest bid allowed: ' + state.captains.filter(function (c) { return c.name; })
        .map(function (c) { return c.name + ' ' + CA.num(capFor(c)); }).join(', ') + '.';
    }
    $('#cap-note').textContent = capText;

    var od = [];
    if (st.overdraft_max > 0) {
      if (!state.captains.some(function (c) { return c.overdraft > 0; })) od.push(T('Enter a number for at least one captain, or nobody can go over the max bid.'));
      if (!st.overdraft_penalty) od.push('You haven\'t written a penalty yet.');
    }
    $('#od-note').textContent = od.join(' ');
    $('#spend-note').textContent = T('A captain who runs out of tokens can\'t bid any more, even if their team isn\'t full.' +
      (st.free_fill !== 0 ? ' They can still get free players at the end.' : ''));

    var sub = st.sub_column;
    var pool = poolRows();
    $('#sub-note').textContent = typeof sub === 'number' && sub >= 0
      ? pool.filter(function (r) { return isYes(r[sub]); }).length + ' of ' + pool.length + T(' players said yes.')
      : '';
    var blank = state.captains.filter(function (c) { return c.name && !c.info; }).map(function (c) { return c.name; });
    $('#capinfo-note').textContent = blank.length ? 'Nothing to show yet for ' + blank.join(', ') + '. You can type it in.' : '';
    var floorText = '';
    if (st.floor_column >= 0) {
      if (!st.floor_value) floorText = 'Type the value to look for, for example a rank.';
      else if (!(st.floor_bid > (st.min_bid || 1))) floorText = 'The lowest bid here must be higher than the normal minimum bid (' + CA.num(st.min_bid || 1) + ').';
      else {
        var word = new RegExp('(^|[^\\p{L}\\p{N}])' + st.floor_value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '($|[^\\p{L}\\p{N}])', 'iu');
        var hits = poolRows().filter(function (r) { return word.test(r[st.floor_column] || ''); }).length;
        floorText = hits + ' of ' + poolRows().length + T(' players match.');
      }
    }
    $('#floor-note').textContent = floorText;
    advancedBadge();
  }

  // ------------------------------------------------------------ save + step 5: links

  function payload() {
    readCaptains();
    readSettings();
    if (optOn('capinfo')) fillCaptainInfo(false);
    return {
      title: state.title,
      mode: state.mode,
      settings: state.settings,
      columns: { labels: state.labels, name_index: state.nameIndex, visible: state.visible, id_index: state.idIndex },
      players: poolRows().map(function (r) { return { cells: r }; }),
      captains: state.captains.map(function (c) {
        return { id: c.id, name: c.name, team: c.team, bonus: bonusOf(c), overdraft: state.settings.overdraft_max > 0 ? (c.overdraft || 0) : 0, info: c.info || '' };
      })
    };
  }

  function save() {
    // Saving takes captains off the list, so keep their rows in case the organiser picks another column.
    state.captains.forEach(function (c) { var row = c.name && captainRow(c.name); if (row) state.captainRows[c.name.toLowerCase()] = row; });
    return CA.api('save_setup', { id: params.id, key: params.key, body: payload() }).then(function (data) {
      state.saved = data.setup;
      state.settings = data.setup.settings || state.settings;
      state.rows = (data.setup.players || []).map(function (p) { return pad(p.cells || []); });
      state.captains = data.setup.captains.map(captainFromServer);
      renderQuickLinks();
      return data.setup;
    });
  }

  function linkRow(who, url, color, organiser, ready) {
    var tag = ready === undefined ? null : (ready ? el('span.pill.pill-good.tiny', 'Ready') : el('span.pill.tiny', 'Not ready'));
    var row = el('div.link-row',
      el('div.who', color ? el('span.swatch', { style: { '--team': color } }) : null, el('span', who), tag),
      el('div.url', { title: url }, url),
      el('button.btn.btn-sm', { type: 'button', onclick: function () { CA.copy(url, who + "'s link"); } }, CA.svg(CA.icons.copy, 16), ' Copy'));
    if (organiser) row.classList.add('organiser');
    return row;
  }

  function renderLinks() {
    fillLinks($('#link-list'));
    renderReady();
    watchReady();
    loadOrgPick();
  }

  // ------------------------------------------------------------ the organiser's player list (Links step)
  // The same list captains star from on their links, with the same search, sorting and filters, but no stars.
  // Sorting and filters are remembered under the same key as the organiser's list in the room.

  var orgPool = null;

  function loadOrgPick() {
    var list = $('#orgpick-list');
    $('#orgpick-sub').textContent = T(state.settings.player_list
      ? 'Every player you added. Captains see this same list on their links to star who they want, without the contact columns (the game ID column is the exception). Tap a player for their details.'
      : 'Every player you added. Only you can see this list, because Player list for captains is off. Tap a player for their details.');
    if (!orgPool) { CA.clear(list); list.appendChild(el('p.empty', T('Loading players...'))); }
    CA.Pool.load(params.id, params.key).then(function (pool) {
      orgPool = pool;
      renderOrgPick();
    }).catch(function () {
      orgPool = null;
      CA.clear(list);
      list.appendChild(el('p.empty', T('The player list could not be loaded. Reload the page to try again.')));
    });
  }

  function renderOrgPick() {
    var pool = orgPool;
    if (!pool) return;
    var list = $('#orgpick-list');
    orgTools.update(pool);
    var opened = CA.Pool.openNames(list);
    CA.clear(list);
    var caps = CA.Pool.captainsById(pool);
    var found = CA.Pool.filter(pool, $('#orgpick-search').value, 'all');
    var shown = orgTools.apply(found);
    shown.forEach(function (p) { list.appendChild(CA.Pool.card(pool, p, { captains: caps, open: !!opened[p.name] })); });
    $('#orgpick-shown').textContent = shown.length < pool.players.length ? 'Showing ' + shown.length + ' of ' + pool.players.length : '';
    if (!shown.length) {
      list.appendChild(el('p.empty', !pool.players.length ? T('No players yet. Add them on the Players step.')
        : found.length ? T('No players match your filters.')
        : T('No players match that search.')));
    }
  }

  var orgTools = CA.Pool.tools({
    sort: $('#orgpick-sort'), dir: $('#orgpick-dir'), filtersBtn: $('#orgpick-filters-btn'), reset: $('#orgpick-reset'), box: $('#orgpick-filters'),
    prefix: 'orgpick',
    storageKey: function () { return 'ca-pick-' + params.id + '-org'; },
    onChange: renderOrgPick
  });
  $('#orgpick-search').addEventListener('input', renderOrgPick);

  // ------------------------------------------------------------ ready-up (captains press Ready in their room)

  var readyTimer = null;
  var readyKey = '';

  function readyCounts() {
    var caps = (state.saved && state.saved.captains) || [];
    return { ready: caps.filter(function (c) { return c.ready; }).length, total: caps.length };
  }

  function renderReady() {
    var box = $('#ready-summary');
    var button = $('#start-btn');
    var n = readyCounts();
    var allReady = n.total > 0 && n.ready === n.total;
    // Starting needs every captain ready (the server checks this too).
    button.disabled = !allReady;
    button.textContent = allReady ? 'Start the auction'
      : 'Waiting for ' + (n.total - n.ready) + T(n.total - n.ready === 1 ? ' captain' : ' captains') + ' to be ready';
    if (!n.total) { box.hidden = true; return; }
    box.hidden = false;
    box.className = 'notice small' + (allReady ? ' notice-good' : '');
    box.textContent = allReady
      ? 'All ' + n.total + T(' captains are ready. You can start.')
      : n.ready + ' of ' + n.total + T(' captains ready. Waiting for: ') + waitingNames().join(', ') + T('. Captains press Ready on their own link. You can start once everyone is ready.');
  }

  function waitingNames() {
    return ((state.saved && state.saved.captains) || []).filter(function (c) { return !c.ready; }).map(function (c) { return c.name; });
  }

  // While the links step is open, check every few seconds who has pressed Ready.
  function watchReady() {
    clearTimeout(readyTimer);
    if (state.step !== 4) return;
    readyTimer = setTimeout(function () {
      if (state.step !== 4 || document.hidden) { watchReady(); return; }
      CA.api('setup', { id: params.id, key: params.key }).then(function (data) {
        if (data.setup.status !== 'setup') { location.replace(CA.link('room.php', params.id, params.key)); return; }
        var key = data.setup.captains.map(function (c) { return c.id + ':' + (c.ready ? 1 : 0); }).join(',');
        if (state.saved && key !== readyKey) {
          readyKey = key;
          var byId = {};
          data.setup.captains.forEach(function (c) { byId[c.id] = c.ready; });
          state.saved.captains.forEach(function (c) { if (byId[c.id] !== undefined) c.ready = byId[c.id]; });
          fillLinks($('#link-list'));
          renderReady();
        }
      }).catch(function () {}).then(watchReady);
    }, 4000);
  }

  // Show/hide captain links from the page header, on any step, once captains are saved.
  var quickBtn = $('#quick-links-btn');
  quickBtn.addEventListener('click', function () {
    var card = $('#quick-links');
    card.hidden = !card.hidden;
    renderQuickLinks();
  });

  function renderQuickLinks() {
    var card = $('#quick-links');
    var has = !!(state.saved && state.saved.captains && state.saved.captains.length);
    quickBtn.hidden = !has;
    if (!has) card.hidden = true;
    quickBtn.textContent = T(card.hidden ? 'Show captain links' : 'Hide captain links');
    quickBtn.setAttribute('aria-expanded', card.hidden ? 'false' : 'true');
    if (!card.hidden) fillLinks($('#quick-link-list'));
  }

  function fillLinks(list) {
    var setup = state.saved;
    CA.clear(list);
    if (!setup) return;
    var all = [];
    var orgUrl = CA.link('room.php', params.id, params.key);
    list.appendChild(linkRow('You (organiser)', orgUrl, null, true));
    setup.captains.forEach(function (c) {
      var url = CA.link('room.php', params.id, c.key);
      all.push(c.name + ' (' + c.team + '): ' + url);
      list.appendChild(linkRow(c.name, url, c.color, false, !!c.ready));
    });
    list.appendChild(el('div.row',
      el('button.btn.btn-sm', { type: 'button', onclick: function () { CA.copy(all.join('\n'), T('All captain links')); } }, CA.svg(CA.icons.copy, 16), T(' Copy all captain links'))));
    // Player list shared: a read-only flyer link that is safe to post publicly.
    if (setup.flyer) {
      var flyerUrl = CA.link('flyer.php', params.id, setup.flyer);
      list.appendChild(el('div.flyer-share',
        el('div.flyer-share-head', CA.svg(CA.icons.list, 16), el('b', T('Player list flyer')),
          el('span.muted.small', T(state.settings.flyer_details
            ? 'A public page to look at only. It shows the player details captains see (not contact columns, apart from the game ID). Post it anywhere, like your Discord.'
            : 'A public page to look at only. It shows each player\'s name and game ID, and who drafted them. Post it anywhere, like your Discord.'))),
        el('div.flyer-share-row',
          el('div.url', { title: flyerUrl }, flyerUrl),
          el('a.btn.btn-sm', { href: flyerUrl, target: '_blank', rel: 'noopener' }, 'Open'),
          el('button.btn.btn-sm', { type: 'button', onclick: function () { CA.copy(flyerUrl, 'Flyer link'); } }, CA.svg(CA.icons.copy, 16), ' Copy'))));
    }
  }

  $('#start-btn').addEventListener('click', function () {
    var button = this;
    var n = readyCounts();
    if (!n.total || n.ready < n.total) {
      CA.toast('Waiting for: ' + waitingNames().join(', ') + T('. You can start once every captain is ready.'), 'bad');
      return;
    }
    CA.busy(button, CA.api('start', { id: params.id, key: params.key, body: {} }).then(function () {
      location.href = CA.link('room.php', params.id, params.key);
    })).catch(function (error) { CA.toast(error.message, 'bad'); });
  });
})();
