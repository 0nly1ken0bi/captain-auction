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

    <div class="room mt-3" id="room-live">
      <div class="room-main">
        <section class="stage" id="stage" aria-live="polite"></section>
        <section class="card card-tight" id="bid-card" hidden></section>
        <section class="card card-tight" id="feed-card">
          <div class="card-head"><h2 class="section-title">Activity</h2><span class="tiny muted" id="feed-count"></span></div>
          <ul class="feed" id="feed"></ul>
        </section>
      </div>
      <aside class="room-side">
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
<?php
page_end(['room.js']);
