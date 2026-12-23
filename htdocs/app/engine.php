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
    'max_bid_pct'          => [0, 100],
    'overdraft_max'        => [0, 20],
    'sub_column'           => [-1, 29],
    'allow_reject'         => [0, 1],
    'player_list'          => [0, 1],
    'item_sale'            => [0, 1],
    'free_fill'            => [0, 1],
    'hold_back'            => [0, 1],
    'captain_info'         => [0, 1],
    'captain_column'       => [-1, 29],
    'tie_pause'            => [0, 1],
    'tie_wheel'            => [0, 1],
    'hide_passes'          => [0, 1],
    'step_zero'            => [0, 1],
    'pool_always'          => [0, 1],
    'flyer_details'        => [0, 1],
    'end_on_dry_round'     => [0, 1],
    'pick_leftovers'       => [0, 1],
    'floor_column'         => [-1, 29],
    'floor_bid'            => [0, 1000000],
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
    // 0 = no cap. Otherwise one bid may be at most this % of the captain's own starting tokens.
    'max_bid_pct'          => 0,
    // How many times a captain may go over the cap using their overdraft budget (0 = overdraft off).
    'overdraft_max'        => 0,
    // Column holding "willing to be a substitute" answers (-1 = none).
    'sub_column'           => -1,
    // Lets the organiser reject the top live bid. Off unless chosen during setup.
    'allow_reject'         => 0,
    // Lets captains browse the whole player pool (room drawer + a shareable flyer link). Off unless chosen during setup.
    'player_list'          => 0,
    // 0 = captains building teams of players, 1 = bidders buying items. Only changes the wording and the defaults for it.
    'item_sale'            => 0,
    // Hand leftover players out free at the end to teams with open slots. 0 = they stay unsold.
    'free_fill'            => 1,
    // Hold back the minimum bid for each of a captain's other open slots. 0 = they may spend everything at once.
    'hold_back'            => 1,
    // Show one detail about each captain (usually their rank) next to their name in the auction and the results.
    'captain_info'         => 0,
    // The column that detail comes from (-1 = typed in by the organiser).
    'captain_column'       => -1,
    // Sealed bids: a tie for the top bid pauses the auction so the organiser can settle it. 0 = whoever bid first wins.
    'tie_pause'            => 0,
    // With the tie pause on: the organiser also gets a Spin the wheel button. The server picks one tied captain at random
    // and they win at the tied price; every screen shows the wheel landing on them.
    'tie_wheel'            => 0,
    // Sealed bids: captains never see who passed, only that a captain has decided. The organiser's log keeps every pass.
    'hide_passes'          => 1,
    // The minus buttons on the bid card can go down to 0 instead of stopping at the lowest bid allowed.
    'step_zero'            => 0,
    // With the player list shared: the pick list stays on the page under the bidding for the whole auction, with every player in it.
    'pool_always'          => 0,
    // With the player list shared: the public flyer shows the same details captains see (no contact columns,
    // apart from the game ID column, which is always shown). 0 = the flyer shows only each player's name and game ID.
    'flyer_details'        => 0,
    // A round of unsold players with no sales ends the auction. 0 = the rounds keep going until the organiser presses Finish.
    'end_on_dry_round'     => 1,
    // With the free hand-out on: at the end, captains with open slots pick the leftover players themselves, one at a time,
    // most tokens left first, instead of the site handing them out. 0 = handed out automatically.
    'pick_leftovers'       => 0,
    // A higher minimum bid for some players: those whose floor_column holds floor_value (e.g. rank "Quark") start at
    // floor_bid, while at least one captain with an open slot can still bid that much. -1 = off.
    'floor_column'         => -1,
    'floor_bid'            => 0,
];

const CA_FLOOR_VALUE_LENGTH = 80;

/** How long every screen shows the tie wheel spinning and landing, before the usual pause between players starts. */
const CA_WHEEL_MS = 10000;

const CA_WORD_LENGTH = 24;

/** The words shown for a player, a captain and a team, by item_sale. The organiser can replace any of them. */
const CA_WORDS = [
    0 => ['player' => 'player', 'players' => 'players', 'captain' => 'captain', 'captains' => 'captains', 'team' => 'team', 'teams' => 'teams'],
    1 => ['player' => 'item', 'players' => 'items', 'captain' => 'bidder', 'captains' => 'bidders', 'team' => 'collection', 'teams' => 'collections'],
];

const CA_PENALTY_LENGTH = 200;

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
    'captain_info' => 80,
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
    // What happens to a captain who uses an overdraft, written by the organiser (e.g. "loses a map vote").
    $settings['overdraft_penalty'] = text_limit((string) ($input['overdraft_penalty'] ?? ''), CA_PENALTY_LENGTH);
    // The value in floor_column that gets the higher minimum bid (e.g. "Quark").
    $settings['floor_value'] = text_limit((string) ($input['floor_value'] ?? ''), CA_FLOOR_VALUE_LENGTH);
    $settings['words'] = clean_words(is_array($input['words'] ?? null) ? $input['words'] : []);
    return $settings;
}

/** The organiser's own words. '' = use the usual one. A word with no plural gets an "s". */
function clean_words(array $input): array
{
    $words = [];
    foreach (['player', 'captain', 'team'] as $key) {
        $one = clean_word($input[$key] ?? '');
        $many = clean_word($input[$key . 's'] ?? '');
        $words[$key] = $one;
        $words[$key . 's'] = $one === '' ? '' : ($many === '' ? $one . 's' : $many);
    }
    return $words;
}

/** Letters, numbers, spaces, hyphens and apostrophes only. "Item" becomes "item"; "NFT" stays as typed. */
function clean_word(mixed $value): string
{
    $word = is_string($value) ? text_limit($value, 200) : '';
    $word = preg_replace('/[^\p{L}\p{N}\'’ -]+/u', '', $word) ?? '';
    $word = trim(mb_substr(trim(preg_replace('/ +/', ' ', $word) ?? ''), 0, CA_WORD_LENGTH));
    return preg_match('/^\p{Lu}(?!\p{Lu})/u', $word) ? mb_strtolower(mb_substr($word, 0, 1)) . mb_substr($word, 1) : $word;
}

/**
 * A message in this auction's words: every "player", "captain" and "team" in $text becomes the word the
 * organiser chose, then $args fill it in (as in sprintf). Names always go in $args, so they are never changed.
 */
function say(array $settings, string $text, string|int ...$args): string
{
    $words = array_filter($settings['words'], fn ($word) => $word !== '') + CA_WORDS[$settings['item_sale']];
    if ($words != CA_WORDS[0]) {
        $text = preg_replace_callback('/\b(?:(an?)(\s+))?(player|captain|team)(s?)\b/i', function ($m) use ($words) {
            $word = $words[strtolower($m[3] . $m[4])];
            $article = $m[1] === '' ? '' : $m[1][0] . (preg_match('/^[aeiou]/i', $word) ? 'n' : '') . $m[2];
            return $article . (ctype_upper($m[3][0]) ? mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1) : $word);
        }, $text) ?? $text;
    }
    return vsprintf($text, $args);
}

/** A "yes" answer in the substitute column: yes, y, yeah, true, 1, or a tick. */
function is_yes_answer(string $value): bool
{
    return (bool) preg_match('/^\s*(y|true\b|1\b|✓|✔)/iu', $value);
}

function auction_settings(array $auction): array
{
    return clean_settings(json_decode((string) $auction['settings'], true) ?: []);
}

function auction_columns(array $auction): array
{
    $columns = json_decode((string) $auction['columns_json'], true) ?: [];
    $labels = array_values($columns['labels'] ?? []);
    $nameIndex = (int) ($columns['name_index'] ?? 0);
    // Older auctions saved before the game ID picker existed fall back to a guess from the labels.
    $idIndex = array_key_exists('id_index', $columns) ? (int) $columns['id_index'] : guess_id_column($labels, $nameIndex);
    if ($idIndex >= count($labels) || $idIndex === $nameIndex) {
        $idIndex = -1;
    }
    return [
        'labels'     => $labels,
        'name_index' => $nameIndex,
        'visible'    => array_values(array_map('intval', $columns['visible'] ?? [])),
        'id_index'   => $idIndex,
    ];
}

/**
 * The column most likely to hold a player's in-game ID ("ING Player ID", "Game ID", "UID"), or -1.
 * Contact details (Discord, email, phone) never count. setup.js uses the same rule for its default.
 */
