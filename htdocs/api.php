<?php
declare(strict_types=1);

// JSON API. Access is by key only (no cookies): the organiser key or a captain's private key is sent in
// the X-Auction-Key header, so links never put a key in server logs and no request can be forged cross-site.

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function respond(array $body, int $status = 200): void
{
    http_response_code($status);
    $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
    if (empty($GLOBALS['CA_LIVE_CHANGED']) || !live_settings()) {
        echo $json;
        exit;
    }
    // Something changed: send the answer first, then tell everyone else in the room over Pusher.
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    ignore_user_abort(true);
    live_announce_changes();
    exit;
}

function request_body(): array
{
    // Room for the largest player list setup allows (3 MB of CSV grows when sent as JSON).
    $raw = file_get_contents('php://input', false, null, 0, 8 * 1024 * 1024);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new AuctionError('The request could not be read.');
    }
    return $data;
}

/** Refuses an action once a visitor has $max successful uses within the window. Visitors are kept only as a keyed hash. */
function rate_check(string $bucket, int $max, int $windowMs, string $message): string
{
    $visitor = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'ca-rate|' . (string) config('db.pass', '') . '|' . (string) config('db.name', ''));
    $now = now_ms();
    db_exec('DELETE FROM ca_rate WHERE bucket = ? AND created_at < ?', [$bucket, $now - $windowMs]);
    $used = (int) db_value('SELECT COUNT(*) FROM ca_rate WHERE bucket = ? AND visitor = ?', [$bucket, $visitor]);
    if ($used >= $max) {
        respond(['ok' => false, 'error' => $message], 429);
    }
    return $visitor;
}

/** Counts one successful use of an action against a visitor. */
function rate_record(string $bucket, string $visitor): void
{
    db_exec('INSERT INTO ca_rate (bucket, visitor, created_at) VALUES (?, ?, ?)', [$bucket, $visitor, now_ms()]);
}

function require_access(string $auctionId, ?string $role = null): array
{
    $access = resolve_access($auctionId, (string) ($_SERVER['HTTP_X_AUCTION_KEY'] ?? ''));
    if (!$access) {
        $gone = !db_value('SELECT 1 FROM ca_auctions WHERE id = ?', [$auctionId]);
        respond(['ok' => false, 'gone' => $gone, 'error' => $gone
            ? 'This auction no longer exists. The organiser deleted it, or it expired (auctions are removed 90 days after they finish).'
            : 'This link is not valid for this auction.'], $gone ? 404 : 403);
    }
    if ($role !== null && $access['role'] !== $role) {
        respond(['ok' => false, 'error' => $role === 'organiser' ? 'Only the organiser can do that.' : 'This link can\'t be used to bid.'], 403);
    }
    return $access;
}

/** The player (lot) a bid was made for, so a late bid can't land on the next player. */
function bid_lot(array $body): int
{
    $lotId = filter_var($body['lot'] ?? null, FILTER_VALIDATE_INT);
    if ($lotId === false || $lotId < 1) {
        throw new AuctionError('This page is out of date. Refresh it and bid again.');
    }
    return $lotId;
}

/**
 * Captains only get the columns the organiser chose to show (plus the name). Hidden columns,
 * such as contact details, stay with the organiser.
 */
function history_for_viewer(array $history, array $access): array
{
    if ($access['role'] === 'organiser') {
        return $history;
    }
    $columns = $history['columns'];
    $allowed = array_flip(array_merge([(int) $columns['name_index']], array_map('intval', $columns['visible'])));
    foreach ($history['players'] as &$player) {
        foreach ($player['cells'] as $index => $cell) {
            if (!isset($allowed[$index])) {
                $player['cells'][$index] = '';
            }
        }
    }
    unset($player);
    foreach ($history['columns']['labels'] as $index => $label) {
        if (!isset($allowed[$index])) {
            $history['columns']['labels'][$index] = '';
        }
    }
    return $history;
}

