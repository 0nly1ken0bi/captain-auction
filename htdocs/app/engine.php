<?php
declare(strict_types=1);

// The auction engine. The server is the only authority: it owns the clock, checks every bid and
// decides every sale. Browsers only send requests and display the state they are given.
//
// There is no background process on shared hosting, so deadlines are resolved by whichever request
// arrives first after they pass (auction_tick). Every change runs inside a transaction that locks the
// auction row, so two requests can never change the same auction at the same time.

/** A problem the person can fix (shown to them as-is). */
final class AuctionError extends RuntimeException
{
}

const CA_SETTING_LIMITS = [
    'start_tokens'         => [1, 1000000],
    'team_size'            => [1, 50],
    'min_bid'              => [1, 1000000],
    'increment'            => [1, 1000000],
    'opening_seconds'      => [5, 300],
    'reset_seconds'        => [3, 120],
    'sealed_seconds'       => [5, 300],
    'intermission_seconds' => [2, 20],
];

const CA_DEFAULT_SETTINGS = [
    'start_tokens'         => 1000,
    'team_size'            => 5,
    'min_bid'              => 10,
    'increment'            => 10,
    'opening_seconds'      => 20,
    'reset_seconds'        => 10,
    'sealed_seconds'       => 30,
    'intermission_seconds' => 5,
];

const CA_TEAM_COLORS = [
    '#7c5cff', '#ff4d6d', '#20c997', '#ffb020', '#38bdf8', '#f472b6', '#a3e635', '#fb923c',
    '#2dd4bf', '#c084fc', '#facc15', '#60a5fa', '#f87171', '#4ade80', '#e879f9', '#94a3b8',
];

const CA_LIMITS = [
    'players'      => 500,
    'captains'     => 32,
    'columns'      => 30,
    'cell_length'  => 300,
    'label_length' => 80,
];

/** Statuses of a player who belongs to a team. */
const CA_ROSTER_STATUSES = "('sold','free')";

function now_ms(): int
{
    return $GLOBALS['CA_FAKE_NOW'] ?? (int) floor(microtime(true) * 1000);
}

function random_public_id(int $length = 10): string
{
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $id = '';
    for ($i = 0; $i < $length; $i++) {
        $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $id;
}

function new_access_key(): string
{
    return bin2hex(random_bytes(16));
}

function text_limit(string $value, int $max): string
{
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');
    return mb_substr($value, 0, $max);
}

function clean_settings(array $input): array
{
    $settings = [];
    foreach (CA_DEFAULT_SETTINGS as $name => $default) {
        [$min, $max] = CA_SETTING_LIMITS[$name];
        $value = isset($input[$name]) && is_numeric($input[$name]) ? (int) $input[$name] : $default;
        $settings[$name] = max($min, min($max, $value));
    }
    return $settings;
}

function auction_settings(array $auction): array
{
    return clean_settings(json_decode((string) $auction['settings'], true) ?: []);
}

function auction_columns(array $auction): array
{
    $columns = json_decode((string) $auction['columns_json'], true) ?: [];
    return [
        'labels'     => array_values($columns['labels'] ?? []),
        'name_index' => (int) ($columns['name_index'] ?? 0),
        'visible'    => array_values(array_map('intval', $columns['visible'] ?? [])),
    ];
}

// ---------------------------------------------------------------- access

/** Who is holding this key: ['role' => 'organiser'|'captain', 'captain_id' => ?int], or null. */
function resolve_access(string $auctionId, string $key): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
        return null;
    }
    $auction = db_one('SELECT org_key_hash FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        return null;
    }
    if (hash_equals($auction['org_key_hash'], hash('sha256', $key))) {
        return ['role' => 'organiser', 'captain_id' => null];
    }
    $captain = db_one('SELECT id FROM ca_captains WHERE auction_id = ? AND access_key = ?', [$auctionId, $key]);
    return $captain ? ['role' => 'captain', 'captain_id' => (int) $captain['id']] : null;
}

function lock_auction(string $auctionId): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ? FOR UPDATE', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    return $auction;
}

function bump_version(string $auctionId): void
{
    db_exec('UPDATE ca_auctions SET version = version + 1, updated_at = ? WHERE id = ?', [now_ms(), $auctionId]);
}

function log_event(array $auction, string $type, array $fields = []): void
{
    db_exec(
        'INSERT INTO ca_events (auction_id, at_ms, type, round_no, lot_id, player_id, captain_id, amount, note) VALUES (?,?,?,?,?,?,?,?,?)',
        [
            $auction['id'], now_ms(), $type, (int) $auction['round_no'],
            $fields['lot_id'] ?? null, $fields['player_id'] ?? null, $fields['captain_id'] ?? null,
            $fields['amount'] ?? null, isset($fields['note']) ? (string) $fields['note'] : null,
        ]
    );
}

// ---------------------------------------------------------------- setup

function create_auction(string $title): array
{
    $title = text_limit($title, 80);
    if ($title === '') {
        throw new AuctionError('Give the auction a name.');
    }
    $orgKey = new_access_key();
    $now = now_ms();
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $id = random_public_id();
        try {
            db_exec(
                'INSERT INTO ca_auctions (id, title, org_key_hash, settings, columns_json, created_at, updated_at) VALUES (?,?,?,?,?,?,?)',
                [$id, $title, hash('sha256', $orgKey), json_encode(CA_DEFAULT_SETTINGS), json_encode(['labels' => [], 'name_index' => 0, 'visible' => []]), $now, $now]
            );
            return ['id' => $id, 'key' => $orgKey];
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') {
                throw $error;
            }
        }
    }
    throw new RuntimeException('Could not allocate an auction id.');
}

