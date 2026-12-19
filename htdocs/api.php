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
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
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

function require_access(string $auctionId, ?string $role = null): array
{
    $access = resolve_access($auctionId, (string) ($_SERVER['HTTP_X_AUCTION_KEY'] ?? ''));
    if (!$access) {
        respond(['ok' => false, 'error' => 'This link is not valid for this auction.'], 403);
    }
    if ($role !== null && $access['role'] !== $role) {
        respond(['ok' => false, 'error' => $role === 'organiser' ? 'Only the organiser can do that.' : 'Only captains can bid.'], 403);
    }
    return $access;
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
    $writes = ['create', 'save_setup', 'start', 'bid', 'sealed', 'control'];
    if (in_array($action, $writes, true) && $method !== 'POST') {
        respond(['ok' => false, 'error' => 'Use POST.'], 405);
    }

    switch ($action) {
        case 'create':
            $body = request_body();
            respond(['ok' => true] + create_auction((string) ($body['title'] ?? '')));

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
            respond(['ok' => true] + auction_state($auctionId, $access, (int) ($_GET['v'] ?? 0)));

        case 'bid':
            $access = require_access($auctionId, 'captain');
            $body = request_body();
            $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount < 0) {
                throw new AuctionError('Enter a whole number of tokens.');
            }
            auction_tick($auctionId);
            place_live_bid($auctionId, $access['captain_id'], $amount);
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
            auction_tick($auctionId);
            place_sealed_bid($auctionId, $access['captain_id'], $amount);
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'control':
            $access = require_access($auctionId, 'organiser');
            $body = request_body();
            auction_tick($auctionId);
            organiser_control($auctionId, (string) ($body['op'] ?? ''));
            respond(['ok' => true] + auction_state($auctionId, $access));

        case 'history':
            $access = require_access($auctionId);
            auction_tick($auctionId);
            respond(['ok' => true, 'history' => history_for_viewer(auction_history($auctionId, $access), $access)]);

        case 'summary':
            $access = require_access($auctionId);
            respond(['ok' => true, 'summary' => auction_summary($auctionId, $access)]);

        default:
            respond(['ok' => false, 'error' => 'Unknown action.'], 404);
    }
} catch (AuctionError $error) {
    respond(['ok' => false, 'error' => $error->getMessage()], 409);
} catch (Throwable $error) {
    error_log('api ' . ($action ?? '?') . ': ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine());
    respond(['ok' => false, 'error' => 'Something went wrong on the server. Try again in a moment.'], 500);
}
