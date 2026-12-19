<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Results', 'results');
?>
<main class="wrap">
  <div class="notice notice-bad" id="load-error" hidden></div>
  <div class="stack" id="results" hidden>
    <div class="row row-between">
      <div class="grow">
        <p class="eyebrow" id="res-status">Results</p>
        <h1 class="page-title" id="res-title"></h1>
        <p class="muted small mt-3" id="res-sub"></p>
      </div>
      <div class="row">
        <a class="btn" id="back-room">Back to auction</a>
      </div>
    </div>

    <section class="card card-tight stack">
      <h2 class="section-title">Download the data</h2>
      <p class="muted small">Keep a copy of everything: every player and where they went, every bid, and the full record in one file. <span id="retention"></span></p>
      <div class="row">
        <button type="button" class="btn btn-primary" id="dl-players"></button>
        <button type="button" class="btn" id="dl-events"></button>
        <button type="button" class="btn" id="dl-json"></button>
      </div>
    </section>

    <section class="stack">
      <h2 class="section-title">Teams</h2>
      <div class="teams" id="res-teams"></div>
    </section>

    <section class="card card-tight stack">
      <div class="row row-between"><h2 class="section-title">Transactions</h2><span class="tiny muted" id="tx-count"></span></div>
      <div class="table-wrap"><table class="data" id="tx-table"></table></div>
    </section>

    <section class="card card-tight stack" id="undrafted-card" hidden>
      <h2 class="section-title">Not drafted</h2>
      <p class="small muted" id="undrafted-list"></p>
    </section>

    <section class="card card-tight stack">
      <div class="row row-between"><h2 class="section-title">Full bid log</h2><span class="tiny muted" id="log-count"></span></div>
      <div class="table-wrap"><table class="data" id="log-table"></table></div>
    </section>

    <section class="card card-tight stack" id="delete-card" hidden>
      <h2 class="section-title">Delete this auction</h2>
      <p class="muted small">Removes the players, captains, teams, bids and history from the server for good, and every link to it stops working. Download the data above first if you want to keep a copy.</p>
      <div class="row"><button type="button" class="btn btn-danger" id="delete-btn">Delete auction</button></div>
    </section>
  </div>
</main>
<?php
page_end(['csv.js', 'results.js']);
