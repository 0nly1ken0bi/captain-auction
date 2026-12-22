<?php
declare(strict_types=1);
require __DIR__ . '/app/layout.php';
page_start('Privacy', 'legal');
?>
<main class="wrap wrap-narrow">
  <article class="card legal">
    <p class="eyebrow">Last updated 22 December 2026</p>
    <h1 class="page-title">Privacy</h1>
    <p>Captain Auction is a free hobby tool for running player draft auctions. It has no accounts, no ads and no tracking. This page explains what it stores, who can see it and when it is deleted.</p>

    <h2>What is stored</h2>
    <ul>
      <li><b>The player list the organiser uploads</b>, exactly as uploaded: every column in the file. Captains only see the name column and the columns the organiser picks, but all of it is stored.</li>
      <li><b>Captain and team names</b>, the detail shown next to each captain if the organiser turns that on (such as their rank), the auction's rules, and the players each captain starred on their player list.</li>
      <li><b>Everything that happens in the auction</b>: bids, sales, the activity log and when each thing happened.</li>
      <li><b>The private link keys.</b> The organiser key is only kept as a one-way hash.</li>
    </ul>
    <p>No emails, passwords, payment details or accounts are collected. Organisers should only upload what the draft needs, such as in-game names, ranks and roles. The setup page warns when a list looks like it holds emails or phone numbers and offers to remove those columns before upload.</p>

    <h2>Spam protection</h2>
    <p>To stop one connection from creating hundreds of auctions, new auctions are counted per connection for one hour. The connection's address is never stored as-is: only a one-way keyed hash, deleted once the hour has passed.</p>

    <h2>Your browser</h2>
    <p>Your theme choice, whether you pinned the player list open, whether you hid the player list from the auction page, how you sorted and filtered a player list (on a captain or organiser link, or on the flyer), which page layout you picked for the auction page, and your <a href="history.php">Past auctions</a> list are saved in your own browser (local storage), not on the server. Remove an auction from that list there, or clear your browser's site data to remove everything.</p>

    <h2>Hosting</h2>
    <p>The site is hosted by InfinityFree. Like any web host, their servers may keep standard access logs, and they set a cookie for their browser security check so the site can load. That cookie is theirs and is only used for that check.</p>

    <h2>Who can see an auction</h2>
    <ul>
      <li>There is no public list of auctions, and search engines are asked not to index the pages.</li>
      <li>Anyone with the <b>organiser link</b> can see and change everything, including hidden columns.</li>
      <li>Anyone with a <b>captain link</b> can bid as that captain and see the auction, the teams, the bids and the columns the organiser chose to show. With sealed bids, other captains' amounts only show once the bids are revealed, and if the organiser hides passes, captains don't see who passed. Contact columns such as Discord are left off the player who is up for bids.</li>
      <li>If the organiser switches on <b>Player list for captains</b>, captains can also browse every player with the same columns as the player card. Contact columns such as Discord only show for the players that captain drafted, unless the organiser picked one as the game ID column, which every captain sees. Players a captain stars are stored with the auction and only shown back to that captain, not to other captains or the organiser. The organiser also gets a <b>flyer link</b>. Anyone with the flyer link can see each player's name and game ID, and for drafted players, which team drafted them and the price. If the organiser turns on <b>Player details on the flyer</b>, it also shows the same columns captains see (still without contact columns, apart from the game ID column). It can't bid, change anything or open captain links, and it stops working if the organiser switches the player list off.</li>
    </ul>
    <p>Links are the only key, so share them privately. The flyer link is the only one meant to be posted where others can see it.</p>

    <h2>How long it is kept</h2>
    <div class="table-wrap">
      <table class="data">
        <thead><tr><th>Auction</th><th>Deleted automatically</th></tr></thead>
        <tbody>
          <tr><td>Set up but never started</td><td>30 days after it was created</td></tr>
          <tr><td>Finished</td><td>90 days after it finished</td></tr>
          <tr><td>Started but never finished</td><td>90 days after its last activity</td></tr>
        </tbody>
      </table>
    </div>
    <p>Deleting removes the player list, captains, teams, bids and history for good. The organiser can delete an auction at any time from the setup page or the results page. Download the results first if you want a copy.</p>

    <h2>Getting your details removed</h2>
    <p>If you are a player in someone's auction, ask the organiser first: they can delete the auction, or take you off the list before it starts. If you can't reach them, <a href="<?= e(CA_REPO_URL) ?>/issues" target="_blank" rel="noopener">open an issue on GitHub</a> with the auction's id (the part after <code>?a=</code> in a link, never the part after <code>#</code>). Don't post your personal details there, as issues are public.</p>

    <h2>Organisers</h2>
    <p>By uploading a player list you confirm you are allowed to share it for running the draft, for example because players signed up for it. See the <a href="terms.php">terms</a>.</p>

    <h2>Changes</h2>
    <p>If this page changes, the date at the top changes with it. The site's source code is public on <a href="<?= e(CA_REPO_URL) ?>" target="_blank" rel="noopener">GitHub</a>, so you can check what it does.</p>
  </article>
</main>
<?php
page_end();
