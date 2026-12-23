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

/** The lot the room is showing, which is the one a captain's page sends with a bid. */
function open_lot(string $id): int
{
    return (int) db_value('SELECT current_lot_id FROM ca_auctions WHERE id = ?', [$id]);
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

expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 10), 'not open', 'no bidding before the start');

// ------------------------------------------------------------------ live bidding
start_auction($id);
expect_error(fn () => save_setup($id, $setup), 'locked', 'setup locked once started');
$s = state($id);
check($s['auction']['status'] === 'live' && $s['lot'] === null, 'started, first player not up yet');
$s = run_clock($id);
check($s['lot'] !== null && $s['lot']['status'] === 'open', 'first player is up after the start countdown');
check($s['lot']['player']['fields'][0] === ['Rank', 'Quark ' . substr($s['lot']['player']['name'], 7)], 'player card shows chosen columns');

expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 5), 'lowest bid', 'bid below minimum refused');
place_live_bid($id, $alpha, open_lot($id), 10);
expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 20), 'already hold', 'cannot outbid yourself');
expect_error(fn () => place_live_bid($id, $bravo, open_lot($id), 12), 'lowest bid you can make now is 15', 'increment enforced');
expect_error(fn () => place_live_bid($id, $bravo, open_lot($id), 150), 'most you can bid is 90', 'cannot bid into the reserve for other open slots');
advance(15000);
place_live_bid($id, $bravo, open_lot($id), 15);
$s = state($id);
check($s['lot']['ends_at'] === $GLOBALS['CA_FAKE_NOW'] + 10000, 'a late bid resets the clock to the reset time');
check($s['lot']['top_bid'] === 15 && $s['lot']['top_captain'] === $bravo, 'top bid tracked');
$firstPlayer = $s['lot']['player']['name'];

$s = run_clock($id);
check($s['lot']['status'] === 'sold', 'player sold when the clock runs out');
$bravoState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $bravo))[0];
check($bravoState['tokens'] === 85 && $bravoState['roster'][0]['name'] === $firstPlayer && $bravoState['roster'][0]['price'] === 15, 'winner charged and player on the roster');
expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 50), 'closed', 'no bids during the SOLD pause');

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
expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 10), 'paused', 'no bidding while paused');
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
place_live_bid($id, $alpha, open_lot($id), 40);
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
            place_live_bid($id, $alpha, open_lot($id), 10);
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
// Passes shown (hide_passes off) so captains get the 'sealed' events, without amounts. Hidden passes are tested further down.
[$created, $setup] = setup_auction('sealed', 4, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'intermission_seconds' => 5, 'hide_passes' => 0]);
$id = $created['id'];
[$alpha, $bravo, $charlie] = array_map(fn ($c) => $c['id'], $setup['captains']);
start_auction($id);
$s = run_clock($id);
check($s['lot']['mode'] === 'sealed' && $s['lot']['status'] === 'open', 'sealed lot open');
place_sealed_bid($id, $alpha, open_lot($id), 20);
advance(1000);
place_sealed_bid($id, $bravo, open_lot($id), 30);
$asCharlie = state($id, $charlie);
check($asCharlie['lot']['bids'] === [] && count($asCharlie['lot']['decided']) === 2 && $asCharlie['lot']['my_bid'] === null, 'sealed amounts hidden from other captains');
$asAlpha = state($id, $alpha);
check($asAlpha['lot']['my_bid'] === 20, 'a captain sees their own sealed bid');
$hidden = auction_history($id, ['role' => 'captain', 'captain_id' => $charlie]);
check(!in_array('reveal', array_column($hidden['events'], 'type'), true), 'history hides an open sealed lot');
$openAmounts = fn (array $events) => array_values(array_column(array_filter($events, fn ($e) => $e['type'] === 'sealed'), 'amount'));
check($openAmounts($hidden['events']) === [null, null] && $openAmounts($asCharlie['feed']) === [null, null], 'open lot: no sealed amount reaches a captain');
check($openAmounts(state($id)['feed']) === [30, 20], 'open lot: the organiser sees the amounts');
expect_error(fn () => place_sealed_bid($id, $charlie, open_lot($id), 5), 'minimum', 'sealed minimum enforced');
advance(1000);
place_sealed_bid($id, $alpha, open_lot($id), 30); // ties Bravo but later -> Bravo wins
advance(1000);
place_sealed_bid($id, $charlie, open_lot($id), null); // pass; everyone has decided -> reveal now
$sealedAmounts = fn (array $events) => array_values(array_column(array_filter($events, fn ($e) => $e['type'] === 'sealed'), 'amount'));
check($sealedAmounts(state($id)['feed']) === [30, 30, 20], 'organiser feed shows every sealed amount, changed bids included');
check($sealedAmounts(auction_history($id, organiser())['events']) === [20, 30, 30], 'organiser bid log shows every sealed amount');
foreach ([$alpha, $charlie] as $viewer) {
    check($sealedAmounts(state($id, $viewer)['feed']) === [null, null, null], 'captains never get sealed amounts in the feed');
    check($sealedAmounts(auction_history($id, ['role' => 'captain', 'captain_id' => $viewer])['events']) === [null, null, null], 'captains never get sealed amounts in the bid log');
}
$s = state($id);
check($s['lot']['status'] === 'sold' && $s['lot']['top_captain'] === $bravo && $s['lot']['top_bid'] === 30, 'sealed: highest wins, earliest wins a tie, early reveal when all decided');
check(count(array_filter($s['lot']['bids'], fn ($b) => $b['amount'] !== null)) === 2, 'bids revealed after the close');

