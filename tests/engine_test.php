<?php
declare(strict_types=1);

// Engine tests against a real MySQL/MariaDB database, driven by a fake clock.
// CI: the workflow's MariaDB service (root, no password, database auction_test).
// Local: set DB_HOST / DB_NAME / DB_USER / DB_PASS environment variables first.
// Run: php tests/engine_test.php

$GLOBALS['CA_CONFIG'] = [
    'base_url' => 'http://localhost',
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'name' => getenv('DB_NAME') ?: 'auction_test',
        'user' => getenv('DB_USER') ?: 'root',
        'pass' => getenv('DB_PASS') ?: '',
    ],
    'debug' => true,
];
require __DIR__ . '/../htdocs/app/bootstrap.php';
ini_set('display_errors', '1');
ini_set('error_log', '');

$checks = 0;
$failures = 0;

function check(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        echo "FAIL: {$label}\n";
    }
}

function expect_error(callable $work, string $contains, string $label): void
{
    try {
        $work();
        check(false, "{$label} (no error raised)");
    } catch (AuctionError $error) {
        check(stripos($error->getMessage(), $contains) !== false, "{$label} (got: {$error->getMessage()})");
    }
}

function clock(int $ms): void
{
    $GLOBALS['CA_FAKE_NOW'] = $ms;
}

function advance(int $ms): void
{
    $GLOBALS['CA_FAKE_NOW'] += $ms;
}

function organiser(): array
{
    return ['role' => 'organiser', 'captain_id' => null];
}

function state(string $id, ?int $captainId = null): array
{
    auction_tick($id);
    return auction_state($id, $captainId === null ? organiser() : ['role' => 'captain', 'captain_id' => $captainId]);
}

/** Moves the clock past whatever deadline is pending and lets the engine act on it. */
function run_clock(string $id): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$id]);
    $lot = current_lot($auction);
    if ($lot && $lot['status'] === 'open') {
        clock((int) $lot['ends_at']);
    } elseif ($auction['next_lot_at'] !== null) {
        clock((int) $auction['next_lot_at']);
    }
    return state($id);
}

/** Creates and saves an auction. By default every captain presses Ready, since starting needs it. */
function setup_auction(string $mode, int $players, array $settings, ?array $captains = null, bool $ready = true): array
{
    $created = create_auction('Test ' . $mode);
    $rows = [];
    for ($i = 1; $i <= $players; $i++) {
        // The Notes column doubles as a "willing to sub" answer: odd players say yes.
        $rows[] = ['cells' => ["2026-01-0{$i}", "Player {$i}", "Quark {$i}", $i % 2 ? 'Yes, happy to' : 'No']];
    }
    $setup = save_setup($created['id'], [
        'title'    => 'Test ' . $mode,
        'mode'     => $mode,
        'settings' => $settings,
        'columns'  => ['labels' => ['Timestamp', 'Name', 'Rank', 'Notes'], 'name_index' => 1, 'visible' => [2, 3, 1]],
        'players'  => $rows,
        'captains' => $captains ?? [['name' => 'Alpha'], ['name' => 'Bravo', 'team' => 'Bravo Squad'], ['name' => 'Charlie']],
    ]);
    if ($ready) {
        foreach ($setup['captains'] as $captain) {
            set_captain_ready($created['id'], (int) $captain['id'], true);
        }
        $setup = get_setup($created['id']);
    }
    return [$created, $setup];
}

function captain_state(array $state, int $captainId): array
{
    return array_values(array_filter($state['captains'], fn ($c) => $c['id'] === $captainId))[0];
}

// Clean slate.
db_migrate();
foreach (['ca_events', 'ca_bids', 'ca_lots', 'ca_players', 'ca_captains', 'ca_auctions'] as $table) {
    db()->exec("DELETE FROM {$table}");
}
clock(1700000000000);

// ------------------------------------------------------------------ setup + access
[$created, $setup] = setup_auction('live', 7, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'increment' => 5, 'opening_seconds' => 20, 'reset_seconds' => 10, 'intermission_seconds' => 5]);
$id = $created['id'];
check(strlen($id) === 10, 'public id is 10 characters');
check(count($setup['players']) === 7 && count($setup['captains']) === 3, 'setup saved players and captains');
check($setup['columns']['visible'] === [2, 3], 'name column is never in the visible detail list');
check($setup['captains'][1]['team'] === 'Bravo Squad' && $setup['captains'][0]['team'] === 'Team Alpha', 'team names kept or defaulted');
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
check(resolve_access($id, $created['key'])['role'] === 'organiser', 'organiser key works');
check(resolve_access($id, $setup['captains'][0]['key'])['captain_id'] === $alpha, 'captain key works');
check(resolve_access($id, str_repeat('a', 32)) === null, 'wrong key refused');
check(resolve_access($id, 'not-a-key') === null, 'malformed key refused');