try {
    db_migrate();

    $action = (string) ($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $auctionId = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['a'] ?? ''));
    $writes = ['create', 'save_setup', 'start', 'bid', 'sealed', 'control', 'pick', 'ready', 'stars', 'delete'];
    if (in_array($action, $writes, true) && $method !== 'POST') {
        respond(['ok' => false, 'error' => 'Use POST.'], 405);
    }

    switch ($action) {
        case 'create':
            $body = request_body();
            $visitor = rate_check('create', 10, 3600 * 1000, 'Too many new auctions from this connection. Try again in an hour.');
            cleanup_old_auctions();
            $created = create_auction((string) ($body['title'] ?? ''));
            rate_record('create', $visitor);
            respond(['ok' => true] + $created);

        case 'setup':
            require_access($auctionId, 'organiser');
            respond(['ok' => true, 'setup' => get_setup($auctionId)]);

        case 'save_setup':
            require_access($auctionId, 'organiser');
            respond(['ok' => true, 'setup' => save_setup($auctionId, request_body())]);

        case 'start':
            require_access($auctionId, 'organiser');
            start_auction($auctionId);
            respond(['ok' => true]);

        case 'state':
            $access = require_access($auctionId);
            auction_tick($auctionId);
            respond(['ok' => true, 'live' => live_client_info($auctionId)] + auction_state($auctionId, $access, (int) ($_GET['v'] ?? 0)));

        case 'bid':
            $access = require_access($auctionId, 'captain');
            $body = request_body();
            $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount < 0) {
                throw new AuctionError('Enter a whole number of tokens.');
            }
            $lotId = bid_lot($body);
            auction_tick($auctionId);
            place_live_bid($auctionId, $access['captain_id'], $lotId, $amount);
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'sealed':
            $access = require_access($auctionId, 'captain');
            $body = request_body();
            $amount = null;
            if (empty($body['pass'])) {
                $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_INT);
                if ($amount === false || $amount < 0) {
                    throw new AuctionError('Enter a whole number of tokens.');
                }
            }
            $lotId = bid_lot($body);
            auction_tick($auctionId);
            place_sealed_bid($auctionId, $access['captain_id'], $lotId, $amount);
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'ready':
            $access = require_access($auctionId, 'captain');
            $body = request_body();
            set_captain_ready($auctionId, $access['captain_id'], !empty($body['ready']));
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'stars':
            // A captain's own shortlist from their player list. Only ever read back by that captain.
            $access = require_access($auctionId, 'captain');
            $body = request_body();
            $names = is_array($body['names'] ?? null) ? array_slice($body['names'], 0, CA_LIMITS['players']) : [];
            respond(['ok' => true, 'starred' => set_captain_stars($auctionId, (int) $access['captain_id'], $names)]);

        case 'control':
            $access = require_access($auctionId, 'organiser');
            $body = request_body();
            auction_tick($auctionId);
            organiser_control($auctionId, (string) ($body['op'] ?? ''));
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'pick':
            // A leftover pick at the end: the captain whose turn it is, or the organiser for them.
            $access = require_access($auctionId);
            $body = request_body();
            $playerId = filter_var($body['player'] ?? null, FILTER_VALIDATE_INT);
            if ($playerId === false || $playerId < 1) {
                throw new AuctionError('This page is out of date. Refresh it and pick again.');
            }
            pick_leftover($auctionId, $access, $playerId);
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'pool':
            // The player list: any auction link, or the read-only flyer key when the organiser shared the list.
            $key = (string) ($_SERVER['HTTP_X_AUCTION_KEY'] ?? '');
            if (strlen($key) === 24) {
                if (!is_flyer_key($auctionId, $key)) {
                    $gone = !db_value('SELECT 1 FROM ca_auctions WHERE id = ?', [$auctionId]);
                    respond(['ok' => false, 'gone' => $gone, 'error' => $gone ? 'This auction no longer exists.' : 'This list link is not valid.'], $gone ? 404 : 403);
                }
                $access = ['role' => 'flyer', 'captain_id' => null];
            } else {
                $access = require_access($auctionId);
            }
            auction_tick($auctionId);
            respond(['ok' => true, 'pool' => player_pool($auctionId, $access)]);

        case 'history':
            $access = require_access($auctionId);
            auction_tick($auctionId);
            respond(['ok' => true, 'history' => history_for_viewer(auction_history($auctionId, $access), $access)]);

        case 'summary':
            // The Past auctions page asks for summaries, so expired auctions also get cleared here, not only on create.
            cleanup_old_auctions();
            $access = require_access($auctionId);
            respond(['ok' => true, 'summary' => auction_summary($auctionId, $access)]);

        case 'delete':
            require_access($auctionId, 'organiser');
            delete_auction($auctionId);
            respond(['ok' => true]);

        default:
            respond(['ok' => false, 'error' => 'Unknown action.'], 404);
    }
} catch (AuctionError $error) {
    respond(['ok' => false, 'error' => $error->getMessage()], 409);
} catch (Throwable $error) {
    error_log('api ' . ($action ?? '?') . ': ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine());
    respond(['ok' => false, 'error' => 'Something went wrong on the server. Try again in a moment.'], 500);
}