function get_setup(string $auctionId): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $players = array_map(fn ($row) => [
        'name'  => $row['name'],
        'cells' => json_decode($row['data_json'], true) ?: [],
    ], db_all('SELECT name, data_json FROM ca_players WHERE auction_id = ? ORDER BY sort_order', [$auctionId]));
    $captains = array_map(fn ($row) => [
        'id'    => (int) $row['id'],
        'name'  => $row['name'],
        'team'  => $row['team_name'],
        'color' => $row['color'],
        'key'   => $row['access_key'],
    ], db_all('SELECT * FROM ca_captains WHERE auction_id = ? ORDER BY sort_order, id', [$auctionId]));

    return [
        'id'       => $auction['id'],
        'title'    => $auction['title'],
        'status'   => $auction['status'],
        'mode'     => $auction['mode'],
        'settings' => auction_settings($auction),
        'columns'  => auction_columns($auction),
        'players'  => $players,
        'captains' => $captains,
    ];
}

/** Replaces the setup of an auction that has not started yet. */
function save_setup(string $auctionId, array $input): array
{
    db_transaction(function () use ($auctionId, $input) {
        $auction = lock_auction($auctionId);
        if ($auction['status'] !== 'setup') {
            throw new AuctionError('The auction has already started, so its setup is locked.');
        }

        $title = text_limit((string) ($input['title'] ?? $auction['title']), 80);
        if ($title === '') {
            throw new AuctionError('Give the auction a name.');
        }
        $mode = ($input['mode'] ?? 'live') === 'sealed' ? 'sealed' : 'live';
        $settings = clean_settings(is_array($input['settings'] ?? null) ? $input['settings'] : []);

        // Columns
        $labels = [];
        foreach (array_slice(is_array($input['columns']['labels'] ?? null) ? $input['columns']['labels'] : [], 0, CA_LIMITS['columns']) as $index => $label) {
            $labels[] = text_limit((string) $label, CA_LIMITS['label_length']) ?: 'Column ' . ($index + 1);
        }
        $nameIndex = (int) ($input['columns']['name_index'] ?? 0);
        if ($labels && ($nameIndex < 0 || $nameIndex >= count($labels))) {
            $nameIndex = 0;
        }
        $visible = [];
        foreach (is_array($input['columns']['visible'] ?? null) ? $input['columns']['visible'] : [] as $index) {
            $index = (int) $index;
            if ($index >= 0 && $index < count($labels) && $index !== $nameIndex && !in_array($index, $visible, true)) {
                $visible[] = $index;
            }
        }

        // Players
        $rawPlayers = is_array($input['players'] ?? null) ? $input['players'] : [];
        if (count($rawPlayers) > CA_LIMITS['players']) {
            throw new AuctionError('An auction can hold up to ' . CA_LIMITS['players'] . ' players.');
        }
        $players = [];
        foreach ($rawPlayers as $raw) {
            $cells = [];
            foreach (array_slice(is_array($raw['cells'] ?? null) ? $raw['cells'] : [], 0, max(1, count($labels))) as $cell) {
                $cells[] = text_limit((string) $cell, CA_LIMITS['cell_length']);
            }
            $name = text_limit((string) ($cells[$nameIndex] ?? ''), 120);
            if ($name !== '') {
                $players[] = ['name' => $name, 'cells' => $cells];
            }
        }

        // Captains
        $rawCaptains = is_array($input['captains'] ?? null) ? $input['captains'] : [];
        if (count($rawCaptains) > CA_LIMITS['captains']) {
            throw new AuctionError('An auction can have up to ' . CA_LIMITS['captains'] . ' captains.');
        }
        $existing = [];
        foreach (db_all('SELECT * FROM ca_captains WHERE auction_id = ?', [$auctionId]) as $row) {
            $existing[(int) $row['id']] = $row;
        }
        $keepIds = [];
        foreach (array_values($rawCaptains) as $position => $raw) {
            $name = text_limit((string) ($raw['name'] ?? ''), 60);
            if ($name === '') {
                throw new AuctionError('Every captain needs a name.');
            }
            $team = text_limit((string) ($raw['team'] ?? ''), 60) ?: 'Team ' . $name;
            $id = (int) ($raw['id'] ?? 0);
            if ($id && isset($existing[$id])) {
                db_exec('UPDATE ca_captains SET name = ?, team_name = ?, sort_order = ? WHERE id = ?', [$name, $team, $position, $id]);
                $keepIds[] = $id;
            } else {
                $color = CA_TEAM_COLORS[$position % count(CA_TEAM_COLORS)];
                $keepIds[] = db_insert(
                    'INSERT INTO ca_captains (auction_id, name, team_name, access_key, color, tokens, sort_order) VALUES (?,?,?,?,?,?,?)',
                    [$auctionId, $name, $team, new_access_key(), $color, $settings['start_tokens'], $position]
                );
            }
        }
        foreach (array_keys($existing) as $id) {
            if (!in_array($id, $keepIds, true)) {
                db_exec('DELETE FROM ca_captains WHERE id = ?', [$id]);
            }
        }
        // Colours follow the list order so they stay distinct after removals.
        foreach ($keepIds as $position => $id) {
            db_exec('UPDATE ca_captains SET color = ? WHERE id = ?', [CA_TEAM_COLORS[$position % count(CA_TEAM_COLORS)], $id]);
        }

        db_exec('DELETE FROM ca_players WHERE auction_id = ?', [$auctionId]);
        foreach (array_chunk($players, 100, true) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $order => $player) {
                $placeholders[] = '(?,?,?,?)';
                array_push($params, $auctionId, $player['name'], json_encode($player['cells'], JSON_UNESCAPED_UNICODE), $order);
            }
            db_exec('INSERT INTO ca_players (auction_id, name, data_json, sort_order) VALUES ' . implode(',', $placeholders), $params);
        }

        db_exec(
            'UPDATE ca_auctions SET title = ?, mode = ?, settings = ?, columns_json = ? WHERE id = ?',
            [$title, $mode, json_encode($settings), json_encode(['labels' => $labels, 'name_index' => $nameIndex, 'visible' => $visible], JSON_UNESCAPED_UNICODE), $auctionId]
        );
        bump_version($auctionId);
    });
    return get_setup($auctionId);
}