// Re-saving keeps existing captain keys.
$resaved = save_setup($id, $setup + ['players' => array_map(fn ($p) => ['cells' => $p['cells']], $setup['players'])]);
check($resaved['captains'][0]['key'] === $setup['captains'][0]['key'], 're-saving setup keeps captain links');

expect_error(fn () => place_live_bid($id, $alpha, 10), 'not open', 'no bidding before the start');

// ------------------------------------------------------------------ live bidding
start_auction($id);
expect_error(fn () => save_setup($id, $setup), 'locked', 'setup locked once started');
$s = state($id);
check($s['auction']['status'] === 'live' && $s['lot'] === null, 'started, first player not up yet');
$s = run_clock($id);
check($s['lot'] !== null && $s['lot']['status'] === 'open', 'first player is up after the start countdown');
check($s['lot']['player']['fields'][0] === ['Rank', 'Quark ' . substr($s['lot']['player']['name'], 7)], 'player card shows chosen columns');

expect_error(fn () => place_live_bid($id, $alpha, 5), 'lowest bid', 'bid below minimum refused');
place_live_bid($id, $alpha, 10);
expect_error(fn () => place_live_bid($id, $alpha, 20), 'already hold', 'cannot outbid yourself');
expect_error(fn () => place_live_bid($id, $bravo, 12), 'lowest bid you can make now is 15', 'increment enforced');
expect_error(fn () => place_live_bid($id, $bravo, 150), 'most you can bid is 90', 'cannot bid into the reserve for other open slots');
advance(15000);
place_live_bid($id, $bravo, 15);
$s = state($id);
check($s['lot']['ends_at'] === $GLOBALS['CA_FAKE_NOW'] + 10000, 'a late bid resets the clock to the reset time');
check($s['lot']['top_bid'] === 15 && $s['lot']['top_captain'] === $bravo, 'top bid tracked');
$firstPlayer = $s['lot']['player']['name'];

$s = run_clock($id);
check($s['lot']['status'] === 'sold', 'player sold when the clock runs out');
$bravoState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $bravo))[0];
check($bravoState['tokens'] === 85 && $bravoState['roster'][0]['name'] === $firstPlayer && $bravoState['roster'][0]['price'] === 15, 'winner charged and player on the roster');
expect_error(fn () => place_live_bid($id, $alpha, 50), 'closed', 'no bids during the SOLD pause');

// Second player: nobody bids -> unsold.
$s = run_clock($id);
check($s['lot']['no'] === 2 && $s['lot']['status'] === 'open', 'second player up after the pause');
$s = run_clock($id);
check($s['lot']['status'] === 'unsold' && $s['counts']['unsold'] === 1, 'no bids -> unsold');

// Pause / resume keeps the remaining time.
$s = run_clock($id);
advance(5000);
organiser_control($id, 'pause');
$s = state($id);
check($s['auction']['status'] === 'paused' && $s['auction']['paused_remaining_ms'] === 15000, 'pause stores remaining time');
expect_error(fn () => place_live_bid($id, $alpha, 10), 'paused', 'no bidding while paused');
advance(60000);
organiser_control($id, 'resume');
$s = state($id);
check($s['lot']['status'] === 'open' && $s['lot']['ends_at'] === $GLOBALS['CA_FAKE_NOW'] + 15000, 'resume restores remaining time');

// Skip sends the player to the back of the queue.
organiser_control($id, 'skip');
$s = state($id);
check($s['lot']['status'] === 'skipped', 'skip closes the lot');

// Sell now + undo.
$s = run_clock($id);
place_live_bid($id, $alpha, 40);
organiser_control($id, 'sell');
$s = state($id);
check($s['lot']['status'] === 'sold' && $s['lot']['top_captain'] === $alpha, 'sell now closes to the top bidder');
$undoneName = $s['lot']['player']['name'];
organiser_control($id, 'undo');
$s = state($id);
$alphaState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $alpha))[0];
check($alphaState['tokens'] === 100 && $alphaState['roster'] === [], 'undo refunds and removes the player');
$s = run_clock($id);
check($s['lot']['player']['name'] === $undoneName, 'undone player comes up next');

