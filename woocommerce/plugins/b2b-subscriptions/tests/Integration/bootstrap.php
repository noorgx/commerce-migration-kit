<?php

declare(strict_types=1);

// Boot the real WordPress + WooCommerce install of the test store.
define('WP_USE_THEMES', false);
$_SERVER['HTTP_HOST'] ??= 'localhost:8080';
require '/var/www/html/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