// ------------------------------------------------------------------ replacing a sealed bid, and late bids
[$created, $setup] = setup_auction('sealed', 6, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'intermission_seconds' => 5]);
$lateId = $created['id'];
[$a, $b] = array_map(fn ($c) => $c['id'], $setup['captains']);
start_auction($lateId);
run_clock($lateId);
$firstLot = open_lot($lateId);
place_sealed_bid($lateId, $a, $firstLot, 50);
expect_error(fn () => place_sealed_bid($lateId, $a, $firstLot, 5), 'minimum', 'a refused bid is not saved');
check(state($lateId, $a)['lot']['my_bid'] === 50, 'the old sealed bid stands when the new one is refused');
place_sealed_bid($lateId, $a, $firstLot, 30);
check(state($lateId, $a)['lot']['my_bid'] === 30, 'a lower sealed bid replaces the higher one, nothing is added up');
advance(1000);
place_sealed_bid($lateId, $b, $firstLot, 40);
$late = run_clock($lateId);
check($late['lot']['status'] === 'sold' && $late['lot']['top_captain'] === $b && $late['lot']['top_bid'] === 40, 'only the last sealed bid counts at the reveal');
expect_error(fn () => place_sealed_bid($lateId, $a, $firstLot, 60), 'closed', 'no sealed bid once the player is sold');
run_clock($lateId);
check(open_lot($lateId) !== $firstLot, 'the next player is a different lot');
expect_error(fn () => place_sealed_bid($lateId, $a, $firstLot, 60), 'that player has closed', 'a late sealed bid never lands on the next player');
expect_error(fn () => place_sealed_bid($lateId, $a, $firstLot, null), 'that player has closed', 'a late pass never lands on the next player');
$asA = state($lateId, $a)['lot'];
check($asA['my_bid'] === null && !$asA['my_passed'] && $asA['decided'] === [], 'late bids leave nothing on the next player');

