<?php
/**
 * Prepares the freshly installed test app for the browser tests, then keeps it available until they finish.
 * Run through `npm run test:browser`, which passes the run ID and signals completion.
 */

require __DIR__ . '/verify.php';

use Tests\Support\GateFixtures;

$runId = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--browser-run=')) {
        $runId = substr($argument, 14);
    }
}

if (!$runId || !preg_match('/^[a-f0-9-]{36}$/', $runId)) {
    throw new RuntimeException('Run the browser tests with npm run test:browser.');
}

GateFixtures::ensure();

// The data cache outlives the rebuilt database, so a previous run's saved settings, such as Allow IPs, would
// otherwise come back through the cached project config
Craft::$app->getCache()->flush();

// Start with no failed attempts, because every scenario's visitor shares one IP address
GateFixtures::clearLogins();

// Start from no saved settings, as a scenario saves Allow IPs through the settings page
Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
Craft::$app->getProjectConfig()->saveModifiedConfigData();

$config = CRAFT_CONFIG_PATH;
$general = (string)file_get_contents($config . '/general.php');
// DDEV serves tests/runtime/web, so Craft must publish control panel resources there too
$resources = var_export(dirname(__DIR__) . '/runtime/web/cpresources', true);
file_put_contents($config . '/general.php', str_replace(";\n", "->omitScriptNameInUrls(true)->storeUserIps(true)->resourceBasePath({$resources})->resourceBaseUrl('@web/cpresources');\n", rtrim($general, "\n") . "\n"));
// Scenarios change settings through knock-knock.json. The PHP file itself never changes after this, because opcache
// wouldn't reliably notice a rewrite from the host (see tests/Browser/run.mjs).
file_put_contents($config . '/knock-knock.json', json_encode(['enabled' => true, 'password' => 'browser-password']));
file_put_contents($config . '/knock-knock.php', "<?php return json_decode((string)@file_get_contents(__DIR__ . '/knock-knock.json'), true) ?: [];\n");

$runtime = dirname(CRAFT_BASE_PATH);
file_put_contents($runtime . '/browser.json', json_encode([
    'runId' => $runId,
    'url' => rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/'),
    'admin' => ['username' => GateFixtures::ADMIN_USERNAME, 'password' => GateFixtures::ADMIN_PASSWORD],
]));

echo 'Browser runtime ready.' . PHP_EOL;

// Keep the task running, and the app in place, until the browser tests say they're done
$done = $runtime . '/browser-done-' . $runId;
$deadline = time() + 900;

while (!is_file($done) && time() < $deadline) {
    usleep(250000);
}

@unlink($done);
