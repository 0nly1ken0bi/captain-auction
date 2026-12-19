<?php
// Copy to config.php for local development. In production the deploy workflow writes config.php
// from GitHub secrets, so this file is only a template.
return [
    'base_url' => 'http://localhost/captain-auction',
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'captain_auction',
        'user' => 'root',
        'pass' => '',
    ],
    'debug' => true,
];
