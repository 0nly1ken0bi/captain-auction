<div align="center">

# Captain Auction

**A simple, no-login player draft auction.**<br>
Upload a CSV of players, add your captains, and run a live token auction: players come up one at a time in random order and captains bid from their own devices to build their teams.

<br>

![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-7c5cff?style=for-the-badge&logo=php&logoColor=white)
![MySQL or MariaDB](https://img.shields.io/badge/MySQL%20%7C%20MariaDB-database-22d3ee?style=for-the-badge&logo=mariadb&logoColor=white)
![No build step](https://img.shields.io/badge/build%20step-none-a78bfa?style=for-the-badge)
![License MIT](https://img.shields.io/badge/license-MIT-0ea5b7?style=for-the-badge)

[Features](#features) · [Requirements](#requirements) · [Run your own copy](#run-your-own-copy) · [Privacy](#privacy) · [Development](#development)

</div>

---

## Features

### Running an auction

- **CSV import**: any CSV with a header row (Google Forms and Sheets exports work as-is, including multi-line headers). Pick the name column and which details captains see.
- **Two bidding modes**, chosen per auction:

  | Mode | How it works |
  |---|---|
  | **Live** | Open bidding against a countdown. Every bid must beat the top bid by a set amount, and a last-second bid puts time back on the clock. |
  | **Sealed** | Hidden bids revealed together. The highest bid wins, and a tie goes to whoever bid first (or pauses the auction, with **Pause on a tie** on). A captain's new bid replaces their old one (bids never add up) until the clock runs out or every captain has decided, and lowering or cancelling a bid needs a second tap. Only the organiser's activity feed and bid log show each sealed amount as it comes in. |

- **Players or items**: switch step 1 to "Items" to sell things instead of drafting players. Every page then says item, bidder and collection. "Use your own words" under Advanced replaces all three with words you type, for either kind. Names and titles people typed are never changed.
- **Private links instead of accounts**: the organiser gets a control link and each captain gets their own bidding link.
- **Ready-up**: captains press Ready on their link before the start, and the organiser sees who is ready. The auction can only start once every captain is ready (the server checks this too).
- **Organiser controls**: pause, resume, sell now, skip, undo the last sale, finish. Optionally, reject the top live bid (off by default; every rejection is shown to everyone in the activity feed and kept in the history).
- **Max bid button**: one button bids the most the captain is allowed on this player (the organiser's % cap and any tokens kept back for their other open slots), so nobody does maths under the clock. It never uses an overdraft.
- **Tap again, no pop-ups**: Max bid, lowering a sealed bid, passing after placing one and going into an overdraft each need a second tap on the same button within 3 seconds. The button says what will happen, the clock stays in view, and without the second tap nothing is sent.
- **Player list for captains** (optional): before the start, each captain's link lists every player (the same details as the player card in the auction, A to Z, so the random queue order stays hidden) and the captain stars the ones they want. Each captain can sort and filter the list by any column they can see, and their browser remembers how they left it. During the auction their Players drawer shows only their starred players and can be pinned open beside the bidding, and the stage marks a starred player when they come up. Contact columns such as Discord, e-mail or phone are hidden from captains by default, on the block and in the list, except for players they drafted. An organiser who wants one shown to everyone can choose it as the game ID column. Stars are stored per captain and never shown to anyone else. The organiser also gets a read-only flyer link (name, game ID, and the team and price once drafted) to share or print. Anyone viewing it can sort and filter it the same way captains can. With **Player details on the flyer** it shows the same details captains see: no contact columns, apart from the game ID column if the organiser picked one.
- **Always show the player list** (optional, needs the player list): the pick list stays on the page during the auction for the organiser and every captain, under the player up for bidding. It shows every player and who has been drafted, and captains keep starring. On a computer, the player and the bid box stay at the top while the list scrolls. Each screen can hide the list with its own **List on page** switch.
- **Own team first**: on a captain's link, their own team is always listed first.
- **Your own page layout**: on a computer, the organiser and each captain can pick a layout for the auction page from a set of presets, then drag or tap blocks to swap them, or take a block off the page. Each browser remembers its own choice. On a phone the blocks stack in the chosen order.
- **Settings file**: download the rules and options as a small JSON file and load it into the next auction's setup. Columns are matched by header text.

### Fair rules, checked on the server

- Captains can't spend more tokens than they have or go past the team size.
- Each captain always keeps the minimum bid back for every other open slot, so nobody can end up with an empty slot and no tokens. The organiser can turn this off (see "Let captains spend everything" below).
- The server owns the clock, so bids can't be faked or sent late.
- Every bid is tied to the player it was made for. If it arrives after that player has closed, it is refused and never counts for the next player.

- **Captain's rank** (optional): show each captain's rank, or any other column from your list, next to their name during the auction, in the results and in the players CSV. It is filled in from the captain's row in the list, and the organiser can change it or type it in.

### Balancing options (all optional)

| Option | What it does |
|---|---|
| **Bonus tokens** | Extra tokens per captain, to help weaker captains outbid stronger ones. |
| **Max bid per player** | A cap, as a % of each captain's own starting tokens. |
| **Overdraft** | A captain may go over the cap using their own overdraft budget (set per captain by the organiser), a limited number of times, with a penalty the organiser writes (shown before the captain confirms the bid, on the team, in the results and in the downloads). |
| **Leave unsold players unsold** | Players nobody bids on are listed as not drafted at the end, instead of being handed out free. |
| **Keep going until I finish** | A round with no sales no longer ends the auction. Unsold players keep coming round until the organiser presses Finish. |
| **Captains pick the leftovers** (needs the free hand-out) | Instead of handing out the players nobody bought, captains with open spots pick them one at a time, for free. The captain with the most tokens left picks first, then it goes round. The organiser can pick for the captain whose turn it is, and pressing Finish hands out whoever is left. |
| **Higher minimum for some players** | A higher lowest bid for players with a given value in a column (for example a rank), matched as a whole word. It only counts while at least one captain with open spots can afford it; after that the normal minimum is used again. |
| **Let captains spend everything** | No tokens are kept back for open slots, so a captain can bid everything on one player. |
| **Minus buttons go down to 0** | The minus buttons on the bid box go down to 0 instead of stopping at the lowest bid allowed. |
| **Pause on a tie** (sealed) | A tie for the top sealed bid pauses the auction. The organiser sees who tied and chooses Sell now (first bid wins), Skip, or Resume (bidding reopens with the clock reset). |
| **Spin a wheel on a tie** (sealed, needs Pause on a tie) | The organiser gets a **Spin the wheel** button on a tie. Every tied captain, however many, goes on a wheel. The server picks one at random and they win at the tied bid. Every screen watches the same wheel spin and land. |
| **Hide who passed** (sealed, on by default) | Captains only see that a captain has decided, never whether they passed. The organiser's log keeps every pass. |

### Unsold players and subs

- **Unsold players** go to the back of the queue. When a round sells nobody, the leftovers are handed out free to the teams with open spots, picked by the captains, or stay unsold, whichever the organiser chose. Every screen shows a warning when the round that could end the auction starts. With **Keep going until I finish** on, the rounds go on until the organiser presses Finish.
- **Substitutes**: pick a "willing to sub" column. Willing subs who don't sell in round 1 skip the extra rounds and fill empty slots first at the end. Not available for item sales or when unsold players stay unsold.

### After the auction

- **History**: every bid and sale is recorded. Download the results as CSV (players and teams, full bid log) or JSON.
- **Two themes**: dark esports and clean light. Works on phones.
- **Privacy built in**: organiser delete button, automatic deletion 90 days after an auction finishes, and a warning when an uploaded CSV has personal-data columns (see [Privacy](#privacy)).

---

## Requirements

- PHP 8.1+ with PDO MySQL
- MySQL 5.7+ or MariaDB 10.3+

> [!NOTE]
> There is no build step and nothing to install. The app creates its own tables (all prefixed `ca_`) on first request.
> On Apache with `mod_rewrite` (most shared hosts), pages open without `.php` (`/room` instead of `/room.php`). Without it, the links simply keep `.php`.

---

## Run your own copy

You don't need anyone's permission or any of the original site's settings. Pick one:

### Option A: upload by hand

Any host with PHP and MySQL works.

1. Create an empty database on your host.
2. Copy `htdocs/app/config.example.php` to `htdocs/app/config.php` and fill in your database details and your site's address (`base_url`).
3. Upload the contents of `htdocs/` to your site's web folder.
4. Open the site. The tables are created on the first visit.

### Option B: deploy automatically from GitHub on every push

1. Fork this repository. A fork doesn't receive anyone else's secrets, and until you finish step 3 its Actions only run the tests.
2. In your fork, go to **Settings > Secrets and variables > Actions** and add these **secrets**:

   | Secret | What it is |
   |---|---|
   | `FTP_HOST`, `FTP_USER`, `FTP_PASS` | Your host's FTP login. The upload uses encrypted FTP (explicit TLS). |
   | `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` | Your database. |
   | `BASE_URL` | Your site's address, e.g. `https://auction.example.com`. |
   | `PUSHER_APP_ID`, `PUSHER_KEY`, `PUSHER_SECRET`, `PUSHER_CLUSTER` | *Optional.* Instant updates in the auction room, from a free [Pusher Channels](https://pusher.com/channels) app. |

3. On the **Variables** tab, add `DEPLOY_HOST` with just your site's domain, e.g. `auction.example.com`.
4. Push to `master` (or run the workflow from the Actions tab).

> [!TIP]
> Pusher is optional. Set all four Pusher secrets or none. Without them the room checks for updates every couple of seconds instead.

> [!IMPORTANT]
> The deploy only runs when `DEPLOY_HOST` is set. It refuses to upload anywhere except `/<DEPLOY_HOST>/htdocs` on the FTP server, and only when `BASE_URL` points at the same domain. If your host uses a different folder layout, change `REMOTE_DIR` in `.github/workflows/deploy.yml`.

`.github/workflows/deploy.yml` runs the tests, compacts the JavaScript (comments and spacing removed, inner names shortened; the repo keeps the readable code) and then uploads `htdocs/`. The production `config.php` is generated on the runner from your secrets and uploaded straight to the server. It is never committed.

---

## Privacy

> [!WARNING]
> Links are the only access control, so share captain links privately.

Captains only see the player columns the organiser chose to show. Auctions are listed per browser (Past auctions), never publicly.

| | |
|---|---|
| **Retention** | Auctions that never start are deleted after 30 days. Finished auctions are deleted 90 days after they finish. Auctions left running are deleted 90 days after their last activity. The cleanup runs on normal requests (no cron needed). |
| **Delete** | The organiser can delete an auction at any time from the setup page or the results page. |
| **Upload warning** | The setup page reminds organisers to upload only what the draft needs. It flags columns that look like emails, phone numbers, real names or ages, and offers to remove them before anything is saved. |
| **Policies** | The site has a privacy page (`privacy.php`) and a short terms page (`terms.php`). Both are linked in the footer. |

The top bar also shows the deployed commit (short hash, linking to it in the repository it was deployed from), stamped into `htdocs/app/build.json` at deploy time. Running locally, it shows "local".

---

## Development

### Running locally

1. Create a database.
2. Copy `htdocs/app/config.example.php` to `htdocs/app/config.php` and fill in your database details.
3. Serve the `htdocs` folder, e.g. `php -S localhost:8000 -t htdocs`.

> [!CAUTION]
> `htdocs/app/config.php` is git-ignored. Never commit it.

### Tests

```
DB_NAME=auction_test php tests/engine_test.php
```

This runs the auction engine against a real database (bidding rules, timers, rounds, sealed bids, undo and the final hand-out). The settings are `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASS`.

### Secrets check

`deploy/check_no_secrets.sh` runs in CI and as git hooks. It refuses any commit that contains config files, env files, keys or hardcoded credentials, and any commit message with AI attribution. To install the hooks in a fresh clone:

```
printf '#!/usr/bin/env bash\nexec bash deploy/check_no_secrets.sh --staged\n' > .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
printf '#!/usr/bin/env bash\nexec bash deploy/check_no_secrets.sh --message "$1"\n' > .git/hooks/commit-msg && chmod +x .git/hooks/commit-msg
```

---

<div align="center">

**License:** [MIT](LICENSE)

</div>
