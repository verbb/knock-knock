<?php
// The bootstrap refuses to run outside this checkout's owned, disposable DDEV project. Browser tests reach the
// test app through DDEV's own web server, so the gate runs exactly as it would on a real site.
require dirname(__DIR__) . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
$app->run();
