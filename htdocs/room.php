<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Auction', 'room');
?>
<main class="wrap">
  <div class="notice notice-bad" id="load-error" hidden></div>

  <div id="room" hidden>
    <div class="room-head">
      <div class="grow">
        <h1 class="room-title" id="room-title"></h1>
        <div class="room-meta" id="room-meta"></div>
      </div>
      <div class="row" id="room-actions"></div>
    </div>

    <div class="org-bar mt-3" id="org-bar" hidden>
      <span class="label">Organiser</span>
      <button type="button" class="btn btn-sm" data-op="pause">Pause</button>
      <button type="button" class="btn btn-sm" data-op="resume">Resume</button>
      <button type="button" class="btn btn-sm" data-op="sell" title="Close bidding now and sell to the top bid">Sell now</button>
      <button type="button" class="btn btn-sm" data-op="skip" title="Send this player to the back of the queue">Skip</button>
      <button type="button" class="btn btn-sm" data-op="reject" title="Throw out the current top bid (everyone sees this in the activity feed)" hidden>Reject top bid</button>
      <button type="button" class="btn btn-sm" data-op="undo" title="Cancel the last sale and refund the tokens">Undo last sale</button>
      <button type="button" class="btn btn-sm btn-danger" data-op="finish">Finish</button>
    </div>
    <section class="card card-tight stack mt-3" id="links-card" hidden>
      <div>
        <h2 class="section-title">Captain links</h2>
        <p class="muted small">Anyone with a link can act as that captain, so share them privately.</p>
      </div>
      <div class="link-list" id="link-list"></div>
    </section>

    <!-- Page layout: each person picks how the blocks below sit on their own screen (layout.js, saved in this browser). -->
    <section class="card card-tight stack mt-3" id="layout-card" hidden>
      <div class="card-head">
        <div class="grow">
          <h2 class="section-title">Page layout</h2>
          <p class="muted small">Pick a layout, then move the blocks where you want them. This only changes your screen and is saved in this browser. On a phone the blocks stack in the same order, top left first.</p>
        </div>
      </div>
      <div class="stack" id="layout-body"></div>
      <div class="row">
        <button type="button" class="btn btn-sm" id="layout-reset">Back to the standard layout</button>
        <button type="button" class="btn btn-sm btn-primary" id="layout-done">Done</button>
      </div>
    </section>

    <!-- Each direct child with data-panel is one block of the layout grid. -->
    <div class="room mt-3" id="room-live">
        <!-- The player on the block and the bid box. With "always show the player list" on, these stay in view while the page scrolls. -->
        <div class="room-focus panel" id="room-focus" data-panel="stage">
          <section class="stage" id="stage" aria-live="polite"></section>
          <section class="card card-tight" id="bid-card" hidden></section>
        </div>
        <!-- Before the start: the captain's own player list, where they star who they want (shared list only).
             With "always show the player list" on, it stays here for everyone while the auction runs. -->
        <section class="card card-tight stack panel" id="pick-card" data-panel="list" hidden>
          <div class="card-head">
            <div class="grow">
              <h2 class="section-title" id="pick-title">Pick the players you want</h2>
              <p class="muted small" id="pick-sub">Star the players you want to keep an eye on. Once the auction starts, your <b>Players</b> list shows only them. Only you can see your stars, and you can change them at any time.</p>
            </div>
            <span class="pill pill-accent" id="pick-count"></span>
          </div>
          <div class="pick-tools">
            <input class="input" type="search" id="pick-search" placeholder="Search players..." aria-label="Search players" autocomplete="off">
            <div class="seg" id="pick-filter" role="group" aria-label="Show">
              <button type="button" data-filter="all" aria-pressed="true">All</button>
              <button type="button" data-filter="available" aria-pressed="false" hidden>Available</button>
              <button type="button" data-filter="starred" aria-pressed="false">★ Starred</button>
            </div>
          </div>
          <div class="pick-tools pick-order">
            <label class="pick-sort"><span class="small muted">Sort by</span><select class="input" id="pick-sort"></select></label>
            <button type="button" class="btn btn-sm" id="pick-dir"></button>
            <button type="button" class="btn btn-sm" id="pick-filters-btn" aria-expanded="false" aria-controls="pick-filters">Filters</button>
            <button type="button" class="btn btn-sm" id="pick-reset" hidden>Reset</button>
            <span class="tiny muted" id="pick-shown" role="status"></span>
          </div>
          <div class="pick-filters" id="pick-filters" hidden></div>
          <div class="flyer-grid pick-grid" id="pick-list" aria-live="polite"></div>
        </section>
        <section class="card card-tight panel" id="feed-card" data-panel="feed">
          <div class="card-head"><h2 class="section-title">Activity</h2><span class="tiny muted" id="feed-count"></span></div>
          <ul class="feed" id="feed"></ul>
        </section>
      <aside class="room-side panel" data-panel="teams">
        <div class="row row-between"><h2 class="section-title">Teams</h2><span class="tiny muted" id="pool-left"></span></div>
        <div class="teams" id="teams"></div>
      </aside>
    </div>

    <div id="room-finished" hidden>
      <section class="finish-hero">
        <p class="eyebrow">Auction complete</p>
        <h1 id="finish-title">Final teams</h1>
        <p class="muted mt-3" id="finish-sub"></p>
        <div class="row mt-3" id="finish-actions"></div>
      </section>
      <div class="teams" id="final-teams"></div>
    </div>
  </div>
