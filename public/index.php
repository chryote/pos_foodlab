<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Apache mod_php di sini pakai build Thread-Safe (WinNT MPM, 64 thread dalam
// 1 proses) — dotenv's default PutenvAdapter menulis env var lewat putenv(),
// yang scope-nya PROSES (bukan per-thread/per-request), jadi request yang
// konkuren bisa saling menimpa env var satu sama lain. Ketahuan lewat error
// acak "No application encryption key has been specified" yang cuma muncul
// saat Livewire/Filament (banyak request AJAX bersamaan), tidak pernah pas
// Inertia (request lebih jarang/berurutan). Non-aktifkan putenv, cukup pakai
// $_ENV/$_SERVER (superglobal ini memang reset per-request oleh PHP sendiri,
// aman di server threaded manapun) — dicek 2026-09-22.
\Illuminate\Support\Env::disablePutenv();

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
