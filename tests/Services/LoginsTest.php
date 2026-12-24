<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\Login;
use verbb\knockknock\models\Settings;

function insertLogins(int $count, string $date, string $ip = '198.51.100.1'): void
{
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $rows[] = [$ip, IpHelper::getNetwork($ip), $date, $date, StringHelper::UUID()];
    }

    foreach (array_chunk($rows, 1000) as $chunk) {
        Craft::$app->getDb()->createCommand()->batchInsert('{{%knockknock_logins}}', ['ipAddress', 'network', 'dateCreated', 'dateUpdated', 'uid'], $chunk)->execute();
    }
}

function loginRows(): array
{
    return (new Query())->from('{{%knockknock_logins}}')->orderBy(['id' => SORT_ASC])->all();
}

function saveFailedLogin(string $ip = '203.0.113.10'): bool
{
    $login = new Login();
    $login->ipAddress = $ip;

    return KnockKnock::$plugin->getLogins()->saveLogin($login);
}

beforeEach(function() {
    Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
    $this->settings = KnockKnock::$plugin->getSettings();
    $this->originalWindow = $this->settings->invalidLoginWindowDuration;
    $this->originalMax = $this->settings->maxInvalidLogins;
    $this->originalLockout = $this->settings->lockoutDuration;
    $this->originalRetention = $this->settings->activityRetention;
    $this->originalAllowIps = $this->settings->allowIps;
    $this->originalStoreUserIps = Craft::$app->getConfig()->getGeneral()->storeUserIps;
    Craft::$app->getConfig()->getGeneral()->storeUserIps = true;
});

afterEach(function() {
    $this->settings->checkInvalidLogins = true;
    $this->settings->allowIps = $this->originalAllowIps;
    Craft::$app->getConfig()->getGeneral()->storeUserIps = $this->originalStoreUserIps;
    $this->settings->invalidLoginWindowDuration = $this->originalWindow;
    $this->settings->maxInvalidLogins = $this->originalMax;
    $this->settings->lockoutDuration = $this->originalLockout;
    $this->settings->activityRetention = $this->originalRetention;
    Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
});

it('stores a failed attempt with only its IP metadata', function() {
    expect(saveFailedLogin())->toBeTrue();

    $row = loginRows()[0];

    expect($row['ipAddress'])->toBe('203.0.113.10')
        ->and(array_keys($row))->not->toContain('password');
});

it('prunes attempts older than the window, keeping the cutoff', function() {
    // Installs from before 3.1 keep attempts only as long as they count
    $this->settings->invalidLoginWindowDuration = '3600';
    $this->settings->lockoutDuration = '';
    $this->settings->activityRetention = '';
    insertLogins(3, Db::prepareDateForDb(new DateTime('-2 hours')));
    insertLogins(2, Db::prepareDateForDb(new DateTime('-30 minutes')));
    saveFailedLogin();

    expect(count(loginRows()))->toBe(3);
});

it('keeps attempts for the retention period', function() {
    $this->settings->invalidLoginWindowDuration = '3600';
    $this->settings->lockoutDuration = '';
    $this->settings->activityRetention = 'P1D';
    insertLogins(2, Db::prepareDateForDb(new DateTime('-2 hours')));
    insertLogins(1, Db::prepareDateForDb(new DateTime('-2 days')));
    saveFailedLogin();

    expect(count(loginRows()))->toBe(3);
});

it('removes attempts past the retention period during garbage collection, without a new attempt', function() {
    $this->settings->activityRetention = 'P7D';
    insertLogins(2, Db::prepareDateForDb(new DateTime('-30 days')));
    insertLogins(1, Db::prepareDateForDb(new DateTime('-1 day')));
    Craft::$app->getGc()->trigger(craft\services\Gc::EVENT_RUN);

    expect(count(loginRows()))->toBe(1);
});

it('leaves attempts past the retention period out of recent attempts', function() {
    $this->settings->activityRetention = 'P7D';
    insertLogins(2, Db::prepareDateForDb(new DateTime('-30 days')), '198.51.100.1');
    insertLogins(1, Db::prepareDateForDb(new DateTime('-1 day')), '198.51.100.2');
    $logins = KnockKnock::$plugin->getLogins();

    expect(array_map(fn($login) => $login->ipAddress, $logins->getRecentAttempts()))->toBe(['198.51.100.2'])
        ->and($logins->getAttemptCount())->toBe(1);
});

