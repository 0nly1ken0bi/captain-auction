<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Player pool', 'flyer');
?>
<main class="wrap">
  <div class="notice notice-bad" id="load-error" hidden></div>

  <div id="flyer" class="flyer" hidden>
    <section class="flyer-hero">
      <p class="eyebrow">Player pool · Draft board</p>
      <h1 class="flyer-title" id="flyer-title"></h1>
      <div class="flyer-stats" id="flyer-stats"></div>
    </section>

    <div class="flyer-tools no-print">
      <input class="input" type="search" id="flyer-search" placeholder="Search names or IDs..." aria-label="Search players" autocomplete="off">
      <div class="seg" id="flyer-filter" role="group" aria-label="Show">
        <button type="button" data-filter="all" aria-pressed="true">All</button>
        <button type="button" data-filter="available" aria-pressed="false">Available</button>
        <button type="button" data-filter="drafted" aria-pressed="false">Drafted</button>
      </div>
      <div class="row flyer-actions">
        <button type="button" class="btn btn-sm" id="flyer-copy">Copy link</button>
        <button type="button" class="btn btn-sm btn-primary" id="flyer-print">Print / save PDF</button>
      </div>
    </div>
    <!-- Sort and filter by any column on this page, same controls as the captains' list -->
    <div class="pick-tools pick-order flyer-order no-print">
      <label class="pick-sort"><span class="small muted">Sort by</span><select class="input" id="flyer-sort"></select></label>
      <button type="button" class="btn btn-sm" id="flyer-dir"></button>
      <button type="button" class="btn btn-sm" id="flyer-filters-btn" aria-expanded="false" aria-controls="flyer-filters">Filters</button>
      <button type="button" class="btn btn-sm" id="flyer-reset" hidden>Reset</button>
      <span class="tiny muted" id="flyer-shown" role="status"></span>
    </div>
    <div class="pick-filters no-print" id="flyer-filters" hidden></div>

    <div class="flyer-grid" id="flyer-grid" aria-live="polite"></div>
    <p class="tiny muted center mt-3" id="flyer-foot"></p>
  </div>
</main>
<?php
page_end(['pool.js', 'flyer.js']);
