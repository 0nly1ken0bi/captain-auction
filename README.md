# Captain Auction

A simple, no-login player draft auction. Upload a CSV of players, add your captains, and run a live token auction: players come up one at a time in random order and captains bid from their own devices to build their teams.

## Features

- **CSV import**: any CSV with a header row (Google Forms and Sheets exports work as-is, including multi-line headers). Pick the name column and which details captains see.
- **Two bidding modes**, chosen per auction:
  - **Live**: open bidding with a countdown that gets more time added with every bid.
  - **Sealed**: hidden bids revealed together. The highest bid wins, and a tie goes to whoever bid first.
- **Private links instead of accounts**: the organiser gets a control link and each captain gets their own bidding link.
- **Organiser controls**: pause, resume, sell now, skip, undo the last sale, finish.
- **Fair rules, checked on the server**:
  - captains can't spend more tokens than they have or go past the team size;
  - the server owns the clock, so bids can't be faked or sent late.
- **Unsold players** go to the back of the queue. When a round sells nobody, the leftovers are handed out free to the teams with open spots.
- **History**: every bid and sale is recorded. Download the results as CSV (players and teams, full bid log) or JSON.
- **Two themes**: dark esports and clean light. Works on phones.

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

## Deploying

`.github/workflows/deploy.yml` runs the tests and then uploads `htdocs/` over FTP. The production `config.php` is generated on the runner from repository secrets and uploaded straight to the server. It is never committed.

Repository secrets: `FTP_HOST`, `FTP_USER`, `FTP_PASS`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `BASE_URL`.

`deploy/check_no_secrets.sh` runs in CI and as a pre-commit hook. It refuses any commit that contains config files, env files, keys or hardcoded credentials. To install the hook in a fresh clone:

```
printf '#!/usr/bin/env bash\nexec bash deploy/check_no_secrets.sh --staged\n' > .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
```

## Privacy

Links are the only access control, so share captain links privately. Captains only see the player columns the organiser chose to show. Auctions are listed per browser (Past auctions), never publicly.

## License

MIT
