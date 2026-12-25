<?php

use craft\models\Site;
use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateServer;
use verbb\knockknock\models\Settings;

/**
 * Requests are addressed to the site's own host, so Craft resolves the site from the path the way it would in production.
 */
function siteHeaders(): array
{
    return ['Host' => parse_url(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), PHP_URL_HOST)];
}

function primaryHandle(): string
{
    return Craft::$app->getSites()->getPrimarySite()->handle;
}

beforeAll(function() {
    $sites = Craft::$app->getSites();

    if ($sites->getSiteByHandle('second')) {
        return;
    }

    $primary = $sites->getPrimarySite();
    $site = new Site([
        'groupId' => $primary->groupId,
        'name' => 'Second',
        'handle' => 'second',
        'language' => 'en-GB',
        'hasUrls' => true,
        'baseUrl' => rtrim($primary->getBaseUrl(), '/') . '/second/',
    ]);

    if (!$sites->saveSite($site)) {
        throw new RuntimeException('Could not create the second test site: ' . implode(', ', $site->getFirstErrors()));
    }
});

afterAll(function() {
    $sites = Craft::$app->getSites();

    if ($site = $sites->getSiteByHandle('second')) {
        $sites->deleteSite($site);
    }
});

describe('per-site settings over HTTP', function() {
    it('protects only the sites enabled under siteSettings', function() {
        GateServer::configure(['enabled' => false, 'siteSettings' => [primaryHandle() => ['enabled' => true], 'second' => ['enabled' => false]]]);

        expect(isChallenged(GateServer::get('/members/secret', null, siteHeaders())))->toBeTrue()
            ->and((string)GateServer::get('/second/members/secret', null, siteHeaders())->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });

    it('sends visitors to the prompt on their own site', function() {
        GateServer::configure(['enabled' => true]);
        $response = GateServer::get('/second/members/secret', null, siteHeaders());

        expect($response->getStatusCode())->toBe(302)
            ->and(GateServer::path($response))->toBe('/second/knock-knock/who-is-there');
    });

    it('uses each site’s own password', function() {
        GateServer::configure(['enabled' => true, 'password' => '', 'siteSettings' => [primaryHandle() => ['password' => 'primary-password'], 'second' => ['password' => 'second-password']]]);
        $jar = new CookieJar();
        GateServer::get('/second/members/secret', $jar, siteHeaders());

        $wrong = GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar), 'password' => 'primary-password'], $jar, siteHeaders());
        $right = GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar), 'password' => 'second-password'], $jar, siteHeaders());

        expect((string)$wrong->getBody())->toContain('That password isn’t right.')
            ->and($right->getStatusCode())->toBe(302)
            ->and(GateServer::get('/second/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200);
    });

    it('remembers access separately for each site', function() {
        GateServer::configure(['enabled' => true]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'correct-password', siteHeaders());

        expect(GateServer::get('/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200)
            ->and(GateServer::path(GateServer::get('/second/members/secret', $jar, siteHeaders())))->toBe('/second/knock-knock/who-is-there');
    });
});

