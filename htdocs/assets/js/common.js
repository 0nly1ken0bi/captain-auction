/* Shared helpers. Everything the pages render goes through el()/textContent, never innerHTML. */
(function () {
  'use strict';

  var CA = {};

  /** Build an element: el('div.card#id', {attrs}, children...). Text children are always escaped. */
  CA.el = function (spec, attrs) {
    var match = /^([a-z0-9]+)?((?:[.#][\w-]+)*)$/i.exec(spec) || [];
    var node = document.createElement(match[1] || 'div');
    (match[2] || '').replace(/([.#])([\w-]+)/g, function (_, kind, name) {
      if (kind === '.') node.classList.add(name); else node.id = name;
    });
    var start = 1;
    if (attrs && typeof attrs === 'object' && !(attrs instanceof Node) && !Array.isArray(attrs)) {
      start = 2;
      Object.keys(attrs).forEach(function (key) {
        var value = attrs[key];
        if (value === null || value === undefined || value === false) return;
        if (key === 'text') node.textContent = String(value);
        else if (key === 'style' && typeof value === 'object') {
          Object.keys(value).forEach(function (prop) { node.style.setProperty(prop, value[prop]); });
        } else if (key.slice(0, 2) === 'on' && typeof value === 'function') node.addEventListener(key.slice(2), value);
        else if (value === true) node.setAttribute(key, '');
        else node.setAttribute(key, String(value));
      });
    }
    for (var i = start; i < arguments.length; i++) CA.append(node, arguments[i]);
    return node;
  };

  CA.append = function (node, child) {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) { child.forEach(function (c) { CA.append(node, c); }); return; }
    node.appendChild(child instanceof Node ? child : document.createTextNode(String(child)));
  };

  CA.clear = function (node) { while (node.firstChild) node.removeChild(node.firstChild); return node; };
  CA.$ = function (selector, root) { return (root || document).querySelector(selector); };
  CA.$$ = function (selector, root) { return Array.prototype.slice.call((root || document).querySelectorAll(selector)); };

  CA.svg = function (path, size) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', size || 18);
    svg.setAttribute('height', size || 18);
    svg.setAttribute('aria-hidden', 'true');
    var p = document.createElementNS(ns, 'path');
    p.setAttribute('d', path);
    p.setAttribute('fill', 'currentColor');
    svg.appendChild(p);
    return svg;
  };

  CA.icons = {
    copy: 'M8 3h10a3 3 0 0 1 3 3v10h-2V6a1 1 0 0 0-1-1H8zM5 7h10a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2zm0 2v10h10V9z',
    upload: 'M12 3l5 5-1.4 1.4L13 6.8V16h-2V6.8L8.4 9.4 7 8zM4 18h16v2H4z',
    trash: 'M9 3h6l1 2h4v2H4V5h4zm-3 6h12l-1 12H7z',
    play: 'M7 4l13 8-13 8z',
    pause: 'M6 4h4v16H6zm8 0h4v16h-4z',
    download: 'M11 3h2v9.2l3.6-3.6L18 10l-6 6-6-6 1.4-1.4L11 12.2zM4 18h16v2H4z',
    plus: 'M11 4h2v7h7v2h-7v7h-2v-7H4v-2h7z',
    list: 'M3 5h3v3H3zm5 .5h13v2H8zM3 10.5h3v3H3zm5 .5h13v2H8zM3 16h3v3H3zm5 .5h13v2H8z',
    open: 'M14 3h7v7h-2V6.4l-8.3 8.3-1.4-1.4L17.6 5H14zM5 5h6v2H5v12h12v-6h2v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z'
  };

  // ------------------------------------------------------------ numbers and time

  CA.num = function (n) { return Number(n || 0).toLocaleString(); };

  CA.clockOffset = 0; // server time minus browser time, refreshed from every API response
  CA.serverNow = function () { return Date.now() + CA.clockOffset; };
  CA.noteServerTime = function (now) {
    if (typeof now !== 'number') return;
    var offset = now - Date.now();
    // Smooth small jitters, jump on big corrections.
    CA.clockOffset = Math.abs(offset - CA.clockOffset) > 1500 ? offset : Math.round(CA.clockOffset * 0.7 + offset * 0.3);
  };

  CA.timeOfDay = function (ms) {
    return new Date(ms).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  };
  CA.dateTime = function (ms) {
    if (!ms) return '';
    return new Date(ms).toLocaleString([], { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  };

  // ------------------------------------------------------------ links and keys

  /** Auction id from ?a= and key from the #fragment (the fragment never reaches server logs). */
  CA.linkParams = function () {
    var id = (new URLSearchParams(location.search).get('a') || '').replace(/[^A-Za-z0-9]/g, '');
    var key = location.hash.replace(/^#/, '').replace(/[^A-Za-z0-9]/g, '');
    return { id: id, key: key };
  };

  CA.baseUrl = function () {
    return location.origin + location.pathname.replace(/[^/]*$/, '');
  };
  /** A page's address: without ".php" where the server opens clean addresses (it says so on <html data-clean>). */
  CA.page = function (page) {
    return document.documentElement.getAttribute('data-clean') === '1' ? page.replace(/\.php$/, '') : page;
  };
  CA.link = function (page, id, key) {
    return CA.baseUrl() + CA.page(page) + '?a=' + encodeURIComponent(id) + (key ? '#' + key : '');
  };

  /** Pull ?a= and #key out of any pasted Captain Auction link. */
  CA.parseLink = function (text) {
    try {
      var url = new URL(String(text).trim(), location.href);
      var id = (url.searchParams.get('a') || '').replace(/[^A-Za-z0-9]/g, '');
      var key = url.hash.replace(/^#/, '').replace(/[^A-Za-z0-9]/g, '');
      if (id && key) return { id: id, key: key };
    } catch (e) {}
    return null;
  };

  // ------------------------------------------------------------ API

  CA.api = function (action, options) {
    options = options || {};
    var query = '?action=' + encodeURIComponent(action);
    if (options.id) query += '&a=' + encodeURIComponent(options.id);
    if (options.query) Object.keys(options.query).forEach(function (k) { query += '&' + k + '=' + encodeURIComponent(options.query[k]); });
    // same-origin: the host's security-check cookie must ride along or every call gets its challenge page.
    // Access itself still comes only from the key header, which other sites cannot set.
    var init = { method: options.body !== undefined ? 'POST' : 'GET', headers: { 'Accept': 'application/json' }, cache: 'no-store', credentials: 'same-origin' };
    if (options.key) init.headers['X-Auction-Key'] = options.key;
    if (options.body !== undefined) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(options.body);
    }
    return fetch('api.php' + query, init).then(function (response) {
      return response.text().then(function (text) {
        var data = null;
        try { data = JSON.parse(text); } catch (e) {}
        if (!data) {
          // The host's browser check expired: reloading the page renews its cookie (at most once a minute).
          if (text.indexOf('/aes.js') !== -1) {
            var last = 0;
            try { last = Number(sessionStorage.getItem('ca.recheck')) || 0; } catch (e) {}
            if (Date.now() - last > 60000) {
              try { sessionStorage.setItem('ca.recheck', String(Date.now())); } catch (e) {}
              location.reload();
              return new Promise(function () {});
            }
          }
          // Hosting sometimes answers with an HTML page (rate limit or security check).
          var err = new Error('The server did not answer properly. Reload the page and try again.');
          err.status = response.status;
          throw err;
        }
        if (typeof data.now === 'number') CA.noteServerTime(data.now);
        if (!response.ok || data.ok === false) {
          var error = new Error(data.error || 'Something went wrong.');
          error.status = response.status;
          throw error;
        }
        return data;
      });
    });
  };

  // ------------------------------------------------------------ saved auctions (this browser only)

  var STORE = 'ca.auctions';
  CA.saved = function () {
    try {
      var list = JSON.parse(localStorage.getItem(STORE) || '[]');
      return Array.isArray(list) ? list.filter(function (x) { return x && x.id && x.key; }) : [];
    } catch (e) { return []; }
  };
  CA.remember = function (entry) {
    var list = CA.saved().filter(function (x) { return !(x.id === entry.id && x.key === entry.key); });
    var previous = CA.saved().filter(function (x) { return x.id === entry.id && x.key === entry.key; })[0] || {};
    var merged = Object.assign({}, previous, entry, { seen: entry.seen || Date.now() });
    list.unshift(merged);
    try { localStorage.setItem(STORE, JSON.stringify(list.slice(0, 100))); } catch (e) {}
  };
  CA.forget = function (id, key) {
    var list = CA.saved().filter(function (x) { return !(x.id === id && x.key === key); });
    try { localStorage.setItem(STORE, JSON.stringify(list)); } catch (e) {}
  };
  /** Drops every saved link for an auction (organiser and captain links alike). */
  CA.forgetAuction = function (id) {
    var list = CA.saved().filter(function (x) { return x.id !== id; });
    try { localStorage.setItem(STORE, JSON.stringify(list)); } catch (e) {}
  };

  /** Organiser only: deletes the auction and everything recorded about it, then goes to Past auctions. */
  CA.deleteAuction = function (id, key, title, button) {
    if (!window.confirm('Delete "' + (title || 'this auction') + '" for everyone?\n\n' + CA.T('The players, captains, teams, bids and history are removed from the server for good, and every link to it stops working. Download the results first if you want a copy.'))) return;
    if (button) button.disabled = true;
    CA.api('delete', { id: id, key: key, body: {} }).then(function () {
      CA.forgetAuction(id);
      location.href = CA.page('history.php');
    }).catch(function (error) {
      if (button) button.disabled = false;
      CA.toast(error.message, 'bad');
    });
  };
  CA.retentionText = function (deleteAt) {
    return deleteAt ? 'Kept until ' + new Date(deleteAt).toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' }) + ', then deleted automatically.' : '';
  };

  // ------------------------------------------------------------ feedback

  CA.toast = function (message, kind) {
    var box = document.getElementById('toasts');
    if (!box) return;
    var node = CA.el('div.toast', { role: 'status' }, message);
    if (kind) node.classList.add(kind);
    box.appendChild(node);
    setTimeout(function () { node.style.opacity = '0'; node.style.transition = 'opacity .3s'; }, 3200);
    setTimeout(function () { node.remove(); }, 3600);
  };

  CA.copy = function (text, label) {
    function done() { CA.toast((label || 'Link') + ' copied', 'good'); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, fallback);
    } else {
      fallback();
    }
    function fallback() {
      var area = CA.el('textarea', { style: { position: 'fixed', opacity: '0' } });
      area.value = text;
      document.body.appendChild(area);
      area.select();
      try { document.execCommand('copy'); done(); } catch (e) { CA.toast('Copy failed. Select the link and copy it by hand.', 'bad'); }
      area.remove();
    }
  };

  /** Disable a button while a promise runs. */
  CA.busy = function (button, promise) {
    if (button) button.disabled = true;
    return promise.finally(function () { if (button) button.disabled = false; });
  };

  CA.download = function (filename, text, type) {
    var blob = new Blob([text], { type: type || 'text/plain;charset=utf-8' });
    var url = URL.createObjectURL(blob);
    var a = CA.el('a', { href: url, download: filename });
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  };

  CA.slug = function (text) {
    return String(text || 'auction').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40) || 'auction';
  };

  // ------------------------------------------------------------ words
  // The pages are written with "player", "captain" and "team". An organiser can sell items instead, or use
  // their own words; CA.T() swaps them in. Only pass it the page's own text, never a name someone typed.

  // Same as CA_WORDS in engine.php, by item_sale.
  CA.WORDS = [
    { player: 'player', players: 'players', captain: 'captain', captains: 'captains', team: 'team', teams: 'teams' },
    { player: 'item', players: 'items', captain: 'bidder', captains: 'bidders', team: 'collection', teams: 'collections' }
  ];

  // Sentences that need more than a word swap when things are being sold instead of people.
  var ITEM_TEXT = [
    ['like Name and Rank', 'like Name and Condition'],
    ['Name,Rank,Role\nPlayer One,Gold,Tank', 'Name,Condition\nOak chair,Good'],
    ['the in-game IDs', 'an ID number'],
    ['name, game ID and team', 'name, ID and team'],
    ['Search names or IDs', 'Search'],
    ['Players per team, not counting the captain', 'Most players each captain can win'],
    ['loses one map vote', 'pays a small fee'],
    ['to help weaker captains compete', 'as a reward'],
    ['who to save tokens for', 'what to save tokens for'],
    ['who is coming up next', 'what is coming up next'],
    ['Any bids on them are dropped', 'Any bids on it are dropped'],
    ['Tap a player for their details. Discord and other contact details unlock for the players you draft.', 'Tap a player for its details. Any contact details unlock for the players you win.'],
    ['Player pool', 'Player list']
  ];
  var ITEM_WORDS = [[/\bnot drafted\b/gi, 'not sold'], [/\bundrafted\b/gi, 'unsold'], [/\bdrafted\b/gi, 'sold'], [/\bdraft\b/gi, 'auction'], [/\bjoins\b/gi, 'goes to']];
  var OUR_WORDS = /\b(?:(an?)(\s+))?(player|captain|team)(s?)\b(?! Auction)/gi;

  function sameCase(like, word) {
    return like.charAt(0) !== like.charAt(0).toLowerCase() ? word.charAt(0).toUpperCase() + word.slice(1) : word;
  }
  /** As clean_word() in engine.php: "Item" becomes "item", "NFT" stays. */
  function tidyWord(value) {
    var word = String(value || '').trim();
    var second = word.charAt(1);
    return second && second !== second.toLowerCase() ? word : word.charAt(0).toLowerCase() + word.slice(1);
  }

  /** A translator for one auction. `from` needs item_sale and words (settings, a player list or a summary). */
  CA.wordsFor = function (from) {
    var kind = from && from.item_sale ? 1 : 0;
    var own = (from && from.words) || {};
    var words = {};
    var plain = !kind;
    ['player', 'captain', 'team'].forEach(function (key) {
      var one = tidyWord(own[key]);
      words[key] = one || CA.WORDS[kind][key];
      words[key + 's'] = one ? (tidyWord(own[key + 's']) || one + 's') : CA.WORDS[kind][key + 's'];
      if (words[key] !== key || words[key + 's'] !== key + 's') plain = false;
    });
    return function (text) {
      text = String(text);
      if (plain) return text;
      if (kind) {
        ITEM_TEXT.forEach(function (pair) { text = text.split(pair[0]).join(pair[1]); });
        ITEM_WORDS.forEach(function (pair) { text = text.replace(pair[0], function (m) { return sameCase(m, pair[1]); }); });
      }
      return text.replace(OUR_WORDS, function (m, article, space, word, plural) {
        var chosen = words[(word + plural).toLowerCase()];
        return (article ? article.charAt(0) + (/^[aeiou]/i.test(chosen) ? 'n' : '') + space : '') + sameCase(word, chosen);
      });
    };
  };

  var currentWords = CA.wordsFor(null);
  var wordsKey = '';
  var pageText = null;   // the text that came with the page, so it can be reworded again and again
  CA.T = function (text) { return currentWords(text); };

  /** Use this auction's words from now on, and reword the text that came with the page. */
  CA.setWords = function (from) {
    var key = JSON.stringify([from.item_sale || 0, from.words || {}]);
    if (key === wordsKey) return;
    wordsKey = key;
    currentWords = CA.wordsFor(from);
    if (!pageText) pageText = findPageText();
    pageText.forEach(function (item) {
      var now = item.attr ? item.node.getAttribute(item.attr) : item.node.nodeValue;
      if (now !== item.shown) return;   // the page has since put something else there
      item.shown = CA.T(item.text);
      if (item.attr) item.node.setAttribute(item.attr, item.shown); else item.node.nodeValue = item.shown;
    });
  };

  // Anything inside [data-own-words] is left alone.
  function findPageText() {
    var found = [];
    CA.$$('main, .drawer').forEach(function (root) {
      var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      while (walker.nextNode()) {
        var node = walker.currentNode;
        if (node.nodeValue.trim() && !node.parentNode.closest('[data-own-words]')) found.push({ node: node, text: node.nodeValue, shown: node.nodeValue });
      }
      CA.$$('[title], [placeholder], [aria-label]', root).forEach(function (node) {
        if (node.closest('[data-own-words]')) return;
        ['title', 'placeholder', 'aria-label'].forEach(function (attr) {
          var text = node.getAttribute(attr);
          if (text) found.push({ node: node, attr: attr, text: text, shown: text });
        });
      });
    });
    return found;
  }

  // ------------------------------------------------------------ theme

  CA.setTheme = function (theme) {
    document.documentElement.setAttribute('data-theme', theme);
    try { localStorage.setItem('ca.theme', theme); } catch (e) {}
  };
  document.addEventListener('DOMContentLoaded', function () {
    var toggle = document.getElementById('theme-toggle');
    if (toggle) toggle.addEventListener('click', function () {
      CA.setTheme(document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
    });
  });

  window.CA = CA;
})();
