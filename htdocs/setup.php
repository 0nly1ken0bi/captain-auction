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
        <p class="muted small">Anyone who has a captain's link can bid for that captain, so send each one privately.</p>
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
        <div class="row row-between">
          <h2 class="section-title">Upload your player list</h2>
          <div class="tabs" id="kind-switch" role="group" aria-label="What are you auctioning?" data-own-words>
            <button type="button" data-kind="0">Players</button>
            <button type="button" data-kind="1">Items</button>
          </div>
        </div>
        <p class="muted small mt-3">A CSV file with one player on each row and column titles like Name and Rank at the top. <a href="assets/sample-players.csv" id="sample-link" download>Download an example</a></p>
      </div>
      <p class="muted small" id="privacy-tip">Leave out emails, real names, phone numbers and ages. Your list is saved until the auction is deleted. <a href="<?= e(page_url('privacy')) ?>" target="_blank" rel="noopener">Privacy</a></p>
      <div class="notice notice-bad small" id="sensitive-warn" hidden></div>
      <label class="dropzone" id="dropzone">
        <input type="file" id="csv-file" accept=".csv,text/csv,.tsv,text/tab-separated-values,text/plain" class="sr-only">
        <span id="drop-icon"></span>
        <b>Drop your CSV file here, or tap to choose it</b>
        <span class="muted small">Up to 500 players</span>
      </label>
      <details>
        <summary class="small muted">Or paste your list instead</summary>
        <div class="stack mt-3">
          <textarea class="textarea" id="csv-paste" placeholder="Name,Rank,Role&#10;Player One,Gold,Tank"></textarea>
          <div class="row"><button type="button" class="btn btn-sm" id="paste-btn">Use this list</button></div>
        </div>
      </details>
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
        <p class="muted small">Choose the column with the player names, then tick what captains should see when a player comes up.</p>
      </div>
      <label class="field">
        <span>Which column has the player names?</span>
        <select class="select" id="name-col"></select>
      </label>
      <label class="field">
        <span>Which column has the in-game IDs?</span>
        <select class="select" id="id-col"></select>
        <small class="tiny muted">Only used if you share the player list (step 4, Advanced). On the shared list, captains and the public flyer always see this column next to the name, even if it holds Discord names. The flyer shows nothing else unless you turn on Player details on the flyer.</small>
      </label>
      <div>
        <p class="label mb-2">What captains see about each player</p>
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
        <p class="label">These players said yes to being a captain. Tap a name to add them.</p>
        <div class="suggest" id="suggest"></div>
      </div>
      <div class="captain-list" id="captain-list"></div>
      <div class="row row-between">
        <button type="button" class="btn" id="add-captain"></button>
        <label class="check" id="remove-captains-label"><input type="checkbox" id="remove-captains" checked> Take captains off the player list, so nobody can bid on them</label>
      </div>
    </section>

    <!-- Step 4: rules -->
    <section class="card stack" data-panel="3" hidden>
      <div>
        <h2 class="section-title">Auction rules</h2>
        <p class="muted small">Captains bid with tokens, which are pretend money. They can't bid more than they have left.</p>
      </div>
      <!-- Settings file: save these rules once, load them into the next auction -->
      <div class="settings-file">
        <button type="button" class="btn btn-sm" id="settings-download">Download settings</button>
        <button type="button" class="btn btn-sm" id="settings-load">Load settings file</button>
        <input type="file" id="settings-file" accept=".json,application/json" hidden>
        <span class="tiny muted">Save these rules and options to a file, then load it next time instead of picking them again.</span>
      </div>
      <div class="tabs" role="tablist" aria-label="Rule settings">
        <button type="button" role="tab" id="tab-btn-basic" aria-controls="tab-basic" aria-selected="true">Basic</button>
        <button type="button" role="tab" id="tab-btn-advanced" aria-controls="tab-advanced" aria-selected="false">Advanced <span class="tab-badge" id="advanced-badge" hidden></span></button>
      </div>
      <div class="stack" id="tab-basic" role="tabpanel" aria-labelledby="tab-btn-basic">
      <div class="mode-cards" id="mode-cards">
        <button type="button" class="mode-card" data-mode="live"><b>Live bidding</b><span>Everyone sees every bid. A last-second bid puts time back on the clock so others can answer it.</span></button>
        <button type="button" class="mode-card" data-mode="sealed"><b>Sealed bids</b><span>Captains bid in secret. All bids are shown at the same time, and the highest one wins. A tie goes to whoever bid first, unless you turn on Pause on a tie under Advanced.</span></button>
      </div>
      <div class="rules-grid">
        <label class="field"><span>Starting tokens for each captain</span><input class="input" type="number" inputmode="numeric" data-setting="start_tokens" min="1"></label>
        <label class="field"><span>Players per team, not counting the captain</span><input class="input" type="number" inputmode="numeric" data-setting="team_size" min="1"></label>
        <label class="field"><span>Minimum bid</span><input class="input" type="number" inputmode="numeric" data-setting="min_bid" min="1"></label>
        <label class="field" data-only="live"><span>Each bid must beat the last by</span><input class="input" type="number" inputmode="numeric" data-setting="increment" min="1"></label>
        <label class="field" data-only="live"><span>Seconds to bid on each player</span><input class="input" type="number" inputmode="numeric" data-setting="opening_seconds" min="5"></label>
        <label class="field" data-only="live"><span>Seconds always left after a new bid</span><input class="input" type="number" inputmode="numeric" data-setting="reset_seconds" min="3"></label>
        <label class="field" data-only="sealed"><span>Seconds to bid on each player</span><input class="input" type="number" inputmode="numeric" data-setting="sealed_seconds" min="5"></label>
        <label class="field"><span>Seconds between players</span><input class="input" type="number" inputmode="numeric" data-setting="intermission_seconds" min="2"></label>
      </div>
      <div class="notice" id="rules-note"></div>
      </div>

      <div class="stack" id="tab-advanced" role="tabpanel" aria-labelledby="tab-btn-advanced" hidden>
        <p class="muted small">These are all optional. Turn on the ones you want.</p>

        <div class="opt-list">
          <!-- Max bid per player -->
          <div class="opt-card" data-opt="cap">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="6" y="26" width="11" height="10" rx="2"/><rect x="22" y="19" width="11" height="17" rx="2"/><rect class="hl" x="38" y="12" width="11" height="24" rx="2"/><path class="hl dash" d="M2 12h60"/><text class="txt hl-txt" x="52" y="9">%</text></svg>
              <span class="opt-text"><b>Max bid per player</b><span>Limits how much a captain can bid on one player, so nobody spends everything at once.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="cap" aria-label="Max bid per player"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <label class="field"><span>Max bid</span>
                <span class="input-suffix"><input class="input" type="number" inputmode="numeric" data-setting="max_bid_pct" min="1" max="100"><i>%</i></span>
                <small class="muted">of each captain's starting tokens</small></label>
              <p class="opt-note" id="cap-note"></p>
            </div>
          </div>

          <!-- Overdraft -->
          <div class="opt-card" data-opt="overdraft">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="6" y="20" width="11" height="16" rx="2"/><rect x="22" y="16" width="11" height="20" rx="2"/><rect class="hl fill" x="22" y="5" width="11" height="11"/><path class="hl" d="M22 16V5h11v11"/><path class="thin dash" d="M2 16h36"/><path class="hl" d="M50 33l6-12 6 12z"/><path class="hl" d="M56 25v3"/></svg>
              <span class="opt-text"><b>Overdraft with a penalty</b><span>Lets a captain win a player by going over the max bid, but each time they get a penalty you choose.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="overdraft" aria-label="Overdraft with a penalty"><i></i></span>
            </label>
            <p class="opt-needs" id="od-needs">Turn on Max bid per player first.</p>
            <div class="opt-body" hidden>
              <div class="adv-row">
                <label class="field"><span>How many times</span>
                  <input class="input" type="number" inputmode="numeric" data-setting="overdraft_max" min="1" max="20">
                  <small class="muted">for each captain</small></label>
                <label class="field grow"><span>Penalty</span>
                  <input class="input" type="text" id="overdraft-penalty" maxlength="200" placeholder="e.g. loses one map vote">
                  <small class="muted">everyone sees this next to their team and in the results</small></label>
              </div>
              <table class="data adv-table">
                <thead><tr><th>Captain</th><th class="num">Tokens they can go over by, in total</th></tr></thead>
                <tbody id="od-list"></tbody>
              </table>
              <p class="opt-note" id="od-note"></p>
            </div>
          </div>

          <!-- Bonus tokens -->
          <div class="opt-card" data-opt="bonus">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><ellipse cx="22" cy="31" rx="13" ry="4.5"/><path d="M9 31v-6M35 31v-6"/><ellipse cx="22" cy="25" rx="13" ry="4.5"/><path d="M9 25v-6M35 25v-6"/><ellipse cx="22" cy="19" rx="13" ry="4.5"/><path class="hl" d="M51 11v16M43 19h16"/></svg>
              <span class="opt-text"><b>Bonus tokens</b><span>Give some captains extra tokens to start with, for example to help weaker captains compete.</span></span>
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
              <span class="opt-text"><b>Substitutes</b><span>If nobody bids on a player who said they're happy to be a substitute, they wait until the end. Then they're the first to fill any empty spots.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="subs" aria-label="Substitutes"><i></i></span>
            </label>
            <p class="opt-needs" id="sub-needs" hidden>Turn off Leave unsold players unsold first.</p>
            <div class="opt-body" hidden>
              <label class="field"><span>Which column says who's happy to be a substitute?</span><select class="select" id="sub-col"></select></label>
              <p class="opt-note" id="sub-note"></p>
            </div>
          </div>

          <!-- Leftovers stay unsold -->
          <div class="opt-card" data-opt="keep">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="12" width="15" height="17" rx="2"/><rect x="24" y="12" width="15" height="17" rx="2"/><rect class="hl dash" x="44" y="12" width="15" height="17" rx="2"/><path class="hl" d="M47.5 20.5h8"/><path d="M2 34h60"/></svg>
              <span class="opt-text"><b>Leave unsold players unsold</b><span>Normally, players nobody bids on are given away free at the end to captains with room left. Turn this on if they shouldn't be.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="keep" aria-label="Leave unsold players unsold"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">Players nobody bids on still come up again in later rounds. The auction ends when a round goes by with no sales (unless Keep going until I finish is on). Players still left then are listed as not drafted in the results.</p>
            </div>
          </div>

          <!-- Keep going after a round with no sales -->
          <div class="opt-card" data-opt="keepgoing">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><path d="M8 20a12 12 0 1 1 4 9"/><path d="M4 28l8 1 1-8"/><path class="hl" d="M40 12v16M48 12l10 8-10 8z"/></svg>
              <span class="opt-text"><b>Keep going until I finish</b><span>Normally the auction ends by itself when a whole round goes by with no sales. Turn this on to keep it going until you press Finish.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="keepgoing" aria-label="Keep going until I finish"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">Unsold players keep coming up round after round. When you're ready, press Finish. Without this option, everyone sees a warning when the round that could end the auction starts.</p>
            </div>
          </div>

          <!-- Captains pick the leftovers -->
          <div class="opt-card" data-opt="leftoverpick">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="8" width="14" height="11" rx="2"/><rect x="4" y="23" width="14" height="11" rx="2"/><rect class="hl" x="24" y="8" width="14" height="11" rx="2"/><path class="hl" d="M40 13h8M44 9l4 4-4 4"/><circle cx="56" cy="13" r="4"/><path d="M50 30c0-4 3-7 6-7s6 3 6 7"/></svg>
              <span class="opt-text"><b>Captains pick the leftovers</b><span>Normally players nobody bought are handed out at the end. Turn this on to let captains with room left pick them instead, one at a time.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="leftoverpick" aria-label="Captains pick the leftovers"><i></i></span>
            </label>
            <p class="opt-needs" id="leftoverpick-needs" hidden>Turn off Leave unsold players unsold first.</p>
            <div class="opt-body" hidden>
              <p class="opt-note">The captain with the most tokens left picks first, then the next, and so on, round and round until every team is full or nobody is left. Picks are free. You can pick for a captain, and pressing Finish hands out whoever is left the normal way.</p>
            </div>
          </div>

          <!-- Higher minimum bid for some players -->
          <div class="opt-card" data-opt="floor">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="6" y="24" width="11" height="12" rx="2"/><rect x="22" y="24" width="11" height="12" rx="2"/><rect class="hl" x="38" y="10" width="11" height="26" rx="2"/><path class="hl dash" d="M34 10h28"/></svg>
              <span class="opt-text"><b>Higher minimum for some players</b><span>Set a higher lowest bid for players with a certain value in a column, for example a rank.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="floor" aria-label="Higher minimum for some players"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <div class="adv-row">
                <label class="field"><span>Column</span><select class="select" id="floor-col"></select></label>
                <label class="field"><span>Value</span><input class="input" type="text" id="floor-value" maxlength="80" placeholder="e.g. Quark"></label>
                <label class="field"><span>Lowest bid</span><input class="input" type="number" inputmode="numeric" data-setting="floor_bid" min="1"></label>
              </div>
              <p class="opt-note">It only counts while at least one captain with room left can still afford it. Once nobody can, the normal minimum bid is used again.</p>
              <p class="opt-note" id="floor-note"></p>
            </div>
          </div>

          <!-- No tokens held back -->
          <div class="opt-card" data-opt="spend">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><ellipse cx="16" cy="30" rx="12" ry="4.500"/><path d="M4 30v-6M28 30v-6"/><ellipse cx="16" cy="24" rx="12" ry="4.500"/><path class="hl" d="M34 20h20M47 13l7 7-7 7"/></svg>
              <span class="opt-text"><b>Let captains spend everything</b><span>Normally, a captain always keeps enough tokens to pay the minimum bid for every spot they still have open. Turn this on to let them bid it all on one player.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="spend" aria-label="Let captains spend everything"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note" id="spend-note"></p>
            </div>
          </div>

          <!-- Minus buttons go to 0 -->
          <div class="opt-card" data-opt="stepzero">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="10" width="26" height="20" rx="3"/><path class="hl" d="M11 20h12"/><path d="M36 20h10"/><text class="txt big hl-txt" x="50" y="26">0</text></svg>
              <span class="opt-text"><b>Minus buttons go down to 0</b><span>Normally the minus buttons on the bid box stop at the lowest bid allowed. Turn this on to let them go all the way down to 0.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="stepzero" aria-label="Minus buttons go down to 0"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">This only changes the number in the box. A bid still has to be at least the lowest bid allowed before it can be placed.</p>
            </div>
          </div>

          <!-- Sealed bids: pause on a tie -->
          <div class="opt-card" data-opt="tie">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="10" width="20" height="20" rx="3"/><text class="txt" x="8" y="24">50</text><path class="hl" d="M28 17h8M28 23h8"/><rect x="40" y="10" width="20" height="20" rx="3"/><text class="txt" x="44" y="24">50</text></svg>
              <span class="opt-text"><b>Pause on a tie</b><span>If two or more captains make the same top sealed bid, the auction pauses so you can settle it. Normally whoever bid first wins.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="tie" aria-label="Pause on a tie"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">You see who tied and for how much. Captains only see that there's a tie. Then you choose: <b>Sell now</b> gives the player to whoever bid first, <b>Skip</b> sends them to the back of the queue, and <b>Resume</b> reopens bidding with the clock reset so the tied captains can change their bids. After a Resume the clock always runs out (nobody wins early), and if it's still a tie, it pauses again.</p>
            </div>
          </div>

          <!-- Sealed bids: settle a tie with a wheel -->
          <div class="opt-card" data-opt="tiewheel">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><circle cx="32" cy="22" r="15"/><path d="M32 7v30M17 22h30M21.4 11.4l21.2 21.2M42.6 11.4L21.4 32.6"/><path class="hl" d="M27 2h10l-5 7z"/></svg>
              <span class="opt-text"><b>Spin a wheel on a tie</b><span>When the auction pauses on a tie, you also get a Spin the wheel button. Every tied captain goes on the wheel, and whoever it lands on wins.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="tiewheel" aria-label="Spin a wheel on a tie"><i></i></span>
            </label>
            <p class="opt-needs" id="tiewheel-needs">Turn on Pause on a tie first.</p>
            <div class="opt-body" hidden>
              <p class="opt-note">It works for any number of tied captains, 2 or 20. The site picks the winner at random, and they get the player for the tied bid. Everyone in the auction watches the wheel spin and land. Sell now, Skip and Resume still work as before, so you can still pick one of those instead.</p>
            </div>
          </div>

          <!-- Sealed bids: hide passes -->
          <div class="opt-card" data-opt="hidepass">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><circle cx="13" cy="14" r="5"/><path d="M4 33c0-6 4-10 9-10s9 4 9 10"/><path class="hl" d="M32 20c4-6 9-9 14-9s10 3 14 9c-4 6-9 9-14 9s-10-3-14-9z"/><path class="hl" d="M34 32L58 8"/></svg>
              <span class="opt-text"><b>Hide who passed</b><span>Captains see that a captain has made their choice, but not whether they bid or passed. Only your log shows the passes.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="hidepass" aria-label="Hide who passed"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">This also applies to the activity feed, the bids shown after each player, and the results. Your organiser link still shows every pass.</p>
            </div>
          </div>

          <!-- Player list for captains -->
          <div class="opt-card" data-opt="pool">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="4" width="34" height="32" rx="3"/><circle cx="11" cy="12" r="2"/><path d="M16 12h16"/><circle cx="11" cy="20" r="2"/><path d="M16 20h16"/><circle cx="11" cy="28" r="2"/><path d="M16 28h10"/><path class="hl" d="M42 20c3-5 7-7.5 10-7.5s7 2.5 10 7.5c-3 5-7 7.5-10 7.5s-7-2.5-10-7.5z"/><circle class="hl" cx="52" cy="20" r="3"/></svg>
              <span class="opt-text"><b>Player list for captains</b><span>Lets captains look through all the players before the auction, so they can plan who to save tokens for.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="pool" aria-label="Player list for captains"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <p class="opt-note">Before the auction starts, captains can look through all the players from their own link, with the details you chose in step 2. They can <b>star</b> the players they want.</p>
              <p class="opt-note">During the auction, the <b>Players</b> button shows a captain the players they starred, and they can keep that list open next to the bidding. They also see a star when one of those players comes up. The list is in A to Z order, so nobody can tell who is coming up next.</p>
              <p class="opt-note">Contact details like Discord, email and phone stay hidden from captains until they win that player. The one exception is the game ID column from step 2, which captains always see. Captains can't see each other's stars.</p>
              <p class="opt-note">On the last step you also get a <b>flyer link</b>: a public page you can post anywhere. It shows each player's name and game ID, and once a player is drafted, their team and price. People can sort and filter it. To show more details on it, turn on <b>Player details on the flyer</b>. People who open it can't bid or see the captain links.</p>
            </div>
          </div>

          <!-- The pick list stays on the page during the auction -->
          <div class="opt-card" data-opt="poolalways">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="4" width="34" height="32" rx="3"/><path class="hl" d="M10 12h22M10 20h22M10 28h22"/><rect class="hl dash" x="42" y="4" width="18" height="32" rx="3"/><path d="M46 12h10M46 20h10M46 28h6"/></svg>
              <span class="opt-text"><b>Always show the player list</b><span>Keeps the captains' pick list on the page during the auction, under the player up for bidding, which stays in view while the page scrolls.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="poolalways" aria-label="Always show the player list"><i></i></span>
            </label>
            <p class="opt-needs" id="poolalways-needs">Turn on Player list for captains first.</p>
            <div class="opt-body" hidden>
              <p class="opt-note">The player list captains star their picks from before the start stays on the page during the auction, under the player up for bidding, for you and every captain. It shows every player and who has been drafted, and captains can keep starring the players they want. The <b>Players</b> button stays in the header too, and each screen can hide the list with its own <b>List on page</b> switch. On a computer, the player up for bidding and the bid box stay at the top of the screen while you scroll down the list.</p>
            </div>
          </div>

          <!-- The public flyer shows the same details captains see -->
          <div class="opt-card" data-opt="flyerdetails">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="4" width="26" height="32" rx="3"/><path d="M9 12h16M9 19h16M9 26h10"/><path class="hl" d="M36 10h22M36 17h22M36 24h22M36 31h14"/></svg>
              <span class="opt-text"><b>Player details on the flyer</b><span>The public flyer shows the same player details captains see, not just the name and game ID.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="flyerdetails" aria-label="Player details on the flyer"><i></i></span>
            </label>
            <p class="opt-needs" id="flyerdetails-needs">Turn on Player list for captains first.</p>
            <div class="opt-body" hidden>
              <p class="opt-note">Anyone with the flyer link sees the details you chose in step 2, the same as captains, and can sort and filter by them. Contact details like Discord, email and phone are left off, except the game ID column from step 2, which the flyer always shows.</p>
            </div>
          </div>

          <!-- A detail next to each captain, usually their rank -->
          <div class="opt-card" data-opt="capinfo">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><circle cx="14" cy="13" r="6"/><path d="M3 35c0-7 5-11 11-11s11 4 11 11"/><path class="hl" d="M36 17l10-7 10 7M36 25l10-7 10 7M36 33l10-7 10 7"/></svg>
              <span class="opt-text"><b>Show each captain's rank</b><span>Puts a captain's rank, or another detail from your list, next to their name during the auction and in the results.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="capinfo" aria-label="Show each captain's rank"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <label class="field"><span>Which column should it come from?</span><select class="select" id="capinfo-col"></select>
                <small class="muted">everyone in the auction sees this</small></label>
              <table class="data adv-table capinfo-table">
                <thead><tr><th>Captain</th><th id="capinfo-head"></th></tr></thead>
                <tbody id="capinfo-list"></tbody>
              </table>
              <p class="opt-note" id="capinfo-note"></p>
            </div>
          </div>

          <!-- Own words -->
          <div class="opt-card" data-opt="words">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="9" width="40" height="22" rx="3"/><path d="M11 17h18M11 23h11"/><path class="hl" d="M52 8v24M48 8h8M48 32h8"/></svg>
              <span class="opt-text"><b>Use your own words</b><span>Choose what the pages call players, captains and teams.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="words" aria-label="Use your own words"><i></i></span>
            </label>
            <div class="opt-body" data-own-words hidden>
              <p class="opt-note">Leave a box empty to keep the word shown in it.</p>
            <div class="word-row">
              <b>What people bid on</b>
              <label class="field"><span>One</span><input class="input" type="text" data-word="player" maxlength="24" autocomplete="off"></label>
              <label class="field"><span>More than one</span><input class="input" type="text" data-word="players" maxlength="24" autocomplete="off"></label>
            </div>
            <div class="word-row">
              <b>Who is bidding</b>
              <label class="field"><span>One</span><input class="input" type="text" data-word="captain" maxlength="24" autocomplete="off"></label>
              <label class="field"><span>More than one</span><input class="input" type="text" data-word="captains" maxlength="24" autocomplete="off"></label>
            </div>
            <div class="word-row">
              <b>What each of them builds</b>
              <label class="field"><span>One</span><input class="input" type="text" data-word="team" maxlength="24" autocomplete="off"></label>
              <label class="field"><span>More than one</span><input class="input" type="text" data-word="teams" maxlength="24" autocomplete="off"></label>
            </div>
            </div>
          </div>

          <!-- Organiser veto -->
          <div class="opt-card" data-opt="reject">
            <label class="opt-top">
              <svg class="glyph" viewBox="0 0 64 40" aria-hidden="true"><rect x="4" y="10" width="30" height="20" rx="3"/><text class="txt big" x="10" y="25">50</text><circle class="hl" cx="49" cy="20" r="11"/><path class="hl" d="M44 15l10 10M54 15L44 25"/></svg>
              <span class="opt-text"><b>Organiser veto</b><span>Lets you reject the top bid during live bidding. The bid before it becomes the top bid again.</span></span>
              <span class="switch"><input type="checkbox" data-opt-toggle="reject" aria-label="Organiser veto"><i></i></span>
            </label>
            <div class="opt-body" hidden>
              <div class="notice notice-warn small">Everyone sees when you reject a bid, and it stays in the history. It can still look like favouritism, so only use this if your captains agree.</div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- Step 5: links -->
    <section class="card stack" data-panel="4" hidden>
      <div>
        <h2 class="section-title">Share the links</h2>
        <p class="muted small">Send each captain their own link. Anyone who has a captain's link can bid for that captain, so send each one privately. Keep the organiser link to yourself.</p>
      </div>
      <div class="notice small" id="ready-summary"></div>
      <div class="link-list" id="link-list"></div>
      <div class="notice notice-warn small">When you press Start, the players are put in a random order and the first one comes up a few seconds later.</div>
      <button type="button" class="btn btn-good btn-lg btn-block" id="start-btn">Start the auction</button>
    </section>

    <!-- Step 5: the player list, the same one captains star from on their links, with the same sort and filters -->
    <section class="card card-tight stack" data-panel="4" id="orgpick-card" hidden>
      <div class="card-head">
        <div class="grow">
          <h2 class="section-title">Player list</h2>
          <p class="muted small" id="orgpick-sub"></p>
        </div>
      </div>
      <div class="pick-tools">
        <input class="input" type="search" id="orgpick-search" placeholder="Search players..." aria-label="Search players" autocomplete="off">
      </div>
      <div class="pick-tools pick-order">
        <label class="pick-sort"><span class="small muted">Sort by</span><select class="input" id="orgpick-sort"></select></label>
        <button type="button" class="btn btn-sm" id="orgpick-dir"></button>
        <button type="button" class="btn btn-sm" id="orgpick-filters-btn" aria-expanded="false" aria-controls="orgpick-filters">Filters</button>
        <button type="button" class="btn btn-sm" id="orgpick-reset" hidden>Reset</button>
        <span class="tiny muted" id="orgpick-shown" role="status"></span>
      </div>
      <div class="pick-filters" id="orgpick-filters" hidden></div>
      <div class="flyer-grid pick-grid" id="orgpick-list" aria-live="polite"></div>
    </section>

    <div class="wizard-foot" id="wizard-foot" hidden>
      <button type="button" class="btn" id="back-btn">Back</button>
      <button type="button" class="btn btn-primary" id="next-btn">Next</button>
    </div>
  </div>
</main>
<?php
page_end(['csv.js', 'pool.js', 'setup.js']);
