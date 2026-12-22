<?php
declare(strict_types=1);

// Local development server without a config file:
//   DB_NAME=auction_dev php -S localhost:8000 -t htdocs tests/dev_server.php
// Database settings come from DB_HOST / DB_NAME / DB_USER / DB_PASS (defaults: local root, no password).

$GLOBALS['CA_CONFIG'] = [
    'base_url' => 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'),
    'debug'    => true,
    'db'       => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'name' => getenv('DB_NAME') ?: 'auction_dev',
        'user' => getenv('DB_USER') ?: 'root',
        'pass' => getenv('DB_PASS') ?: '',
    ],
];
// Optional live updates: set all four PUSHER_* variables (same names as the GitHub secrets).
if (getenv('PUSHER_APP_ID') && getenv('PUSHER_KEY') && getenv('PUSHER_SECRET') && getenv('PUSHER_CLUSTER')) {
    $GLOBALS['CA_CONFIG']['pusher'] = [
        'app_id' => getenv('PUSHER_APP_ID'), 'key' => getenv('PUSHER_KEY'),
        'secret' => getenv('PUSHER_SECRET'), 'cluster' => getenv('PUSHER_CLUSTER'),
    ];
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/app/')) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}
// Clean page addresses like the live .htaccess: /room opens room.php.
if (preg_match('#^/[A-Za-z0-9_-]+$#', $path) && is_file(__DIR__ . '/../htdocs' . $path . '.php')) {
    $path .= '.php';
}
$_SERVER['CA_CLEAN'] = '1';
$file = realpath(__DIR__ . '/../htdocs' . ($path === '/' ? '/index.php' : $path));
$root = realpath(__DIR__ . '/../htdocs');
if ($file === false || !str_starts_with($file, $root)) {
    return false;
}
if (str_ends_with($file, '.php')) {
    chdir(dirname($file));
    require $file;
    return true;
}
return false;
