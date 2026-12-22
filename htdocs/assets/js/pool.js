/* Player list: shared by the room drawer and the flyer page. Renders only what api.php 'pool' returns
   (the name, the columns captains may see and each player's standing). Waiting players arrive sorted by
   name, so nothing here can give away the queue order. */
(function () {
  'use strict';
  var el = CA.el;

  var STATUS = {
    up:        { label: 'On the block', cls: 'up' },
    waiting:   { label: 'Available',    cls: 'waiting' },
    subs:      { label: 'Sub pool',     cls: 'subs' },
    sold:      { label: 'Drafted',      cls: 'sold' },
    free:      { label: 'Drafted',      cls: 'sold' },
    undrafted: { label: 'Undrafted',    cls: 'undrafted' }
  };
  // Display order: who is up, then who can still be bought, then the rest.
  var RANK = { up: 0, waiting: 1, subs: 2, sold: 3, free: 3, undrafted: 4 };

  var Pool = {};

  // Filter buttons, with "(12)" added after the label.
  var FILTER = { all: 'All', available: 'Available', drafted: 'Drafted', starred: '★ Starred' };
  Pool.filterText = function (filter, count) { return CA.T(FILTER[filter]) + ' (' + count + ')'; };

  Pool.load = function (id, key) {
    return CA.api('pool', { id: id, key: key }).then(function (data) { return data.pool; });
  };

  Pool.flyerUrl = function (id, flyer) {
    return flyer ? CA.link('flyer.php', id, flyer) : '';
  };

  Pool.isAvailable = function (p) { return p.status === 'up' || p.status === 'waiting' || p.status === 'subs'; };
  Pool.isDrafted = function (p) { return p.status === 'sold' || p.status === 'free'; };

  Pool.counts = function (pool) {
    var c = { total: pool.players.length, available: 0, drafted: 0 };
    pool.players.forEach(function (p) {
      if (Pool.isAvailable(p)) c.available++;
      else if (Pool.isDrafted(p)) c.drafted++;
    });
    return c;
  };

  /** Players matching a search text and a filter ('all' | 'available' | 'drafted' | 'starred'), in display order. */
  Pool.filter = function (pool, text, filter, starred) {
    var q = String(text || '').trim().toLowerCase();
    return pool.players.filter(function (p) {
      if (filter === 'available' && !Pool.isAvailable(p)) return false;
      if (filter === 'drafted' && !Pool.isDrafted(p)) return false;
      if (filter === 'starred' && !(starred && starred[p.name])) return false;
      if (!q) return true;
      if (p.name.toLowerCase().indexOf(q) >= 0) return true;
      return p.fields.some(function (f) { return String(f[1]).toLowerCase().indexOf(q) >= 0; });
    }).sort(function (a, b) {
      return (RANK[a.status] - RANK[b.status]) || a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
    });
  };

  // ---- sorting and filtering by any column the viewer was sent (nothing here knows what the columns are)

  var MAX_CHOICES = 8;       // up to this many different values: tap to choose. More: type to match.
  var MAX_SUGGESTIONS = 60;

  function compare(a, b) { return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }); }

  function fieldValue(p, label) {
    for (var i = 0; i < p.fields.length; i++) if (p.fields[i][0] === label) return String(p.fields[i][1]).trim();
    return '';
  }

  function distinct(values) {
    var seen = Object.create(null);
    return values.filter(function (v) {
      var k = v.toLowerCase();
      if (!v || seen[k]) return false;
      seen[k] = true;
      return true;
    }).sort(compare);
  }

  /**
   * The columns in this list: { label, choices, suggestions }. choices = the few values to tap, or null when
   * there are too many; suggestions = values (or the parts of "a, b, c" lists) offered while typing.
   */
  Pool.columns = function (pool) {
    var labels = [], byLabel = Object.create(null);
    pool.players.forEach(function (p) {
      p.fields.forEach(function (f) {
        if (!byLabel[f[0]]) { byLabel[f[0]] = []; labels.push(f[0]); }
        byLabel[f[0]].push(String(f[1]).trim());
      });
    });
    return labels.map(function (label) {
      var all = byLabel[label];
      var values = distinct(all);
      var few = values.length <= MAX_CHOICES && (values.length < all.length || values.length === 1);
      var parts = few ? [] : distinct([].concat.apply([], all.map(function (v) {
        return v.split(/[,;\n]/).map(function (s) { return s.trim(); });
      })));
      return { label: label, choices: few ? values : null, suggestions: parts.length <= MAX_SUGGESTIONS ? parts : [] };
    });
  };

  /** Keeps players matching every filter: { label: ['Yes', 'Maybe'] } = any of these, { label: 'a, b' } = contains a or b. */
  Pool.match = function (players, filters) {
    var labels = Object.keys(filters);
    return players.filter(function (p) {
      return labels.every(function (label) {
        var want = filters[label], value = fieldValue(p, label).toLowerCase();
        if (Array.isArray(want)) return !want.length || want.some(function (w) { return w.toLowerCase() === value; });
        var words = want.toLowerCase().split(',').map(function (w) { return w.trim(); }).filter(Boolean);
        return !words.length || words.some(function (w) { return value.indexOf(w) >= 0; });
      });
    });
  };

  /** Sorted by a column ('' = name). Players with nothing in that column always come last. */
  Pool.sort = function (players, label, desc) {
    var dir = desc ? -1 : 1;
    return players.slice().sort(function (a, b) {
      if (!label) return dir * compare(a.name, b.name);
      var x = fieldValue(a, label), y = fieldValue(b, label);
      if (!x !== !y) return x ? -1 : 1;
      return dir * compare(x, y) || compare(a.name, b.name);
    });
  };

  /**
   * Sort by / A to Z / Filters / Reset controls over any column the viewer was sent (captains' pick list, flyer).
   * o = { sort, dir, filtersBtn, reset, box: the elements; prefix: id prefix for labels; storageKey(): where this
   * viewer's choices are remembered in their browser; onChange(): redraw the list }.
   * Returns { update(pool): refresh the controls, apply(players): sort and filter a list }.
   */
  Pool.tools = function (o) {
    var view = { sort: '', desc: false, filters: {} };
    var loaded = false;
    var columnsKey = null;  // the controls are only rebuilt when the columns change, so a refresh never closes them

    function load(columns) {
      var saved = null;
      if (!loaded) {
        try { saved = JSON.parse(localStorage.getItem(o.storageKey())); } catch (e) { /* nothing saved */ }
        loaded = true;
      }
      saved = saved || view;
      var filters = {}, sort = '';
      columns.forEach(function (c) {
        if (saved.sort === c.label) sort = c.label;
        var want = (saved.filters || {})[c.label];
        if (c.choices && Array.isArray(want)) {
          want = want.filter(function (v) { return c.choices.indexOf(v) >= 0; });
          if (want.length) filters[c.label] = want;
        } else if (!c.choices && typeof want === 'string' && want.trim()) filters[c.label] = want;
      });
      view = { sort: sort, desc: !!saved.desc, filters: filters };
    }

    function changed() {
      try { localStorage.setItem(o.storageKey(), JSON.stringify(view)); } catch (e) { /* not remembered, still works now */ }
      o.onChange();
    }

    function setFilter(label, want) {
      if (want.length) view.filters[label] = want; else delete view.filters[label];
      changed();
    }

    function build(columns) {
      var box = CA.clear(o.box), p = o.prefix;
      columns.forEach(function (c, i) {
        var name = el('span.pick-filter-name', { id: p + '-f' + i, title: c.label }, c.label);
        if (c.choices) {
          box.appendChild(el('div.pick-filter', { role: 'group', 'aria-labelledby': p + '-f' + i }, name,
            el('div.pick-choices', c.choices.map(function (value) {
              var on = (view.filters[c.label] || []).indexOf(value) >= 0;
              var chip = el('button.pick-choice', { type: 'button', 'aria-pressed': on ? 'true' : 'false', title: value }, value);
              chip.addEventListener('click', function () {
                var want = (view.filters[c.label] || []).slice();
                var at = want.indexOf(value);
                if (at >= 0) want.splice(at, 1); else want.push(value);
                chip.setAttribute('aria-pressed', at >= 0 ? 'false' : 'true');
                setFilter(c.label, want);
              });
              return chip;
            }))));
          return;
        }
        var input = el('input.input', { type: 'text', autocomplete: 'off', placeholder: 'Contains... (commas for either)', 'aria-labelledby': p + '-f' + i });
        input.value = view.filters[c.label] || '';
        input.addEventListener('input', function () { setFilter(c.label, input.value.trim() ? input.value : ''); });
        var row = el('div.pick-filter', name, input);
        if (c.suggestions.length) {
          input.setAttribute('list', p + '-l' + i);
          row.appendChild(el('datalist', { id: p + '-l' + i }, c.suggestions.map(function (s) { return el('option', { value: s }); })));
        }
        box.appendChild(row);
      });
    }

    function update(pool) {
      var columns = Pool.columns(pool);
      var key = JSON.stringify(columns);
      if (key !== columnsKey) {
        columnsKey = key;
        load(columns);
        var select = CA.clear(o.sort);
        select.appendChild(el('option', { value: '' }, 'Name'));
        columns.forEach(function (c) { select.appendChild(el('option', { value: c.label }, c.label)); });
        select.value = view.sort;
        build(columns);
      }
      o.dir.textContent = view.desc ? 'Z to A ↓' : 'A to Z ↑';
      o.dir.title = 'Tap to reverse the order. Numbers go ' + (view.desc ? 'high to low.' : 'low to high.');
      var active = Object.keys(view.filters).length;
      o.filtersBtn.hidden = !columns.length;
      o.filtersBtn.textContent = 'Filters' + (active ? ' (' + active + ')' : '');
      o.filtersBtn.classList.toggle('on', active > 0);
      o.reset.hidden = !active && !view.sort && !view.desc;
    }

    o.sort.addEventListener('change', function () { view.sort = this.value; changed(); });
    o.dir.addEventListener('click', function () { view.desc = !view.desc; changed(); });
    o.filtersBtn.addEventListener('click', function () {
      o.box.hidden = !o.box.hidden;
      this.setAttribute('aria-expanded', o.box.hidden ? 'false' : 'true');
    });
    o.reset.addEventListener('click', function () {
      view = { sort: '', desc: false, filters: {} };
      columnsKey = null;
      changed();
      o.sort.focus();
    });

    return {
      update: update,
      apply: function (players) { return Pool.sort(Pool.match(players, view.filters), view.sort, view.desc); }
    };
  };

  function captainsById(pool) {
    var map = {};
    pool.captains.forEach(function (c) { map[c.id] = c; });
    return map;
  }

  // How many details a closed card shows. The rest open with a tap, so 70+ players stay scannable.
  var PEEK = 2;

  /**
   * One player card: a <details> that shows the name, status and the first two non-empty details
   * (in the organiser's column order), and opens to a label/value sheet of everything.
   * opts.myCaptain = the viewer's captain id (marks their own picks). opts.open = start opened.
   */
  Pool.card = function (pool, p, opts) {
    opts = opts || {};
    var caps = opts.captains || captainsById(pool);
    var st = STATUS[p.status] || STATUS.waiting;
    var team = p.captain !== null && p.captain !== undefined ? caps[p.captain] : null;
    var mine = !!team && opts.myCaptain !== undefined && opts.myCaptain === team.id;
    var fields = p.fields.filter(function (f) { return String(f[1]).trim() !== ''; });
    var peek = fields.slice(0, PEEK);
    var more = fields.length - peek.length;

    var card = el('details.pcard.pcard-' + st.cls, { style: team ? { '--team': team.color } : null });
    if (mine) card.classList.add('pcard-mine');
    if (opts.open) card.open = true;

    // Star (captain's pick list, before the start and while it is kept on the page): their private shortlist, saved on the server. Clicking it must not open the card.
    var star = null;
    if (opts.onStar) {
      var on = !!opts.starred;
      star = el('button.pcard-star', {
        type: 'button', 'aria-pressed': on ? 'true' : 'false',
        'aria-label': (on ? 'Unstar ' : 'Star ') + p.name, title: on ? 'Starred: tap to remove' : CA.T('Star to keep an eye on this player')
      }, on ? '★' : '☆');
      star.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        opts.onStar(p.name);
      });
      if (on) card.classList.add('pcard-starred');
    } else if (opts.starMark) {
      // Live drawer: a fixed gold star showing this is one of the captain's picks (not a button).
      star = el('span.pcard-star.pcard-star-mark', { 'aria-label': 'Starred', title: CA.T('One of your starred players') }, '★');
      card.classList.add('pcard-starred');
    }

    var summary = el('summary.pcard-sum',
      el('div.pcard-head', star, el('h3.pcard-name', { title: p.name }, p.name)),
      peek.length ? el('div.pcard-peek', peek.map(function (f) {
        return el('span.pcard-peek-item', { title: f[0] + ': ' + f[1] }, el('i', f[0]), ' ', String(f[1]));
      })) : null,
      el('div.pcard-foot',
        more > 0 ? el('span.pcard-more', el('span.pcard-more-closed', '+' + more + ' more'), el('span.pcard-more-open', 'Less')) : null,
        team ? teamChip(team, p, mine) : el('span.pchip.pchip-' + st.cls, CA.T(st.label))));
    card.appendChild(summary);

    if (fields.length) {
      card.appendChild(el('dl.pcard-sheet', fields.map(function (f) {
        return el('div.pcard-row', el('dt', f[0]), el('dd', String(f[1])));
      })));
    }
    // Nothing more to show: the card stays closed and isn't a button.
    if (!more) {
      card.classList.add('pcard-flat');
      summary.setAttribute('tabindex', '-1');
      summary.addEventListener('click', function (e) { e.preventDefault(); });
    }
    return card;
  };

  /** A drafted player's badge: their team and price, in the team colour, in place of the status badge, so the tile stays the same height. */
  function teamChip(team, p, mine) {
    var price = p.status === 'free' ? 'free pick' : CA.num(p.price) + ' tokens';
    var name = mine ? CA.T('Your team') : team.team;
    return el('span.pchip.pchip-team' + (mine ? '.pchip-mine' : ''), { title: team.team + ' · ' + price, style: { '--team': team.color } },
      el('span.swatch'), el('span.pchip-team-name', name), el('span.pchip-price', '· ' + price));
  }

  /** Names of the cards opened in a list, so a refresh doesn't snap them shut. */
  Pool.openNames = function (list) {
    var names = {};
    Array.prototype.forEach.call(list.querySelectorAll('details.pcard[open] .pcard-name'), function (n) { names[n.textContent] = true; });
    return names;
  };

  Pool.captainsById = captainsById;
  CA.Pool = Pool;
})();
