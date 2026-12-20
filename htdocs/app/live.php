<?php
declare(strict_types=1);

// Live updates over Pusher. The free host counts every request, so instead of every open link asking
// "anything new?" every few seconds, the server announces each change once and only then do the
// browsers fetch it. Without Pusher settings (or if Pusher is down) the room falls back to polling.
//
// The announcement carries only the new version number, never auction data: each viewer still fetches
// the state through api.php with their own key, so captains keep seeing only what they are allowed to.

/** Pusher settings from config.php, or null when live updates are not set up. */
function live_settings(): ?array
{
    $p = config('pusher');
    if (!is_array($p)) {
        return null;
    }
    foreach (['app_id', 'key', 'secret', 'cluster'] as $field) {
        if (!isset($p[$field]) || !is_string($p[$field]) || $p[$field] === '') {
            return null;
        }
    }
    if (!preg_match('/^[a-z0-9-]+$/', $p['cluster'])) {
        return null;
    }
    return $p;
}

/** The auction's channel: derived from the Pusher secret, so it can't be guessed from the auction id. */
function live_channel(string $auctionId, string $secret): string
{
    return 'ca-' . substr(hash_hmac('sha256', 'channel|' . $auctionId, $secret), 0, 32);
}

/** What a browser holding a valid key needs to listen, or null when live updates are off. */
function live_client_info(string $auctionId): ?array
{
    $p = live_settings();
    if (!$p) {
        return null;
    }
    return ['key' => $p['key'], 'cluster' => $p['cluster'], 'channel' => live_channel($auctionId, $p['secret'])];
}

/** Called by bump_version(): the announcement waits until the response has been sent. */
function live_mark_changed(string $auctionId): void
{
    $GLOBALS['CA_LIVE_CHANGED'][$auctionId] = true;
}

/**
 * Announces every auction this request changed. Runs after the transaction committed and, where the
 * server allows it, after the response reached the browser, so a slow Pusher never slows a bid down.
 */
function live_announce_changes(): void
{
    $changed = array_keys($GLOBALS['CA_LIVE_CHANGED'] ?? []);
    $GLOBALS['CA_LIVE_CHANGED'] = [];
    $p = live_settings();
    if (!$changed || !$p || !function_exists('curl_init')) {
        return;
    }
    foreach ($changed as $auctionId) {
        try {
            $version = db_value('SELECT version FROM ca_auctions WHERE id = ?', [$auctionId]);
        } catch (Throwable $error) {
            continue;
        }
        if ($version === null || $version === false) {
            continue; // deleted
        }
        live_send($p, live_channel((string) $auctionId, $p['secret']), 'changed', ['v' => (int) $version]);
    }
}

/** One Pusher REST call (signed as Pusher's HTTP API requires). Failures are logged, never thrown. */
function live_send(array $p, string $channel, string $event, array $data): bool
{
    $body = json_encode(['name' => $event, 'channels' => [$channel], 'data' => json_encode($data)]);
    $path = '/apps/' . $p['app_id'] . '/events';
    $query = 'auth_key=' . $p['key'] . '&auth_timestamp=' . time() . '&auth_version=1.0&body_md5=' . md5((string) $body);
    $signature = hash_hmac('sha256', "POST\n{$path}\n{$query}", $p['secret']);
    $ch = curl_init('https://api-' . $p['cluster'] . '.pusher.com' . $path . '?' . $query . '&auth_signature=' . $signature);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 3,
    ]);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($code !== 200) {
        error_log('pusher ' . $event . ': HTTP ' . $code . ' ' . ($error !== '' ? $error : substr((string) $response, 0, 200)));
        return false;
    }
    return true;
}
