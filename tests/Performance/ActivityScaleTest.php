<?php

use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\IpHelper;

/**
 * Lockout checks and the Activity screen with the attempts table at its 10,000 row cap, spread over 1,000
 * networks inside the lockout window, which is the most a distributed attacker can keep counting at once.
 */
function fillAttempts(int $networks, int $perNetwork): void
{
    $rows = [];
    $now = time();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    for ($n = 0; $n < $networks; $n++) {
        $ip = '10.' . intdiv($n, 256) . '.' . ($n % 256) . '.1';

        for ($i = 0; $i < $perNetwork; $i++) {
            $date = Db::prepareDateForDb(new DateTime('@' . ($now - 60 - $i)));
            $rows[] = [$ip, IpHelper::getNetwork($ip), $siteId, 'members/secret-' . $n, $date, $date, StringHelper::UUID()];
        }
    }

    foreach (array_chunk($rows, 1000) as $chunk) {
        Craft::$app->getDb()->createCommand()->batchInsert('{{%knockknock_logins}}', ['ipAddress', 'network', 'siteId', 'path', 'dateCreated', 'dateUpdated', 'uid'], $chunk)->execute();
    }
}

/**
 * Returns the mean time of a callback in milliseconds, after one warm-up call.
 */
function meanMs(callable $callback, int $runs = 5): float
{
    $callback();
    $start = hrtime(true);

    for ($i = 0; $i < $runs; $i++) {
        $callback();
    }

    return round((hrtime(true) - $start) / $runs / 1e6, 1);
}

beforeEach(function() {
    Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
    $this->settings = KnockKnock::$plugin->getSettings();
    $this->original = [$this->settings->checkInvalidLogins, $this->settings->maxInvalidLogins, $this->settings->invalidLoginWindowDuration, $this->settings->lockoutDuration];
    $this->settings->checkInvalidLogins = true;
    $this->originalStoreUserIps = Craft::$app->getConfig()->getGeneral()->storeUserIps;
    Craft::$app->getConfig()->getGeneral()->storeUserIps = true;
    $this->settings->maxInvalidLogins = 5;
    $this->settings->invalidLoginWindowDuration = 300;
    $this->settings->lockoutDuration = 900;
});

afterEach(function() {
    [$this->settings->checkInvalidLogins, $this->settings->maxInvalidLogins, $this->settings->invalidLoginWindowDuration, $this->settings->lockoutDuration] = $this->original;
    Craft::$app->getConfig()->getGeneral()->storeUserIps = $this->originalStoreUserIps;
    Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
});

it('checks lockouts and lists activity quickly with a full attempts table', function() {
    fillAttempts(1000, 10);
    $logins = KnockKnock::$plugin->getLogins();
    $recorded = 0;

    $timings = [
        'lockout check, locked network' => meanMs(fn() => $logins->getLockoutExpiry('10.0.5.1')),
        'lockout check, clean network' => meanMs(fn() => $logins->getLockoutExpiry('192.0.2.1')),
        // Each attempt from its own network, so recording doesn't lock out another one
        'record an attempt' => meanMs(function() use ($logins, &$recorded) {
            $logins->recordFailedAttempt('192.0.2.' . ++$recorded, null, 'members/secret');
        }),
        'all lockouts' => meanMs(fn() => $logins->getLockouts()),
        'attempts page' => meanMs(fn() => [$logins->getAttemptCount(), $logins->getRecentAttempts(100)]),
        'attempts page, last page' => meanMs(fn() => $logins->getRecentAttempts(100, 9900)),
        'attempts search' => meanMs(fn() => [$logins->getAttemptCount('secret-99'), $logins->getRecentAttempts(100, 0, 'secret-99')]),
    ];

    $questions = fn() => (int)Craft::$app->getDb()->createCommand("SHOW GLOBAL STATUS LIKE 'Questions'")->queryOne()['Value'];
    $before = $questions();
    $logins->getLockouts();
    $lockoutQueries = $questions() - $before - 1;

    fwrite(STDERR, "\nActivity timings at 10,000 attempts (ms): " . json_encode($timings) . ", all lockouts queries: $lockoutQueries\n");

    expect($logins->getLockoutExpiry('10.0.5.1'))->not->toBeNull()
        ->and(count($logins->getLockouts()))->toBe(1000)
        // The control panel's Activity badge counts lockouts on every page, so it can't cost a query per network
        ->and($lockoutQueries)->toBeLessThanOrEqual(3);

    // Generous ceilings that still catch a lost index or a per-row query
    expect($timings['lockout check, locked network'])->toBeLessThan(50)
        ->and($timings['lockout check, clean network'])->toBeLessThan(50)
        ->and($timings['record an attempt'])->toBeLessThan(100)
        ->and($timings['all lockouts'])->toBeLessThan(150)
        ->and($timings['attempts page'])->toBeLessThan(200)
        ->and($timings['attempts search'])->toBeLessThan(200);
})->group('perf');