function guess_id_column(array $labels, int $nameIndex): int
{
    foreach ($labels as $index => $label) {
        $label = (string) $label;
        if ($index !== $nameIndex && preg_match('/\bid\b|\buid\b/i', $label) && !preg_match('/discord|e-?mail|phone|captain/i', $label)) {
            return (int) $index;
        }
    }
    return -1;
}

/** What the captain detail is called: its column's label, or '' when the organiser typed the details in or the option is off. */
function captain_info_label(array $settings, array $columns): string
{
    return $settings['captain_info'] ? (string) ($columns['labels'][$settings['captain_column']] ?? '') : '';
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
    live_mark_changed($auctionId);   // announced over Pusher once the response is out (live.php)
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
        'bonus' => (int) $row['bonus_tokens'],
        'overdraft' => (int) $row['overdraft_budget'],
        'info'  => $row['info'],
        'ready' => $row['ready_at'] !== null,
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
        'flyer'    => auction_settings($auction)['player_list'] ? flyer_key($auctionId) : null,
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
        $fullTeamCost = $settings['team_size'] * $settings['min_bid'];
        if ($settings['hold_back'] && $settings['start_tokens'] < $fullTeamCost) {
            throw new AuctionError(say($settings, 'Each captain needs at least %d starting tokens to fill a team (%d players at the minimum bid of %d). Or turn on "Let captains spend everything" under Advanced.', $fullTeamCost, $settings['team_size'], $settings['min_bid']));
        }
        if ($settings['start_tokens'] < $settings['min_bid']) {
            throw new AuctionError('The starting tokens must be at least the minimum bid.');
        }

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

        // The one detail everyone may see besides the name (flyer, other captains). -1 = none.
        $idIndex = array_key_exists('id_index', is_array($input['columns'] ?? null) ? $input['columns'] : [])
            ? (int) $input['columns']['id_index']
            : guess_id_column($labels, $nameIndex);
        if ($idIndex < -1 || $idIndex >= count($labels) || $idIndex === $nameIndex) {
            $idIndex = -1;
        }

        // Substitutes fill empty slots at the end, so they need the free hand-out (and people, not items).
        if ($settings['sub_column'] >= count($labels) || $settings['sub_column'] === $nameIndex || !$settings['free_fill'] || $settings['item_sale']) {
            $settings['sub_column'] = -1;
        }
        if ($settings['item_sale']) {
            $settings['captain_info'] = 0;
        }
        if ($settings['captain_column'] >= count($labels) || $settings['captain_column'] === $nameIndex) {
            $settings['captain_column'] = -1;
        }
        // The higher minimum needs a column, a value to look for, and an amount above the normal minimum bid.
        if ($settings['floor_column'] >= count($labels) || $settings['floor_value'] === '' || $settings['floor_bid'] <= $settings['min_bid']) {
            $settings['floor_column'] = -1;
        }
        if ($settings['floor_column'] < 0) {
            $settings['floor_value'] = '';
            $settings['floor_bid'] = 0;
        }
        // Captains pick from the leftovers that would otherwise be handed out, so it needs the free hand-out.
        if (!$settings['free_fill']) {
            $settings['pick_leftovers'] = 0;
        }

        // Players
        $rawPlayers = is_array($input['players'] ?? null) ? $input['players'] : [];
        if (count($rawPlayers) > CA_LIMITS['players']) {
            throw new AuctionError(say($settings, 'An auction can hold up to %d players.', CA_LIMITS['players']));
        }
        $players = [];
        foreach ($rawPlayers as $raw) {
            $cells = [];
            foreach (array_slice(is_array($raw['cells'] ?? null) ? $raw['cells'] : [], 0, max(1, count($labels))) as $cell) {
                $cells[] = text_limit((string) $cell, CA_LIMITS['cell_length']);
            }
            $name = text_limit((string) ($cells[$nameIndex] ?? ''), 120);
            if ($name !== '') {
                $subOk = $settings['sub_column'] >= 0 && is_yes_answer((string) ($cells[$settings['sub_column']] ?? ''));
                $players[] = ['name' => $name, 'cells' => $cells, 'sub_ok' => $subOk ? 1 : 0];
            }
        }

        // Captains
        $rawCaptains = is_array($input['captains'] ?? null) ? $input['captains'] : [];
        if (count($rawCaptains) > CA_LIMITS['captains']) {
            throw new AuctionError(say($settings, 'An auction can have up to %d captains.', CA_LIMITS['captains']));
        }
        $existing = [];
        foreach (db_all('SELECT * FROM ca_captains WHERE auction_id = ?', [$auctionId]) as $row) {
            $existing[(int) $row['id']] = $row;
        }
        $keepIds = [];
        foreach (array_values($rawCaptains) as $position => $raw) {
            $name = text_limit((string) ($raw['name'] ?? ''), 60);
            if ($name === '') {
                throw new AuctionError(say($settings, 'Every captain needs a name.'));
            }
            $team = text_limit((string) ($raw['team'] ?? ''), 60) ?: text_limit(say($settings, 'Team') . ' ' . $name, 65);
            // Extra starting tokens and an overdraft budget, set by hand for weaker captains.
            $bonus = max(0, min(CA_SETTING_LIMITS['start_tokens'][1], (int) ($raw['bonus'] ?? 0)));
            $overdraft = max(0, min(CA_SETTING_LIMITS['start_tokens'][1], (int) ($raw['overdraft'] ?? 0)));
            $info = text_limit((string) ($raw['info'] ?? ''), CA_LIMITS['captain_info']);
            $id = (int) ($raw['id'] ?? 0);
            if ($id && isset($existing[$id])) {
                db_exec(
                    'UPDATE ca_captains SET name = ?, team_name = ?, sort_order = ?, bonus_tokens = ?, overdraft_budget = ?, overdraft_left = ?, tokens = ?, info = ? WHERE id = ?',
                    [$name, $team, $position, $bonus, $overdraft, $overdraft, $settings['start_tokens'] + $bonus, $info, $id]
                );
                $keepIds[] = $id;
            } else {
                $color = CA_TEAM_COLORS[$position % count(CA_TEAM_COLORS)];
                $keepIds[] = db_insert(
                    'INSERT INTO ca_captains (auction_id, name, team_name, access_key, color, tokens, sort_order, bonus_tokens, overdraft_budget, overdraft_left, info) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [$auctionId, $name, $team, new_access_key(), $color, $settings['start_tokens'] + $bonus, $position, $bonus, $overdraft, $overdraft, $info]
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
                $placeholders[] = '(?,?,?,?,?)';
                array_push($params, $auctionId, $player['name'], json_encode($player['cells'], JSON_UNESCAPED_UNICODE), $order, $player['sub_ok']);
            }
            db_exec('INSERT INTO ca_players (auction_id, name, data_json, sort_order, sub_ok) VALUES ' . implode(',', $placeholders), $params);
        }

        db_exec(
            'UPDATE ca_auctions SET title = ?, mode = ?, settings = ?, columns_json = ? WHERE id = ?',
            [$title, $mode, json_encode($settings), json_encode(['labels' => $labels, 'name_index' => $nameIndex, 'visible' => $visible, 'id_index' => $idIndex], JSON_UNESCAPED_UNICODE), $auctionId]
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
            throw new AuctionError(say($settings, 'Add at least two captains before starting.'));
        }
        if (!$playerIds) {
            throw new AuctionError(say($settings, 'Upload the player list before starting.'));
        }
        // Every captain must press Ready first.
        $waiting = array_column(db_all('SELECT name FROM ca_captains WHERE auction_id = ? AND ready_at IS NULL ORDER BY sort_order', [$auctionId]), 'name');
        if ($waiting) {
            throw new AuctionError(say($settings, 'You can start once every captain is ready. Still waiting for: %s.', implode(', ', $waiting)));
        }

        // The randomizer: a fresh, unbiased shuffle of every player.
        shuffle_secure($playerIds);
        foreach ($playerIds as $position => $playerId) {
            db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ?, captain_id = NULL, price = NULL, won_round = NULL, acquired_at = NULL, overdraft = 0 WHERE id = ?", [$position + 1, $playerId]);
        }
        db_exec(
            'UPDATE ca_captains SET tokens = ? + bonus_tokens, overdraft_left = overdraft_budget, overdrafts_used = 0 WHERE auction_id = ?',
            [$settings['start_tokens'], $auctionId]
        );
        db_exec('DELETE FROM ca_bids WHERE auction_id = ?', [$auctionId]);
        db_exec('DELETE FROM ca_lots WHERE auction_id = ?', [$auctionId]);
        db_exec('DELETE FROM ca_events WHERE auction_id = ?', [$auctionId]);

        $now = now_ms();
        db_exec(
            "UPDATE ca_auctions SET status = 'live', started_at = ?, round_no = 1, round_sales = 0, lot_count = 0, current_lot_id = NULL, next_lot_at = ?, paused_remaining_ms = NULL WHERE id = ?",
            [$now, $now + 4000, $auctionId]
        );
        // The all-time "auctions run" count on the home page. It never goes down.
        db_exec('INSERT INTO ca_counter (id, auctions_run) VALUES (1, 1) ON DUPLICATE KEY UPDATE auctions_run = auctions_run + 1');
        $auction['round_no'] = 1;
        log_event($auction, 'start', ['note' => say($settings, '%d players, %d captains, %s bidding', count($playerIds), $captainCount, $auction['mode'])]);
        bump_version($auctionId);
    });
}