// Play out: Alpha buys everything it can, the rest goes unsold, then the final pass hands out leftovers.
$guard = 0;
while ($s['auction']['status'] !== 'finished' && $guard++ < 60) {
    if ($s['lot'] && $s['lot']['status'] === 'open') {
        $alphaState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $alpha))[0];
        if (count($alphaState['roster']) < 2) {
            place_live_bid($id, $alpha, 10);
        }
    }
    $s = run_clock($id);
}
check($s['auction']['status'] === 'finished', 'auction finishes on its own');
$rosterSizes = array_map(fn ($c) => count($c['roster']), $s['captains']);
check(array_sum($rosterSizes) === 6 && max($rosterSizes) === 2, 'every open slot filled, nobody over the team size');
check($s['counts']['undrafted'] === 1, 'player beyond the open slots is undrafted');
$free = 0;
foreach ($s['captains'] as $captain) {
    foreach ($captain['roster'] as $player) {
        $free += $player['free'] ? 1 : 0;
    }
}
check($free >= 1, 'leftovers handed out free');
$history = auction_history($id, organiser());
$types = array_count_values(array_column($history['events'], 'type'));
check(($types['sold'] ?? 0) >= 2 && ($types['undo'] ?? 0) === 1 && ($types['finish'] ?? 0) === 1, 'history records sales, undo and finish');
expect_error(fn () => organiser_control($id, 'pause'), 'not running', 'no controls after the finish');

// ------------------------------------------------------------------ sealed bidding
[$created, $setup] = setup_auction('sealed', 4, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'intermission_seconds' => 5]);
$id = $created['id'];
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
start_auction($id);
$s = run_clock($id);
check($s['lot']['mode'] === 'sealed' && $s['lot']['status'] === 'open', 'sealed lot open');
place_sealed_bid($id, $alpha, 20);
advance(1000);
place_sealed_bid($id, $bravo, 30);
$asCharlie = state($id, $charlie);
check($asCharlie['lot']['bids'] === [] && count($asCharlie['lot']['decided']) === 2 && $asCharlie['lot']['my_bid'] === null, 'sealed amounts hidden from other captains');
$asAlpha = state($id, $alpha);
check($asAlpha['lot']['my_bid'] === 20, 'a captain sees their own sealed bid');
$hidden = auction_history($id, ['role' => 'captain', 'captain_id' => $charlie]);
check(!in_array('reveal', array_column($hidden['events'], 'type'), true), 'history hides an open sealed lot');
expect_error(fn () => place_sealed_bid($id, $charlie, 5), 'minimum', 'sealed minimum enforced');
advance(1000);
place_sealed_bid($id, $alpha, 30); // ties Bravo but later -> Bravo wins
advance(1000);
place_sealed_bid($id, $charlie, null); // pass; everyone has decided -> reveal now
$s = state($id);
check($s['lot']['status'] === 'sold' && $s['lot']['top_captain'] === $bravo && $s['lot']['top_bid'] === 30, 'sealed: highest wins, earliest wins a tie, early reveal when all decided');
check(count(array_filter($s['lot']['bids'], fn ($b) => $b['amount'] !== null)) === 2, 'bids revealed after the close');

// ------------------------------------------------------------------ token reserve for open slots
$bravoState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $bravo))[0];
$alphaState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $alpha))[0];
check($alphaState['max_bid'] === 90, 'max bid keeps the minimum bid back for each other open slot');
check($bravoState['max_bid'] === 70, 'last open slot: max bid is every token left');
$s = run_clock($id);
check($s['lot']['status'] === 'open', 'next sealed lot open');
expect_error(fn () => place_sealed_bid($id, $alpha, 95), 'most you can bid is 90', 'sealed bid cannot eat the reserve');
place_sealed_bid($id, $alpha, 90);
$asAlpha = state($id, $alpha);
check($asAlpha['lot']['my_bid'] === 90, 'sealed bid up to the max is accepted');
expect_error(fn () => organiser_control($id, 'reject'), 'not turned on', 'reject is off unless the organiser chose it');
expect_error(fn () => setup_auction('sealed', 4, ['start_tokens' => 15, 'team_size' => 2, 'min_bid' => 10]), 'at least 20', 'setup refuses starting tokens that cannot fill a team');