// ------------------------------------------------------------------ sealed: pause on a tie, hidden passes
$sealedState = $s;   // the token reserve checks below carry on from the sealed auction above
check(auction_settings(['settings' => '{}'])['hide_passes'] === 1 && auction_settings(['settings' => '{}'])['tie_pause'] === 0, 'passes hidden and tie pause off by default');
[$created, $setup] = setup_auction('sealed', 8, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'intermission_seconds' => 5, 'tie_pause' => 1, 'step_zero' => 1, 'pool_always' => 1]);
$tieId = $created['id'];
[$ta, $tb, $tc] = array_map(fn ($c) => $c['id'], $setup['captains']);
check($setup['settings']['tie_pause'] === 1 && $setup['settings']['step_zero'] === 1 && $setup['settings']['pool_always'] === 1, 'new options are saved');
start_auction($tieId);
run_clock($tieId);
$tieLot = open_lot($tieId);
place_sealed_bid($tieId, $ta, $tieLot, 30);
advance(1000);
place_sealed_bid($tieId, $tb, $tieLot, 30);
advance(1000);
place_sealed_bid($tieId, $tc, $tieLot, null);   // everyone decided, top two tie -> pause instead of first-bid-wins
$s = state($tieId);
check($s['auction']['status'] === 'paused' && $s['lot']['status'] === 'open' && $s['lot']['id'] === $tieLot, 'tie: the auction pauses with the player still up');
check($s['lot']['tie']['captains'] === [$ta, $tb] && $s['lot']['tie']['amount'] === 30, 'tie: the organiser sees who tied and for how much');
$tieEvents = array_values(array_filter($s['feed'], fn ($e) => $e['type'] === 'tie'));
check(count($tieEvents) === 1 && $tieEvents[0]['amount'] === 30 && $tieEvents[0]['note'] === 'Alpha, Bravo', 'tie: the organiser feed names the tied captains');
$asC = state($tieId, $tc);
check($asC['lot']['tie']['captains'] === [] && $asC['lot']['tie']['amount'] === null && !$asC['lot']['tie']['me'], 'tie: other captains only learn there is a tie');
$capTie = array_values(array_filter($asC['feed'], fn ($e) => $e['type'] === 'tie'));
check(count($capTie) === 1 && $capTie[0]['amount'] === null && $capTie[0]['note'] === null, 'tie: captains never get the amount or names in the feed');
check(state($tieId, $tb)['lot']['tie']['me'] === true, 'tie: a tied captain is told they are in it');
// Hidden passes: captains see "made their choice", the organiser sees the pass.
$types = fn (array $events) => array_values(array_unique(array_column($events, 'type')));
check(!in_array('pass', $types($asC['feed']), true) && !in_array('sealed', $types($asC['feed']), true) && in_array('decided', $types($asC['feed']), true), 'hidden passes: captains see only "made their choice" in the feed');
$capHistory = auction_history($tieId, ['role' => 'captain', 'captain_id' => $ta]);
check(!in_array('pass', $types($capHistory['events']), true) && in_array('decided', $types($capHistory['events']), true), 'hidden passes: captains see no pass in the history');
check(in_array('pass', $types($s['feed']), true) && in_array('pass', $types(auction_history($tieId, organiser())['events']), true), 'hidden passes: the organiser log keeps every pass');
// Resume: bidding reopens, nobody wins early, the clock decides.
organiser_control($tieId, 'resume');
advance(1000);
place_sealed_bid($tieId, $tb, $tieLot, 40);
check(state($tieId)['lot']['status'] === 'open', 'after a tie pause a changed bid does not reveal early');
$s = run_clock($tieId);
check($s['lot']['status'] === 'sold' && $s['lot']['top_captain'] === $tb && $s['lot']['top_bid'] === 40, 'after Resume the higher changed bid wins when the clock runs out');
$asA = state($tieId, $ta);
check(count(array_filter($asA['lot']['bids'], fn ($b) => $b['amount'] === null)) === 0 && count($asA['lot']['bids']) === 2, 'hidden passes: revealed bids show captains no pass');
check(count(array_filter(state($tieId)['lot']['bids'], fn ($b) => $b['amount'] === null)) === 1, 'the organiser still sees the pass among the revealed bids');
// Sell now settles a tie: whoever bid first wins.
run_clock($tieId);
$tieLot = open_lot($tieId);
place_sealed_bid($tieId, $tc, $tieLot, 25);
advance(1000);
place_sealed_bid($tieId, $ta, $tieLot, 25);
advance(1000);
place_sealed_bid($tieId, $tb, $tieLot, null);
check(state($tieId)['auction']['status'] === 'paused', 'second tie pauses too');
organiser_control($tieId, 'sell');
$s = state($tieId);
check($s['lot']['status'] === 'sold' && $s['lot']['top_captain'] === $tc && $s['lot']['top_bid'] === 25, 'Sell now on a tie: the first to bid wins');
// Still tied after a Resume: it pauses again, then Skip sends the player back.
organiser_control($tieId, 'resume');
run_clock($tieId);
$tieLot = open_lot($tieId);
place_sealed_bid($tieId, $ta, $tieLot, 20);
place_sealed_bid($tieId, $tc, $tieLot, 20);
place_sealed_bid($tieId, $tb, $tieLot, null);
organiser_control($tieId, 'resume');
$s = run_clock($tieId);
check($s['auction']['status'] === 'paused' && $s['lot']['id'] === $tieLot && $s['lot']['status'] === 'open', 'still tied when the clock runs out: pauses again');
organiser_control($tieId, 'skip');
$s = state($tieId);
check($s['lot']['status'] === 'skipped', 'Skip on a tie sends the player to the back of the queue');
// Finish settles an open tie instead of pausing.
[$created, $setup] = setup_auction('sealed', 4, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'tie_pause' => 1]);
$finId = $created['id'];
[$fa, $fb, $fc] = array_map(fn ($c) => $c['id'], $setup['captains']);
start_auction($finId);
run_clock($finId);
place_sealed_bid($finId, $fa, open_lot($finId), 15);
place_sealed_bid($finId, $fb, open_lot($finId), 15);
place_sealed_bid($finId, $fc, open_lot($finId), null);
organiser_control($finId, 'finish');
$s = state($finId);
// The hand-out after Finish may give Alpha a free player too, so look for the sale anywhere on each roster.
$paid15 = fn (int $c) => in_array(15, array_column(captain_state($s, $c)['roster'], 'price'), true);
check($s['auction']['status'] === 'finished' && $paid15($fa) && !$paid15($fb), 'Finish on an open tie: the first to bid wins, no pause');
// The tie wheel: off unless chosen; when on, one of the tied captains wins at random at the tied price.
[$created, $setup] = setup_auction('sealed', 3, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'tie_pause' => 1]);
$noWheel = $created['id'];
[$na, $nb, $nc] = array_map(fn ($c) => $c['id'], $setup['captains']);
check($setup['settings']['tie_wheel'] === 0, 'tie wheel is off by default');
start_auction($noWheel);
run_clock($noWheel);
place_sealed_bid($noWheel, $na, open_lot($noWheel), 15);
place_sealed_bid($noWheel, $nb, open_lot($noWheel), 15);
place_sealed_bid($noWheel, $nc, open_lot($noWheel), null);
expect_error(fn () => organiser_control($noWheel, 'wheel'), 'not switched on', 'no wheel unless it was chosen in setup');
[$created, $setup] = setup_auction('sealed', 6, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'intermission_seconds' => 5, 'tie_pause' => 1, 'tie_wheel' => 1],
    array_map(fn ($n) => ['name' => $n], ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot']));
$wheelId = $created['id'];
$w = array_map(fn ($c) => $c['id'], $setup['captains']);
check($setup['settings']['tie_wheel'] === 1, 'tie wheel setting is saved');
start_auction($wheelId);
run_clock($wheelId);
expect_error(fn () => organiser_control($wheelId, 'wheel'), 'no tie', 'no wheel while nothing is tied');
$wheelLot = open_lot($wheelId);
foreach ([0, 1, 2, 3] as $i) {
    place_sealed_bid($wheelId, $w[$i], $wheelLot, 20);
    advance(500);
}
place_sealed_bid($wheelId, $w[4], $wheelLot, 12);
place_sealed_bid($wheelId, $w[5], $wheelLot, null);
check(state($wheelId)['auction']['status'] === 'paused', 'four-way tie pauses');
$spunAt = now_ms();
organiser_control($wheelId, 'wheel');
$s = state($wheelId);
$tiedFour = [$w[0], $w[1], $w[2], $w[3]];
check($s['lot']['status'] === 'sold' && in_array($s['lot']['top_captain'], $tiedFour, true) && $s['lot']['top_bid'] === 20, 'wheel: one of the tied captains wins at the tied price');
check($s['auction']['status'] === 'live' && $s['auction']['next_lot_at'] === $spunAt + CA_WHEEL_MS + 5000, 'wheel: the auction carries on after the spin and the usual pause');
check(captain_state($s, $s['lot']['top_captain'])['tokens'] === 80, 'wheel: the winner pays the tied bid');
$asLow = state($wheelId, $w[4]);
check($asLow['lot']['wheel']['captains'] === $tiedFour && $asLow['lot']['wheel']['winner'] === $s['lot']['top_captain'] && $asLow['lot']['wheel']['ms'] === CA_WHEEL_MS, 'wheel: every captain gets who was on the wheel and who won');
$wheelEvents = array_values(array_filter($asLow['feed'], fn ($e) => $e['type'] === 'wheel'));
check(count($wheelEvents) === 1 && $wheelEvents[0]['captain'] === $s['lot']['top_captain'] && $wheelEvents[0]['note'] === 'Alpha, Bravo, Charlie, Delta', 'wheel: the feed says who the wheel picked and who was on it');
expect_error(fn () => organiser_control($wheelId, 'wheel'), 'no tie', 'the wheel cannot spin twice');
// Many spins: every tied captain can win (random, not first bid).
$winners = [];
for ($i = 0; $i < 40; $i++) {
    [$created, $setup] = setup_auction('sealed', 3, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'sealed_seconds' => 30, 'tie_pause' => 1, 'tie_wheel' => 1]);
    $rid = $created['id'];
    $r = array_map(fn ($c) => $c['id'], $setup['captains']);
    start_auction($rid);
    run_clock($rid);
    place_sealed_bid($rid, $r[0], open_lot($rid), 10);
    advance(100);
    place_sealed_bid($rid, $r[1], open_lot($rid), 10);
    advance(100);
    place_sealed_bid($rid, $r[2], open_lot($rid), 10);
    organiser_control($rid, 'wheel');
    $winners[array_search(state($rid)['lot']['top_captain'], $r, true)] = true;
}
check(count($winners) === 3, 'wheel: over many spins every tied captain wins sometimes');
$s = $sealedState;

[$created, $setup] = setup_auction('live', 6, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'increment' => 5]);
$lateId = $created['id'];
$a = $setup['captains'][0]['id'];
start_auction($lateId);
run_clock($lateId);
$firstLot = open_lot($lateId);
run_clock($lateId);
run_clock($lateId);
expect_error(fn () => place_live_bid($lateId, $a, $firstLot, 20), 'that player has closed', 'a late live bid never lands on the next player');
check(state($lateId)['lot']['top_bid'] === null, 'the next player still has no bid');
place_live_bid($lateId, $a, open_lot($lateId), 20);
check(state($lateId)['lot']['top_bid'] === 20, 'a bid for the player who is up counts');

