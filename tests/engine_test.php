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

function setup_auction(string $mode, int $players, array $settings): array
{
    $created = create_auction('Test ' . $mode);
    $rows = [];
    for ($i = 1; $i <= $players; $i++) {
        $rows[] = ['cells' => ["2026-01-0{$i}", "Player {$i}", "Quark {$i}", "note {$i}"]];
    }
    $setup = save_setup($created['id'], [
        'title'    => 'Test ' . $mode,
        'mode'     => $mode,
        'settings' => $settings,
        'columns'  => ['labels' => ['Timestamp', 'Name', 'Rank', 'Notes'], 'name_index' => 1, 'visible' => [2, 3, 1]],
        'players'  => $rows,
        'captains' => [['name' => 'Alpha'], ['name' => 'Bravo', 'team' => 'Bravo Squad'], ['name' => 'Charlie']],
    ]);
    return [$created, $setup];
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
expect_error(fn () => place_live_bid($id, $bravo, 150), 'only have 100', 'cannot bid more than your tokens');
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

echo "{$checks} checks, {$failures} failed\n";
exit($failures ? 1 : 0);
