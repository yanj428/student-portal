<?php
// Loads the app. Used by public/index.php (the website) and by the
// command-line scripts in scripts/php/.

declare(strict_types=1);

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// A warning is a bug, so it stops the request like an error in the Node
// version did (a 500 with the details only in the server log), instead of
// carrying on with a wrong value or printing PHP's message into a page.
// Calls written with @ have chosen to ignore their warning.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/' . $class . '.php';
    if (is_file($file)) require $file;
});
// Request and Response share one file.
require_once __DIR__ . '/Http.php';

Config::load(dirname(__DIR__));

// Every endpoint, in the order the Node version registered them: a
// "PUT .../reorder" route must come before any "PUT .../:id" on the same
// path, or ":id" would match the word "reorder" first.
function build_app(): App
{
    $app = new App();
    foreach ([
        'adminAuth', 'admins', 'students', 'content', 'lunch', 'calendarImage', 'slideArchive', 'clubs', 'csEvents',
        'csResources', 'calendarEvents', 'council', 'quickLinks', 'voice', 'csHours', 'homeLayout', 'studentAuth', 'security',
    ] as $name) {
        $register = require __DIR__ . "/routes/$name.php";
        $register($app);
    }
    return $app;
}
