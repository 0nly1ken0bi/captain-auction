<?php
declare(strict_types=1);

/**
 * The home page numbers: auctions live right now and auctions run all-time.
 * "Live" means live or paused with activity in the last hour, so an abandoned room stops counting.
 */
function site_counts(): array
{
    $live = (int) db_value(
        "SELECT COUNT(*) FROM ca_auctions WHERE status IN ('live', 'paused') AND updated_at >= ?",
        [now_ms() - 3600000]
    );
    $run = (int) (db_value('SELECT auctions_run FROM ca_counter WHERE id = 1') ?? 0);
    return ['live' => $live, 'run' => $run];
}

/**
 * Short count: 999, 1K, 1.54K, 11.57K, 100K, 1M. Cut down, never rounded up,
 * so the number shown is never more than the real one.
 */
function format_count(int $n): string
{
    if ($n < 1000) {
        return (string) max(0, $n);
    }
    foreach ([[1000000000, 'B'], [1000000, 'M'], [1000, 'K']] as [$size, $suffix]) {
        if ($n >= $size) {
            $hundredths = intdiv($n * 100, $size);
            $text = intdiv($hundredths, 100) . '.' . str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT);
            return rtrim(rtrim($text, '0'), '.') . $suffix;
        }
    }
    return (string) $n;
}
