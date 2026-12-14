<?php

declare(strict_types=1);

namespace Tests\Support;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use RuntimeException;

/**
 * Content the gate tests request: template-routed pages, a URL-rule route, an entry and a front-end user.
 */
final class GateFixtures
{
    public const USERNAME = 'gate-visitor';
    public const USER_PASSWORD = 'gate-visitor-password';
    public const ADMIN_USERNAME = 'gate-admin';
    public const ADMIN_PASSWORD = 'gate-admin-password';

    private static bool $installed = false;

    public static function ensure(): void
    {
        if (self::$installed) {
            return;
        }

        GateServer::writeTemplate('index.twig', 'HOME-PAGE');
        GateServer::writeTemplate('members/secret.twig', 'SECRET-MEMBERS-PAGE');
        GateServer::writeTemplate('members/_dashboard.twig', 'SECRET-DASHBOARD');
        GateServer::writeTemplate('public/page.twig', 'PUBLIC-PAGE');
        GateServer::writeTemplate('_entry.twig', 'ENTRY-PAGE {{ entry.title }}');
        GateServer::writeTemplate('_gate/custom.twig', "<form method=\"post\">{{ actionInput('knock-knock/default/answer') }}{{ csrfInput() }}<input type=\"password\" name=\"password\">CUSTOM-PROMPT {% if errors is defined %}{{ errors|join(',') }}{% endif %}</form>");
        GateServer::writeRoutes(['members/dashboard' => ['template' => 'members/_dashboard']]);

        self::_ensureUser();
        self::_ensureEntry();

        // Craft holds the project config lock until a request ends, which a test run or the browser task doesn't
        // for a long time. Save now so the test app's own requests can change settings.
        Craft::$app->getProjectConfig()->saveModifiedConfigData();

        self::$installed = true;
    }

    public static function clearLogins(): void
    {
        Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
    }

    public static function loginCount(): int
    {
        return (int)(new Query())->from('{{%knockknock_logins}}')->count();
    }

    private static function _ensureUser(): void
    {
        foreach ([[self::USERNAME, self::USER_PASSWORD, false], [self::ADMIN_USERNAME, self::ADMIN_PASSWORD, true]] as [$username, $password, $admin]) {
            if (User::find()->username($username)->status(null)->exists()) {
                continue;
            }

            $user = new User([
                'username' => $username,
                'email' => $username . '@example.test',
                'newPassword' => $password,
                'admin' => $admin,
            ]);
            $user->active = true;

            if (!Craft::$app->getElements()->saveElement($user, false)) {
                throw new RuntimeException('Could not create the gate test user ' . $username . '.');
            }
        }
    }

    private static function _ensureEntry(): void
    {
        $entries = Craft::$app->getEntries();

        if ($entries->getSectionByHandle('someChannel')) {
            return;
        }

        $entryType = new EntryType(['name' => 'Gate Page', 'handle' => 'gatePage']);

        if (!$entries->saveEntryType($entryType)) {
            throw new RuntimeException('Could not create the gate test entry type.');
        }

        $siteSettings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new Section_SiteSettings([
                'siteId' => $site->id,
                'hasUrls' => true,
                'uriFormat' => 'some-channel/{slug}',
                'template' => '_entry',
            ]);
        }

        $section = new Section([
            'name' => 'Some Channel',
            'handle' => 'someChannel',
            'type' => Section::TYPE_CHANNEL,
            'entryTypes' => [$entryType],
            'siteSettings' => $siteSettings,
        ]);

        if (!$entries->saveSection($section)) {
            throw new RuntimeException('Could not create the gate test section.');
        }

        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'title' => 'News',
            'slug' => 'news',
        ]);

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not create the gate test entry: ' . implode(', ', $entry->getFirstErrors()));
        }
    }
}