// ------------------------------------------------------------------ token reserve for open slots
$bravoState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $bravo))[0];
$alphaState = array_values(array_filter($s['captains'], fn ($c) => $c['id'] === $alpha))[0];
check($alphaState['max_bid'] === 90, 'max bid keeps the minimum bid back for each other open slot');
check($bravoState['max_bid'] === 70, 'last open slot: max bid is every token left');
$s = run_clock($id);
check($s['lot']['status'] === 'open', 'next sealed lot open');
expect_error(fn () => place_sealed_bid($id, $alpha, open_lot($id), 95), 'most you can bid is 90', 'sealed bid cannot eat the reserve');
place_sealed_bid($id, $alpha, open_lot($id), 90);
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

// ------------------------------------------------------------------ a detail (rank) next to each captain
$infoInput = fn (array $settings) => [
    'title' => 'Captain rank', 'settings' => $settings + ['start_tokens' => 100, 'team_size' => 1, 'min_bid' => 10],
    'columns' => ['labels' => ['Name', 'Current Rank'], 'name_index' => 0, 'visible' => [1]],
    'players' => [['cells' => ['P1', 'Gold']], ['cells' => ['P2', 'Silver']]],
    'captains' => [['name' => 'Alpha', 'info' => 'Gold 2'], ['name' => 'Bravo', 'info' => str_repeat('x', 200)]],
];
$infoId = create_auction('Captain rank')['id'];
$setup = save_setup($infoId, $infoInput(['captain_info' => 1, 'captain_column' => 1]));
check($setup['captains'][0]['info'] === 'Gold 2' && mb_strlen($setup['captains'][1]['info']) === 80, 'setup keeps each captain\'s detail, cut to 80 characters');
$s = state($infoId, $setup['captains'][1]['id']);
check($s['captains'][0]['info'] === 'Gold 2' && $s['auction']['captain_label'] === 'Current Rank', 'everyone sees the detail and what it is called');
$h = auction_history($infoId, organiser());
check($h['captains'][0]['info'] === 'Gold 2' && $h['auction']['captain_label'] === 'Current Rank', 'the results have it too');
$input = $infoInput(['captain_info' => 1, 'captain_column' => 7]);
$input['captains'][0] = ['id' => $setup['captains'][0]['id'], 'name' => 'Alpha', 'info' => 'Gold 1'];
save_setup($infoId, $input);
$s = state($infoId);
check($s['captains'][0]['info'] === 'Gold 1' && $s['auction']['captain_label'] === '', 'saving again updates it; a column that is not there means no label');
save_setup($infoId, $infoInput(['captain_column' => 1]));
check(state($infoId)['captains'][0]['info'] === '' && state($infoId)['auction']['captain_label'] === '' && auction_history($infoId, organiser())['captains'][0]['info'] === '', 'off by default: nothing is sent');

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
expect_error(fn () => place_live_bid($id, $alpha, open_lot($id), 35), 'most you can bid on one player is 30', 'bid over the cap refused');
place_live_bid($id, $alpha, open_lot($id), 30);
expect_error(fn () => place_live_bid($id, $bravo, open_lot($id), 70), 'cap of 45 plus your overdraft of 20', 'overdraft limited to the budget');
place_live_bid($id, $bravo, open_lot($id), 60);
organiser_control($id, 'reject');
$s = state($id);
check($s['lot']['top_captain'] === $alpha && $s['lot']['top_bid'] === 30, 'reject puts the previous bid back on top');
check($s['feed'][0]['type'] === 'reject' && $s['feed'][0]['captain'] === $bravo && $s['feed'][0]['amount'] === 60, 'rejection is in the public feed');
place_live_bid($id, $bravo, open_lot($id), 60);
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
expect_error(fn () => place_live_bid($id, $bravo, open_lot($id), 50), 'most you can bid on one player is 45', 'cap applies again after the overdraft is used');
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
place_live_bid($id, $alpha, open_lot($id), 10);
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

// ------------------------------------------------------------------ player list for captains
// The retention tests below reuse the finished sub-pool auction ($id): keep it.
$subPoolId = $id;
// Off by default: captains are refused, the organiser can still look.
[$created, $setup] = setup_auction('live', 10, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10]);
$id = $created['id'];
$alphaId = (int) $setup['captains'][0]['id'];
$asAlpha = ['role' => 'captain', 'captain_id' => $alphaId];
check(get_setup($id)['settings']['player_list'] === 0, 'player list is off by default');
check(get_setup($id)['flyer'] === null, 'no flyer key while the list is off');
check(state($id)['auction']['flyer'] === null, 'room state has no flyer key while the list is off');
expect_error(fn () => player_pool($id, $asAlpha), 'not shared', 'captain refused while the list is off');
expect_error(fn () => set_captain_stars($id, $alphaId, ['Player 1']), 'not shared', 'no stars while the list is off');
expect_error(fn () => player_pool($id, ['role' => 'flyer']), 'not shared', 'flyer link refused while the list is off');
check(count(player_pool($id, organiser())['players']) === 10, 'organiser can always see the list');

// Switched on: names A to Z, only the columns captains see, no ids or queue positions.
[$created, $setup] = setup_auction('live', 10, ['start_tokens' => 100, 'team_size' => 2, 'min_bid' => 10, 'player_list' => 1]);
$id = $created['id'];
$alphaId = (int) $setup['captains'][0]['id'];
$asAlpha = ['role' => 'captain', 'captain_id' => $alphaId];
check(get_setup($id)['settings']['player_list'] === 1, 'player list setting saved');
$flyer = get_setup($id)['flyer'];
check(is_string($flyer) && preg_match('/^[a-f0-9]{24}$/', $flyer) === 1, 'flyer key is 24 hex characters');
check($flyer === flyer_key($id), 'setup carries the flyer key');
check(state($id, $alphaId)['auction']['flyer'] === $flyer, 'room state carries the flyer key when on');
check(is_flyer_key($id, $flyer), 'real flyer key accepted');
check(!is_flyer_key($id, str_repeat('0', 24)), 'wrong flyer key refused');
check(!is_flyer_key($id, $created['key']), 'organiser key is not a flyer key');
check(flyer_key($id) !== flyer_key(create_auction('Other')['id']), 'each auction has its own flyer key');