function start_auction(string $auctionId): void
{
    db_transaction(function () use ($auctionId) {
        $auction = lock_auction($auctionId);
        if ($auction['status'] !== 'setup') {
            throw new AuctionError('The auction has already started.');
        }
        $settings = auction_settings($auction);
        $captainCount = (int) db_value('SELECT COUNT(*) FROM ca_captains WHERE auction_id = ?', [$auctionId]);
        $playerIds = array_map('intval', array_column(db_all('SELECT id FROM ca_players WHERE auction_id = ?', [$auctionId]), 'id'));
        if ($captainCount < 2) {
            throw new AuctionError('Add at least two captains before starting.');
        }
        if (!$playerIds) {
            throw new AuctionError('Upload the player list before starting.');
        }

        // The randomizer: a fresh, unbiased shuffle of every player.
        shuffle_secure($playerIds);
        foreach ($playerIds as $position => $playerId) {
            db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ?, captain_id = NULL, price = NULL, won_round = NULL, acquired_at = NULL WHERE id = ?", [$position + 1, $playerId]);
        }
        db_exec('UPDATE ca_captains SET tokens = ? WHERE auction_id = ?', [$settings['start_tokens'], $auctionId]);
        db_exec('DELETE FROM ca_bids WHERE auction_id = ?', [$auctionId]);
        db_exec('DELETE FROM ca_lots WHERE auction_id = ?', [$auctionId]);
        db_exec('DELETE FROM ca_events WHERE auction_id = ?', [$auctionId]);

        $now = now_ms();
        db_exec(
            "UPDATE ca_auctions SET status = 'live', started_at = ?, round_no = 1, round_sales = 0, lot_count = 0, current_lot_id = NULL, next_lot_at = ?, paused_remaining_ms = NULL WHERE id = ?",
            [$now, $now + 4000, $auctionId]
        );
        $auction['round_no'] = 1;
        log_event($auction, 'start', ['note' => count($playerIds) . ' players, ' . $captainCount . ' captains, ' . $auction['mode'] . ' bidding']);
        bump_version($auctionId);
    });
}

/** Fisher-Yates with a cryptographic random source. */
function shuffle_secure(array &$items): void
{
    for ($i = count($items) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
    }
}

// ---------------------------------------------------------------- the running auction

/** Captains with their roster size, in display order. */
function captains_with_rosters(string $auctionId): array
{
    return db_all(
        'SELECT c.*, (SELECT COUNT(*) FROM ca_players p WHERE p.captain_id = c.id AND p.status IN ' . CA_ROSTER_STATUSES . ') AS roster
         FROM ca_captains c WHERE c.auction_id = ? ORDER BY c.sort_order, c.id',
        [$auctionId]
    );
}

/** Captains who can still bid: a free roster slot and at least the minimum bid in tokens. */
function eligible_captain_ids(string $auctionId, array $settings): array
{
    $ids = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        if ((int) $captain['roster'] < $settings['team_size'] && (int) $captain['tokens'] >= $settings['min_bid']) {
            $ids[] = (int) $captain['id'];
        }
    }
    return $ids;
}

function open_slot_count(string $auctionId, array $settings): int
{
    $slots = 0;
    foreach (captains_with_rosters($auctionId) as $captain) {
        $slots += max(0, $settings['team_size'] - (int) $captain['roster']);
    }
    return $slots;
}

function current_lot(array $auction): ?array
{
    return $auction['current_lot_id'] ? db_one('SELECT * FROM ca_lots WHERE id = ?', [(int) $auction['current_lot_id']]) : null;
}

/** Cheap check (no lock) whether a deadline has passed and the auction needs to move on. */
function auction_tick(string $auctionId): void
{
    $auction = db_one('SELECT id, status, current_lot_id, next_lot_at FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction || $auction['status'] !== 'live' || !tick_due($auction)) {
        return;
    }
    db_transaction(function () use ($auctionId) {
        $auction = lock_auction($auctionId);
        if ($auction['status'] === 'live' && tick_due($auction)) {
            advance_auction($auction);
        }
    });
}

function tick_due(array $auction): bool
{
    $now = now_ms();
    $lot = current_lot($auction);
    if ($lot && $lot['status'] === 'open') {
        return $now >= (int) $lot['ends_at'];
    }
    return $auction['next_lot_at'] !== null && $now >= (int) $auction['next_lot_at'];
}

function advance_auction(array $auction): void
{
    $lot = current_lot($auction);
    if ($lot && $lot['status'] === 'open') {
        resolve_lot($auction, $lot);
        return;
    }
    open_next_lot($auction);
}

