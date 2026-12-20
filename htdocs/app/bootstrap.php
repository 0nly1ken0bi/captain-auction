<?php
declare(strict_types=1);

// Every page and endpoint starts with: require __DIR__ . '/app/bootstrap.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/storage/php-errors.log');
date_default_timezone_set('UTC');

if (!isset($GLOBALS['CA_CONFIG'])) {
    $configFile = __DIR__ . '/config.php';
    if (!is_file($configFile)) {
        http_response_code(500);
        exit('Captain Auction is not configured yet: copy app/config.example.php to app/config.php.');
    }
    $GLOBALS['CA_CONFIG'] = require $configFile;
    if (!is_array($GLOBALS['CA_CONFIG'])) {
        error_log('Settings file is empty or broken (a deploy upload went wrong). Re-run the deploy.');
        http_response_code(503);
        header('Retry-After: 30');
        exit('The site is updating. Try again in a minute.');
    }
}

function config(string $key, $default = null)
{
    $value = $GLOBALS['CA_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

if (config('debug')) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

require __DIR__ . '/db.php';
require __DIR__ . '/migrate.php';
require __DIR__ . '/live.php';
require __DIR__ . '/engine.php';
