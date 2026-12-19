<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Past auctions', 'history');
?>
<main class="wrap wrap-narrow">
  <div class="stack">
    <div>
      <p class="eyebrow">History</p>
      <h1 class="page-title">Past auctions</h1>
      <p class="muted small mt-3">Auctions you created or joined on this device. Links are private, so nothing is listed publicly. To open one from another device, paste its link below.</p>
    </div>
    <form class="card card-tight row" id="add-form" autocomplete="off">
      <input class="input grow" id="add-link" placeholder="Paste an organiser or captain link" aria-label="Auction link">
      <button class="btn btn-primary" type="submit">Add</button>
    </form>
    <div class="past-list" id="past-list"></div>
  </div>
</main>
<?php
page_end(['history.js']);
