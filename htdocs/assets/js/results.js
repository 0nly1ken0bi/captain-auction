(function () {
  'use strict';
  var el = CA.el, $ = CA.$;
  var params = CA.linkParams();

  function fail(message) {
    var box = $('#load-error');
    box.textContent = message;
    box.hidden = false;
  }
  if (!params.id || !params.key) {
    fail('This page needs your private auction link.');
    return;
  }

  var STATUS = { sold: 'Sold', free: 'Free pick', undrafted: 'Not drafted', queued: 'Waiting', unsold: 'Unsold', onblock: 'Up for bidding', setaside: 'Sub, waiting for the end', leftover: 'Waiting to be picked' };

  var EVENT = {
    start: 'Auction started', lot: 'Up for bidding', bid: 'Bid', sealed: 'Sealed bid placed', pass: 'Passed',
    reveal: 'Sealed bid revealed', sold: 'Sold', unsold: 'No sale', skip: 'Skipped', pause: 'Paused',
    resume: 'Resumed', undo: 'Sale undone', free: 'Free pick', undrafted: 'Not drafted', round: 'New round', finish: 'Finished',
    reject: 'Bid rejected by organiser', overdraft: 'Overdraft used', setaside: 'Subs set aside',
    decided: 'Made their choice', tie: 'Tie for the top bid (paused)', wheel: 'Tie settled by the wheel',
    picking: 'Captains pick the leftovers', pick: 'Picked from the leftovers'
  };

  CA.api('history', { id: params.id, key: params.key }).then(function (data) {
    render(data.history);
  }).catch(function (error) { fail(error.message); });

  function render(h) {
    CA.setWords(h.auction.settings);
    var T = CA.T;
    var captains = {};
    h.captains.forEach(function (c) { captains[c.id] = c; });
    var players = {};
    h.players.forEach(function (p) { players[p.id] = p; });
    var st = h.auction.settings;
    var slug = CA.slug(h.auction.title);
    function captainStart(c) { return c.start || st.start_tokens; }
    function teamPenalty(c) {
      return c && c.overdrafts_used && st.overdraft_penalty ? st.overdraft_penalty + (c.overdrafts_used > 1 ? ' (x' + c.overdrafts_used + ')' : '') : '';
    }

    document.title = h.auction.title + ' · Results · Captain Auction';
    $('#results').hidden = false;
    $('#res-title').textContent = h.auction.title;
    $('#res-status').textContent = h.auction.status === 'finished' ? 'Final results' : 'Results so far (auction still running)';
    var drafted = h.players.filter(function (p) { return p.status === 'sold' || p.status === 'free'; });
    var spent = drafted.reduce(function (sum, p) { return sum + (p.price || 0); }, 0);
    $('#res-sub').textContent = (h.auction.finished_at ? 'Finished ' + CA.dateTime(h.auction.finished_at) + ' · ' : '') +
      (h.auction.mode === 'sealed' ? 'Sealed bids' : 'Live bidding') + ' · ' + drafted.length + ' of ' + h.players.length + T(' players drafted') + ' · ' + CA.num(spent) + ' tokens spent';
    $('#back-room').href = CA.link('room.php', params.id, params.key);
    $('#retention').textContent = h.auction.status === 'finished' ? CA.retentionText(h.auction.delete_at) : 'Auctions are deleted automatically 90 days after they finish.';
    if (h.me && h.me.role === 'organiser') {
      var del = $('#delete-btn');
      $('#delete-card').hidden = false;
      del.onclick = function () { CA.deleteAuction(params.id, params.key, h.auction.title, del); };
    }

    // Teams
    var teams = CA.clear($('#res-teams'));
    // On a captain's own link their team comes first.
    var myId = h.me && h.me.role === 'captain' ? h.me.captain_id : null;
    var ordered = myId === null ? h.captains : h.captains.filter(function (c) { return c.id === myId; }).concat(h.captains.filter(function (c) { return c.id !== myId; }));
    ordered.forEach(function (c) {
      var roster = drafted.filter(function (p) { return p.captain === c.id; }).sort(function (a, b) { return (a.acquired || 0) - (b.acquired || 0); });
      var list = el('ul.roster', roster.map(function (p) {
        return el('li', el('span', p.name), el('span.price', p.status === 'free' ? 'free' : CA.num(p.price) + (p.overdraft ? ' (OD)' : '')));
      }));
      if (!roster.length) list.appendChild(el('li.slot', el('span', T('No players'))));
      var notes = [];
      if (c.bonus) notes.push('+' + CA.num(c.bonus) + ' bonus tokens');
      if (c.overdrafts_used) notes.push(c.overdrafts_used + ' overdraft' + (c.overdrafts_used === 1 ? '' : 's') + ' used (' + CA.num(c.overdraft_used) + ' tokens over the cap)');
      teams.appendChild(el('div.team', { style: { '--team': c.color } },
        el('div.team-head',
          el('div.grow', el('div.team-name', c.team), el('div.team-captain', c.name),
            c.info ? el('div.team-info', h.auction.captain_label ? h.auction.captain_label + ' ' : '', el('b', c.info)) : null),
          el('div.team-tokens', CA.num(captainStart(c) - c.tokens), el('small', 'SPENT · ' + CA.num(c.tokens) + ' LEFT'))),
        notes.length ? el('div.tiny.muted.team-note', notes.join(' · ')) : null,
        c.overdrafts_used && st.overdraft_penalty ? el('div.small.team-penalty', 'Penalty' + (c.overdrafts_used > 1 ? ' ×' + c.overdrafts_used : '') + ': ' + st.overdraft_penalty) : null,
        list));
    });

    // Transactions
    var tx = drafted.slice().sort(function (a, b) { return (a.acquired || 0) - (b.acquired || 0); });
    $('#tx-count').textContent = tx.length + T(' players');
    var txTable = CA.clear($('#tx-table'));
    txTable.appendChild(el('thead', el('tr', el('th.num', '#'), el('th', T('Player')), el('th', T('Team')), el('th', T('Captain')), el('th.num', 'Price'), el('th.num', 'Round'), el('th', 'Time'))));
    txTable.appendChild(el('tbody', tx.map(function (p, i) {
      var c = captains[p.captain] || {};
      return el('tr', el('td.num', i + 1), el('td', p.name), el('td', c.team || ''), el('td', c.name || ''),
        el('td.num', p.status === 'free' ? 'free' : CA.num(p.price)), el('td.num', p.round || ''), el('td', p.acquired ? CA.timeOfDay(p.acquired) : ''));
    })));
    if (!tx.length) txTable.appendChild(el('tbody', el('tr', el('td.muted', { colspan: 7 }, 'No sales yet.'))));

    var undrafted = h.players.filter(function (p) { return p.status === 'undrafted'; });
    $('#undrafted-card').hidden = !undrafted.length;
    $('#undrafted-list').textContent = undrafted.map(function (p) { return p.name; }).join(', ');

    // Bid log
    var events = h.events.filter(function (e) { return e.type !== 'lot'; });
    $('#log-count').textContent = events.length + ' entries';
    var logTable = CA.clear($('#log-table'));
    logTable.appendChild(el('thead', el('tr', el('th', 'Time'), el('th', 'Event'), el('th', T('Player')), el('th', T('Team')), el('th.num', 'Tokens'), el('th', 'Note'))));
    logTable.appendChild(el('tbody', events.slice().reverse().map(function (e) {
      var c = captains[e.captain] || {};
      var p = players[e.player] || {};
      return el('tr', { style: c.color ? { '--team': c.color } : null },
        el('td', CA.timeOfDay(e.at)), el('td', T(EVENT[e.type] || e.type)), el('td', p.name || ''), el('td', c.team || ''),
        el('td.num', e.amount === null || e.amount === undefined ? '' : CA.num(e.amount)), el('td', e.note || ''));
    })));

    // Downloads
    setButton('#dl-players', T('Players and teams (CSV)'), function () {
      var labels = h.columns.labels.map(function (l, i) { return { label: l, index: i }; })
        .filter(function (x) { return x.label && x.index !== h.columns.name_index; });
      // The captain's rank (or whatever the organiser chose to show), only when that option is on.
      var info = st.captain_info ? [T('Captain') + ': ' + (h.auction.captain_label || 'details')] : [];
      var rows = [[T('Player'), 'Status', T('Team'), T('Captain'), 'Price', 'Overdraft', 'Round', 'Acquired', T('Team penalty')].concat(info, labels.map(function (x) { return x.label; }))];
      h.players.slice().sort(function (a, b) {
        var ta = captains[a.captain] ? captains[a.captain].team : '~';
        var tb = captains[b.captain] ? captains[b.captain].team : '~';
        return ta === tb ? (a.acquired || 0) - (b.acquired || 0) : (ta < tb ? -1 : 1);
      }).forEach(function (p) {
        var c = captains[p.captain] || {};
        rows.push([p.name, T(STATUS[p.status] || p.status), c.team || '', c.name || '', p.price === null ? '' : p.price, p.overdraft || '', p.round || '', p.acquired ? new Date(p.acquired).toISOString() : '', teamPenalty(captains[p.captain])]
          .concat(st.captain_info ? [c.info || ''] : [], labels.map(function (x) { return p.cells[x.index] || ''; })));
      });
      CA.download(slug + '-players.csv', CSV.stringify(rows), 'text/csv;charset=utf-8');
    });
    setButton('#dl-events', 'Bid log (CSV)', function () {
      var rows = [['Time', 'Event', 'Round', T('Player'), T('Team'), T('Captain'), 'Tokens', 'Note']];
      h.events.forEach(function (e) {
        var c = captains[e.captain] || {};
        var p = players[e.player] || {};
        rows.push([new Date(e.at).toISOString(), T(EVENT[e.type] || e.type), e.round || '', p.name || '', c.team || '', c.name || '', e.amount === null ? '' : e.amount, e.note || '']);
      });
      CA.download(slug + '-bid-log.csv', CSV.stringify(rows), 'text/csv;charset=utf-8');
    });
    setButton('#dl-json', 'Everything (JSON)', function () {
      var copy = JSON.parse(JSON.stringify(h));
      delete copy.me;
      copy.exported_at = new Date().toISOString();
      CA.download(slug + '-full.json', JSON.stringify(copy, null, 2), 'application/json');
    });
  }

  function setButton(selector, label, handler) {
    var button = CA.clear($(selector));
    button.appendChild(CA.svg(CA.icons.download, 16));
    button.appendChild(document.createTextNode(' ' + label));
    button.onclick = handler;
  }
})();
