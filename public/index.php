<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Utils\Cache\StaticCache;
use App\Utils\Performance\Timing;

Timing::start();

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__. '/../');
$dotenv->load();

// Finished HTML pages (STATIC_PAGES): never for a visitor with a login (bug B38: the stored page's name came from
// cookies the visitor sets himself) and not for a warm-up view after an edit, which must render the page again.
$hasLogin = isset($_COOKIE['loginToken']) || isset($_COOKIE['leadGroupIds']);
$isWarmUp = isset($_SERVER['HTTP_YNFINITE_WARM']);
if($_ENV['STATIC_PAGES'] !== "false" && $_SERVER['REQUEST_METHOD'] === 'GET' && strpos($_SERVER['REQUEST_URI'], '/yn-api/') !== 0 && !$hasLogin && !$isWarmUp) {
    $cachedPage = StaticCache::getCache("PAGE");
    if ($cachedPage) {
        if (Timing::enabled()) {
            header('Server-Timing: ' . Timing::header() . ', yn-static;desc="finished HTML"');
        }
        echo $cachedPage;
        exit;
    } 
}

if($_ENV['STATIC_REQUESTS'] !== "false" && $_SERVER['REQUEST_METHOD'] === 'POST' && $_SERVER["REQUEST_URI"] === "/yn-form/send" && $_POST["method"] !== "post") {
    $cachedData = StaticCache::getCache("REQUEST");
    if ($cachedData) {
        header('Content-type: application/json');
        echo $cachedData;
        exit;
    }
}

(require __DIR__ . '/../config/bootstrap.php')->run();