$pool = player_pool($id, $asAlpha);
$names = array_column($pool['players'], 'name');
$expected = $names;
usort($expected, 'strnatcasecmp');
check($names === $expected && $names[0] === 'Player 1' && $names[9] === 'Player 10', 'players listed A to Z, natural order');
$labelsSeen = function (array $pool): array {
    $labels = [];
    foreach ($pool['players'] as $p) {
        foreach ($p['fields'] as $f) {
            $labels[$f[0]] = true;
        }
    }
    return $labels;
};
$orgLabels = $labelsSeen(player_pool($id, organiser()));
check(!isset($orgLabels['Timestamp']), 'hidden column never sent');
check(isset($orgLabels['Rank']) && isset($orgLabels['Notes']), 'organiser sees every visible column');
check(!array_filter($pool['players'], fn ($p) => $p['full']), 'captains do not get full details before drafting');
check($labelsSeen($pool) === ['Rank' => true, 'Notes' => true], 'captains see the same columns as the player card in the auction');
check(!isset($pool['labels']), 'column names are not listed for captains');

// Game ID column: guessed from the labels, contact columns never count.
check(guess_id_column(['Name', 'Discord ID', 'ING Player ID'], 0) === 2, 'game ID guess skips Discord ID');
check(guess_id_column(['Name', 'Email', 'Rank'], 0) === -1, 'no game ID column guessed when none fits');
check(guess_id_column(['UID', 'Name'], 1) === 0, 'UID counts as a game ID');
// Pretend Notes is the game ID column: captains get it first, the flyer gets only that one detail.
$cols = json_decode((string) db_value('SELECT columns_json FROM ca_auctions WHERE id = ?', [$id]), true);
$cols['id_index'] = 3;
db_exec('UPDATE ca_auctions SET columns_json = ? WHERE id = ?', [json_encode($cols), $id]);
$pool = player_pool($id, $asAlpha);
check(array_column($pool['players'][0]['fields'], 0) === ['Notes', 'Rank'], 'captains get the game ID first, then the other card columns');
check($labelsSeen(player_pool($id, ['role' => 'flyer', 'captain_id' => null])) === ['Notes' => true], 'flyer shows only the game ID');
check($pool['id_label'] === 'Notes', 'game ID label sent');
// flyer_details: the flyer gets what captains get (game ID first, the card columns), never full details.
$flyerSettings = json_decode((string) db_value('SELECT settings FROM ca_auctions WHERE id = ?', [$id]), true);
check(($flyerSettings['flyer_details'] ?? 0) === 0, 'flyer details are off by default');
$flyerSettings['flyer_details'] = 1;
db_exec('UPDATE ca_auctions SET settings = ? WHERE id = ?', [json_encode($flyerSettings), $id]);
$flyerPool = player_pool($id, ['role' => 'flyer', 'captain_id' => null]);
check(array_column($flyerPool['players'][0]['fields'], 0) === ['Notes', 'Rank'], 'flyer details: game ID first, then the card columns');
check(!array_filter($flyerPool['players'], fn ($p) => $p['full']), 'flyer details are never full details');
// A Discord column is shown to the organiser but never in a captain's list.
$discordCols = $cols;
$discordCols['labels'][2] = 'Discord Username';
db_exec('UPDATE ca_auctions SET columns_json = ? WHERE id = ?', [json_encode($discordCols), $id]);
check($labelsSeen(player_pool($id, $asAlpha)) === ['Notes' => true], 'captains never get the Discord column in the list');
check($labelsSeen(player_pool($id, ['role' => 'flyer', 'captain_id' => null])) === ['Notes' => true], 'flyer details never include the Discord column');
check(isset($labelsSeen(player_pool($id, organiser()))['Discord Username']), 'organiser still sees the Discord column');
$flyerSettings['flyer_details'] = 0;
db_exec('UPDATE ca_auctions SET settings = ? WHERE id = ?', [json_encode($flyerSettings), $id]);
$cols['id_index'] = 2;
db_exec('UPDATE ca_auctions SET columns_json = ? WHERE id = ?', [json_encode($cols), $id]);
$pool = player_pool($id, $asAlpha);

// Stars: picked by each captain before the start, saved on the server, only ever sent back to that captain.
check($pool['starred'] === [], 'a captain starts with no stars');
$saved = set_captain_stars($id, $alphaId, ['Player 3', 'Player 7', 'Player 3', 'Nobody', 42]);
check($saved === ['Player 3', 'Player 7'], 'stars keep only real players, once each');
check(player_pool($id, $asAlpha)['starred'] === ['Player 3', 'Player 7'], 'stars come back to that captain');
$betaId = (int) $setup['captains'][1]['id'];
check(player_pool($id, ['role' => 'captain', 'captain_id' => $betaId])['starred'] === [], 'other captains never see them');
check(player_pool($id, organiser())['starred'] === null, 'organiser gets no stars');
check(player_pool($id, ['role' => 'flyer', 'captain_id' => null])['starred'] === null, 'flyer gets no stars');
set_captain_stars($id, $alphaId, ['Player 7']);
check(player_pool($id, $asAlpha)['starred'] === ['Player 7'], 'unstarring saves');
$leaks = array_filter($pool['players'], fn ($p) => isset($p['id']) || isset($p['queue_pos']) || isset($p['cells']));
check(!$leaks, 'no ids, queue positions or raw cells in the list');
check(!array_filter($pool['players'], fn ($p) => $p['status'] !== 'waiting'), 'everyone is available before the start');
check($pool['flyer'] === $flyer, 'captains get the flyer link to share');
check(player_pool($id, ['role' => 'flyer', 'captain_id' => null])['flyer'] === null, 'flyer viewers do not get the key echoed back');

// During the auction: the open lot shows as up; a sale shows the team and price.
start_auction($id);
$s = run_clock($id);
$upName = $s['lot']['player']['name'];
$up = array_values(array_filter(player_pool($id, $asAlpha)['players'], fn ($p) => $p['status'] === 'up'));
check(count($up) === 1 && $up[0]['name'] === $upName, 'player on the block shows as up');
place_live_bid($id, $alphaId, open_lot($id), 25);
$s = run_clock($id);
$sold = array_values(array_filter(player_pool($id, $asAlpha)['players'], fn ($p) => $p['name'] === $upName))[0];
check($sold['status'] === 'sold' && $sold['captain'] === $alphaId && $sold['price'] === 25, 'sold player shows team and price');
check($sold['full'] && isset($labelsSeen(['players' => [$sold]])['Notes']), 'drafting captain unlocks every detail of their pick');
$asBeta = ['role' => 'captain', 'captain_id' => (int) $setup['captains'][1]['id']];
$soldForBeta = array_values(array_filter(player_pool($id, $asBeta)['players'], fn ($p) => $p['name'] === $upName))[0];
check(!$soldForBeta['full'] && $labelsSeen(['players' => [$soldForBeta]]) === ['Rank' => true, 'Notes' => true], 'other captains still see only the card columns of that pick');
$soldForFlyer = array_values(array_filter(player_pool($id, ['role' => 'flyer', 'captain_id' => null])['players'], fn ($p) => $p['name'] === $upName))[0];
check(!$soldForFlyer['full'] && count($soldForFlyer['fields']) === 1, 'flyer never unlocks details');
$waiting = array_filter(player_pool($id, $asAlpha)['players'], fn ($p) => $p['status'] === 'waiting');
check(!array_filter($waiting, fn ($p) => array_key_exists('price', $p) && $p['price'] !== null), 'waiting players carry no price');
check(player_pool($id, $asAlpha)['starred'] === ['Player 7'], 'stars carry into the live auction');
organiser_control($id, 'finish');
expect_error(fn () => set_captain_stars($id, $alphaId, []), 'finished', 'no star changes after the finish');
$id = $subPoolId;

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