it('trims the oldest attempts beyond 10,000 once they no longer count towards a lockout', function() {
    $this->settings->invalidLoginWindowDuration = '3600';
    $this->settings->lockoutDuration = '';
    $this->settings->activityRetention = 'P7D';
    insertLogins(10000, Db::prepareDateForDb(new DateTime('-2 hours')));
    $oldest = loginRows()[0]['id'];
    saveFailedLogin();
    $rows = loginRows();

    expect(count($rows))->toBe(10000)
        ->and(array_column($rows, 'id'))->not->toContain($oldest)
        ->and(end($rows)['ipAddress'])->toBe('203.0.113.10');
})->group('slow');

it('never trims attempts that still count towards a lockout', function() {
    $this->settings->invalidLoginWindowDuration = '86400';
    $this->settings->lockoutDuration = '';
    insertLogins(10000, Db::prepareDateForDb(new DateTime('-10 minutes')));
    saveFailedLogin();

    expect(count(loginRows()))->toBe(10001);
})->group('slow');

it('does not prune when the cap is exactly reached', function() {
    $this->settings->invalidLoginWindowDuration = '3600';
    $this->settings->lockoutDuration = '';
    insertLogins(9999, Db::prepareDateForDb(new DateTime('-2 hours')));
    saveFailedLogin();

    expect(count(loginRows()))->toBe(10000);
})->group('slow');

it('counts lockouts within the window per IP', function() {
    $this->settings->invalidLoginWindowDuration = '3600';
    $this->settings->maxInvalidLogins = 3;
    insertLogins(3, Db::prepareDateForDb(new DateTime('-10 minutes')), '198.51.100.1');
    insertLogins(3, Db::prepareDateForDb(new DateTime('-2 hours')), '198.51.100.2');

    $logins = KnockKnock::$plugin->getLogins();

    expect($logins->checkLockout('198.51.100.1'))->toBeTrue()
        ->and($logins->checkLockout('198.51.100.2'))->toBeFalse()
        ->and($logins->checkLockout('198.51.100.3'))->toBeFalse();
});

it('falls back to a one hour window when the setting is empty or invalid', function() {
    $this->settings->maxInvalidLogins = 1;
    $this->settings->lockoutDuration = '';
    insertLogins(1, Db::prepareDateForDb(new DateTime('-30 minutes')));

    foreach (['', 'not a duration'] as $window) {
        $this->settings->invalidLoginWindowDuration = $window;

        expect(KnockKnock::$plugin->getLogins()->checkLockout('198.51.100.1'))->toBeTrue();
    }

    expect(Settings::FALLBACK_INVALID_LOGIN_WINDOW)->toBe(3600)
        ->and((new Settings())->invalidLoginWindowDuration)->toBe('300');
});

it('accepts the legacy password property without keeping its value', function() {
    $login = new Login();
    $login->password = 'legacy-secret';

    expect(property_exists($login, 'password'))->toBeFalse()
        ->and($login->password)->toBeNull()
        ->and($login->toArray())->not->toHaveKey('password');
});

