<?php

// Installs the plugins that integration tests switch on, once per run. A test can't install them itself, because
// their migrations can take longer than a test's time limit.
require_once __DIR__ . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$config = json_decode(file_get_contents(__DIR__ . '/suite.json'), true, 512, JSON_THROW_ON_ERROR);
if (getenv('DDEV_SITENAME') !== $config['project']) {
    throw new RuntimeException('Integration setup requires the isolated Knock Knock test project.');
}

// Blitz stays inert through `tests/_craft/config/blitz.php`, and the gate server disables it unless a test asks for it
$plugins = $app->getPlugins();
if (!$plugins->isPluginInstalled('blitz')) {
    $plugins->installPlugin('blitz');
}
$app->getProjectConfig()->saveModifiedConfigData();