it('signs the visitor out of the site the logout link is on', function() {
    GateServer::configure(['enabled' => true]);
    GateServer::writeTemplate('members/logout.twig', '{{ craft.knockKnock.getLogoutUrl() | raw }}');
    $jar = new CookieJar();
    GateServer::unlock($jar, '/members/secret', 'correct-password', siteHeaders());
    GateServer::get('/second/members/secret', $jar, siteHeaders());
    GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar), 'password' => 'correct-password'], $jar, siteHeaders());

    $logoutUrl = parse_url((string)GateServer::get('/second/members/logout', $jar, siteHeaders())->getBody());
    $response = GateServer::get($logoutUrl['path'] . (isset($logoutUrl['query']) ? '?' . $logoutUrl['query'] : ''), $jar, siteHeaders());

    expect(GateServer::path($response))->toBe('/second/')
        ->and(GateServer::get('/second/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(302)
        ->and(GateServer::get('/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200);
});

it('leaves a shared link’s token out of the logout link', function() {
    GateServer::configure(['enabled' => true]);
    GateServer::writeTemplate('members/logout.twig', '{{ craft.knockKnock.getLogoutUrl() | raw }}');
    $token = Craft::$app->getTokens()->createToken(['templates/render', ['template' => 'members/logout']]);

    expect((string)GateServer::get("/second/public/page?token=$token", null, siteHeaders())->getBody())->toEndWith('/second/actions/knock-knock/default/logout');
});

it('keeps a working logout link when URLs include index.php', function() {
    GateServer::configure(['enabled' => true], ['omitScriptNameInUrls' => false]);
    GateServer::writeTemplate('members/logout.twig', '{{ craft.knockKnock.getLogoutUrl() | raw }}');
    $jar = new CookieJar();
    GateServer::unlock($jar, '/members/secret', 'correct-password', siteHeaders());
    $logoutUrl = parse_url((string)GateServer::get('/members/logout', $jar, siteHeaders())->getBody());
    GateServer::get($logoutUrl['path'] . '?' . ($logoutUrl['query'] ?? ''), $jar, siteHeaders());

    expect(GateServer::get('/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(302);
});

it('names the source of the value in use when the config file and stored settings both have one', function(array $stored, string $file, string $row) {
    Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', $stored);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    GateServer::configurePhp($file);

    try {
        [, $output] = runStatus();
    } finally {
        GateServer::syncProjectConfig();
        Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }

    expect($output)->toMatch("/second.*Yes \\({$row}\\).*1 \\({$row}\\)/");
})->with([
    'a stored value for every site' => [['enabled' => true, 'password' => 'stored'], "<?php return ['siteSettings' => ['second' => ['enabled' => false, 'password' => 'file']]];", 'settings'],
    'a stored value for one site' => [['siteSettings' => ['second' => ['enabled' => true, 'password' => 'stored']]], "<?php return ['enabled' => false, 'password' => ''];", 'settings'],
    'a config file value for one site' => [[], "<?php return ['siteSettings' => ['second' => ['enabled' => true, 'password' => 'file']]];", 'config'],
    'a config file value for every site' => [[], "<?php return ['enabled' => true, 'password' => 'file'];", 'config'],
]);

it('names each site’s static caching cookie on Status', function(array $settings, array $shown, array $hidden) {
    GateServer::configure($settings);
    $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

    foreach ($shown as $text) {
        expect($html)->toContain($text);
    }

    foreach ($hidden as $text) {
        expect($html)->not->toContain($text);
    }
})->with([
    'on for one site' => [
        ['siteSettings' => ['second' => ['enableStaticCaching' => true, 'staticCacheCookieName' => 'secondCookie']]],
        ['Static caching is on for Second', '<code>secondCookie</code>'],
        ['<code>knockKnockAccess</code>'],
    ],
    'a cookie for each site' => [
        ['enableStaticCaching' => true, 'siteSettings' => ['second' => ['staticCacheCookieName' => 'secondCookie']]],
        ['Static caching is on for Second', '<code>secondCookie</code>', '<code>knockKnockAccess</code>'],
        [],
    ],
    'the same cookie for every site' => [
        ['enableStaticCaching' => true],
        ['Static caching is on', '<code>knockKnockAccess</code>'],
        ['Static caching is on for'],
    ],
    'off' => [[], [], ['Static caching is on']],
]);

it('says on Status that site pages are open only where the visitor is signed in', function() {
    GateServer::configure(['enabled' => true]);
    $jar = adminJar();

    // Without the sites' own host, the control panel is on another domain
    expect((string)GateServer::get('/admin/knock-knock', $jar, siteHeaders())->getBody())->toContain('Open, because you’re signed in')
        ->and((string)GateServer::get('/admin/knock-knock', $jar)->getBody())->toContain('Open on domains where you’re signed in');
});

describe('setting precedence', function() {
    $resolve = function(array $config, string $siteHandle, callable $read) {
        $sites = Craft::$app->getSites();
        $original = $sites->getCurrentSite();
        $sites->setCurrentSite($siteHandle === 'primary' ? $sites->getPrimarySite() : $sites->getSiteByHandle($siteHandle));

        try {
            return $read(new Settings($config));
        } finally {
            $sites->setCurrentSite($original);
        }
    };

    it('lets an enabled top-level value override every site', function() use ($resolve) {
        expect($resolve(['enabled' => true, 'siteSettings' => ['second' => ['enabled' => false]]], 'second', fn($s) => $s->getEnabled()))->toBeTrue();
    });

    it('lets a disabled top-level value defer to the site', function() use ($resolve) {
        expect($resolve(['enabled' => false, 'siteSettings' => ['second' => ['enabled' => true]]], 'second', fn($s) => $s->getEnabled()))->toBeTrue()
            ->and($resolve(['enabled' => false, 'siteSettings' => ['second' => ['enabled' => true]]], 'primary', fn($s) => $s->getEnabled()))->toBeFalse();
    });

    it('lets an empty top-level password defer to the site, and a filled one win', function() use ($resolve) {
        expect($resolve(['password' => '', 'siteSettings' => ['second' => ['password' => 'site']]], 'second', fn($s) => $s->getPassword()))->toBe('site')
            ->and($resolve(['password' => 'global', 'siteSettings' => ['second' => ['password' => 'site']]], 'second', fn($s) => $s->getPassword()))->toBe('global');
    });

    it('resolves per-site login paths, templates and cookie names', function() use ($resolve) {
        $config = ['siteSettings' => ['second' => ['loginPath' => 'second-gate', 'template' => '_second', 'staticCacheCookieName' => 'secondAccess']]];

        expect($resolve($config, 'second', fn($s) => [$s->getLoginPath(), $s->getTemplate(), $s->getStaticCacheCookieName()]))->toBe(['second-gate', '_second', 'secondAccess'])
            ->and($resolve($config, 'primary', fn($s) => [$s->getLoginPath(), $s->getTemplate(), $s->getStaticCacheCookieName()]))->toBe(['knock-knock/who-is-there', '', 'knockKnockAccess']);
    });

    it('keeps rules, IP lists, durations and lockouts global', function() use ($resolve) {
        $config = ['cookieDuration' => 60, 'protectedUrls' => ['global'], 'allowIps' => ['192.0.2.1'], 'siteSettings' => ['second' => ['cookieDuration' => 120, 'protectedUrls' => ['site'], 'allowIps' => ['192.0.2.2']]]];

        expect($resolve($config, 'second', fn($s) => [$s->getCookieDuration(), $s->getProtectedUrls(), $s->getAllowIps()]))->toBe([60, ['global'], ['192.0.2.1']]);
    });
});

describe('setting values', function() {
    it('describes how long attempts are kept in the setting’s own units', function(string $retention, string $label) {
        $settings = new Settings(['activityRetention' => $retention, 'invalidLoginWindowDuration' => '300', 'lockoutDuration' => '900']);

        expect($settings->getActivityRetentionLabel())->toBe($label);
    })->with([
        'days' => ['P90D', '90 days'],
        'weeks' => ['P7D', '1 week'],
        'months' => ['P1M', '1 month'],
        'shorter than a lockout needs' => ['PT1M', '20 minutes'],
        'empty' => ['', '20 minutes'],
    ]);

    it('parses boolean strings and environment variables', function() {
        putenv('KK_TEST_ENABLED=false');

        try {
            expect((new Settings(['enabled' => 'true']))->getEnabled())->toBeTrue()
                ->and((new Settings(['enabled' => '1']))->getEnabled())->toBeTrue()
                ->and((new Settings(['enabled' => 'off']))->getEnabled())->toBeFalse()
                ->and((new Settings(['enabled' => '$KK_TEST_ENABLED']))->getEnabled())->toBeFalse();
        } finally {
            putenv('KK_TEST_ENABLED');
        }
    });

    it('calls closures', function() {
        expect((new Settings(['enabled' => fn() => true]))->getEnabled())->toBeTrue()
            ->and((new Settings(['enabled' => fn() => 0]))->getEnabled())->toBeFalse();
    });

    it('parses environment variables in the password', function() {
        putenv('KK_TEST_PASSWORD=from-env');

        try {
            expect((new Settings(['password' => '$KK_TEST_PASSWORD']))->getPassword())->toBe('from-env')
                ->and((new Settings(['password' => '$KK_TEST_PASSWORD']))->getPassword(false))->toBe('$KK_TEST_PASSWORD');
        } finally {
            putenv('KK_TEST_PASSWORD');
        }
    });

    it('accepts durations as seconds or Craft duration strings, never below zero', function() {
        expect((new Settings(['cookieDuration' => 90]))->getCookieDuration())->toBe(90)
            ->and((new Settings(['cookieDuration' => 'PT2H']))->getCookieDuration())->toBe(7200)
            ->and((new Settings(['cookieDuration' => 0]))->getCookieDuration())->toBe(0);
    });

    it('uses the default for an access duration it can’t read', function() {
        expect((new Settings(['cookieDuration' => '12 hours']))->getCookieDuration())->toBe(3600);
    });

    it('accepts URL and IP lists as arrays, newline strings or the legacy single multi-line array', function() {
        expect((new Settings(['protectedUrls' => "a\nb\n\nc"]))->getProtectedUrls())->toBe(['a', 'b', 'c'])
            ->and((new Settings(['allowIps' => ["192.0.2.1\r\n192.0.2.2"]]))->getAllowIps())->toBe(['192.0.2.1', '192.0.2.2'])
            ->and(array_values((new Settings(['denyIps' => ['192.0.2.3', '']]))->getDenyIps()))->toBe(['192.0.2.3']);
    });

    it('validates the static cache cookie name', function() {
        expect((new Settings(['staticCacheCookieName' => 'knock.access']))->validate())->toBeFalse()
            ->and((new Settings(['staticCacheCookieName' => 'knock-access_1']))->validate())->toBeTrue();
    });
});

describe('per-site access codes', function() {
    it('accepts a site’s own codes only on that site, alongside global codes', function() {
        GateServer::configure(['enabled' => true, 'accessCodes' => ['everyone' => 'global-code'], 'siteSettings' => ['second' => ['accessCodes' => ['secondTeam' => 'second-code']]]]);

        $second = new CookieJar();
        GateServer::get('/second/members/secret', $second, siteHeaders());
        $csrf = GateServer::sessionCsrf($second);
        GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => $csrf, 'password' => 'second-code'], $second, siteHeaders());

        $primary = new CookieJar();
        $wrongSite = GateServer::unlock($primary, '/members/secret', 'second-code', siteHeaders());

        $global = new CookieJar();
        GateServer::get('/second/members/secret', $global, siteHeaders());
        GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($global), 'password' => 'global-code'], $global, siteHeaders());

        expect(GateServer::get('/second/members/secret', $second, siteHeaders())->getStatusCode())->toBe(200)
            ->and((string)$wrongSite->getBody())->toContain('That password isn’t right.')
            ->and(GateServer::get('/second/members/secret', $global, siteHeaders())->getStatusCode())->toBe(200);
    });
});