/** A captain tells the organiser they are ready (or not yet) before the start. */
function set_captain_ready(string $auctionId, int $captainId, bool $ready): void
{
    db_transaction(function () use ($auctionId, $captainId, $ready) {
        $auction = lock_auction($auctionId);
        if ($auction['status'] !== 'setup') {
            throw new AuctionError('The auction has already started.');
        }
        db_exec('UPDATE ca_captains SET ready_at = ? WHERE id = ? AND auction_id = ?', [$ready ? now_ms() : null, $captainId, $auctionId]);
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

/**
 * The most a captain may bid on one player: their tokens minus the minimum bid held back
 * for every other open slot, so they can always afford to fill their team. The organiser can turn that off.
 */
function max_bid_for(int $tokens, int $roster, array $settings): int
{
    if (!$settings['hold_back']) {
        return $tokens;
    }
    $otherOpenSlots = max(0, $settings['team_size'] - $roster - 1);
    return $tokens - $otherOpenSlots * $settings['min_bid'];
}

/** The organiser's per-player cap for this captain (a % of their own starting tokens), or null when there is no cap. */
function bid_cap(array $captain, array $settings): ?int
{
    if ($settings['max_bid_pct'] <= 0) {
        return null;
    }
    $start = $settings['start_tokens'] + (int) ($captain['bonus_tokens'] ?? 0);
    return max($settings['min_bid'], intdiv($start * $settings['max_bid_pct'], 100));
}

/**
 * Every limit on one bid by this captain:
 *  reserve_max   - tokens left after holding back the minimum bid for each other open slot (never beatable)
 *  cap           - the organiser's per-player cap, or null
 *  max           - the most they can bid without an overdraft
 *  overdraft_max - the most they can bid using an overdraft (equal to max when they have none to use)
 */
function bid_limits(array $captain, array $settings): array
{
    $reserveMax = max_bid_for((int) $captain['tokens'], (int) $captain['roster'], $settings);
    $cap = bid_cap($captain, $settings);
    $max = $cap === null ? $reserveMax : min($reserveMax, $cap);
    $overdraftMax = $max;
    if ($cap !== null && overdraft_available($captain, $settings)) {
        $overdraftMax = min($reserveMax, $cap + (int) $captain['overdraft_left']);
    }
    return ['reserve_max' => $reserveMax, 'cap' => $cap, 'max' => $max, 'overdraft_max' => max($max, $overdraftMax)];
}

function overdraft_available(array $captain, array $settings): bool
{
    return $settings['overdraft_max'] > 0
        && (int) ($captain['overdrafts_used'] ?? 0) < $settings['overdraft_max']
        && (int) ($captain['overdraft_left'] ?? 0) > 0;
}

/**
 * Captains who can still bid: a free roster slot and enough tokens for the minimum bid after the reserve.
 * $min = the lowest bid on the player up now, when it is higher than the usual minimum.
 */
function eligible_captain_ids(string $auctionId, array $settings, ?int $min = null): array
{
    $ids = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        $roster = (int) $captain['roster'];
        if ($roster < $settings['team_size'] && max_bid_for((int) $captain['tokens'], $roster, $settings) >= ($min ?? $settings['min_bid'])) {
            $ids[] = (int) $captain['id'];
        }
    }
    return $ids;
}

/** True when this player falls under the organiser's higher minimum: floor_value found as a whole word in floor_column. */
function floor_applies_to(array $cells, array $settings): bool
{
    if ($settings['floor_column'] < 0 || $settings['floor_value'] === '' || $settings['floor_bid'] <= $settings['min_bid']) {
        return false;
    }
    $cell = (string) ($cells[$settings['floor_column']] ?? '');
    return (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($settings['floor_value'], '/') . '(?![\p{L}\p{N}])/iu', $cell);
}

/**
 * The lowest first bid on this player. Normally the minimum bid. A player under the higher minimum starts at floor_bid
 * while at least one captain with an open slot can bid that much without an overdraft; once nobody can, the usual
 * minimum applies again so the player can still be bought.
 */
function lot_min_bid(string $auctionId, int $playerId, array $settings): int
{
    if ($settings['floor_column'] < 0) {
        return $settings['min_bid'];
    }
    $cells = json_decode((string) db_value('SELECT data_json FROM ca_players WHERE id = ?', [$playerId]), true) ?: [];
    if (!floor_applies_to($cells, $settings)) {
        return $settings['min_bid'];
    }
    foreach (captains_with_rosters($auctionId) as $captain) {
        if ((int) $captain['roster'] < $settings['team_size'] && bid_limits($captain, $settings)['max'] >= $settings['floor_bid']) {
            return $settings['floor_bid'];
        }
    }
    return $settings['min_bid'];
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

/**
 * Closes the open lot: the top bid wins, or the player goes back for a later round.
 * $forced = the organiser closed it (Sell now / Finish), so a sealed tie goes to whoever bid first instead of pausing.
 * $pick = the tied captain the wheel picked (sealed only): they win at the top bid instead of whoever bid first.
 */
function resolve_lot(array $auction, array $lot, bool $forced = false, ?int $pick = null): void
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
        // Tie for the top bid with the tie pause on: stop and let the organiser settle it (Sell now, Skip or Resume).
        $tied = sealed_tie($bids);
        if ($tied && !$forced && $settings['tie_pause'] && $auction['status'] === 'live') {
            $names = array_column(db_all(
                'SELECT name FROM ca_captains WHERE id IN (' . implode(',', array_fill(0, count($tied), '?')) . ') ORDER BY sort_order, id',
                $tied
            ), 'name');
            db_exec("UPDATE ca_auctions SET status = 'paused', paused_remaining_ms = ?, next_lot_at = NULL WHERE id = ?", [$settings['sealed_seconds'] * 1000, $auction['id']]);
            // The amount stays in the organiser's log only (event_amount strips it for captains).
            log_event($auction, 'tie', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'amount' => (int) $bids[0]['amount'], 'note' => implode(', ', $names)]);
            bump_version($auction['id']);
            return;
        }
        $reveal = [];
        foreach ($bids as $bid) {
            $reveal[] = ['captain_id' => (int) $bid['captain_id'], 'amount' => (int) $bid['amount']];
            log_event($auction, 'reveal', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => (int) $bid['captain_id'], 'amount' => (int) $bid['amount']]);
        }
        if ($bids) {
            $winnerId = $pick ?? (int) $bids[0]['captain_id'];
            $price = (int) $bids[0]['amount'];
        }
    }

    // A winner must still be able to pay and have room (an undo can never reduce either, but be certain).
    $overdraft = 0;
    if ($winnerId !== null) {
        $captain = db_one('SELECT c.*, (SELECT COUNT(*) FROM ca_players p WHERE p.captain_id = c.id AND p.status IN ' . CA_ROSTER_STATUSES . ') AS roster FROM ca_captains c WHERE c.id = ?', [$winnerId]);
        if (!$captain || (int) $captain['tokens'] < $price || (int) $captain['roster'] >= $settings['team_size']) {
            $winnerId = null;
        } else {
            $overdraft = overdraft_part($price, $captain, $settings);
            if ($overdraft > 0 && (!overdraft_available($captain, $settings) || $overdraft > (int) $captain['overdraft_left'])) {
                $winnerId = null;
            }
        }
    }

    $now = now_ms();
    if ($winnerId !== null) {
        assign_player($auction, (int) $lot['player_id'], $winnerId, $price, 'sold', $overdraft);
        log_event($auction, 'sold', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $winnerId, 'amount' => $price]);
        if ($overdraft > 0) {
            $penalty = $settings['overdraft_penalty'];
            log_event($auction, 'overdraft', [
                'lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $winnerId, 'amount' => $overdraft,
                'note' => ((int) $captain['overdrafts_used'] + 1) . ' of ' . $settings['overdraft_max'] . ($penalty !== '' ? ' · Penalty: ' . $penalty : ''),
            ]);
        }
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