echo "- contact columns on the block\n";
$cols = ['labels' => ['Name', 'Discord Username', 'ING Player ID', 'E-mail', 'Peak Rank'], 'visible' => [1, 2, 3, 4]];
$cells = ['Hollow', 'hollow_dc', '4598211', 'h@example.test', 'Superstring'];
$capFields = array_column(lot_fields($cols, $cells, false), 0);
$orgFields = array_column(lot_fields($cols, $cells, true), 0);
check($capFields === ['ING Player ID', 'Peak Rank'], 'captains never see Discord or e-mail on the player up for bids');
check(in_array('Discord Username', $orgFields, true) && count($orgFields) === 4, 'the organiser still sees every chosen column on the block');
check(!is_contact_label('ING Player ID') && is_contact_label('discord') && is_contact_label('Phone number'), 'contact columns are spotted by their label');

echo "- selling items: words, unsold items, tokens held back\n";
$plain = clean_settings([]);
check($plain['item_sale'] === 0 && $plain['free_fill'] === 1 && $plain['hold_back'] === 1, 'auctions saved before these options keep the hand-out and the held-back tokens');
check(say($plain, 'Every player and captain on %s', 'Team Player') === 'Every player and captain on Team Player', 'the usual words are left alone');
$sale = clean_settings(['item_sale' => 1]);
check(say($sale, 'A player, the captain\'s Team and two Players on %s', 'Record Player 5% off') === 'An item, the bidder\'s Collection and two Items on Record Player 5% off', 'item words fit a/an, plurals and capitals, and never touch a name');
$own = clean_settings(['item_sale' => 1, 'words' => ['player' => ' Horse ', 'captain' => 'NFT <b>fan</b>', 'captains' => '', 'teams' => 'stables', 'evil' => 'x']]);
check($own['words'] === ['player' => 'horse', 'players' => 'horses', 'captain' => 'NFT bfanb', 'captains' => 'NFT bfanbs', 'team' => '', 'teams' => ''], 'own words are cleaned, get a plural, and fall back in pairs');
check(say($own, 'An auction can hold up to %d players per team.', 500) === 'An auction can hold up to 500 horses per collection.', 'own words mix with the item words');
check(clean_settings(['words' => 'nope'])['words']['player'] === '', 'words that are not a list are ignored');

$sell = function (array $settings, int $sales, string $mode = 'live') {
    [$made, $setup] = setup_auction($mode, 9, $settings + ['start_tokens' => 100, 'team_size' => 4, 'min_bid' => 10, 'increment' => 5, 'sub_column' => 3]);
    start_auction($made['id']);
    $who = (int) $setup['captains'][0]['id'];
    for ($i = 0, $sold = 0; $i < 60; $i++) {
        $now = run_clock($made['id']);
        if ($now['auction']['status'] === 'finished') {
            break;
        }
        if ($sold < $sales && $now['lot'] && $now['lot']['status'] === 'open') {
            $mode === 'live' ? place_live_bid($made['id'], $who, open_lot($made['id']), 10) : place_sealed_bid($made['id'], $who, open_lot($made['id']), 10);
            $sold++;
        }
    }
    $by = [];
    foreach (db_all('SELECT status, COUNT(*) AS n FROM ca_players WHERE auction_id = ? GROUP BY status', [$made['id']]) as $row) {
        $by[$row['status']] = (int) $row['n'];
    }
    return [$now['auction']['status'], $by, $setup, $made['id']];
};
[$status, $by] = $sell([], 3);
check($status === 'finished' && ($by['sold'] ?? 0) === 3 && ($by['free'] ?? 0) === 6, 'by default leftovers are still handed out free');
foreach (['live', 'sealed'] as $mode) {
    [$status, $by, $setup, $saleId] = $sell(['free_fill' => 0, 'item_sale' => 1], 3, $mode);
    check($status === 'finished' && ($by['sold'] ?? 0) === 3 && ($by['undrafted'] ?? 0) === 6 && !isset($by['free']), "{$mode}: leftovers stay unsold when the organiser chose that");
}
check($setup['settings']['sub_column'] === -1, 'substitutes are off when leftovers stay unsold');
check($setup['captains'][0]['team'] === 'Collection Alpha', 'the default team name uses the auction\'s word');
$history = auction_history($saleId, organiser());
check($history['events'][0]['note'] === '9 items, 3 bidders, sealed bidding', 'the log is written in the auction\'s words');
check(auction_summary($saleId, organiser())['item_sale'] === 1 && player_pool($saleId, organiser())['item_sale'] === 1, 'past auctions and the player list get the words too');
[$made, $setup] = setup_auction('live', 9, ['free_fill' => 0, 'start_tokens' => 100, 'team_size' => 4, 'min_bid' => 10]);
start_auction($made['id']);
run_clock($made['id']);
organiser_control($made['id'], 'finish');
check((int) db_value("SELECT COUNT(*) FROM ca_players WHERE auction_id = ? AND status = 'undrafted'", [$made['id']]) === 9, 'pressing Finish leaves them unsold too');