describe('shared access across sites', function() {
    function unlockSecond(CookieJar $jar, string $password): void
    {
        GateServer::get('/second/members/secret', $jar, siteHeaders());
        GateServer::post('/second/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar), 'password' => $password], $jar, siteHeaders());
    }

    it('lets a visitor who unlocks one site into the others on the domain with the same password', function() {
        GateServer::configure(['enabled' => true, 'shareAccessAcrossSites' => true]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'correct-password', siteHeaders());

        expect(GateServer::get('/second/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200);
    });

    it('still asks on a site with a different password', function() {
        GateServer::configure(['enabled' => true, 'password' => '', 'shareAccessAcrossSites' => true, 'siteSettings' => [primaryHandle() => ['password' => 'primary-password'], 'second' => ['password' => 'second-password']]]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'primary-password', siteHeaders());

        expect(GateServer::path(GateServer::get('/second/members/secret', $jar, siteHeaders())))->toBe('/second/knock-knock/who-is-there');

        unlockSecond($jar, 'second-password');

        expect(GateServer::get('/second/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200);
    });

    it('shares access granted by a code both sites accept', function() {
        GateServer::configure(['enabled' => true, 'shareAccessAcrossSites' => true, 'accessCodes' => ['agency' => 'agency-code']]);
        $jar = new CookieJar();
        unlockSecond($jar, 'agency-code');

        expect(GateServer::get('/members/secret', $jar, siteHeaders())->getStatusCode())->toBe(200);
    });

    it('signs everyone out when sharing is switched on', function() {
        GateServer::configure(['enabled' => true]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'correct-password', siteHeaders());
        GateServer::configure(['enabled' => true, 'shareAccessAcrossSites' => true]);

        expect(isChallenged(GateServer::get('/members/secret', $jar, siteHeaders())))->toBeTrue();
    });

    it('shares static caching access too', function() {
        GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'shareAccessAcrossSites' => true]);
        $jar = new CookieJar();
        staticUnlock($jar, '/members/secret', 'correct-password', siteHeaders());

        expect((string)GateServer::get('/second/members/secret', $jar, siteHeaders())->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });
});

it('saves one site’s settings without changing another site’s', function(string $config) {
    GateServer::configurePhp("<?php return {$config};");
    // Written straight to project config, so validation of whatever this process last loaded can't get in the way
    Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', [
        'siteSettings' => [primaryHandle() => ['enabled' => true, 'password' => 'primary-password']],
    ]);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/access?siteHandle=second', $jar)->getBody();

    expect($html)->toContain('settings[siteSettings][second][password]');

    $response = GateServer::post('/admin/knock-knock/settings/access?siteHandle=second', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['siteSettings' => ['second' => ['password' => 'second-password', 'notASiteSetting' => 'x']]],
    ], $jar);

    // The server saved it in another process, so reload project config before reading the nested values
    GateServer::syncProjectConfig();
    $stored = craft\helpers\ProjectConfig::unpackAssociativeArray(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings.siteSettings') ?? []);

    expect($response->getStatusCode())->toBe(302)
        ->and($stored[primaryHandle()]['password'] ?? null)->toBe('primary-password')
        ->and($stored['second']['password'] ?? null)->toBe('second-password')
        ->and($stored['second'])->not->toHaveKey('notASiteSetting');

    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
})->with(['without a config file' => ['[]'], 'with some site settings in the config file' => ["['siteSettings' => ['second' => ['loginHeading' => 'File']]]"]]);

it('shows a site’s Protection page when its own closure decides whether it’s protected', function() {
    GateServer::configurePhp("<?php return ['password' => 'correct-password', 'siteSettings' => ['second' => ['enabled' => fn() => true]]];");
    $response = GateServer::get('/admin/knock-knock/settings/protection?siteHandle=second', adminJar());

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toMatch('/<option value="1"[^>]*selected/');
});

it('shows what a closure gives for the site on the page', function(string $config) {
    GateServer::configurePhp("<?php \$isSecond = fn() => Craft::\$app->getSites()->getCurrentSite()->handle === 'second'; return ['password' => 'correct-password', {$config}];");
    $second = (string)GateServer::get('/admin/knock-knock/settings/protection?siteHandle=second', adminJar())->getBody();

    expect($second)->toMatch('/<option value="1"[^>]*selected/');
})->with([
    'for all sites' => ["'enabled' => \$isSecond"],
    'for one site' => ["'siteSettings' => ['second' => ['enabled' => \$isSecond]]"],
]);

it('shows a site’s own value as overridden while All Sites has one', function() {
    GateServer::configure(['password' => 'all-sites-password']);
    $html = (string)GateServer::get('/admin/knock-knock/settings/access?siteHandle=second', adminJar())->getBody();

    expect($html)->toContain('All Sites value applies');
});


it('treats Craft’s own site parameter as All Sites, since Craft adds it to every control panel link', function() {
    GateServer::configurePhp("<?php return [];");
    $jar = adminJar();
    $allSites = (string)GateServer::get('/admin/knock-knock/settings/access?site=second', $jar)->getBody();
    $site = (string)GateServer::get('/admin/knock-knock/settings/access?siteHandle=second', $jar)->getBody();

    expect($allSites)->not->toContain('class="kk-site-note"')
        ->and($allSites)->not->toContain('settings[siteSettings][second][password]')
        ->and($site)->toContain('class="kk-site-note"')
        ->and($site)->toContain('settings[siteSettings][second][password]')
        // The other settings pages with a Site menu keep the site that was picked
        ->and($site)->toContain('settings/appearance?siteHandle=second');
});

describe('changing a site’s handle', function() {
    $save = function(string $name, string $handle): void {
        $site = clone Craft::$app->getSites()->getSiteById((new craft\db\Query())->select('id')->from('{{%sites}}')->where(['name' => ['Second', 'Renamed'], 'dateDeleted' => null])->scalar());
        $site->setName($name);
        $site->handle = $handle;

        expect(Craft::$app->getSites()->saveSite($site))->toBeTrue();
    };
    $stored = fn() => craft\helpers\ProjectConfig::unpackAssociativeArray(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings.siteSettings') ?? []);

    it('moves its own settings to the new handle', function() use ($save, $stored) {
        $own = ['enabled' => '1', 'password' => 'second-password'];
        $settings = [primaryHandle() => ['password' => 'primary-password'], 'second' => $own, 'renamed' => ['password' => 'left-behind']];
        Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', ['pluginName' => 'Kept', 'siteSettings' => craft\helpers\ProjectConfig::packAssociativeArray($settings)]);

        try {
            $save('Renamed', 'second');
            expect($stored())->toBe($settings);

            $save('Renamed', 'renamed');
            expect($stored())->toEqual([primaryHandle() => ['password' => 'primary-password'], 'renamed' => $own])
                ->and(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings.pluginName'))->toBe('Kept');
        } finally {
            $save('Second', 'second');
            Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        }
    });

    it('keeps the site protected', function() use ($save) {
        GateServer::configurePhp('<?php return [];');
        Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', ['siteSettings' => ['second' => ['enabled' => '1', 'password' => 'second-password']]]);

        try {
            $save('Renamed', 'renamed');
            Craft::$app->getProjectConfig()->saveModifiedConfigData();

            expect(GateServer::path(GateServer::get('/second/members/secret', null, siteHeaders())))->toBe('/second/knock-knock/who-is-there');
        } finally {
            $save('Second', 'second');
            Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        }
    });

    it('doesn’t write while project config changes are being applied', function() use ($stored) {
        $settings = ['second' => ['enabled' => '1']];
        Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', ['siteSettings' => $settings]);
        $site = clone Craft::$app->getSites()->getSiteByHandle('second');
        $projectConfig = Craft::$app->getProjectConfig();
        $applying = new ReflectionProperty($projectConfig, '_applyingExternalChanges');

        try {
            // Saving a site that hasn't changed only triggers the first event, so its old handle is still remembered
            Craft::$app->getSites()->trigger(craft\services\Sites::EVENT_BEFORE_SAVE_SITE, new craft\events\SiteEvent(['site' => $site]));
            $site->handle = 'renamed';
            $applying->setValue($projectConfig, true);
            Craft::$app->getSites()->trigger(craft\services\Sites::EVENT_AFTER_SAVE_SITE, new craft\events\SiteEvent(['site' => $site]));
            $applying->setValue($projectConfig, false);

            expect($stored())->toBe($settings);
        } finally {
            $applying->setValue($projectConfig, false);
            $projectConfig->remove('plugins.knock-knock.settings');
            $projectConfig->saveModifiedConfigData();
        }
    });

    it('leaves other sites’ settings alone when it has none', function() use ($save, $stored) {
        Craft::$app->getProjectConfig()->set('plugins.knock-knock.settings', ['siteSettings' => [primaryHandle() => ['enabled' => '1']]]);

        try {
            $save('Renamed', 'renamed');
            expect($stored())->toBe([primaryHandle() => ['enabled' => '1']]);
        } finally {
            $save('Second', 'second');
            Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        }
    });
});
