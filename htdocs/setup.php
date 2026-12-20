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
      <div class="row">
        <button type="button" class="btn btn-sm" id="quick-links-btn" aria-controls="quick-links" aria-expanded="false" hidden>Show captain links</button>
        <button type="button" class="btn btn-sm btn-danger" id="delete-btn" hidden>Delete auction</button>
      </div>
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
      <button type="button" data-step="0" aria-label="Step 1: Players"><span class="num">1</span><span>Players</span></button>
      <button type="button" data-step="1" aria-label="Step 2: Columns"><span class="num">2</span><span>Columns</span></button>
      <button type="button" data-step="2" aria-label="Step 3: Captains"><span class="num">3</span><span>Captains</span></button>
      <button type="button" data-step="3" aria-label="Step 4: Rules"><span class="num">4</span><span>Rules</span></button>
      <button type="button" data-step="4" aria-label="Step 5: Links"><span class="num">5</span><span>Links</span></button>
    </nav>

    <!-- Step 1: players -->
    <section class="card stack" data-panel="0" hidden>
      <div>
        <h2 class="section-title">Upload your player list</h2>
        <p class="muted small">A CSV file with one player per row and a header row. Google Sheets: File, Download, Comma-separated values.</p>
      </div>
      <div class="notice notice-warn small" id="privacy-tip">
        <b>Only upload what the draft needs.</b> Usually that's in-game names, ranks and roles. Delete columns with emails, real names, phone numbers or ages from your sheet first. Captains only see the columns you pick, but everything you upload is stored until the auction is deleted (90 days after it finishes, or sooner if you delete it). <a href="privacy.php" target="_blank" rel="noopener">Privacy</a>
      </div>
      <div class="notice notice-bad small" id="sensitive-warn" hidden></div>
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
      <label class="field">
        <span>Game ID column</span>
        <select class="select" id="id-col"></select>
        <small class="tiny muted">The only detail on the public player list flyer and on other captains' player lists. A captain sees everything else only for the players they draft.</small>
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
        <p class="muted small">All optional. Each one is separate: switch on only what you need.</p>

        <div class="opt-list">
          <!-- Max bid per player -->
          <div class="opt-card" data-opt="cap">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="6" y="26" width="11" height="10" rx="2"/><rect x="22" y="19" width="11" height="17" rx="2"/><rect class="hl" x="38" y="12" width="11" height="24" rx="2"/><path class="hl dash" d="M2 12h60"/><text class="txt hl-txt" x="52" y="9">%</text></svg>
              <span class="opt-text"><b>Max bid per player</b><span>No single bid can go over a set share of a captain's starting tokens, so nobody blows everything on one star.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="cap" aria-label="Max bid per player"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <label class="field"><span>Max bid</span>
                <span class="input-suffix"><input class="input" type="number" inputmode="numeric" data-setting="max_bid_pct" min="1" max="100"><i>%</i></span>
                <small class="muted">of each captain's own starting tokens</small></label>
              <p class="opt-note" id="cap-note"></p>
            </div>
          </div>

          <!-- Overdraft -->
          <div class="opt-card" data-opt="overdraft">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="6" y="20" width="11" height="16" rx="2"/><rect x="22" y="16" width="11" height="20" rx="2"/><rect class="hl fill" x="22" y="5" width="11" height="11"/><path class="hl" d="M22 16V5h11v11"/><path class="thin dash" d="M2 16h36"/><path class="hl" d="M50 33l6-12 6 12z"/><path class="hl" d="M56 25v3"/></svg>
              <span class="opt-text"><b>Overdraft with a penalty</b><span>A captain may go over the max bid a few times, but each time costs them a penalty you choose.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="overdraft" aria-label="Overdraft with a penalty"><i></i></span>
            </label>
            <p class="opt-needs" id="od-needs">Switch on Max bid per player first.</p>
            <div class="opt-body" hidden>
              <div class="adv-row">
                <label class="field"><span>Times allowed</span>
                  <input class="input" type="number" inputmode="numeric" data-setting="overdraft_max" min="1" max="20">
                  <small class="muted">per captain</small></label>
                <label class="field grow"><span>Penalty</span>
                  <input class="input" type="text" id="overdraft-penalty" maxlength="200" placeholder="e.g. loses one map vote">
                  <small class="muted">shown on their team and in the results</small></label>
              </div>
              <table class="data adv-table">
                <thead><tr><th>Captain</th><th class="num">Overdraft budget</th></tr></thead>
                <tbody id="od-list"></tbody>
              </table>
              <p class="opt-note" id="od-note"></p>
            </div>
          </div>

          <!-- Bonus tokens -->
          <div class="opt-card" data-opt="bonus">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><ellipse cx="22" cy="31" rx="13" ry="4.5"/><path d="M9 31v-6M35 31v-6"/><ellipse cx="22" cy="25" rx="13" ry="4.5"/><path d="M9 25v-6M35 25v-6"/><ellipse cx="22" cy="19" rx="13" ry="4.5"/><path class="hl" d="M51 11v16M43 19h16"/></svg>
              <span class="opt-text"><b>Bonus tokens</b><span>Give weaker captains extra starting tokens so they can outbid the stronger ones.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="bonus" aria-label="Bonus tokens"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <table class="data adv-table">
                <thead><tr><th>Captain</th><th class="num">Bonus tokens</th></tr></thead>
                <tbody id="bonus-list"></tbody>
              </table>
            </div>
          </div>

          <!-- Substitute pool -->
          <div class="opt-card" data-opt="subs">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><circle cx="12" cy="14" r="5"/><path d="M3 33c0-6 4-10 9-10s9 4 9 10"/><path d="M26 20h10M33 16l4 4-4 4"/><rect class="dash" x="42" y="5" width="19" height="30" rx="3"/><circle class="hl" cx="51.5" cy="15" r="4"/><path class="hl" d="M45 30c0-5 3-8 6.5-8s6.5 3 6.5 8"/></svg>
              <span class="opt-text"><b>Substitute pool</b><span>Players happy to be a sub who don't sell in round 1 wait on the side, then fill empty slots first at the end.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="subs" aria-label="Substitute pool"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <label class="field"><span>Column with the sub answers</span><select class="select" id="sub-col"></select></label>
              <p class="opt-note" id="sub-note"></p>
            </div>
          </div>

          <!-- Player list for captains -->
          <div class="opt-card" data-opt="pool">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="4" width="34" height="32" rx="3"/><circle cx="11" cy="12" r="2"/><path d="M16 12h16"/><circle cx="11" cy="20" r="2"/><path d="M16 20h16"/><circle cx="11" cy="28" r="2"/><path d="M16 28h10"/><path class="hl" d="M42 20c3-5 7-7.5 10-7.5s7 2.5 10 7.5c-3 5-7 7.5-10 7.5s-7-2.5-10-7.5z"/><circle class="hl" cx="52" cy="20" r="3"/></svg>
              <span class="opt-text"><b>Player list for captains</b><span>Captains can browse every player before and during the auction, so they can plan who to save tokens for.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="pool" aria-label="Player list for captains"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">Before the start, each captain's link shows the full list (name and game ID) so they can <b>star</b> the players they want. Once bidding starts, their <b>Players</b> drawer lists just their starred players, which they can pin open beside the auction. A star also shows on the stage when one of their picks comes up. Players are listed A to Z, so the random order stays a surprise.</p>
              <p class="opt-note">A captain sees the other columns you picked in step 2 only for the players they draft. Stars are private to each captain.</p>
              <p class="opt-note">You also get a <b>flyer link</b> on the Links step to post anywhere. Anyone with it can see each player's name, game ID and team, but can't bid or see captain links.</p>
            </div>
          </div>

          <!-- Organiser veto -->
          <div class="opt-card" data-opt="reject">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="10" width="30" height="20" rx="3"/><text class="txt big" x="10" y="25">50</text><circle class="hl" cx="49" cy="20" r="11"/><path class="hl" d="M44 15l10 10M54 15L44 25"/></svg>
              <span class="opt-text"><b>Organiser veto</b><span>You can reject the top bid during live bidding. The bid before it becomes the top bid again.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="reject" aria-label="Organiser veto"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <div class="notice notice-warn small">Every rejection is shown to all captains and kept in the history, but it can still look like favouritism. Only use this if your captains agree.</div>
            </div>
          </div>
        </div>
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