// ------------------------------------------------------------------ ready-up
[$created, $setup] = setup_auction('live', 4, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10], null, false);
$id = $created['id'];
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
set_captain_ready($id, $alpha, true);
$s = state($id, $bravo);
check(captain_state($s, $alpha)['ready'] === true && captain_state($s, $bravo)['ready'] === false, 'captains see who is ready');
check(get_setup($id)['captains'][0]['ready'] === true, 'organiser setup shows ready captains');
set_captain_ready($id, $alpha, false);
check(get_setup($id)['captains'][0]['ready'] === false, 'a captain can take back ready');
expect_error(fn () => start_auction($id), 'Still waiting for: Alpha, Bravo, Charlie', 'cannot start until every captain is ready');
set_captain_ready($id, $alpha, true);
set_captain_ready($id, $bravo, true);
expect_error(fn () => start_auction($id), 'Still waiting for: Charlie.', 'one captain not ready still blocks the start');
set_captain_ready($id, $charlie, true);
start_auction($id);
check(state($id)['auction']['status'] === 'live', 'starts once everyone is ready');
expect_error(fn () => set_captain_ready($id, $alpha, true), 'already started', 'no ready-up after the start');

// ------------------------------------------------------------------ bonus tokens, max-bid cap, overdraft, reject
$rules = ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'increment' => 5, 'max_bid_pct' => 30, 'overdraft_max' => 1, 'overdraft_penalty' => 'Loses a map vote', 'allow_reject' => 1];
[$created, $setup] = setup_auction('live', 6, $rules, [
    ['name' => 'Alpha'],
    ['name' => 'Bravo', 'bonus' => 50, 'overdraft' => 20],
    ['name' => 'Charlie'],
]);
$id = $created['id'];
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
check($setup['captains'][1]['bonus'] === 50 && $setup['captains'][1]['overdraft'] === 20, 'setup keeps bonus tokens and overdraft budget per captain');
start_auction($id);
$s = run_clock($id);
check(captain_state($s, $bravo)['tokens'] === 150 && captain_state($s, $bravo)['start'] === 150, 'bonus tokens added at the start');
check(captain_state($s, $alpha)['max_bid'] === 30 && captain_state($s, $alpha)['overdraft_max'] === 30, 'cap is a % of the captain\'s own starting tokens; no overdraft budget means no overdraft');
check(captain_state($s, $bravo)['max_bid'] === 45 && captain_state($s, $bravo)['overdraft_max'] === 65, 'bonus captain: bigger cap, plus their overdraft budget');
expect_error(fn () => place_live_bid($id, $alpha, 35), 'most you can bid on one player is 30', 'bid over the cap refused');
place_live_bid($id, $alpha, 30);
expect_error(fn () => place_live_bid($id, $bravo, 70), 'cap of 45 plus your overdraft of 20', 'overdraft limited to the budget');
place_live_bid($id, $bravo, 60);
organiser_control($id, 'reject');
$s = state($id);
check($s['lot']['top_captain'] === $alpha && $s['lot']['top_bid'] === 30, 'reject puts the previous bid back on top');
check($s['feed'][0]['type'] === 'reject' && $s['feed'][0]['captain'] === $bravo && $s['feed'][0]['amount'] === 60, 'rejection is in the public feed');
place_live_bid($id, $bravo, 60);
$s = run_clock($id);
$b = captain_state($s, $bravo);
check($s['lot']['status'] === 'sold' && $b['tokens'] === 90 && $b['overdraft_left'] === 5 && $b['overdrafts_used'] === 1, 'winning over the cap uses the overdraft');
check($b['roster'][0]['overdraft'] === 15, 'the roster records the overdraft part of the price');
$history = auction_history($id, organiser());
$od = array_values(array_filter($history['events'], fn ($e) => $e['type'] === 'overdraft'));
check(count($od) === 1 && $od[0]['amount'] === 15 && str_contains((string) $od[0]['note'], 'Loses a map vote'), 'overdraft logged with the penalty');
check($history['captains'][1]['overdrafts_used'] === 1 && $history['captains'][1]['overdraft_used'] === 15, 'history shows overdraft use per captain');
$s = run_clock($id);
check($s['lot']['status'] === 'open' && captain_state($s, $bravo)['overdraft_max'] === 45, 'no overdraft left once the allowed number is used');
expect_error(fn () => place_live_bid($id, $bravo, 50), 'most you can bid on one player is 45', 'cap applies again after the overdraft is used');
organiser_control($id, 'undo');
$b = captain_state(state($id), $bravo);
check($b['tokens'] === 150 && $b['overdraft_left'] === 20 && $b['overdrafts_used'] === 0, 'undo gives back the tokens and the overdraft');
expect_error(fn () => organiser_control($id, 'reject'), 'no live top bid', 'nothing to reject without a top bid');

