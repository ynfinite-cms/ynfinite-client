<?php

// Error details (exception, SQL, file paths) only in development: DEV set to something other than "false".
// Without DEV they stay hidden (bug B41, 2026-11-27: visitors saw them). Errors are still logged.
$isDevelopment = isset($_ENV['DEV']) && $_ENV['DEV'] !== 'false';

// Error reporting for production
error_reporting(1);
ini_set('display_errors', $isDevelopment ? '1' : '0');

// Timezone
date_default_timezone_set('Europe/Berlin');

// Settings
$settings = [];

// Path settings
$settings['root'] = dirname(__DIR__);
$settings['temp'] = $settings['root'] . '/tmp';
$settings['public'] = $settings['root'] . '/public';

// Error Handling Middleware settings
$settings['error'] = [

    // Only in development (B41)
    'display_error_details' => $isDevelopment,

    // Parameter is passed to the default ErrorHandler
    // View in rendered output by enabling the "displayErrorDetails" setting.
    // For the console and unit tests we also disable it
    'log_errors' => true,

    // Display error details in error log
    'log_error_details' => true,
];

$settings["ynfinite"] = (require __DIR__ . '/ynfinite.php');

return $settings;