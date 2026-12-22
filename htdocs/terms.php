<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Terms', 'legal');
?>
<main class="wrap wrap-narrow">
  <article class="card legal">
    <p class="eyebrow">Last updated 22 December 2026</p>
    <h1 class="page-title">Terms</h1>
    <p>By using Captain Auction you agree to these terms. They are short on purpose.</p>

    <h2>Free, as-is</h2>
    <p>The site is a free hobby project, provided as-is with no guarantee. It can be slow, go down, or lose data. Download your results when an auction ends if you need to keep them.</p>

    <h2>Pretend tokens only</h2>
    <p>Tokens are pretend money, for a team draft or for sharing out items between bidders. Don't use the site for real-money auctions, betting, or selling anything for real money.</p>

    <h2>Your uploads</h2>
    <ul>
      <li>Only upload player lists you are allowed to share, and only the details the draft needs.</li>
      <li>No hateful, illegal or harassing content in auction, team, captain or player names.</li>
      <li>Keep your links private. Anyone with a link can act as its owner.</li>
    </ul>

    <h2>No spectators</h2>
    <p>An auction room is only for its organiser and captains. Don't share an organiser or captain link with anyone else or open someone else's room to watch it: anyone holding a link sees the bidding as it happens and can bid or act for that captain or organiser. The player list link (the flyer) the organiser can share is separate and is fine to pass around: nobody can bid from it. Anyone with it sees the player names, game IDs, who drafted whom and for how much, plus any other player details the organiser chose to show on it, so organisers should check what it shows before posting it.</p>

    <h2>Deletion</h2>
    <p>Auctions are deleted automatically as described on the <a href="<?= e(page_url('privacy')) ?>">privacy page</a>. Auctions that break these terms may be removed earlier.</p>

    <h2>Liability</h2>
    <p>As far as the law allows, the people who run the site are not responsible for losses that come from using it, including lost data or the result of a draft.</p>

    <h2>Questions</h2>
    <p><a href="<?= e(CA_REPO_URL) ?>/issues" target="_blank" rel="noopener">Open an issue on GitHub</a>. Issues are public, so don't include personal details.</p>
  </article>
</main>
<?php
page_end();
