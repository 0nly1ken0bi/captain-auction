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

    // Star (captain's pick list before the start): their private shortlist, saved on the server. Clicking it must not open the card.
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
      el('div.pcard-head', star, el('h3.pcard-name', p.name), el('span.pchip.pchip-' + st.cls, CA.T(st.label))),
      peek.length ? el('div.pcard-peek', peek.map(function (f) {
        return el('span.pcard-peek-item', { title: f[0] + ': ' + f[1] }, el('i', f[0]), ' ', String(f[1]));
      })) : null,
      team ? teamLine(team, p, mine) : null,
      more > 0 ? el('span.pcard-more', el('span.pcard-more-closed', '+' + more + ' more'), el('span.pcard-more-open', 'Less')) : null);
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

  function teamLine(team, p, mine) {
    return el('div.pcard-team',
      el('span.swatch', { style: { '--team': team.color } }),
      el('span.pcard-team-name', team.team),
      mine ? el('span.pchip.pchip-mine', CA.T('Your team')) : null,
      el('span.pcard-price', p.status === 'free' ? 'free pick' : CA.num(p.price) + ' tokens'));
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