/** Closes the open lot: the top bid wins, or the player goes back for a later round. */
function resolve_lot(array $auction, array $lot): void
{
    $settings = auction_settings($auction);
    $winnerId = null;
    $price = null;

    if ($lot['mode'] === 'live') {
        if ($lot['top_captain_id'] !== null) {
            $winnerId = (int) $lot['top_captain_id'];
            $price = (int) $lot['top_bid'];
        }
    } else {
        $bids = db_all(
            'SELECT captain_id, amount FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL ORDER BY amount DESC, created_at ASC, id ASC',
            [(int) $lot['id']]
        );
        $reveal = [];
        foreach ($bids as $bid) {
            $reveal[] = ['captain_id' => (int) $bid['captain_id'], 'amount' => (int) $bid['amount']];
            log_event($auction, 'reveal', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => (int) $bid['captain_id'], 'amount' => (int) $bid['amount']]);
        }
        if ($bids) {
            $winnerId = (int) $bids[0]['captain_id'];
            $price = (int) $bids[0]['amount'];
        }
    }

    // A winner must still be able to pay and have room (an undo can never reduce either, but be certain).
    if ($winnerId !== null) {
        $captain = db_one('SELECT tokens, (SELECT COUNT(*) FROM ca_players p WHERE p.captain_id = c.id AND p.status IN ' . CA_ROSTER_STATUSES . ') AS roster FROM ca_captains c WHERE c.id = ?', [$winnerId]);
        if (!$captain || (int) $captain['tokens'] < $price || (int) $captain['roster'] >= $settings['team_size']) {
            $winnerId = null;
        }
    }

    $now = now_ms();
    if ($winnerId !== null) {
        assign_player($auction, (int) $lot['player_id'], $winnerId, $price, 'sold');
        log_event($auction, 'sold', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $winnerId, 'amount' => $price]);
        db_exec("UPDATE ca_lots SET status = 'sold', closed_at = ?, top_bid = ?, top_captain_id = ? WHERE id = ?", [$now, $price, $winnerId, (int) $lot['id']]);
        db_exec('UPDATE ca_auctions SET round_sales = round_sales + 1 WHERE id = ?', [$auction['id']]);
    } else {
        db_exec("UPDATE ca_players SET status = 'unsold', queue_pos = NULL WHERE id = ?", [(int) $lot['player_id']]);
        log_event($auction, 'unsold', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id']]);
        db_exec("UPDATE ca_lots SET status = 'unsold', closed_at = ? WHERE id = ?", [$now, (int) $lot['id']]);
    }

    $pause = $settings['intermission_seconds'] * 1000;
    if ($auction['status'] === 'paused') {
        db_exec('UPDATE ca_auctions SET next_lot_at = NULL, paused_remaining_ms = ? WHERE id = ?', [$pause, $auction['id']]);
    } else {
        db_exec('UPDATE ca_auctions SET next_lot_at = ? WHERE id = ?', [$now + $pause, $auction['id']]);
    }
    bump_version($auction['id']);
}

function assign_player(array $auction, int $playerId, int $captainId, int $price, string $status): void
{
    db_exec(
        'UPDATE ca_players SET status = ?, captain_id = ?, price = ?, won_round = ?, acquired_at = ?, queue_pos = NULL WHERE id = ?',
        [$status, $captainId, $price, (int) $auction['round_no'], now_ms(), $playerId]
    );
    if ($price > 0) {
        db_exec('UPDATE ca_captains SET tokens = tokens - ? WHERE id = ?', [$price, $captainId]);
    }
}

/** Puts the next player up, starts a new round for unsold players, or finishes the auction. */
function open_next_lot(array $auction): void
{
    $auctionId = $auction['id'];
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    $settings = auction_settings($auction);
    $eligible = eligible_captain_ids($auctionId, $settings);
    if (!$eligible || open_slot_count($auctionId, $settings) === 0) {
        finish_auction($auction);
        return;
    }

    $next = db_one("SELECT * FROM ca_players WHERE auction_id = ? AND status = 'queued' ORDER BY queue_pos ASC, id ASC LIMIT 1", [$auctionId]);
    if (!$next) {
        $unsoldIds = array_map('intval', array_column(db_all("SELECT id FROM ca_players WHERE auction_id = ? AND status = 'unsold'", [$auctionId]), 'id'));
        // Unsold players come round again while each round still sells someone. A round with no sales
        // is the final pass: whoever is left is handed out free.
        if (!$unsoldIds || (int) $auction['round_sales'] === 0) {
            finish_auction($auction);
            return;
        }
        shuffle_secure($unsoldIds);
        foreach ($unsoldIds as $position => $playerId) {
            db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ? WHERE id = ?", [$position + 1, $playerId]);
        }
        db_exec('UPDATE ca_auctions SET round_no = round_no + 1, round_sales = 0 WHERE id = ?', [$auctionId]);
        $auction['round_no'] = (int) $auction['round_no'] + 1;
        log_event($auction, 'round', ['note' => count($unsoldIds) . ' unsold players are back up']);
        $next = db_one("SELECT * FROM ca_players WHERE auction_id = ? AND status = 'queued' ORDER BY queue_pos ASC, id ASC LIMIT 1", [$auctionId]);
    }

    $now = now_ms();
    $duration = ($auction['mode'] === 'sealed' ? $settings['sealed_seconds'] : $settings['opening_seconds']) * 1000;
    $lotNo = (int) $auction['lot_count'] + 1;
    $lotId = db_insert(
        'INSERT INTO ca_lots (auction_id, player_id, lot_no, round_no, mode, status, opened_at, ends_at) VALUES (?,?,?,?,?,?,?,?)',
        [$auctionId, (int) $next['id'], $lotNo, (int) $auction['round_no'], $auction['mode'], 'open', $now, $now + $duration]
    );
    db_exec("UPDATE ca_players SET status = 'onblock' WHERE id = ?", [(int) $next['id']]);
    db_exec('UPDATE ca_auctions SET current_lot_id = ?, next_lot_at = NULL, lot_count = ? WHERE id = ?', [$lotId, $lotNo, $auctionId]);
    log_event($auction, 'lot', ['lot_id' => $lotId, 'player_id' => (int) $next['id']]);
    bump_version($auctionId);
}

