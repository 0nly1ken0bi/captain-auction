<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Set up', 'setup');
?>
<main class="wrap wrap-narrow">
  <div class="stack">
    <div class="row row-between">
      <div class="grow">
        <p class="eyebrow">Organiser setup</p>
        <h1 class="page-title" id="setup-title">Loading...</h1>
      </div>
      <button type="button" class="btn btn-sm" id="quick-links-btn" aria-controls="quick-links" aria-expanded="false" hidden>Show captain links</button>
    </div>

    <section class="card card-tight stack" id="quick-links" hidden>
      <div>
        <h2 class="section-title">Captain links</h2>
        <p class="muted small">Links for the captains saved so far. Anyone with a link can act as that captain, so share them privately.</p>
      </div>
      <div class="link-list" id="quick-link-list"></div>
    </section>

    <div class="notice notice-bad" id="load-error" hidden></div>

    <nav class="wizard-nav" id="wizard-nav" aria-label="Setup steps" hidden>
      <button type="button" data-step="0"><span class="num">1</span>Players</button>
      <button type="button" data-step="1"><span class="num">2</span>Columns</button>
      <button type="button" data-step="2"><span class="num">3</span>Captains</button>
      <button type="button" data-step="3"><span class="num">4</span>Rules</button>
      <button type="button" data-step="4"><span class="num">5</span>Links</button>
    </nav>

    <!-- Step 1: players -->
    <section class="card stack" data-panel="0" hidden>
      <div>
        <h2 class="section-title">Upload your player list</h2>
        <p class="muted small">A CSV file with one player per row and a header row. Google Sheets: File, Download, Comma-separated values.</p>
      </div>
      <label class="dropzone" id="dropzone">
        <input type="file" id="csv-file" accept=".csv,text/csv,.tsv,text/tab-separated-values,text/plain" class="sr-only">
        <span id="drop-icon"></span>
        <b>Drop a CSV here or tap to choose</b>
        <span class="muted small">Up to 500 players</span>
      </label>
      <details>
        <summary class="small muted">Or paste the data instead</summary>
        <div class="stack mt-3">
          <textarea class="textarea" id="csv-paste" placeholder="Name,Rank,Role&#10;Player One,Gold,Tank"></textarea>
          <div class="row"><button type="button" class="btn btn-sm" id="paste-btn">Use pasted data</button></div>
        </div>
      </details>
      <p class="small"><a href="assets/sample-players.csv" download>Download a sample CSV</a> to see the format.</p>
      <div id="players-preview" hidden class="stack">
        <div class="row row-between">
          <b id="players-count"></b>
          <button type="button" class="btn btn-sm btn-ghost" id="clear-players">Remove list</button>
        </div>
        <div class="table-wrap"><table class="data" id="preview-table"></table></div>
      </div>
    </section>

    <!-- Step 2: columns -->
    <section class="card stack" data-panel="1" hidden>
      <div>
        <h2 class="section-title">Choose what captains see</h2>
        <p class="muted small">Pick the column that holds each player's name, then tick the details to show on the player card.</p>
      </div>
      <label class="field">
        <span>Player name column</span>
        <select class="select" id="name-col"></select>
      </label>
      <div>
        <p class="label mb-2">Shown on the player card</p>
        <div class="col-list" id="col-list"></div>
      </div>
    </section>

    <!-- Step 3: captains -->
    <section class="card stack" data-panel="2" hidden>
      <div>
        <h2 class="section-title">Add your captains</h2>
        <p class="muted small">Each captain gets a private link to bid from their own device. You need at least two.</p>
      </div>
      <div id="suggest-box" class="stack" hidden>
        <p class="label">Players who signed up as captain</p>
        <div class="suggest" id="suggest"></div>
      </div>
      <div class="captain-list" id="captain-list"></div>
      <div class="row row-between">
        <button type="button" class="btn" id="add-captain"></button>
        <label class="check"><input type="checkbox" id="remove-captains" checked> Take captains out of the player pool</label>
      </div>
    </section>

    <!-- Step 4: rules -->
    <section class="card stack" data-panel="3" hidden>
      <div>
        <h2 class="section-title">Auction rules</h2>
        <p class="muted small">Tokens are pretend money. Captains cannot bid more than they have left.</p>
      </div>
      <div class="tabs" role="tablist" aria-label="Rule settings">
        <button type="button" role="tab" id="tab-btn-basic" aria-controls="tab-basic" aria-selected="true">Basic</button>
        <button type="button" role="tab" id="tab-btn-advanced" aria-controls="tab-advanced" aria-selected="false">Advanced <span class="tab-badge" id="advanced-badge" hidden></span></button>
      </div>
      <div class="stack" id="tab-basic" role="tabpanel" aria-labelledby="tab-btn-basic">
      <div class="mode-cards" id="mode-cards">
        <button type="button" class="mode-card" data-mode="live"><b>Live bidding</b><span>Everyone sees every bid. Each new bid puts time back on the clock.</span></button>
        <button type="button" class="mode-card" data-mode="sealed"><b>Sealed bids</b><span>Captains bid in secret. Highest bid wins when all bids are revealed together.</span></button>
      </div>
      <div class="rules-grid">
        <label class="field"><span>Starting tokens</span><input class="input" type="number" inputmode="numeric" data-setting="start_tokens" min="1"></label>
        <label class="field"><span>Players per team</span><input class="input" type="number" inputmode="numeric" data-setting="team_size" min="1"></label>
        <label class="field"><span>Minimum bid</span><input class="input" type="number" inputmode="numeric" data-setting="min_bid" min="1"></label>
        <label class="field" data-only="live"><span>Bid increment</span><input class="input" type="number" inputmode="numeric" data-setting="increment" min="1"></label>
        <label class="field" data-only="live"><span>Opening timer (s)</span><input class="input" type="number" inputmode="numeric" data-setting="opening_seconds" min="5"></label>
        <label class="field" data-only="live"><span>Time added per bid (s)</span><input class="input" type="number" inputmode="numeric" data-setting="reset_seconds" min="3"></label>
        <label class="field" data-only="sealed"><span>Sealed timer (s)</span><input class="input" type="number" inputmode="numeric" data-setting="sealed_seconds" min="5"></label>
        <label class="field"><span>Pause between players (s)</span><input class="input" type="number" inputmode="numeric" data-setting="intermission_seconds" min="2"></label>
      </div>
      <div class="notice" id="rules-note"></div>
      </div>

      <div class="stack" id="tab-advanced" role="tabpanel" aria-labelledby="tab-btn-advanced" hidden>
        <p class="muted small">Optional. Leave everything here alone for a normal auction.</p>

        <div class="adv-group">
          <div class="adv-head"><b>Bid cap</b><span class="muted small">Limit one bid to a % of each captain's own starting tokens.</span></div>
          <div class="adv-row">
            <label class="field"><span>Max bid</span>
              <span class="input-suffix"><input class="input" type="number" inputmode="numeric" data-setting="max_bid_pct" min="0" max="100" placeholder="0"><i>%</i></span>
              <small class="muted">0 = no cap</small></label>
            <label class="field"><span>Overdrafts</span>
              <input class="input" type="number" inputmode="numeric" data-setting="overdraft_max" min="0" max="20" placeholder="0">
              <small class="muted">times a captain may go over the cap</small></label>
            <label class="field grow"><span>Overdraft penalty</span>
              <input class="input" type="text" id="overdraft-penalty" maxlength="200" placeholder="e.g. loses one map vote">
              <small class="muted">shown on their team and in the results</small></label>
          </div>
        </div>

        <div class="adv-group">
          <div class="adv-head"><b>Captain handicaps</b><span class="muted small">Give weaker captains extra tokens or room to go over the cap.</span></div>
          <table class="data adv-table">
            <thead><tr><th>Captain</th><th class="num">Bonus tokens</th><th class="num">Overdraft budget</th></tr></thead>
            <tbody id="handicap-list"></tbody>
          </table>
        </div>

        <div class="adv-group">
          <div class="adv-head"><b>Substitutes</b><span class="muted small">Willing subs who don't sell in round 1 wait, then fill empty slots first.</span></div>
          <label class="field"><span>Sub answers column</span><select class="select" id="sub-col"></select></label>
        </div>

        <div class="adv-group">
          <div class="adv-head"><b>Organiser veto</b></div>
          <label class="check"><input type="checkbox" id="allow-reject"> Let me reject the top bid during live bidding</label>
          <div class="notice notice-warn small" id="reject-warn" hidden>Every rejection is shown to all captains and kept in the history, but it can still look like favouritism. Only turn this on if your captains agree.</div>
        </div>

        <div class="notice small" id="options-note" hidden></div>
      </div>
    </section>

    <!-- Step 5: links -->
    <section class="card stack" data-panel="4" hidden>
      <div>
        <h2 class="section-title">Share the links</h2>
        <p class="muted small">Send each captain their own link. Anyone with a link can act as that person, so share them privately.</p>
      </div>
      <div class="notice small" id="ready-summary"></div>
      <div class="link-list" id="link-list"></div>
      <div class="notice notice-warn small">When you press Start, the player order is shuffled and the first player comes up a few seconds later.</div>
      <button type="button" class="btn btn-good btn-lg btn-block" id="start-btn">Start the auction</button>
    </section>

    <div class="wizard-foot" id="wizard-foot" hidden>
      <button type="button" class="btn" id="back-btn">Back</button>
      <button type="button" class="btn btn-primary" id="next-btn">Next</button>
    </div>
  </div>
</main>
<?php
page_end(['csv.js', 'setup.js']);
