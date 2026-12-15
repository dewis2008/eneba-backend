<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Serve the pre-rendered maintenance response before booting Laravel //
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Load application classes and Composer dependencies //
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and pass the incoming HTTP request to it //
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