/** Ends the auction: leftover players are handed out free to teams with open slots, fewest players first. */
function finish_auction(array $auction): void
{
    $auctionId = $auction['id'];
    $settings = auction_settings($auction);
    $lot = current_lot($auction);
    if ($lot && $lot['status'] === 'open') {
        db_exec("UPDATE ca_lots SET status = 'skipped', closed_at = ? WHERE id = ?", [now_ms(), (int) $lot['id']]);
    }

    $leftover = array_map('intval', array_column(db_all("SELECT id FROM ca_players WHERE auction_id = ? AND status IN ('queued','unsold','onblock')", [$auctionId]), 'id'));
    shuffle_secure($leftover);
    $teams = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        $teams[] = ['id' => (int) $captain['id'], 'roster' => (int) $captain['roster'], 'tiebreak' => random_int(0, PHP_INT_MAX)];
    }
    foreach ($leftover as $playerId) {
        usort($teams, fn ($a, $b) => [$a['roster'], $a['tiebreak']] <=> [$b['roster'], $b['tiebreak']]);
        if ($teams && $teams[0]['roster'] < $settings['team_size']) {
            assign_player($auction, $playerId, $teams[0]['id'], 0, 'free');
            log_event($auction, 'free', ['player_id' => $playerId, 'captain_id' => $teams[0]['id'], 'amount' => 0]);
            $teams[0]['roster']++;
        } else {
            db_exec("UPDATE ca_players SET status = 'undrafted', queue_pos = NULL WHERE id = ?", [$playerId]);
            log_event($auction, 'undrafted', ['player_id' => $playerId]);
        }
    }

    db_exec("UPDATE ca_auctions SET status = 'finished', finished_at = ?, next_lot_at = NULL, paused_remaining_ms = NULL WHERE id = ?", [now_ms(), $auctionId]);
    log_event($auction, 'finish');
    bump_version($auctionId);
}

function require_open_lot(array $auction): array
{
    if ($auction['status'] !== 'live') {
        throw new AuctionError($auction['status'] === 'paused' ? 'The auction is paused.' : 'Bidding is not open right now.');
    }
    $lot = current_lot($auction);
    if (!$lot || $lot['status'] !== 'open' || now_ms() >= (int) $lot['ends_at']) {
        throw new AuctionError('Bidding on this player has closed.');
    }
    return $lot;
}

function captain_for_bid(int $captainId, array $settings): array
{
    $captain = db_one('SELECT c.*, (SELECT COUNT(*) FROM ca_players p WHERE p.captain_id = c.id AND p.status IN ' . CA_ROSTER_STATUSES . ') AS roster FROM ca_captains c WHERE c.id = ?', [$captainId]);
    if (!$captain) {
        throw new AuctionError('Captain not found.');
    }
    if ((int) $captain['roster'] >= $settings['team_size']) {
        throw new AuctionError('Your team is full.');
    }
    return $captain;
}

/** Open bidding: every bid must beat the top bid by at least the increment and keeps the clock alive. */
function place_live_bid(string $auctionId, int $captainId, int $amount): void
{
    db_transaction(function () use ($auctionId, $captainId, $amount) {
        $auction = lock_auction($auctionId);
        $lot = require_open_lot($auction);
        if ($lot['mode'] !== 'live') {
            throw new AuctionError('This player is on sealed bids.');
        }
        $settings = auction_settings($auction);
        $captain = captain_for_bid($captainId, $settings);
        if ($lot['top_captain_id'] !== null && (int) $lot['top_captain_id'] === $captainId) {
            throw new AuctionError('You already hold the top bid.');
        }
        $required = $lot['top_bid'] === null ? $settings['min_bid'] : (int) $lot['top_bid'] + $settings['increment'];
        if ($amount < $required) {
            throw new AuctionError('The lowest bid you can make now is ' . $required . '.');
        }
        if ($amount > (int) $captain['tokens']) {
            throw new AuctionError('You only have ' . (int) $captain['tokens'] . ' tokens.');
        }

        $now = now_ms();
        $endsAt = max((int) $lot['ends_at'], $now + $settings['reset_seconds'] * 1000);
        db_exec('UPDATE ca_lots SET top_bid = ?, top_captain_id = ?, ends_at = ? WHERE id = ?', [$amount, $captainId, $endsAt, (int) $lot['id']]);
        db_insert('INSERT INTO ca_bids (auction_id, lot_id, captain_id, amount, created_at) VALUES (?,?,?,?,?)', [$auctionId, (int) $lot['id'], $captainId, $amount, $now]);
        log_event($auction, 'bid', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $captainId, 'amount' => $amount]);
        bump_version($auctionId);
    });
}