// ------------------------------------------------------------------ substitute pool
// 7 players (odd ones willing to sub), 3 teams of 1. Alpha buys the first player; nobody else bids.
[$created, $setup] = setup_auction('live', 7, ['start_tokens' => 100, 'team_size' => 1, 'min_bid' => 10, 'sub_column' => 3]);
$id = $created['id'];
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
check(get_setup($id)['settings']['sub_column'] === 3, 'sub column saved');
start_auction($id);
$s = run_clock($id);
place_live_bid($id, $alpha, 10);
$guard = 0;
while ($s['auction']['status'] !== 'finished' && $guard++ < 60) {
    $s = run_clock($id);
}
check($s['auction']['status'] === 'finished', 'sub-pool auction finishes');
$history = auction_history($id, organiser());
$subIds = array_column(array_filter($history['players'], fn ($p) => $p['sub_ok']), 'id');
check(count($subIds) === 4, 'yes answers in the sub column detected');
$types = array_count_values(array_column($history['events'], 'type'));
check(($types['setaside'] ?? 0) === 1, 'willing subs set aside after round 1');
$round2Subs = array_filter($history['events'], fn ($e) => $e['type'] === 'lot' && $e['round'] > 1 && in_array($e['player'], $subIds, true));
check(!$round2Subs, 'set-aside subs skip the extra rounds');
$freePicks = array_filter($history['players'], fn ($p) => $p['status'] === 'free');
check(count($freePicks) === 2 && !array_filter($freePicks, fn ($p) => !$p['sub_ok']), 'set-aside subs fill the empty slots first');

// ------------------------------------------------------------------ retention and deletion
$day = 86400 * 1000;
function auction_rows(string $id): int
{
    $total = (int) db_value('SELECT COUNT(*) FROM ca_auctions WHERE id = ?', [$id]);
    foreach (['ca_bids', 'ca_events', 'ca_lots', 'ca_players', 'ca_captains'] as $table) {
        $total += (int) db_value("SELECT COUNT(*) FROM {$table} WHERE auction_id = ?", [$id]);
    }
    return $total;
}
function sweep(): void
{
    $guard = 0;
    while (cleanup_old_auctions() > 0 && $guard++ < 100) {
    }
}

// The organiser deletes an auction: every row goes and the links stop working.
[$created] = setup_auction('live', 4, ['start_tokens' => 100, 'team_size' => 1, 'min_bid' => 10]);
check(auction_rows($created['id']) > 1, 'auction has rows before deleting');
delete_auction($created['id']);
check(auction_rows($created['id']) === 0, 'delete removes the auction, captains, players, lots, bids and events');
check(resolve_access($created['id'], $created['key']) === null, 'organiser link stops working after delete');

// The sub-pool auction above is finished: kept for 90 days after it finished.
$finished = $id;
$finishedAt = (int) db_value('SELECT finished_at FROM ca_auctions WHERE id = ?', [$finished]);
check(auction_summary($finished, organiser())['delete_at'] === $finishedAt + 90 * $day, 'finished auction is due for deletion 90 days after it finished');
clock($finishedAt);
$stale = create_auction('Never started')['id'];
check(auction_summary($stale, organiser())['delete_at'] === $finishedAt + 30 * $day, 'unstarted auction is due 30 days after it was created');
[$abandonedCreated] = setup_auction('live', 4, ['start_tokens' => 100, 'team_size' => 1, 'min_bid' => 10]);
$abandoned = $abandonedCreated['id'];
start_auction($abandoned);
$abandonedLast = (int) db_value('SELECT updated_at FROM ca_auctions WHERE id = ?', [$abandoned]);

clock($finishedAt + 29 * $day);
sweep();
check(auction_rows($stale) > 0 && auction_rows($finished) > 0 && auction_rows($abandoned) > 0, 'nothing deleted before its time');
clock($finishedAt + 31 * $day);
sweep();
check(auction_rows($stale) === 0, 'unstarted auction deleted after 30 days');
check(auction_rows($finished) > 0, 'finished auction still kept after 31 days');
clock($finishedAt + 90 * $day - 1);
sweep();
check(auction_rows($finished) > 0, 'finished auction kept until 90 days have passed');
clock(max($finishedAt, $abandonedLast) + 90 * $day + 1);
sweep();
check(auction_rows($finished) === 0, 'finished auction deleted after 90 days');
check(auction_rows($abandoned) === 0, 'auction left running is deleted 90 days after its last activity');

echo "{$checks} checks, {$failures} failed\n";
exit($failures ? 1 : 0);
