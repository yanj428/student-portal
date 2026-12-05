<?php
// The website's single entry point. Every request that isn't a plain file
// (see .htaccess) comes through here. The rest of the code lives outside
// this public folder, so none of it can be downloaded.

require dirname(__DIR__) . '/app/bootstrap.php';
build_app()->run();