/** Sealed bidding: one hidden bid (or a pass) per captain, changeable until the clock runs out. */
function place_sealed_bid(string $auctionId, int $captainId, ?int $amount): void
{
    db_transaction(function () use ($auctionId, $captainId, $amount) {
        $auction = lock_auction($auctionId);
        $lot = require_open_lot($auction);
        if ($lot['mode'] !== 'sealed') {
            throw new AuctionError('This player is on open bidding.');
        }
        $settings = auction_settings($auction);
        $captain = captain_for_bid($captainId, $settings);
        if ($amount !== null) {
            if ($amount < $settings['min_bid']) {
                throw new AuctionError('The minimum bid is ' . $settings['min_bid'] . '.');
            }
            if ($amount > (int) $captain['tokens']) {
                throw new AuctionError('You only have ' . (int) $captain['tokens'] . ' tokens.');
            }
        }

        $now = now_ms();
        $existing = db_one('SELECT id, amount FROM ca_bids WHERE lot_id = ? AND captain_id = ?', [(int) $lot['id'], $captainId]);
        if ($existing) {
            // Resubmitting the same amount keeps the original time, so a tie still goes to whoever bid first.
            $previous = $existing['amount'] === null ? null : (int) $existing['amount'];
            if ($previous !== $amount) {
                db_exec('UPDATE ca_bids SET amount = ?, created_at = ? WHERE id = ?', [$amount, $now, (int) $existing['id']]);
            }
        } else {
            db_insert('INSERT INTO ca_bids (auction_id, lot_id, captain_id, amount, created_at) VALUES (?,?,?,?,?)', [$auctionId, (int) $lot['id'], $captainId, $amount, $now]);
        }
        // The feed shows that a captain has decided, never the amount, until the reveal.
        log_event($auction, $amount === null ? 'pass' : 'sealed', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $captainId]);

        // Everyone who can bid has decided: reveal now instead of waiting out the clock.
        $eligible = eligible_captain_ids($auctionId, $settings);
        $decided = array_map('intval', array_column(db_all('SELECT DISTINCT captain_id FROM ca_bids WHERE lot_id = ?', [(int) $lot['id']]), 'captain_id'));
        if (!array_diff($eligible, $decided)) {
            resolve_lot($auction, $lot);
            return;
        }
        bump_version($auctionId);
    });
}

