<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';

// The live and all-time counts. Rendered here so they cost no extra requests; if the
// database is unavailable the line is left out and the page still loads.
$counts = null;
if (isset($GLOBALS['CA_CONFIG']) || is_file(__DIR__ . '/app/config.php')) {
    try {
        require __DIR__ . '/app/bootstrap.php';
        require __DIR__ . '/app/counts.php';
        db_migrate();
        $counts = site_counts();
    } catch (Throwable $e) {
        error_log('home counts: ' . $e->getMessage());
        $counts = null;
    }
}

page_start('', 'home', $counts);
?>
<main class="wrap">
  <section class="hero">
    <div>
      <p class="eyebrow">Player draft auction</p>
      <h1>Build your team.<br><em>Outbid the rest.</em></h1>
      <p class="hero-lead">Upload your player list, hand each captain a private link and run a live token auction. Players come up one at a time in random order, and captains bid from any device. When it's over, the final teams stay saved for you to look back on.</p>
      <div class="steps">
        <div class="step"><span class="step-no">1</span><div><b>Upload players</b><span>Any CSV, such as a Google Form export.</span></div></div>
        <div class="step"><span class="step-no">2</span><div><b>Add captains and rules</b><span>Tokens, team size, open or sealed bids.</span></div></div>
        <div class="step"><span class="step-no">3</span><div><b>Share links and start</b><span>No accounts. Each link is the login.</span></div></div>
      </div>
    </div>
    <form class="card stack" id="create-form" autocomplete="off">
      <div>
        <h2 class="section-title">Start a new auction</h2>
        <p class="muted small">You will be the organiser. Keep your organiser link private.</p>
      </div>
      <label class="field">
        <span>Auction name</span>
        <input class="input input-lg" id="title" name="title" maxlength="80" placeholder="e.g. Season 3 Draft" required>
      </label>
      <button class="btn btn-primary btn-lg btn-block" type="submit" id="create-btn">Create auction</button>
      <p class="hint center">Already running one? Open it from <a href="<?= e(page_url('history')) ?>">Past auctions</a> or your organiser link.</p>
    </form>
  </section>
</main>
<?php
page_end(['home.js']);