</main>
<div class="sold-overlay" id="sold-overlay" hidden></div>

<!-- Player list drawer (only when the organiser shared the list) -->
<div class="drawer-scrim" id="pool-scrim" hidden></div>
<aside class="drawer" id="pool-drawer" role="dialog" aria-modal="true" aria-labelledby="pool-title" aria-hidden="true" inert>
  <header class="drawer-head">
    <div class="grow">
      <p class="eyebrow" id="pool-eyebrow">Player pool</p>
      <h2 class="drawer-title" id="pool-title">Players</h2>
      <p class="tiny muted" id="pool-counts"></p>
    </div>
    <button type="button" class="icon-btn" id="pool-pin" aria-pressed="false" aria-label="Pin the player list open" title="Pin open: the list stays beside the auction while you bid">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M15 3l6 6-2 1-3.5 3.5.5 4.5-1.5 1.5-4-4L5 21l-1.5-1.5 5.5-5.5-4-4L6.5 8.5 11 9l3.5-3.5z" fill="currentColor"/></svg>
    </button>
    <button type="button" class="icon-btn" id="pool-close" aria-label="Close the player list">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6.4 5L12 10.6 17.6 5 19 6.4 13.4 12 19 17.6 17.6 19 12 13.4 6.4 19 5 17.6 10.6 12 5 6.4z" fill="currentColor"/></svg>
    </button>
  </header>
  <div class="drawer-tools">
    <input class="input" type="search" id="pool-search" placeholder="Search players..." aria-label="Search players" autocomplete="off">
    <div class="seg seg-full" id="pool-filter" role="group" aria-label="Show">
      <button type="button" data-filter="available" aria-pressed="true">Available</button>
      <button type="button" data-filter="drafted" aria-pressed="false">Drafted</button>
      <button type="button" data-filter="all" aria-pressed="false">All</button>
    </div>
  </div>
  <div class="drawer-body" id="pool-list" aria-live="polite"></div>
  <footer class="drawer-foot" id="pool-foot" hidden>
    <a class="btn btn-sm" id="pool-flyer-open" target="_blank" rel="noopener">Open flyer</a>
    <button type="button" class="btn btn-sm" id="pool-flyer-copy">Copy flyer link</button>
  </footer>
</aside>
<?php
page_end(['pool.js', 'layout.js', 'room.js']);