/** Organiser controls: pause, resume, sell (close now), skip, undo (last sale), finish. */
function organiser_control(string $auctionId, string $operation): void
{
    db_transaction(function () use ($auctionId, $operation) {
        $auction = lock_auction($auctionId);
        if (!in_array($auction['status'], ['live', 'paused'], true)) {
            throw new AuctionError('The auction is not running.');
        }
        $lot = current_lot($auction);
        $lotOpen = $lot && $lot['status'] === 'open';
        $now = now_ms();
        $settings = auction_settings($auction);

        switch ($operation) {
            case 'pause':
                if ($auction['status'] === 'paused') {
                    return;
                }
                $remaining = $lotOpen ? max(1000, (int) $lot['ends_at'] - $now) : max(1000, (int) ($auction['next_lot_at'] ?? $now) - $now);
                db_exec("UPDATE ca_auctions SET status = 'paused', paused_remaining_ms = ?, next_lot_at = NULL WHERE id = ?", [$remaining, $auctionId]);
                log_event($auction, 'pause');
                break;

            case 'resume':
                if ($auction['status'] === 'live') {
                    return;
                }
                $remaining = (int) ($auction['paused_remaining_ms'] ?? 3000);
                if ($lotOpen) {
                    db_exec('UPDATE ca_lots SET ends_at = ? WHERE id = ?', [$now + max(5000, $remaining), (int) $lot['id']]);
                    db_exec("UPDATE ca_auctions SET status = 'live', paused_remaining_ms = NULL WHERE id = ?", [$auctionId]);
                } else {
                    db_exec("UPDATE ca_auctions SET status = 'live', paused_remaining_ms = NULL, next_lot_at = ? WHERE id = ?", [$now + max(1000, $remaining), $auctionId]);
                }
                log_event($auction, 'resume');
                break;

            case 'sell':
                if (!$lotOpen) {
                    throw new AuctionError('No player is up for bidding right now.');
                }
                resolve_lot($auction, $lot);
                return;

            case 'skip':
                if (!$lotOpen) {
                    throw new AuctionError('No player is up for bidding right now.');
                }
                $lastPosition = (int) db_value("SELECT COALESCE(MAX(queue_pos), 0) FROM ca_players WHERE auction_id = ? AND status = 'queued'", [$auctionId]);
                db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ? WHERE id = ?", [$lastPosition + 1, (int) $lot['player_id']]);
                db_exec("UPDATE ca_lots SET status = 'skipped', closed_at = ? WHERE id = ?", [$now, (int) $lot['id']]);
                log_event($auction, 'skip', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id']]);
                if ($auction['status'] === 'paused') {
                    db_exec('UPDATE ca_auctions SET paused_remaining_ms = 2000 WHERE id = ?', [$auctionId]);
                } else {
                    db_exec('UPDATE ca_auctions SET next_lot_at = ? WHERE id = ?', [$now + 2000, $auctionId]);
                }
                break;

            case 'undo':
                $sale = db_one("SELECT * FROM ca_lots WHERE auction_id = ? AND status = 'sold' ORDER BY closed_at DESC, id DESC LIMIT 1", [$auctionId]);
                if (!$sale) {
                    throw new AuctionError('There is no sale to undo.');
                }
                $firstPosition = (int) db_value("SELECT COALESCE(MIN(queue_pos), 1) FROM ca_players WHERE auction_id = ? AND status = 'queued'", [$auctionId]);
                db_exec('UPDATE ca_captains SET tokens = tokens + ? WHERE id = ?', [(int) $sale['top_bid'], (int) $sale['top_captain_id']]);
                db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ?, captain_id = NULL, price = NULL, won_round = NULL, acquired_at = NULL WHERE id = ?", [$firstPosition - 1, (int) $sale['player_id']]);
                db_exec("UPDATE ca_lots SET status = 'undone' WHERE id = ?", [(int) $sale['id']]);
                if ((int) $sale['round_no'] === (int) $auction['round_no']) {
                    db_exec('UPDATE ca_auctions SET round_sales = GREATEST(0, round_sales - 1) WHERE id = ?', [$auctionId]);
                }
                log_event($auction, 'undo', ['lot_id' => (int) $sale['id'], 'player_id' => (int) $sale['player_id'], 'captain_id' => (int) $sale['top_captain_id'], 'amount' => (int) $sale['top_bid']]);
                break;

            case 'finish':
                // A player on the block who already has bids goes to the winning bid, not into the free hand-out.
                if ($lotOpen && (int) db_value('SELECT COUNT(*) FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL', [(int) $lot['id']]) > 0) {
                    resolve_lot($auction, $lot);
                    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
                    if ($auction['status'] === 'finished') {
                        return;
                    }
                }
                finish_auction($auction);
                return;

            default:
                throw new AuctionError('Unknown control.');
        }
        bump_version($auctionId);
    });
}

// ---------------------------------------------------------------- what the browsers see

function player_fields(array $columns, array $cells): array
{
    $fields = [];
    foreach ($columns['visible'] as $index) {
        $value = trim((string) ($cells[$index] ?? ''));
        if ($value !== '') {
            $fields[] = [$columns['labels'][$index] ?? '', $value];
        }
    }
    return $fields;
}

/** The live state of an auction for one viewer. Returns ['changed' => false] when nothing moved since $sinceVersion. */
function auction_state(string $auctionId, array $access, int $sinceVersion = 0): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $now = now_ms();
    if ((int) $auction['version'] === $sinceVersion) {
        return ['changed' => false, 'now' => $now, 'version' => (int) $auction['version']];
    }

    $settings = auction_settings($auction);
    $columns = auction_columns($auction);
    $isOrganiser = $access['role'] === 'organiser';

    $playerNames = [];
    $rosters = [];
    foreach (db_all('SELECT id, name, status, captain_id, price, won_round, acquired_at FROM ca_players WHERE auction_id = ? ORDER BY acquired_at, id', [$auctionId]) as $player) {
        $playerNames[(int) $player['id']] = $player['name'];
        if (in_array($player['status'], ['sold', 'free'], true)) {
            $rosters[(int) $player['captain_id']][] = [
                'id'    => (int) $player['id'],
                'name'  => $player['name'],
                'price' => (int) $player['price'],
                'free'  => $player['status'] === 'free',
            ];
        }
    }

    $captains = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        $id = (int) $captain['id'];
        $entry = [
            'id'     => $id,
            'name'   => $captain['name'],
            'team'   => $captain['team_name'],
            'color'  => $captain['color'],
            'tokens' => (int) $captain['tokens'],
            'roster' => $rosters[$id] ?? [],
        ];
        if ($isOrganiser) {
            $entry['key'] = $captain['access_key'];
        }
        $captains[] = $entry;
    }

    $counts = ['total' => 0, 'queued' => 0, 'unsold' => 0, 'drafted' => 0, 'undrafted' => 0];
    foreach (db_all('SELECT status, COUNT(*) AS n FROM ca_players WHERE auction_id = ? GROUP BY status', [$auctionId]) as $row) {
        $n = (int) $row['n'];
        $counts['total'] += $n;
        if (in_array($row['status'], ['queued', 'onblock'], true)) {
            $counts['queued'] += $n;
        } elseif ($row['status'] === 'unsold') {
            $counts['unsold'] += $n;
        } elseif (in_array($row['status'], ['sold', 'free'], true)) {
            $counts['drafted'] += $n;
        } elseif ($row['status'] === 'undrafted') {
            $counts['undrafted'] += $n;
        }
    }

    $lotState = null;
    $lot = current_lot($auction);
    if ($lot) {
        $player = db_one('SELECT id, name, data_json FROM ca_players WHERE id = ?', [(int) $lot['player_id']]);
        $isOpen = $lot['status'] === 'open';
        $bids = db_all('SELECT captain_id, amount, created_at FROM ca_bids WHERE lot_id = ? ORDER BY id DESC', [(int) $lot['id']]);
        $lotState = [
            'id'          => (int) $lot['id'],
            'no'          => (int) $lot['lot_no'],
            'round'       => (int) $lot['round_no'],
            'mode'        => $lot['mode'],
            'status'      => $lot['status'],
            'opened_at'   => (int) $lot['opened_at'],
            'ends_at'     => (int) $lot['ends_at'],
            'top_bid'     => $lot['top_bid'] === null ? null : (int) $lot['top_bid'],
            'top_captain' => $lot['top_captain_id'] === null ? null : (int) $lot['top_captain_id'],
            'player'      => $player ? [
                'id'     => (int) $player['id'],
                'name'   => $player['name'],
                'fields' => player_fields($columns, json_decode($player['data_json'], true) ?: []),
            ] : null,
        ];
        if ($lot['mode'] === 'sealed' && $isOpen) {
            // Hidden until the reveal: only who has decided, plus the viewer's own bid.
            $lotState['decided'] = array_values(array_unique(array_map(fn ($bid) => (int) $bid['captain_id'], $bids)));
            $lotState['my_bid'] = null;
            $lotState['my_passed'] = false;
            foreach ($bids as $bid) {
                if ($access['captain_id'] !== null && (int) $bid['captain_id'] === $access['captain_id']) {
                    $lotState['my_bid'] = $bid['amount'] === null ? null : (int) $bid['amount'];
                    $lotState['my_passed'] = $bid['amount'] === null;
                }
            }
            $lotState['bids'] = [];
        } else {
            $lotState['bids'] = array_map(fn ($bid) => [
                'captain' => (int) $bid['captain_id'],
                'amount'  => $bid['amount'] === null ? null : (int) $bid['amount'],
                'at'      => (int) $bid['created_at'],
            ], array_slice($bids, 0, 30));
        }
    }

    $feed = array_map(fn ($event) => [
        'id'      => (int) $event['id'],
        'type'    => $event['type'],
        'at'      => (int) $event['at_ms'],
        'round'   => (int) $event['round_no'],
        'player'  => $event['player_id'] === null ? null : ($playerNames[(int) $event['player_id']] ?? null),
        'captain' => $event['captain_id'] === null ? null : (int) $event['captain_id'],
        'amount'  => $event['amount'] === null ? null : (int) $event['amount'],
        'note'    => $event['note'],
    ], db_all("SELECT * FROM ca_events WHERE auction_id = ? AND type NOT IN ('lot','reveal') ORDER BY id DESC LIMIT 40", [$auctionId]));

    return [
        'changed'  => true,
        'now'      => $now,
        'version'  => (int) $auction['version'],
        'me'       => $access,
        'auction'  => [
            'id'                  => $auction['id'],
            'title'               => $auction['title'],
            'status'              => $auction['status'],
            'mode'                => $auction['mode'],
            'round'               => (int) $auction['round_no'],
            'lot_count'           => (int) $auction['lot_count'],
            'next_lot_at'         => $auction['next_lot_at'] === null ? null : (int) $auction['next_lot_at'],
            'paused_remaining_ms' => $auction['paused_remaining_ms'] === null ? null : (int) $auction['paused_remaining_ms'],
            'started_at'          => $auction['started_at'] === null ? null : (int) $auction['started_at'],
            'finished_at'         => $auction['finished_at'] === null ? null : (int) $auction['finished_at'],
            'settings'            => $settings,
        ],
        'captains' => $captains,
        'counts'   => $counts,
        'lot'      => $lotState,
        'feed'     => $feed,
    ];
}

