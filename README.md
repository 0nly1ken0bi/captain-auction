# Captain Auction

A simple, no-login player draft auction. Upload a CSV of players, add your captains, and run a live token auction: players come up one at a time in random order and captains bid from their own devices to build their teams.

## Features

- **CSV import**: any CSV with a header row (Google Forms and Sheets exports work as-is, including multi-line headers). Pick the name column and which details captains see.
- **Two bidding modes**, chosen per auction:
  - **Live**: open bidding with a countdown that gets more time added with every bid.
  - **Sealed**: hidden bids revealed together. The highest bid wins, and a tie goes to whoever bid first.
- **Private links instead of accounts**: the organiser gets a control link and each captain gets their own bidding link.
- **Ready-up**: captains press Ready on their link before the start, and the organiser sees who is ready. The auction can only start once every captain is ready (the server checks this too).
- **Organiser controls**: pause, resume, sell now, skip, undo the last sale, finish. Optionally, reject the top live bid (off by default; every rejection is shown to everyone in the activity feed and kept in the history).
- **Fair rules, checked on the server**:
  - captains can't spend more tokens than they have or go past the team size;
  - each captain always keeps the minimum bid back for every other open slot, so nobody can end up with an empty slot and no tokens;
  - the server owns the clock, so bids can't be faked or sent late.
- **Balancing options** (all optional):
  - **Bonus tokens** per captain, to help weaker captains outbid stronger ones;
  - **Max bid per player**, as a % of each captain's own starting tokens;
  - **Overdraft**: a captain may go over the cap using their own overdraft budget (set per captain by the organiser), a limited number of times, with a penalty the organiser writes (shown on the team, in the results and in the downloads).
- **Unsold players** go to the back of the queue. When a round sells nobody, the leftovers are handed out free to the teams with open spots.
- **Substitute pool**: pick a "willing to sub" column. Willing subs who don't sell in round 1 skip the extra rounds and fill empty slots first at the end.
- **Max bid button**: one button bids the most the captain is allowed on this player (the organiser's % cap and the tokens kept back for their other open slots), so nobody does maths under the clock. It never uses an overdraft, and it needs a second tap to confirm.
- **Player list for captains** (optional): before the start, each captain's link lists every player (the same details as the player card in the auction, A to Z, so the random queue order stays hidden) and the captain stars the ones they want. During the auction their Players drawer shows only their starred players and can be pinned open beside the bidding, and the stage marks a starred player when they come up. Contact columns such as Discord, e-mail or phone are never shown to captains, on the block or in the list, except for players they drafted. Stars are stored per captain and never shown to anyone else. The organiser also gets a read-only flyer link (name, game ID and team only) to share or print.
- **History**: every bid and sale is recorded. Download the results as CSV (players and teams, full bid log) or JSON.
- **Two themes**: dark esports and clean light. Works on phones.
- **Privacy built in**: organiser delete button, automatic deletion 90 days after an auction finishes, and a warning when an uploaded CSV has personal-data columns (see Privacy below).

## Requirements

- PHP 8.1+ with PDO MySQL
- MySQL 5.7+ or MariaDB 10.3+

There is no build step and nothing to install. The app creates its own tables (all prefixed `ca_`) on first request.

## Running locally

1. Create a database.
2. Copy `htdocs/app/config.example.php` to `htdocs/app/config.php` and fill in your database details. That file is git-ignored; never commit it.
3. Serve the `htdocs` folder, e.g. `php -S localhost:8000 -t htdocs`.

## Tests

```
DB_NAME=auction_test php tests/engine_test.php
```

This runs the auction engine against a real database (bidding rules, timers, rounds, sealed bids, undo and the final hand-out). The settings are `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASS`.

## Run your own copy

You don't need anyone's permission or any of the original site's settings. Pick one:

**A. Upload by hand.** Any host with PHP and MySQL works.

1. Create an empty database on your host.
2. Copy `htdocs/app/config.example.php` to `htdocs/app/config.php` and fill in your database details and your site's address (`base_url`).
3. Upload the contents of `htdocs/` to your site's web folder.
4. Open the site. The tables are created on the first visit.

**B. Deploy automatically from GitHub on every push.**

1. Fork this repository. A fork doesn't receive anyone else's secrets, and until you finish step 3 its Actions only run the tests.
2. In your fork, go to Settings > Secrets and variables > Actions and add these **secrets**:
   - `FTP_HOST`, `FTP_USER`, `FTP_PASS`: your host's FTP login. The upload uses encrypted FTP (explicit TLS).
   - `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`: your database.
   - `BASE_URL`: your site's address, e.g. `https://auction.example.com`.
   - Optional, for instant updates in the auction room: `PUSHER_APP_ID`, `PUSHER_KEY`, `PUSHER_SECRET`, `PUSHER_CLUSTER` from a free [Pusher Channels](https://pusher.com/channels) app. Set all four or none. Without them the room checks for updates every couple of seconds instead.
3. On the **Variables** tab, add `DEPLOY_HOST` with just your site's domain, e.g. `auction.example.com`. The deploy only runs when this is set, and it refuses to upload anywhere except `/<DEPLOY_HOST>/htdocs` on the FTP server, and only when `BASE_URL` points at the same domain. If your host uses a different folder layout, change `REMOTE_DIR` in `.github/workflows/deploy.yml`.
4. Push to `master` (or run the workflow from the Actions tab).

`.github/workflows/deploy.yml` runs the tests and then uploads `htdocs/`. The production `config.php` is generated on the runner from your secrets and uploaded straight to the server. It is never committed.

`deploy/check_no_secrets.sh` runs in CI and as a pre-commit hook. It refuses any commit that contains config files, env files, keys or hardcoded credentials. To install the hook in a fresh clone:

```
printf '#!/usr/bin/env bash\nexec bash deploy/check_no_secrets.sh --staged\n' > .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
```

## Privacy

Links are the only access control, so share captain links privately. Captains only see the player columns the organiser chose to show. Auctions are listed per browser (Past auctions), never publicly.

- **Retention**: auctions that never start are deleted after 30 days. Finished auctions are deleted 90 days after they finish. Auctions left running are deleted 90 days after their last activity. The cleanup runs on normal requests (no cron needed).
- **Delete**: the organiser can delete an auction at any time from the setup page or the results page.
- **Upload warning**: the setup page reminds organisers to upload only what the draft needs. It flags columns that look like emails, phone numbers, real names or ages, and offers to remove them before anything is saved.
- The site has a privacy page (`privacy.php`) and a short terms page (`terms.php`). Both are linked in the footer.

The top bar also shows the deployed commit (short hash, linking to it in the repository it was deployed from), stamped into `htdocs/app/build.json` at deploy time. Running locally, it shows "local".

## License

MIT