$tight = ['start_tokens' => 100, 'team_size' => 20, 'min_bid' => 10, 'increment' => 10, 'item_sale' => 1, 'free_fill' => 0];
expect_error(fn () => setup_auction('live', 6, $tight), 'Each bidder needs at least 200 starting tokens', 'with tokens held back, a full set must be affordable');
expect_error(fn () => setup_auction('live', 6, ['start_tokens' => 5, 'hold_back' => 0] + $tight), 'at least the minimum bid', 'nobody can start with less than one bid');
[$made, $setup] = setup_auction('live', 6, ['hold_back' => 0] + $tight);
start_auction($made['id']);
run_clock($made['id']);
[$first, $second, $third] = array_map(fn ($c) => (int) $c['id'], $setup['captains']);
check(captain_state(state($made['id'], $first), $first)['max_bid'] === 100, 'nothing held back: the max bid is every token');
expect_error(fn () => place_live_bid($made['id'], $first, open_lot($made['id']), 101), 'only have 100 tokens', 'still never more than they have');
place_live_bid($made['id'], $first, open_lot($made['id']), 100);
run_clock($made['id']);
run_clock($made['id']);
check(captain_state(state($made['id']), $first)['tokens'] === 0, 'they can spend it all on one item');
expect_error(fn () => place_live_bid($made['id'], $first, open_lot($made['id']), 10), 'tokens', 'and then cannot bid again');
place_live_bid($made['id'], $second, open_lot($made['id']), 100);
run_clock($made['id']);
run_clock($made['id']);
place_live_bid($made['id'], $third, open_lot($made['id']), 95);
run_clock($made['id']);
check(run_clock($made['id'])['auction']['status'] === 'finished', 'the auction ends once nobody can afford the minimum bid');
[$made, $setup] = setup_auction('live', 6, ['hold_back' => 0, 'max_bid_pct' => 30] + $tight);
expect_error(function () use ($made, $setup) {
    start_auction($made['id']);
    run_clock($made['id']);
    place_live_bid($made['id'], (int) $setup['captains'][0]['id'], open_lot($made['id']), 40);
}, 'on one item is 30 (30% of', 'the max bid per item still applies');
organiser_control($made['id'], 'finish');

echo "- last-round warning, keep going, captains pick the leftovers, higher minimum\n";
$plain = clean_settings([]);
check($plain['end_on_dry_round'] === 1 && $plain['pick_leftovers'] === 0 && $plain['floor_column'] === -1 && $plain['floor_bid'] === 0 && $plain['floor_value'] === '', 'the new options are off by default');
$base = ['start_tokens' => 100, 'team_size' => 4, 'min_bid' => 10, 'increment' => 5];
$roundNo = fn (string $id) => (int) db_value('SELECT round_no FROM ca_auctions WHERE id = ?', [$id]);
$statusCount = fn (string $id, string $status) => (int) db_value('SELECT COUNT(*) FROM ca_players WHERE auction_id = ? AND status = ?', [$id, $status]);

// The warning: a round after the first with no sales so far is the one that can end the auction.
[$made, $setup] = setup_auction('live', 9, $base);
$aid = $made['id'];
$first = (int) $setup['captains'][0]['id'];
start_auction($aid);
$s = run_clock($aid);
check($s['auction']['final_round'] === false, 'no last-round warning in round 1');
place_live_bid($aid, $first, open_lot($aid), 10);
for ($i = 0; $i < 40 && $roundNo($aid) < 2; $i++) {
    $s = run_clock($aid);
}
check($roundNo($aid) === 2 && $s['auction']['final_round'] === true, 'round 2 with no sales yet shows the last-round warning');
place_live_bid($aid, $first, open_lot($aid), 10);
$s = run_clock($aid);
check($s['auction']['final_round'] === false, 'the warning goes away once someone is sold that round');
organiser_control($aid, 'finish');

// Keep going until I finish: rounds with no sales don't end it.
[$made] = setup_auction('live', 9, $base + ['end_on_dry_round' => 0]);
$aid = $made['id'];
start_auction($aid);
for ($i = 0; $i < 40; $i++) {
    $s = run_clock($aid);
}
check($s['auction']['status'] === 'live' && $roundNo($aid) >= 3, 'keep going: rounds with no sales go on');
check($s['auction']['final_round'] === false, 'keep going: no last-round warning');
organiser_control($aid, 'finish');
check($statusCount($aid, 'free') === 9 && state($aid)['auction']['status'] === 'finished', 'keep going: Finish ends it and hands out the rest');

// Captains pick the leftovers: most tokens first, one at a time, round and round.
[$made, $setup] = setup_auction('live', 9, $base + ['free_fill' => 0, 'pick_leftovers' => 1]);
check($setup['settings']['pick_leftovers'] === 0, 'picking the leftovers is off when leftovers stay unsold');
[$made, $setup] = setup_auction('live', 9, $base + ['pick_leftovers' => 1]);
$aid = $made['id'];
[$alphaP, $bravoP, $charlieP] = array_map(fn ($c) => (int) $c['id'], $setup['captains']);
$as = fn (int $c) => ['role' => 'captain', 'captain_id' => $c];
start_auction($aid);
run_clock($aid);
place_live_bid($aid, $bravoP, open_lot($aid), 30);
run_clock($aid);
organiser_control($aid, 'finish');
$s = state($aid);
check($s['auction']['status'] === 'picking' && count($s['picking']['players']) === 8, 'Finish moves to picking with every unsold player waiting');
check($s['picking']['turn'] === $alphaP && $s['picking']['order'] === [$alphaP, $charlieP, $bravoP], 'most tokens left picks first, ties in captain order');
$leftIds = array_column($s['picking']['players'], 'id');
expect_error(fn () => pick_leftover($aid, $as($charlieP), $leftIds[0]), 'not your turn', 'a captain cannot pick out of turn');
pick_leftover($aid, $as($alphaP), $leftIds[0]);
check(state($aid)['picking']['turn'] === $charlieP, 'the turn moves on after a pick');
expect_error(fn () => pick_leftover($aid, organiser(), $leftIds[0]), 'already been picked', 'a player cannot be picked twice');
pick_leftover($aid, organiser(), $leftIds[1]);
$pickedFor = db_one('SELECT status, captain_id, price FROM ca_players WHERE id = ?', [$leftIds[1]]);
check($pickedFor['status'] === 'free' && (int) $pickedFor['captain_id'] === $charlieP && (int) $pickedFor['price'] === 0, 'the organiser picks for the captain whose turn it is, for free');
pick_leftover($aid, $as($bravoP), $leftIds[2]);
check(state($aid)['picking']['turn'] === $alphaP, 'after everyone picked once, it goes round again');
advance(600000);
check(state($aid)['auction']['status'] === 'picking', 'the clock never moves picking on by itself');
expect_error(fn () => place_live_bid($aid, $alphaP, open_lot($aid), 10), 'not open', 'no bidding while captains pick');
organiser_control($aid, 'finish');
check(state($aid)['auction']['status'] === 'finished' && $statusCount($aid, 'leftover') === 0 && $statusCount($aid, 'free') === 8, 'Finish while picking hands out whoever is left');