/** Everything recorded about an auction, for the results page and the CSV/JSON downloads. */
function auction_history(string $auctionId, array $access): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $columns = auction_columns($auction);
    $captains = array_map(fn ($row) => [
        'id'     => (int) $row['id'],
        'name'   => $row['name'],
        'team'   => $row['team_name'],
        'color'  => $row['color'],
        'tokens' => (int) $row['tokens'],
    ], db_all('SELECT * FROM ca_captains WHERE auction_id = ? ORDER BY sort_order, id', [$auctionId]));
    $players = array_map(fn ($row) => [
        'id'       => (int) $row['id'],
        'name'     => $row['name'],
        'cells'    => json_decode($row['data_json'], true) ?: [],
        'status'   => $row['status'],
        'captain'  => $row['captain_id'] === null ? null : (int) $row['captain_id'],
        'price'    => $row['price'] === null ? null : (int) $row['price'],
        'round'    => $row['won_round'] === null ? null : (int) $row['won_round'],
        'acquired' => $row['acquired_at'] === null ? null : (int) $row['acquired_at'],
    ], db_all('SELECT * FROM ca_players WHERE auction_id = ? ORDER BY sort_order, id', [$auctionId]));

    // Bids on a sealed lot that is still open stay hidden.
    $events = array_map(fn ($row) => [
        'id'      => (int) $row['id'],
        'at'      => (int) $row['at_ms'],
        'type'    => $row['type'],
        'round'   => (int) $row['round_no'],
        'lot'     => $row['lot_id'] === null ? null : (int) $row['lot_id'],
        'player'  => $row['player_id'] === null ? null : (int) $row['player_id'],
        'captain' => $row['captain_id'] === null ? null : (int) $row['captain_id'],
        'amount'  => $row['amount'] === null ? null : (int) $row['amount'],
        'note'    => $row['note'],
    ], db_all('SELECT * FROM ca_events WHERE auction_id = ? ORDER BY id', [$auctionId]));

    return [
        'auction'  => [
            'id'          => $auction['id'],
            'title'       => $auction['title'],
            'status'      => $auction['status'],
            'mode'        => $auction['mode'],
            'settings'    => auction_settings($auction),
            'created_at'  => (int) $auction['created_at'],
            'started_at'  => $auction['started_at'] === null ? null : (int) $auction['started_at'],
            'finished_at' => $auction['finished_at'] === null ? null : (int) $auction['finished_at'],
        ],
        'me'       => $access,
        'columns'  => $columns,
        'captains' => $captains,
        'players'  => $players,
        'events'   => $events,
    ];
}

function auction_summary(string $auctionId, array $access): array
{
    $auction = db_one('SELECT id, title, status, mode, created_at, started_at, finished_at FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    return [
        'id'          => $auction['id'],
        'title'       => $auction['title'],
        'status'      => $auction['status'],
        'mode'        => $auction['mode'],
        'created_at'  => (int) $auction['created_at'],
        'started_at'  => $auction['started_at'] === null ? null : (int) $auction['started_at'],
        'finished_at' => $auction['finished_at'] === null ? null : (int) $auction['finished_at'],
        'captains'    => (int) db_value('SELECT COUNT(*) FROM ca_captains WHERE auction_id = ?', [$auctionId]),
        'players'     => (int) db_value('SELECT COUNT(*) FROM ca_players WHERE auction_id = ?', [$auctionId]),
        'role'        => $access['role'],
        'captain'     => $access['captain_id'] === null ? null : db_value('SELECT name FROM ca_captains WHERE id = ?', [$access['captain_id']]),
    ];
}
