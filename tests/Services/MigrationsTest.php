<?php

use craft\db\Query;
use craft\helpers\StringHelper;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\migrations\Install;
use verbb\knockknock\migrations\m261003_000000_remove_login_password;
use verbb\knockknock\migrations\m261003_010000_limit_login_history;

const LOGINS_TABLE = '{{%knockknock_logins}}';

/**
 * Runs a migration step quietly, as Craft would during an update.
 */
function migrate(craft\db\Migration $migration, string $method = 'safeUp'): mixed
{
    ob_start();

    try {
        return $migration->$method();
    } finally {
        ob_end_clean();
    }
}

/**
 * Recreates the logins table as it was before the October 2026 migrations, with plaintext passwords and no indexes.
 */
function createLegacyLoginsTable(): void
{
    $db = Craft::$app->getDb();
    $db->createCommand()->dropTableIfExists(LOGINS_TABLE)->execute();
    $db->createCommand()->createTable(LOGINS_TABLE, [
        'id' => 'pk',
        'ipAddress' => 'string',
        'password' => 'string',
        'loginPath' => 'string',
        'dateCreated' => 'datetime NOT NULL',
        'dateUpdated' => 'datetime NOT NULL',
        'uid' => 'char(36) NOT NULL DEFAULT \'0\'',
    ])->execute();
    $db->getSchema()->refresh();
}

function loginIndexes(): array
{
    $schema = Craft::$app->getDb()->getSchema();
    $indexes = array_filter($schema->getTableIndexes($schema->getRawTableName(LOGINS_TABLE), true), fn($index) => !$index->isPrimary);

    return array_values(array_map(fn($index) => implode(',', $index->columnNames), $indexes));
}

afterEach(function() {
    // Leave the real table exactly as a fresh install creates it
    $db = Craft::$app->getDb();
    $db->getSchema()->refresh();

    foreach ($db->getSchema()->getTableNames('', true) as $table) {
        if (str_contains($table, 'knockknock_logins')) {
            $db->createCommand()->dropTableIfExists($table)->execute();
        }
    }

    $db->getSchema()->refresh();

    $install = new Install();
    migrate($install, 'createTables');
    migrate($install, 'createIndexes');
    $db->getSchema()->refresh();
});

it('installs a table with IP metadata and no password column', function() {
    $db = Craft::$app->getDb();

    expect($db->columnExists(LOGINS_TABLE, 'ipAddress'))->toBeTrue()
        ->and($db->columnExists(LOGINS_TABLE, 'password'))->toBeFalse()
        ->and(loginIndexes())->toContain('dateCreated,id', 'ipAddress,dateCreated');
});

it('scrubs passwords from a stale table before archiving it on install', function() {
    createLegacyLoginsTable();
    Craft::$app->getDb()->createCommand()->insert(LOGINS_TABLE, ['ipAddress' => '198.51.100.1', 'password' => 'leaked-secret', 'dateCreated' => '2026-01-01 00:00:00', 'dateUpdated' => '2026-01-01 00:00:00', 'uid' => StringHelper::UUID()])->execute();

    expect(migrate(new Install()))->toBeTrue();

    $db = Craft::$app->getDb();
    $db->getSchema()->refresh();

    foreach ($db->getSchema()->getTableNames() as $table) {
        if (str_contains($table, 'knockknock_logins')) {
            expect($db->columnExists($table, 'password'))->toBeFalse();
        }
    }
});

it('removes the plaintext password column from an existing install, once', function() {
    createLegacyLoginsTable();

    expect(migrate(new m261003_000000_remove_login_password()))->toBeTrue();

    Craft::$app->getDb()->getSchema()->refresh();

    expect(Craft::$app->getDb()->columnExists(LOGINS_TABLE, 'password'))->toBeFalse()
        ->and(migrate(new m261003_000000_remove_login_password()))->toBeTrue();
});

it('treats a missing table as already migrated', function() {
    Craft::$app->getDb()->createCommand()->dropTableIfExists(LOGINS_TABLE)->execute();
    Craft::$app->getDb()->getSchema()->refresh();

    expect(migrate(new m261003_000000_remove_login_password()))->toBeTrue()
        ->and(migrate(new m261003_010000_limit_login_history()))->toBeTrue()
        ->and(Craft::$app->getDb()->tableExists(LOGINS_TABLE))->toBeFalse();
});

