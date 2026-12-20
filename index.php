<?php
declare(strict_types=1);

// any-mail-mcp-php front controller. Upload this folder to any PHP 8.2+ web host and open it in the browser.

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('any-mail-mcp-php needs PHP 8.2 or newer (this server runs ' . PHP_VERSION . ').');
}
// Development server (php -S): let it serve the app's own static files.
if (PHP_SAPI === 'cli-server' && preg_match('~^/assets/[a-z0-9.-]+$~', (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

// Updates from the admin area (see src/Updater.php). Every request holds a shared lock, so an update waits for it; while
// the update holds the exclusive lock, requests get "being updated". A plan without a lock holder was interrupted: undo it.
$ammLock = is_writable(__DIR__) ? @fopen(__DIR__ . '/.update.lock', 'c') : false;
$ammBusy = $ammLock !== false && !flock($ammLock, LOCK_SH | LOCK_NB, $ammBlocked) && $ammBlocked === 1;
$ammToken = $_SERVER['HTTP_X_AMM_UPDATE'] ?? null;
if (is_string($ammToken) && $ammToken !== '' && is_file(__DIR__ . '/.update/token')
    && hash_equals((string) file_get_contents(__DIR__ . '/.update/token'), $ammToken)) {
    define('AMM_UPDATE_CHECK', true); // the update asks whether this version works
} elseif ($ammBusy || is_file(__DIR__ . '/.update/plan.json')) {
    if (!$ammBusy && $ammLock !== false && flock($ammLock, LOCK_EX | LOCK_NB) && is_file(__DIR__ . '/.update/plan.json')) {
        require __DIR__ . '/.update/UpdateSwap.php';
        AnyMailMcp\UpdateSwap::rollback(__DIR__);
        error_log('any-mail-mcp: an interrupted update was rolled back');
    }
    http_response_code(503);
    header('Retry-After: 10');
    header('Cache-Control: no-store');
    exit('any-mail-mcp is being updated. Please try again in a few seconds.');
}

if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    http_response_code(500);
    exit('Dependencies missing: upload the release package (which includes vendor/) or run "composer install".');
}
require __DIR__ . '/vendor/autoload.php';

AnyMailMcp\App::run(__DIR__, $ammLock === false ? null : $ammLock);