// Picking ends by itself once every team is full.
[$made] = setup_auction('live', 9, ['team_size' => 2] + $base + ['pick_leftovers' => 1]);
$aid = $made['id'];
start_auction($aid);
run_clock($aid);
organiser_control($aid, 'finish');
for ($i = 0; $i < 6; $i++) {
    $s = state($aid);
    pick_leftover($aid, organiser(), (int) $s['picking']['players'][0]['id']);
}
check(state($aid)['auction']['status'] === 'finished' && $statusCount($aid, 'free') === 6 && $statusCount($aid, 'undrafted') === 3, 'picking ends when every team is full; the rest are not drafted');

// A higher minimum for some players (the Rank column holds "Quark 1", "Quark 2", ...).
$floor = $base + ['floor_column' => 2, 'floor_value' => 'Quark', 'floor_bid' => 50];
[$made, $setup] = setup_auction('live', 9, $floor);
check($setup['settings']['floor_column'] === 2 && $setup['settings']['floor_value'] === 'Quark' && $setup['settings']['floor_bid'] === 50, 'higher minimum saved');
$aid = $made['id'];
start_auction($aid);
$s = run_clock($aid);
check($s['lot']['min_bid'] === 50, 'the player up shows the higher minimum');
$first = (int) $setup['captains'][0]['id'];
expect_error(fn () => place_live_bid($aid, $first, open_lot($aid), 10), '50', 'a bid under the higher minimum is refused');
place_live_bid($aid, $first, open_lot($aid), 50);
check((int) db_value('SELECT MAX(amount) FROM ca_bids WHERE auction_id = ?', [$aid]) === 50, 'a bid at the higher minimum is taken');
organiser_control($aid, 'finish');
[$made, $setup] = setup_auction('live', 9, ['floor_value' => 'Quar'] + $floor);
start_auction($made['id']);
check(run_clock($made['id'])['lot']['min_bid'] === 10, 'the value must match a whole word');
organiser_control($made['id'], 'finish');
[$made, $setup] = setup_auction('live', 9, ['floor_bid' => 80] + $floor);
start_auction($made['id']);
check(run_clock($made['id'])['lot']['min_bid'] === 10, 'nobody can afford the higher minimum: the normal minimum is used');
organiser_control($made['id'], 'finish');
[$made, $setup] = setup_auction('live', 9, ['floor_bid' => 10] + $floor);
check($setup['settings']['floor_column'] === -1 && $setup['settings']['floor_bid'] === 0, 'a higher minimum that is not higher is switched off');
[$made, $setup] = setup_auction('sealed', 9, $floor + ['sealed_seconds' => 20]);
start_auction($made['id']);
run_clock($made['id']);
expect_error(fn () => place_sealed_bid($made['id'], (int) $setup['captains'][0]['id'], open_lot($made['id']), 20), 'minimum bid for this player is 50', 'sealed: a bid under the higher minimum is refused');
organiser_control($made['id'], 'finish');

echo "- live updates (Pusher)\n";
check(live_client_info('abc') === null, 'no Pusher settings: live updates are off and the room polls');
$GLOBALS['CA_LIVE_CHANGED'] = [];
bump_version('x');
check(isset($GLOBALS['CA_LIVE_CHANGED']['x']), 'a version bump queues an announcement for that auction');
live_announce_changes();
check(empty($GLOBALS['CA_LIVE_CHANGED']), 'announcing clears the queue (and does nothing without settings)');
$GLOBALS['CA_CONFIG']['pusher'] = ['app_id' => '1', 'key' => 'k', 'secret' => 's1', 'cluster' => 'eu'];
$info = live_client_info('abc');
check($info !== null && $info['key'] === 'k' && $info['cluster'] === 'eu' && !isset($info['secret']), 'browsers get the key and cluster, never the secret');
check($info['channel'] === live_channel('abc', 's1') && $info['channel'] !== live_channel('abd', 's1'), 'each auction has its own channel');
check(strpos($info['channel'], 'abc') === false && $info['channel'] !== live_channel('abc', 's2'), 'the channel cannot be worked out from the auction id');
$GLOBALS['CA_CONFIG']['pusher']['cluster'] = 'eu/../x';
check(live_client_info('abc') === null, 'a malformed cluster switches live updates off');
unset($GLOBALS['CA_CONFIG']['pusher']);

echo "- home page counts\n";
require_once __DIR__ . '/../htdocs/app/counts.php';
$shortCases = [0 => '0', 7 => '7', 998 => '998', 999 => '999', 1000 => '1K', 1001 => '1K', 1540 => '1.54K', 1549 => '1.54K',
    1999 => '1.99K', 2310 => '2.31K', 10000 => '10K', 11570 => '11.57K', 99999 => '99.99K', 100000 => '100K',
    999999 => '999.99K', 1000000 => '1M', 1250000 => '1.25M', 2000000000 => '2B'];
foreach ($shortCases as $n => $want) {
    check(format_count($n) === $want, "count {$n} shows as {$want} (got " . format_count($n) . ')');
}
$before = site_counts();
[$counted] = setup_auction('live', 4, ['start_tokens' => 100, 'team_size' => 1, 'min_bid' => 10, 'increment' => 5]);
check(site_counts()['run'] === $before['run'], 'creating an auction does not count it as run');
start_auction($counted['id']);
$after = site_counts();
check($after['run'] === $before['run'] + 1, 'starting an auction adds one to the all-time count');
check($after['live'] === $before['live'] + 1, 'a started auction shows as live');
foreach (explode(';', file_get_contents(__DIR__ . '/../htdocs/app/migrations/005_site_counter.sql')) as $sql) {
    $sql = trim(preg_replace('/^\s*--.*$/m', '', $sql));
    if ($sql !== '') {
        db()->exec($sql);
    }
}
check(site_counts()['run'] === $after['run'], 'running the counter migration again never resets the total');
advance(3600001);
check(site_counts()['live'] === $before['live'], 'an auction quiet for over an hour stops counting as live');
db_exec('DELETE FROM ca_auctions WHERE id = ?', [$counted['id']]);
check(site_counts()['run'] === $after['run'], 'deleting old auctions never lowers the all-time count');

echo "{$checks} checks, {$failures} failed\n";
exit($failures ? 1 : 0);