describe('lockout periods', function() {
    it('locks a network out for the lockout period after too many attempts in the window', function() {
        $this->settings->invalidLoginWindowDuration = '300';
        $this->settings->maxInvalidLogins = 3;
        $this->settings->lockoutDuration = '900';
        insertLogins(3, Db::prepareDateForDb(new DateTime('-10 minutes')), '198.51.100.1');

        $until = KnockKnock::$plugin->getLogins()->getLockoutExpiry('198.51.100.1');

        expect($until)->not->toBeNull()
            ->and($until->getTimestamp() - time())->toBeGreaterThan(200)->toBeLessThanOrEqual(300);
    });

    it('needs the attempts to fall inside one window', function() {
        $this->settings->invalidLoginWindowDuration = '300';
        $this->settings->maxInvalidLogins = 2;
        $this->settings->lockoutDuration = '3600';
        insertLogins(1, Db::prepareDateForDb(new DateTime('-40 minutes')), '198.51.100.1');
        insertLogins(1, Db::prepareDateForDb(new DateTime('-20 minutes')), '198.51.100.1');

        expect(KnockKnock::$plugin->getLogins()->getLockoutExpiry('198.51.100.1'))->toBeNull();
    });

    it('counts IPv6 attempts by /64 network', function() {
        $this->settings->maxInvalidLogins = 2;
        saveFailedLogin('2001:db8:aa:bb::1');
        saveFailedLogin('2001:db8:aa:bb:ffff::2');
        $logins = KnockKnock::$plugin->getLogins();

        expect($logins->checkLockout('2001:db8:aa:bb::99'))->toBeTrue()
            ->and($logins->checkLockout('2001:db8:aa:cc::1'))->toBeFalse()
            ->and(loginRows()[0]['network'])->toBe('2001:db8:aa:bb::/64');
    });

    it('lists current lockouts and unblocks them', function() {
        $this->settings->maxInvalidLogins = 2;
        saveFailedLogin('198.51.100.1');
        saveFailedLogin('198.51.100.1');
        saveFailedLogin('198.51.100.2');
        $logins = KnockKnock::$plugin->getLogins();
        $lockouts = $logins->getLockouts();

        expect(array_column($lockouts, 'network'))->toBe(['198.51.100.1'])
            ->and($lockouts[0]['attempts'])->toBe(2)
            ->and($logins->unblock('198.51.100.1'))->toBe(2)
            ->and($logins->getLockouts())->toBe([])
            ->and($logins->clearAttempts())->toBe(1);
    });

    it('leaves out lockouts that no longer apply', function() {
        $this->settings->maxInvalidLogins = 2;
        insertLogins(2, Db::prepareDateForDb(new DateTime('-1 minute')), '198.51.100.1');
        insertLogins(2, Db::prepareDateForDb(new DateTime('-1 minute')), '198.51.100.2');
        insertLogins(2, Db::prepareDateForDb(new DateTime('-1 minute')), '2001:db8:aa:bb::1');
        $networks = function() {
            $networks = array_column(KnockKnock::$plugin->getLogins()->getLockouts(), 'network');
            sort($networks);

            return $networks;
        };

        expect($networks())->toBe(['198.51.100.1', '198.51.100.2', '2001:db8:aa:bb::/64']);

        // Other addresses in an IPv6 network are still locked out when only some of them are allowed
        $this->settings->allowIps = ['198.51.100.1 # Client', '2001:db8:aa:bb::1', '2001:db8:aa:bb::/96'];
        expect($networks())->toBe(['198.51.100.2', '2001:db8:aa:bb::/64']);

        $this->settings->allowIps = ['198.51.100.0/24', '2001:db8:aa::/48'];
        expect($networks())->toBe([]);

        $this->settings->allowIps = [];
        $this->settings->checkInvalidLogins = false;
        expect($networks())->toBe([]);

        $this->settings->checkInvalidLogins = true;
        Craft::$app->getConfig()->getGeneral()->storeUserIps = false;
        expect($networks())->toBe([]);
    });

    it('lists recent attempts newest first, with their site and path', function() {
        KnockKnock::$plugin->getLogins()->recordFailedAttempt('198.51.100.1', Craft::$app->getSites()->getPrimarySite()->id, '/members/secret');
        KnockKnock::$plugin->getLogins()->recordFailedAttempt('198.51.100.2');
        $attempts = KnockKnock::$plugin->getLogins()->getRecentAttempts();

        expect(array_map(fn($login) => $login->ipAddress, $attempts))->toBe(['198.51.100.2', '198.51.100.1'])
            ->and($attempts[1]->path)->toBe('/members/secret')
            ->and($attempts[1]->siteId)->toBe(Craft::$app->getSites()->getPrimarySite()->id)
            ->and($attempts[1]->dateCreated)->toBeInstanceOf(DateTime::class);
    });

    it('searches IP addresses and paths in any letter case', function(string $search, array $ips) {
        $logins = KnockKnock::$plugin->getLogins();
        $logins->recordFailedAttempt('198.51.100.1', null, '/members/secret');
        $logins->recordFailedAttempt('198.51.100.2', null, '/Members/Secret');
        $logins->recordFailedAttempt('2001:db8::1', null, '/about');

        expect(array_map(fn($login) => $login->ipAddress, $logins->getRecentAttempts(search: $search)))->toBe($ips)
            ->and($logins->getAttemptCount($search))->toBe(count($ips));
    })->with([
        'a path in lower case' => ['/members/secret', ['198.51.100.2', '198.51.100.1']],
        'a path in capitals' => ['/MEMBERS', ['198.51.100.2', '198.51.100.1']],
        'an IPv6 address in capitals' => ['2001:DB8', ['2001:db8::1']],
        'an IPv4 address' => ['100.2', ['198.51.100.2']],
        'nothing that matches' => ['/contact', []],
    ]);
});