it('caps existing history at 10,000 rows and adds indexes, safely on retry', function() {
    createLegacyLoginsTable();
    $rows = [];

    for ($i = 0; $i < 10002; $i++) {
        $rows[] = ['198.51.100.1', '2026-01-01 00:00:00', '2026-01-01 00:00:00', StringHelper::UUID()];
    }

    foreach (array_chunk($rows, 1000) as $chunk) {
        Craft::$app->getDb()->createCommand()->batchInsert(LOGINS_TABLE, ['ipAddress', 'dateCreated', 'dateUpdated', 'uid'], $chunk)->execute();
    }

    $lowestIds = (new Query())->select('id')->from(LOGINS_TABLE)->orderBy(['id' => SORT_ASC])->limit(2)->column();

    expect(migrate(new m261003_010000_limit_login_history()))->toBeTrue();

    $remaining = (new Query())->select('id')->from(LOGINS_TABLE)->column();
    $indexes = loginIndexes();

    expect(count($remaining))->toBe(10000)
        ->and(array_intersect($lowestIds, $remaining))->toBe([])
        ->and($indexes)->toContain('dateCreated,id', 'ipAddress,dateCreated')
        ->and(migrate(new m261003_010000_limit_login_history()))->toBeTrue()
        ->and(loginIndexes())->toHaveCount(count($indexes))
        ->and((int)(new Query())->from(LOGINS_TABLE)->count())->toBe(10000);
})->group('slow');

it('refuses to roll back the one-way migrations', function() {
    expect(migrate(new m261003_000000_remove_login_password(), 'safeDown'))->toBeFalse()
        ->and(migrate(new m261003_010000_limit_login_history(), 'safeDown'))->toBeFalse();
});

it('schedules both migrations through the schema version', function() {
    expect(version_compare(KnockKnock::$plugin->schemaVersion, '1.1.2', '>='))->toBeTrue();
});

it('runs the pending migrations through Craft when updating from a 3.0.11-era install', function() {
    createLegacyLoginsTable();
    Craft::$app->getDb()->createCommand()->insert(LOGINS_TABLE, ['ipAddress' => '198.51.100.1', 'password' => 'leaked-secret', 'dateCreated' => '2026-01-01 00:00:00', 'dateUpdated' => '2026-01-01 00:00:00', 'uid' => StringHelper::UUID()])->execute();
    Craft::$app->getDb()->createCommand()->delete('{{%migrations}}', ['track' => 'plugin:knock-knock'])->execute();
    Craft::$app->getProjectConfig()->set('plugins.knock-knock.schemaVersion', '1.1.1');
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();

    $pending = KnockKnock::$plugin->getMigrator()->getNewMigrations();

    expect($pending)->toContain('m261003_000000_remove_login_password', 'm261003_010000_limit_login_history');

    ob_start();

    try {
        Craft::$app->getUpdates()->runMigrations(['knock-knock']);
    } finally {
        ob_end_clean();
    }

    Craft::$app->getDb()->getSchema()->refresh();

    expect(Craft::$app->getDb()->columnExists(LOGINS_TABLE, 'password'))->toBeFalse()
        ->and((new Query())->from(LOGINS_TABLE)->select('ipAddress')->column())->toBe(['198.51.100.1'])
        ->and(loginIndexes())->toContain('dateCreated,id', 'ipAddress,dateCreated')
        ->and(Craft::$app->getProjectConfig()->get('plugins.knock-knock.schemaVersion'))->toBe(KnockKnock::$plugin->schemaVersion)
        ->and(KnockKnock::$plugin->getMigrator()->getNewMigrations())->toBe([])
        ->and(Craft::$app->getDb()->columnExists(LOGINS_TABLE, 'network'))->toBeTrue()
        ->and((new Query())->from(LOGINS_TABLE)->select('network')->column())->toBe(['198.51.100.1']);

    // Settings that were never saved keep the lockout defaults from before 3.1
    $settings = Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings');

    expect($settings['checkInvalidLogins'])->toBeFalse()
        ->and($settings['maxInvalidLogins'])->toBe(10)
        ->and($settings['invalidLoginWindowDuration'])->toBe('3600')
        ->and($settings['lockoutDuration'])->toBe('');

    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

it('keeps saved lockout settings and backfills IPv6 networks', function() {
    createLegacyLoginsTable();
    Craft::$app->getDb()->createCommand()->insert(LOGINS_TABLE, ['ipAddress' => '2001:db8:aa:bb::7', 'dateCreated' => '2026-01-01 00:00:00', 'dateUpdated' => '2026-01-01 00:00:00', 'uid' => StringHelper::UUID()])->execute();
    Craft::$app->getDb()->createCommand()->delete('{{%migrations}}', ['track' => 'plugin:knock-knock'])->execute();
    Craft::$app->getProjectConfig()->set('plugins.knock-knock.schemaVersion', '1.1.3');
    Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', ['maxInvalidLogins' => 3]);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();

    ob_start();

    try {
        Craft::$app->getUpdates()->runMigrations(['knock-knock']);
    } finally {
        ob_end_clean();
    }

    $settings = Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings');

    expect($settings['maxInvalidLogins'])->toBe(3)
        ->and($settings['checkInvalidLogins'])->toBeFalse()
        ->and((new Query())->from(LOGINS_TABLE)->select('network')->scalar())->toBe('2001:db8:aa:bb::/64');

    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});