/** Captain ids sharing the top sealed bid when two or more do ([] when there is no tie). $bids are sorted highest first. */
function sealed_tie(array $bids): array
{
    if (count($bids) < 2 || (int) $bids[0]['amount'] !== (int) $bids[1]['amount']) {
        return [];
    }
    $top = (int) $bids[0]['amount'];
    $ids = [];
    foreach ($bids as $bid) {
        if ((int) $bid['amount'] === $top) {
            $ids[] = (int) $bid['captain_id'];
        }
    }
    return $ids;
}

/** True once this lot has paused on a tie: from then on it waits for the clock instead of revealing early. */
function lot_was_tied(array $auction, int $lotId): bool
{
    return (bool) db_value("SELECT COUNT(*) FROM ca_events WHERE auction_id = ? AND lot_id = ? AND type = 'tie'", [$auction['id'], $lotId]);
}

function assign_player(array $auction, int $playerId, int $captainId, int $price, string $status, int $overdraft = 0): void
{
    db_exec(
        'UPDATE ca_players SET status = ?, captain_id = ?, price = ?, won_round = ?, acquired_at = ?, queue_pos = NULL, overdraft = ? WHERE id = ?',
        [$status, $captainId, $price, (int) $auction['round_no'], now_ms(), $overdraft, $playerId]
    );
    if ($price > 0) {
        db_exec('UPDATE ca_captains SET tokens = tokens - ? WHERE id = ?', [$price, $captainId]);
    }
    if ($overdraft > 0) {
        db_exec('UPDATE ca_captains SET overdraft_left = overdraft_left - ?, overdrafts_used = overdrafts_used + 1 WHERE id = ?', [$overdraft, $captainId]);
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
        // Players willing to be a substitute skip the extra rounds: they wait until the end, where they
        // fill empty slots first.
        $setAside = (int) db_value("SELECT COUNT(*) FROM ca_players WHERE auction_id = ? AND status = 'unsold' AND sub_ok = 1", [$auctionId]);
        if ($setAside > 0) {
            db_exec("UPDATE ca_players SET status = 'setaside', queue_pos = NULL WHERE auction_id = ? AND status = 'unsold' AND sub_ok = 1", [$auctionId]);
            log_event($auction, 'setaside', ['note' => say($settings, ($setAside === 1 ? '%d player' : '%d players') . ' willing to sub set aside to fill empty slots at the end', $setAside)]);
        }
        $unsoldIds = array_map('intval', array_column(db_all("SELECT id FROM ca_players WHERE auction_id = ? AND status = 'unsold'", [$auctionId]), 'id'));
        // Unsold players come round again while each round still sells someone. A round with no sales
        // is the final pass: whoever is left is handed out free, or stays unsold if the organiser chose that.
        // With end_on_dry_round off the rounds keep going until the organiser presses Finish.
        if (!$unsoldIds || ((int) $auction['round_sales'] === 0 && $settings['end_on_dry_round'])) {
            finish_auction($auction);
            return;
        }
        shuffle_secure($unsoldIds);
        foreach ($unsoldIds as $position => $playerId) {
            db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ? WHERE id = ?", [$position + 1, $playerId]);
        }
        db_exec('UPDATE ca_auctions SET round_no = round_no + 1, round_sales = 0 WHERE id = ?', [$auctionId]);
        $auction['round_no'] = (int) $auction['round_no'] + 1;
        log_event($auction, 'round', ['note' => say($settings, count($unsoldIds) === 1 ? '%d unsold player is back up' : '%d unsold players are back up', count($unsoldIds))]);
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

/**
 * Ends the bidding. With pick_leftovers on (and leftovers and open slots to fill) the auction moves to 'picking',
 * where captains pick the leftovers themselves. Otherwise, or with $handOut (the organiser pressed Finish while
 * captains were picking), the leftovers are handed out at once.
 */
function finish_auction(array $auction, bool $handOut = false): void
{
    $auctionId = $auction['id'];
    $settings = auction_settings($auction);
    $lot = current_lot($auction);
    if ($lot && $lot['status'] === 'open') {
        db_exec("UPDATE ca_lots SET status = 'skipped', closed_at = ? WHERE id = ?", [now_ms(), (int) $lot['id']]);
    }

    if (!$handOut && $settings['free_fill'] && $settings['pick_leftovers'] && $auction['status'] !== 'picking') {
        db_exec("UPDATE ca_players SET status = 'leftover', queue_pos = NULL WHERE auction_id = ? AND status IN ('setaside','queued','unsold','onblock')", [$auctionId]);
        $left = (int) db_value("SELECT COUNT(*) FROM ca_players WHERE auction_id = ? AND status = 'leftover'", [$auctionId]);
        if ($left > 0 && open_slot_count($auctionId, $settings) > 0) {
            db_exec("UPDATE ca_auctions SET status = 'picking', next_lot_at = NULL, paused_remaining_ms = NULL WHERE id = ?", [$auctionId]);
            log_event($auction, 'picking', ['note' => say($settings, ($left === 1 ? '%d player' : '%d players') . ' left: captains with open spots pick them, most tokens left first', $left)]);
            bump_version($auctionId);
            return;
        }
    }
    hand_out_and_close($auction);
}

/** Leftover players are handed out free to teams with open slots, fewest players first (unless they stay unsold), and the auction ends. */
function hand_out_and_close(array $auction): void
{
    $auctionId = $auction['id'];
    $settings = auction_settings($auction);

    // Players set aside as willing subs fill empty slots first, then everyone else left over.
    $subs = array_map('intval', array_column(db_all("SELECT id FROM ca_players WHERE auction_id = ? AND (status = 'setaside' OR (status = 'leftover' AND sub_ok = 1))", [$auctionId]), 'id'));
    $rest = array_map('intval', array_column(db_all("SELECT id FROM ca_players WHERE auction_id = ? AND (status IN ('queued','unsold','onblock') OR (status = 'leftover' AND sub_ok = 0))", [$auctionId]), 'id'));
    shuffle_secure($subs);
    shuffle_secure($rest);
    $leftover = array_merge($subs, $rest);
    $teams = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        $teams[] = ['id' => (int) $captain['id'], 'roster' => (int) $captain['roster'], 'tiebreak' => random_int(0, PHP_INT_MAX)];
    }
    foreach ($leftover as $playerId) {
        usort($teams, fn ($a, $b) => [$a['roster'], $a['tiebreak']] <=> [$b['roster'], $b['tiebreak']]);
        if ($settings['free_fill'] && $teams && $teams[0]['roster'] < $settings['team_size']) {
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

/**
 * Captains with an open slot in picking order: whoever has picked the fewest leftovers so far, then the most tokens
 * left, then the order the captains were added. The first one picks next, so picks go round one at a time.
 */
function picking_order(string $auctionId, array $settings): array
{
    $picks = [];
    foreach (db_all("SELECT captain_id, COUNT(*) AS n FROM ca_events WHERE auction_id = ? AND type = 'pick' GROUP BY captain_id", [$auctionId]) as $row) {
        $picks[(int) $row['captain_id']] = (int) $row['n'];
    }
    $open = [];
    foreach (captains_with_rosters($auctionId) as $position => $captain) {
        if ((int) $captain['roster'] < $settings['team_size']) {
            $open[] = ['id' => (int) $captain['id'], 'key' => [$picks[(int) $captain['id']] ?? 0, -(int) $captain['tokens'], $position]];
        }
    }
    usort($open, fn ($a, $b) => $a['key'] <=> $b['key']);
    return array_column($open, 'id');
}

/** One leftover pick: the captain whose turn it is, or the organiser on their behalf. The auction ends once nobody is left to pick or no slot is open. */
function pick_leftover(string $auctionId, array $access, int $playerId): void
{
    db_transaction(function () use ($auctionId, $access, $playerId) {
        $auction = lock_auction($auctionId);
        $settings = auction_settings($auction);
        if ($auction['status'] !== 'picking') {
            throw new AuctionError(say($settings, 'Nobody is picking players right now.'));
        }
        $order = picking_order($auctionId, $settings);
        if (!$order) {
            hand_out_and_close($auction);
            return;
        }
        $picker = $order[0];
        if ($access['role'] !== 'organiser' && (int) $access['captain_id'] !== $picker) {
            throw new AuctionError('It is not your turn to pick.');
        }
        if (!db_value("SELECT 1 FROM ca_players WHERE id = ? AND auction_id = ? AND status = 'leftover'", [$playerId, $auctionId])) {
            throw new AuctionError(say($settings, 'That player has already been picked.'));
        }
        assign_player($auction, $playerId, $picker, 0, 'free');
        log_event($auction, 'pick', ['player_id' => $playerId, 'captain_id' => $picker, 'amount' => 0, 'note' => $access['role'] === 'organiser' ? 'Picked by the organiser' : null]);
        $left = (int) db_value("SELECT COUNT(*) FROM ca_players WHERE auction_id = ? AND status = 'leftover'", [$auctionId]);
        if ($left === 0 || open_slot_count($auctionId, $settings) === 0) {
            hand_out_and_close($auction);
            return;
        }
        bump_version($auctionId);
    });
}

/**
 * The lot open for bids, which must be the one the bid was made for ($lotId): a bid that arrives after the
 * clock ran out must never count for the next player.
 */
function require_open_lot(array $auction, int $lotId): array
{
    if ($auction['status'] !== 'live') {
        throw new AuctionError($auction['status'] === 'paused' ? 'The auction is paused.' : 'Bidding is not open right now.');
    }
    $lot = current_lot($auction);
    if (!$lot || (int) $lot['id'] !== $lotId) {
        throw new AuctionError(say(auction_settings($auction), 'Too late: bidding on that player has closed.'));
    }
    if ($lot['status'] !== 'open' || now_ms() >= (int) $lot['ends_at']) {
        throw new AuctionError(say(auction_settings($auction), 'Bidding on this player has closed.'));
    }
    return $lot;
}

function captain_for_bid(int $captainId, array $settings): array
{
    $captain = db_one('SELECT c.*, (SELECT COUNT(*) FROM ca_players p WHERE p.captain_id = c.id AND p.status IN ' . CA_ROSTER_STATUSES . ') AS roster FROM ca_captains c WHERE c.id = ?', [$captainId]);
    if (!$captain) {
        throw new AuctionError(say($settings, 'Captain not found.'));
    }
    if ((int) $captain['roster'] >= $settings['team_size']) {
        throw new AuctionError(say($settings, 'Your team is full.'));
    }
    return $captain;
}

function assert_within_max_bid(int $amount, array $captain, array $settings): void
{
    $tokens = (int) $captain['tokens'];
    $limits = bid_limits($captain, $settings);
    if ($amount <= $limits['overdraft_max']) {
        return;
    }
    if ($limits['overdraft_max'] === $limits['reserve_max']) {
        $max = $limits['reserve_max'];
        throw new AuctionError($max === $tokens
            ? 'You only have ' . $tokens . ' tokens.'
            : 'The most you can bid is ' . $max . ': you need to keep ' . ($tokens - $max) . ' tokens to fill your other open slots.');
    }
    if ($limits['overdraft_max'] > $limits['max']) {
        throw new AuctionError('The most you can bid is ' . $limits['overdraft_max'] . ': the cap of ' . $limits['cap'] . ' plus your overdraft of ' . ($limits['overdraft_max'] - $limits['cap']) . '.');
    }
    throw new AuctionError(say($settings, 'The most you can bid on one player is %d (%d%% of your starting tokens).', $limits['cap'], $settings['max_bid_pct']));
}

/** Tokens of a winning price that go over the cap (0 when there is no cap or the price is within it). */
function overdraft_part(int $price, array $captain, array $settings): int
{
    $cap = bid_cap($captain, $settings);
    return $cap === null ? 0 : max(0, $price - $cap);
}

/** Open bidding: every bid must beat the top bid by at least the increment and keeps the clock alive. */
function place_live_bid(string $auctionId, int $captainId, int $lotId, int $amount): void
{
    db_transaction(function () use ($auctionId, $captainId, $lotId, $amount) {
        $auction = lock_auction($auctionId);
        $lot = require_open_lot($auction, $lotId);
        if ($lot['mode'] !== 'live') {
            throw new AuctionError(say(auction_settings($auction), 'This player is on sealed bids.'));
        }
        $settings = auction_settings($auction);
        $captain = captain_for_bid($captainId, $settings);
        if ($lot['top_captain_id'] !== null && (int) $lot['top_captain_id'] === $captainId) {
            throw new AuctionError('You already hold the top bid.');
        }
        $required = $lot['top_bid'] === null ? lot_min_bid($auctionId, (int) $lot['player_id'], $settings) : (int) $lot['top_bid'] + $settings['increment'];
        if ($amount < $required) {
            throw new AuctionError('The lowest bid you can make now is ' . $required . '.');
        }
        assert_within_max_bid($amount, $captain, $settings);

        $now = now_ms();
        $endsAt = max((int) $lot['ends_at'], $now + $settings['reset_seconds'] * 1000);
        db_exec('UPDATE ca_lots SET top_bid = ?, top_captain_id = ?, ends_at = ? WHERE id = ?', [$amount, $captainId, $endsAt, (int) $lot['id']]);
        db_insert('INSERT INTO ca_bids (auction_id, lot_id, captain_id, amount, created_at) VALUES (?,?,?,?,?)', [$auctionId, (int) $lot['id'], $captainId, $amount, $now]);
        log_event($auction, 'bid', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $captainId, 'amount' => $amount]);
        bump_version($auctionId);
    });
}

/** Sealed bidding: one hidden bid (or a pass) per captain. A new one replaces it until the clock runs out or everyone has decided. */
function place_sealed_bid(string $auctionId, int $captainId, int $lotId, ?int $amount): void
{
    db_transaction(function () use ($auctionId, $captainId, $lotId, $amount) {
        $auction = lock_auction($auctionId);
        $lot = require_open_lot($auction, $lotId);
        if ($lot['mode'] !== 'sealed') {
            throw new AuctionError(say(auction_settings($auction), 'This player is on open bidding.'));
        }
        $settings = auction_settings($auction);
        $captain = captain_for_bid($captainId, $settings);
        $lotMin = lot_min_bid($auctionId, (int) $lot['player_id'], $settings);
        if ($amount !== null) {
            if ($amount < $lotMin) {
                throw new AuctionError($lotMin > $settings['min_bid']
                    ? say($settings, 'The minimum bid for this player is %d.', $lotMin)
                    : 'The minimum bid is ' . $lotMin . '.');
            }
            assert_within_max_bid($amount, $captain, $settings);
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
        // The amount is kept for the organiser's log only; event_amount() strips it for everyone else.
        log_event($auction, $amount === null ? 'pass' : 'sealed', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $captainId, 'amount' => $amount]);

        // Everyone who can bid has decided: reveal now instead of waiting out the clock.
        // After a tie pause everyone has already decided, so the clock runs out to give every tied captain the same chance to change.
        // Captains who can't reach this player's minimum bid don't hold up the reveal.
        $eligible = eligible_captain_ids($auctionId, $settings, $lotMin);
        $decided =array_map('intval', array_column(db_all('SELECT DISTINCT captain_id FROM ca_bids WHERE lot_id = ?', [(int) $lot['id']]), 'captain_id'));
        if (!array_diff($eligible, $decided) && !lot_was_tied($auction, (int) $lot['id'])) {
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
        // While captains pick the leftovers, Finish hands out whoever is still left.
        if ($auction['status'] === 'picking' && $operation === 'finish') {
            finish_auction($auction, true);
            return;
        }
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
                    throw new AuctionError(say($settings, 'No player is up for bidding right now.'));
                }
                resolve_lot($auction, $lot, true);
                return;

            case 'wheel':
                // Paused on a sealed tie: the server picks one of the tied captains at random and they win at the tied price.
                if (!$settings['tie_pause'] || !$settings['tie_wheel']) {
                    throw new AuctionError('The tie wheel is not switched on for this auction.');
                }
                if (!$lotOpen || $lot['mode'] !== 'sealed' || $auction['status'] !== 'paused' || !lot_was_tied($auction, (int) $lot['id'])) {
                    throw new AuctionError('There is no tie to settle right now.');
                }
                $bids = db_all('SELECT captain_id, amount FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL ORDER BY amount DESC, created_at ASC, id ASC', [(int) $lot['id']]);
                $tied = sealed_tie($bids);
                if (!$tied) {
                    throw new AuctionError('There is no tie to settle right now.');
                }
                $winner = $tied[random_int(0, count($tied) - 1)];
                $names = array_column(db_all(
                    'SELECT name FROM ca_captains WHERE id IN (' . implode(',', array_fill(0, count($tied), '?')) . ') ORDER BY sort_order, id',
                    $tied
                ), 'name');
                log_event($auction, 'wheel', ['lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => $winner, 'amount' => (int) $bids[0]['amount'], 'note' => implode(', ', $names)]);
                // Back to live so the next player is scheduled, with time for every screen to watch the wheel first.
                db_exec("UPDATE ca_auctions SET status = 'live', paused_remaining_ms = NULL WHERE id = ?", [$auctionId]);
                $auction['status'] = 'live';
                resolve_lot($auction, $lot, true, $winner);
                db_exec('UPDATE ca_auctions SET next_lot_at = next_lot_at + ? WHERE id = ? AND next_lot_at IS NOT NULL', [CA_WHEEL_MS, $auctionId]);
                return;

            case 'skip':
                if (!$lotOpen) {
                    throw new AuctionError(say($settings, 'No player is up for bidding right now.'));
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
                $overdraft = (int) db_value('SELECT overdraft FROM ca_players WHERE id = ?', [(int) $sale['player_id']]);
                db_exec('UPDATE ca_captains SET tokens = tokens + ? WHERE id = ?', [(int) $sale['top_bid'], (int) $sale['top_captain_id']]);
                if ($overdraft > 0) {
                    db_exec('UPDATE ca_captains SET overdraft_left = overdraft_left + ?, overdrafts_used = GREATEST(0, overdrafts_used - 1) WHERE id = ?', [$overdraft, (int) $sale['top_captain_id']]);
                }
                db_exec("UPDATE ca_players SET status = 'queued', queue_pos = ?, captain_id = NULL, price = NULL, won_round = NULL, acquired_at = NULL, overdraft = 0 WHERE id = ?", [$firstPosition - 1, (int) $sale['player_id']]);
                db_exec("UPDATE ca_lots SET status = 'undone' WHERE id = ?", [(int) $sale['id']]);
                if ((int) $sale['round_no'] === (int) $auction['round_no']) {
                    db_exec('UPDATE ca_auctions SET round_sales = GREATEST(0, round_sales - 1) WHERE id = ?', [$auctionId]);
                }
                log_event($auction, 'undo', [
                    'lot_id' => (int) $sale['id'], 'player_id' => (int) $sale['player_id'], 'captain_id' => (int) $sale['top_captain_id'], 'amount' => (int) $sale['top_bid'],
                    'note' => $overdraft > 0 ? 'Overdraft of ' . $overdraft . ' given back' : null,
                ]);
                break;

            case 'reject':
                // Opt-in only. Every rejection goes in the public activity feed and the history.
                if (!$settings['allow_reject']) {
                    throw new AuctionError('Rejecting bids was not turned on for this auction.');
                }
                if (!$lotOpen || $lot['mode'] !== 'live' || $lot['top_captain_id'] === null) {
                    throw new AuctionError('There is no live top bid to reject.');
                }
                $topBid = db_one('SELECT id FROM ca_bids WHERE lot_id = ? AND captain_id = ? AND amount = ? ORDER BY id DESC LIMIT 1', [(int) $lot['id'], (int) $lot['top_captain_id'], (int) $lot['top_bid']]);
                if ($topBid) {
                    db_exec('DELETE FROM ca_bids WHERE id = ?', [(int) $topBid['id']]);
                }
                $previous = db_one('SELECT captain_id, amount FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL ORDER BY amount DESC, id ASC LIMIT 1', [(int) $lot['id']]);
                $endsAt = max((int) $lot['ends_at'], $now + $settings['reset_seconds'] * 1000);
                db_exec(
                    'UPDATE ca_lots SET top_bid = ?, top_captain_id = ?, ends_at = ? WHERE id = ?',
                    [$previous ? (int) $previous['amount'] : null, $previous ? (int) $previous['captain_id'] : null, $endsAt, (int) $lot['id']]
                );
                if ($auction['status'] === 'paused') {
                    db_exec('UPDATE ca_auctions SET paused_remaining_ms = GREATEST(COALESCE(paused_remaining_ms, 0), ?) WHERE id = ?', [$settings['reset_seconds'] * 1000, $auctionId]);
                }
                log_event($auction, 'reject', [
                    'lot_id' => (int) $lot['id'], 'player_id' => (int) $lot['player_id'], 'captain_id' => (int) $lot['top_captain_id'], 'amount' => (int) $lot['top_bid'],
                    'note' => 'Rejected by the organiser',
                ]);
                break;

            case 'finish':
                // A player on the block who already has bids goes to the winning bid, not into the free hand-out.
                if ($lotOpen && (int) db_value('SELECT COUNT(*) FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL', [(int) $lot['id']]) > 0) {
                    resolve_lot($auction, $lot, true);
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

/** A contact column (Discord, e-mail, phone): never shown to captains while the player is up for bids. */
function is_contact_label(string $label): bool
{
    return (bool) preg_match('/discord|e-?mail|phone/i', $label);
}

/**
 * The player card on the block. The organiser sees every chosen column; captains get the same minus
 * contact columns like Discord (the captain who drafts the player sees those in their player list).
 */
function lot_fields(array $columns, array $cells, bool $isOrganiser): array
{
    $fields = player_fields($columns, $cells);
    if ($isOrganiser) {
        return $fields;
    }
    return array_values(array_filter($fields, fn ($field) => !is_contact_label((string) $field[0])));
}

/** The tokens on a log entry. Sealed bid amounts, including ones a captain later changed, only ever go to the organiser. */
function event_amount(array $event, bool $isOrganiser): ?int
{
    if ($event['amount'] === null || ($event['type'] === 'sealed' && !$isOrganiser)) {
        return null;
    }
    return (int) $event['amount'];
}

/**
 * An event as one viewer may see it. Captains never see a tie's amount or who tied. With hide_passes on,
 * captains see a sealed bid or a pass only as "made their choice", so nobody can tell who passed.
 */
function event_for_viewer(array $event, array $settings, bool $isOrganiser): array
{
    $type = $event['type'];
    $note = $event['note'];
    $amount = event_amount($event, $isOrganiser);
    if (!$isOrganiser) {
        if ($type === 'tie') {
            $amount = null;
            $note = null;
        } elseif ($settings['hide_passes'] && ($type === 'sealed' || $type === 'pass')) {
            $type = 'decided';
            $amount = null;
        }
    }
    return ['type' => $type, 'amount' => $amount, 'note' => $note];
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
    foreach (db_all('SELECT id, name, status, captain_id, price, won_round, acquired_at, overdraft FROM ca_players WHERE auction_id = ? ORDER BY acquired_at, id', [$auctionId]) as $player) {
        $playerNames[(int) $player['id']] = $player['name'];
        if (in_array($player['status'], ['sold', 'free'], true)) {
            $rosters[(int) $player['captain_id']][] = [
                'id'    => (int) $player['id'],
                'name'  => $player['name'],
                'price' => (int) $player['price'],
                'free'  => $player['status'] === 'free',
                'overdraft' => (int) $player['overdraft'],
            ];
        }
    }

    $captains = [];
    foreach (captains_with_rosters($auctionId) as $captain) {
        $id = (int) $captain['id'];
        $limits = bid_limits($captain, $settings);
        $entry = [
            'id'      => $id,
            'name'    => $captain['name'],
            'team'    => $captain['team_name'],
            'color'   => $captain['color'],
            'info'    => $settings['captain_info'] ? $captain['info'] : '',
            'tokens'  => (int) $captain['tokens'],
            'start'   => $settings['start_tokens'] + (int) $captain['bonus_tokens'],
            'bonus'   => (int) $captain['bonus_tokens'],
            'max_bid' => max(0, $limits['max']),
            'reserve_max' => max(0, $limits['reserve_max']),
            'cap'     => $limits['cap'],
            'overdraft_max'    => max(0, $limits['overdraft_max']),
            'overdraft_budget' => (int) $captain['overdraft_budget'],
            'overdraft_left'   => (int) $captain['overdraft_left'],
            'overdrafts_used'  => (int) $captain['overdrafts_used'],
            'ready'   => $captain['ready_at'] !== null,
            'roster'  => $rosters[$id] ?? [],
        ];
        if ($isOrganiser) {
            $entry['key'] = $captain['access_key'];
        }
        $captains[] = $entry;
    }

    $counts = ['total' => 0, 'queued' => 0, 'unsold' => 0, 'setaside' => 0, 'drafted' => 0, 'undrafted' => 0];
    foreach (db_all('SELECT status, COUNT(*) AS n FROM ca_players WHERE auction_id = ? GROUP BY status', [$auctionId]) as $row) {
        $n = (int) $row['n'];
        $counts['total'] += $n;
        if (in_array($row['status'], ['queued', 'onblock'], true)) {
            $counts['queued'] += $n;
        } elseif ($row['status'] === 'unsold' || $row['status'] === 'leftover') {
            $counts['unsold'] += $n;
        } elseif (in_array($row['status'], ['sold', 'free'], true)) {
            $counts['drafted'] += $n;
        } elseif ($row['status'] === 'undrafted') {
            $counts['undrafted'] += $n;
        } elseif ($row['status'] === 'setaside') {
            $counts['setaside'] += $n;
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
            // The lowest first bid: the usual minimum, or the higher minimum for this player while it applies.
            'min_bid'     => $isOpen ? lot_min_bid($auctionId, (int) $lot['player_id'], $settings) : $settings['min_bid'],
            'player'      => $player ? [
                'id'     => (int) $player['id'],
                'name'   => $player['name'],
                'fields' => lot_fields($columns, json_decode($player['data_json'], true) ?: [], $isOrganiser),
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
            // Paused on a tie: everyone sees the auction is waiting on the organiser; only the organiser sees who and how much.
            if ($auction['status'] === 'paused' && lot_was_tied($auction, (int) $lot['id'])) {
                $sealed = db_all('SELECT captain_id, amount FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL ORDER BY amount DESC, created_at ASC, id ASC', [(int) $lot['id']]);
                $tied = sealed_tie($sealed);
                if ($tied) {
                    $lotState['tie'] = [
                        'captains' => $isOrganiser ? $tied : [],
                        'amount'   => $isOrganiser ? (int) $sealed[0]['amount'] : null,
                        'me'       => $access['captain_id'] !== null && in_array((int) $access['captain_id'], $tied, true),
                    ];
                }
            }
        } else {
            // Passes stay in the organiser's view only when hide_passes is on.
            $shown = ($lot['mode'] === 'sealed' && $settings['hide_passes'] && !$isOrganiser)
                ? array_values(array_filter($bids, fn ($bid) => $bid['amount'] !== null))
                : $bids;
            $lotState['bids'] = array_map(fn ($bid) => [
                'captain' => (int) $bid['captain_id'],
                'amount'  => $bid['amount'] === null ? null : (int) $bid['amount'],
                'at'      => (int) $bid['created_at'],
            ], array_slice($shown, 0, 30));
        }
        // The tie wheel settled this player: everyone gets who was on it and who it landed on, so every screen plays the spin.
        $spin = $lot['mode'] === 'sealed' ? db_one("SELECT captain_id, at_ms FROM ca_events WHERE auction_id = ? AND lot_id = ? AND type = 'wheel' ORDER BY id DESC LIMIT 1", [$auctionId, (int) $lot['id']]) : null;
        if ($spin) {
            $sealed = db_all('SELECT captain_id, amount FROM ca_bids WHERE lot_id = ? AND amount IS NOT NULL ORDER BY amount DESC, created_at ASC, id ASC', [(int) $lot['id']]);
            $lotState['wheel'] = [
                'captains' => sealed_tie($sealed),
                'winner'   => (int) $spin['captain_id'],
                'at'       => (int) $spin['at_ms'],
                'ms'       => CA_WHEEL_MS,
            ];
        }
    }

    $feed = array_map(fn ($event) => [
        'id'      => (int) $event['id'],
        'at'      => (int) $event['at_ms'],
        'round'   => (int) $event['round_no'],
        'player'  => $event['player_id'] === null ? null : ($playerNames[(int) $event['player_id']] ?? null),
        'captain' => $event['captain_id'] === null ? null : (int) $event['captain_id'],
    ] + event_for_viewer($event, $settings, $isOrganiser), db_all("SELECT * FROM ca_events WHERE auction_id = ? AND type NOT IN ('lot','reveal') ORDER BY id DESC LIMIT 40", [$auctionId]));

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
            'round_sales'         => (int) $auction['round_sales'],
            // A later round with no sales yet: if it ends that way, so does the auction. Every screen gets a warning.
            'final_round'         => in_array($auction['status'], ['live', 'paused'], true) && $settings['end_on_dry_round']
                && (int) $auction['round_no'] >= 2 && (int) $auction['round_sales'] === 0,
            'lot_count'           => (int) $auction['lot_count'],
            'next_lot_at'         => $auction['next_lot_at'] === null ? null : (int) $auction['next_lot_at'],
            'paused_remaining_ms' => $auction['paused_remaining_ms'] === null ? null : (int) $auction['paused_remaining_ms'],
            'started_at'          => $auction['started_at'] === null ? null : (int) $auction['started_at'],
            'finished_at'         => $auction['finished_at'] === null ? null : (int) $auction['finished_at'],
            'settings'            => $settings,
            'captain_label'       => captain_info_label($settings, $columns),
            'flyer'               => $settings['player_list'] ? flyer_key($auctionId) : null,
        ],
        'captains' => $captains,
        'counts'   => $counts,
        'lot'      => $lotState,
        'picking'  => $auction['status'] === 'picking' ? picking_state($auctionId, $settings, $columns, $isOrganiser) : null,
        'feed'     => $feed,
    ];
}

/** Captains picking the leftovers: whose turn it is, the order after them, and the players left (A to Z, so nothing gives away the old queue). */
function picking_state(string $auctionId, array $settings, array $columns, bool $isOrganiser): array
{
    $players = array_map(fn ($player) => [
        'id'     => (int) $player['id'],
        'name'   => $player['name'],
        'sub'    => (bool) $player['sub_ok'],
        'fields' => lot_fields($columns, json_decode($player['data_json'], true) ?: [], $isOrganiser),
    ], db_all("SELECT id, name, sub_ok, data_json FROM ca_players WHERE auction_id = ? AND status = 'leftover' ORDER BY name, id", [$auctionId]));
    $order = picking_order($auctionId, $settings);
    return ['turn' => $order[0] ?? null, 'order' => $order, 'players' => $players];
}

// ---------------------------------------------------------------- player list (opt-in)

/**
 * Read-only key for the shareable player-list flyer. Derived from the auction id with a server secret,
 * so it needs no storage, never matches a captain key (24 vs 32 characters) and only ever opens the list.
 */
function flyer_key(string $auctionId): string
{
    return substr(hash_hmac('sha256', 'ca-flyer|' . $auctionId, 'ca-flyer|' . (string) config('db.pass', '') . '|' . (string) config('db.name', '')), 0, 24);
}

function is_flyer_key(string $auctionId, string $key): bool
{
    return (bool) preg_match('/^[a-f0-9]{24}$/', $key) && hash_equals(flyer_key($auctionId), $key);
}

/**
 * Every player and where they stand now. Waiting players come sorted by name, never in queue order,
 * so the list cannot give away who comes up next. Details: the organiser and the captain who drafted a
 * player get every visible column; other captains get the visible columns minus contact columns like
 * Discord (as on the block); the public flyer gets only the game ID column (or, with flyer_details on, what other captains get). $access role: 'organiser', 'captain' or 'flyer'. Only the organiser sees it while the option is off.
 */
function player_pool(string $auctionId, array $access): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $settings = auction_settings($auction);
    if (!$settings['player_list'] && $access['role'] !== 'organiser') {
        throw new AuctionError(say($settings, 'The organiser has not shared the player list for this auction.'));
    }
    $columns = auction_columns($auction);

    $captains = array_map(fn ($row) => [
        'id'    => (int) $row['id'],
        'name'  => $row['name'],
        'team'  => $row['team_name'],
        'color' => $row['color'],
    ], db_all('SELECT id, name, team_name, color FROM ca_captains WHERE auction_id = ? ORDER BY sort_order, id', [$auctionId]));

    $lot = $auction['status'] === 'setup' ? null : current_lot($auction);
    $upId = $lot && $lot['status'] === 'open' ? (int) $lot['player_id'] : null;

    $players = [];
    foreach (db_all('SELECT id, name, data_json, status, captain_id, price FROM ca_players WHERE auction_id = ?', [$auctionId]) as $row) {
        $status = match ($row['status']) {
            'sold'      => 'sold',
            'free'      => 'free',
            'setaside'  => 'subs',
            'undrafted' => 'undrafted',
            default     => 'waiting',
        };
        if ((int) $row['id'] === $upId) {
            $status = 'up';
        }
        $drafted = $status === 'sold' || $status === 'free';
        $cells = json_decode($row['data_json'], true) ?: [];
        // Full details (Discord etc.) only for the organiser and the captain who drafted this player.
        // Other captains get what the player card in the auction shows: the chosen columns minus contact
        // columns, game ID first. The public flyer gets the name and the game ID column only, unless the
        // organiser chose flyer_details, which gives it the same details as other captains.
        $full = $access['role'] === 'organiser'
            || ($access['role'] === 'captain' && $drafted && $row['captain_id'] !== null && (int) $row['captain_id'] === (int) ($access['captain_id'] ?? 0));
        $gameId = $columns['id_index'] >= 0 ? trim((string) ($cells[$columns['id_index']] ?? '')) : '';
        $idField = $gameId !== '' ? [[$columns['labels'][$columns['id_index']] ?? 'ID', $gameId]] : [];
        if ($full) {
            $fields = player_fields($columns, $cells);
        } elseif ($access['role'] === 'captain' || ($access['role'] === 'flyer' && $settings['flyer_details'])) {
            $idLabel = $idField ? $idField[0][0] : null;
            $rest = array_filter(lot_fields($columns, $cells, false), fn ($f) => $f[0] !== $idLabel);
            $fields = array_merge($idField, array_values($rest));
        } else {
            $fields = $idField;
        }
        $players[] = [
            'name'    => $row['name'],
            'fields'  => $fields,
            'full'    => $full,
            'status'  => $status,
            'captain' => $drafted && $row['captain_id'] !== null ? (int) $row['captain_id'] : null,
            'price'   => $status === 'sold' && $row['price'] !== null ? (int) $row['price'] : null,
        ];
    }
    usort($players, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

    return [
        'title'    => $auction['title'],
        'status'   => $auction['status'],
        'mode'     => $auction['mode'],
        'team_size' => $settings['team_size'],
        'item_sale' => $settings['item_sale'],
        'words'    => $settings['words'],
        'shared'   => (bool) $settings['player_list'],
        'id_label' => $columns['id_index'] >= 0 ? ($columns['labels'][$columns['id_index']] ?? '') : '',
        'captains' => $captains,
        'players'  => $players,
        'flyer'    => $settings['player_list'] && $access['role'] !== 'flyer' ? flyer_key($auctionId) : null,
        // The viewing captain's own stars; nobody else's are ever sent.
        'starred'  => $access['role'] === 'captain' ? captain_stars($auctionId, (int) $access['captain_id']) : null,
    ];
}

function captain_stars(string $auctionId, int $captainId): array
{
    $raw = db_value('SELECT stars_json FROM ca_captains WHERE id = ? AND auction_id = ?', [$captainId, $auctionId]);
    $names = json_decode((string) $raw, true);
    return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
}

/**
 * Saves the players a captain starred on their player list. Starring happens before the start, but the
 * list stays editable until the auction finishes. Only names of players in this auction are kept.
 */
function set_captain_stars(string $auctionId, int $captainId, array $names): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $settings = auction_settings($auction);
    if (!$settings['player_list']) {
        throw new AuctionError(say($settings, 'The organiser has not shared the player list for this auction.'));
    }
    if ($auction['status'] === 'finished') {
        throw new AuctionError('The auction has finished.');
    }
    $known = array_flip(array_column(db_all('SELECT name FROM ca_players WHERE auction_id = ?', [$auctionId]), 'name'));
    $keep = [];
    foreach ($names as $name) {
        if (is_string($name) && isset($known[$name]) && !in_array($name, $keep, true)) {
            $keep[] = $name;
        }
    }
    db_exec('UPDATE ca_captains SET stars_json = ? WHERE id = ? AND auction_id = ?', [json_encode($keep, JSON_UNESCAPED_UNICODE), $captainId, $auctionId]);
    return $keep;
}

/** Everything recorded about an auction, for the results page and the CSV/JSON downloads. */
function auction_history(string $auctionId, array $access): array
{
    $auction = db_one('SELECT * FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $settings = auction_settings($auction);
    $columns = auction_columns($auction);
    $captains = array_map(fn ($row) => [
        'id'     => (int) $row['id'],
        'name'   => $row['name'],
        'team'   => $row['team_name'],
        'color'  => $row['color'],
        'info'   => $settings['captain_info'] ? $row['info'] : '',
        'tokens' => (int) $row['tokens'],
        'start'  => $settings['start_tokens'] + (int) $row['bonus_tokens'],
        'bonus'  => (int) $row['bonus_tokens'],
        'overdraft_budget' => (int) $row['overdraft_budget'],
        'overdraft_used'   => (int) $row['overdraft_budget'] - (int) $row['overdraft_left'],
        'overdrafts_used'  => (int) $row['overdrafts_used'],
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
        'overdraft' => (int) $row['overdraft'],
        'sub_ok'   => (bool) $row['sub_ok'],
    ], db_all('SELECT * FROM ca_players WHERE auction_id = ? ORDER BY sort_order, id', [$auctionId]));

    $isOrganiser = $access['role'] === 'organiser';
    $events = array_map(fn ($row) => [
        'id'      => (int) $row['id'],
        'at'      => (int) $row['at_ms'],
        'round'   => (int) $row['round_no'],
        'lot'     => $row['lot_id'] === null ? null : (int) $row['lot_id'],
        'player'  => $row['player_id'] === null ? null : (int) $row['player_id'],
        'captain' => $row['captain_id'] === null ? null : (int) $row['captain_id'],
    ] + event_for_viewer($row, $settings, $isOrganiser), db_all('SELECT * FROM ca_events WHERE auction_id = ? ORDER BY id', [$auctionId]));

    return [
        'auction'  => [
            'id'          => $auction['id'],
            'title'       => $auction['title'],
            'status'      => $auction['status'],
            'mode'        => $auction['mode'],
            'settings'    => $settings,
            'captain_label' => captain_info_label($settings, $columns),
            'created_at'  => (int) $auction['created_at'],
            'started_at'  => $auction['started_at'] === null ? null : (int) $auction['started_at'],
            'finished_at' => $auction['finished_at'] === null ? null : (int) $auction['finished_at'],
            'delete_at'   => auction_delete_at($auction),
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
    $auction = db_one('SELECT id, title, status, mode, settings, created_at, started_at, finished_at, updated_at FROM ca_auctions WHERE id = ?', [$auctionId]);
    if (!$auction) {
        throw new AuctionError('This auction does not exist.');
    }
    $settings = auction_settings($auction);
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
        'delete_at'   => auction_delete_at($auction),
        'item_sale'   => $settings['item_sale'],
        'words'       => $settings['words'],
    ];
}

// ---------------------------------------------------------------- retention

/** Auctions that never start are removed this long after they were created. */
const CA_KEEP_SETUP_DAYS = 30;
/** Started auctions are removed this long after they finish (or after their last activity if never finished). */
const CA_KEEP_DAYS = 90;

/** When this auction will be removed automatically (Unix ms). */
function auction_delete_at(array $auction): int
{
    $day = 86400 * 1000;
    if ($auction['status'] === 'setup') {
        return (int) $auction['created_at'] + CA_KEEP_SETUP_DAYS * $day;
    }
    $last = $auction['finished_at'] ?? $auction['updated_at'] ?? $auction['started_at'] ?? $auction['created_at'];
    return (int) $last + CA_KEEP_DAYS * $day;
}

/** Removes an auction and everything recorded about it: captains, players, lots, bids and the history. */
function delete_auction(string $auctionId): void
{
    db_transaction(function () use ($auctionId) {
        foreach (['ca_bids', 'ca_events', 'ca_lots', 'ca_players', 'ca_captains'] as $table) {
            db_exec("DELETE FROM {$table} WHERE auction_id = ?", [$auctionId]);
        }
        db_exec('DELETE FROM ca_auctions WHERE id = ?', [$auctionId]);
    });
}

/**
 * Deletes expired auctions a few at a time: never started after 30 days, everything else 90 days
 * after it finished (or after its last activity, for one that was left running). Returns how many went.
 */
function cleanup_old_auctions(?int $now = null): int
{
    $now ??= now_ms();
    $day = 86400 * 1000;
    $ids = array_column(db_all(
        "SELECT id FROM ca_auctions
          WHERE (status = 'setup' AND created_at < ?)
             OR (status <> 'setup' AND COALESCE(finished_at, updated_at) < ?)
          LIMIT 20",
        [$now - CA_KEEP_SETUP_DAYS * $day, $now - CA_KEEP_DAYS * $day]
    ), 'id');
    foreach ($ids as $id) {
        delete_auction($id);
    }
    return count($ids);
}
