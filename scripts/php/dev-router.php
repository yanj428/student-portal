<?php
// For PHP's built-in server (local testing only):
//   php -S localhost:8791 -t public scripts/php/dev-router.php
// Everything goes through the app, as on the school's server, so pages and
// files get the same headers.

require dirname(__DIR__, 2) . '/app/bootstrap.php';
build_app()->run();
