<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;
use verbb\knockknock\KnockKnock;

function adminJar(): CookieJar
{
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::ADMIN_USERNAME, GateFixtures::ADMIN_PASSWORD);

    return $jar;
}

dataset('settings pages', [
    'protection' => ['/admin/knock-knock/settings/protection', ['name="settings[enabled]"', 'name="settings[urlScope]"', 'name="settings[protectedUrls]"', 'name="settings[unprotectedUrls]"', 'name="settings[cpProtectionMode]"']],
    'general' => ['/admin/knock-knock/settings/general', ['name="settings[pluginName]"']],
    'access' => ['/admin/knock-knock/settings/access', ['password-field"', 'accessCodes-field"', 'name="settings[cookieDurationPreset]"', 'name="settings[loginPath]"', 'name="settings[forcedRedirect]"']],
    'exceptions' => ['/admin/knock-knock/settings/exceptions', ['name="settings[ipMode]"', 'name="settings[allowIps]"', 'data-kk-add-ip=', 'automationKey-field"', 'Checked in This Order']],
    'security' => ['/admin/knock-knock/settings/security', ['name="settings[checkInvalidLogins]"', 'name="settings[lockoutDuration]"', 'name="settings[activityRetention]"', 'name="settings[useRemoteIp]"']],
    'appearance' => ['/admin/knock-knock/settings/appearance', ['name="settings[loginPageMode]"', 'template-field"', 'name="settings[loginHeading]"', 'name="settings[loginBackgroundPattern]"', 'data-kk-preview-frame']],
    'caching' => ['/admin/knock-knock/settings/caching', ['name="settings[enableStaticCaching]"', 'name="settings[preventIndexing]"']],
]);

it('renders every settings page for admins', function(string $path, array $fields) {
    $response = GateServer::get($path, adminJar());
    $html = (string)$response->getBody();

    expect($response->getStatusCode())->toBe(200);

    foreach ($fields as $field) {
        expect($html)->toContain($field);
    }
})->with('settings pages');

it('shows a lockout length of 0 as no fixed length', function(int|string $duration) {
    GateServer::configure(['lockoutDuration' => $duration]);
    $response = GateServer::get('/admin/knock-knock/settings/security', adminJar());

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toMatch('/<option value="" selected[^>]*>\s*Until its attempts are older than the window/');
})->with([0, '0', '']);

it('lists every settings page in the sidebar', function() {
    $html = (string)GateServer::get('/admin/knock-knock/settings/protection', adminJar())->getBody();

    foreach (['General Settings', 'Protection', 'Access', 'Exceptions', 'Security', 'Appearance', 'Caching and Indexing'] as $title) {
        expect($html)->toContain($title);
    }
});

it('sends the settings pages from before 3.1 to where their settings live now', function(string $old) {
    $response = GateServer::get("/admin/knock-knock/settings/{$old}", adminJar());

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toContain('knock-knock/settings/protection');
})->with(['urls']);

it('clears Protected URLs when the whole site is protected', function() {
    GateServer::configurePhp("<?php return [];");
    Craft::$app->getPlugins()->savePluginSettings(KnockKnock::$plugin, ['protectedUrls' => "members/(.*)"]);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/protection', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/protection', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['urlScope' => 'except', 'protectedUrls' => "members/(.*)", 'unprotectedUrls' => '', 'cpProtectionMode' => 'off'],
    ], $jar);

    $stored = fn(string $name) => json_decode((string)(new craft\db\Query())->select('value')->from('{{%projectconfig}}')->where(['path' => "plugins.knock-knock.settings.{$name}"])->scalar(), true);

    expect($response->getStatusCode())->toBe(302)
        ->and($stored('protectedUrls'))->toBeIn(['', null, []])
        ->and($stored('urlScope'))->toBeNull();

    GateServer::syncProjectConfig();
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

it('refuses "only some URLs" with an empty list', function() {
    GateServer::configurePhp("<?php return [];");
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/protection', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/protection', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['urlScope' => 'only', 'protectedUrls' => '  ', 'cpProtectionMode' => 'off'],
    ], $jar);

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toContain('The list is blank, so nothing would be protected.');
});

it('shows on Status that the control panel’s password prompt needs Protect Site', function(bool $enabled, string $mode, bool $protected) {
    GateServer::configure(['enabled' => $enabled, 'cpProtectionMode' => $mode, 'allowIps' => ['127.0.0.1', '::1']]);
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock', $jar)->getBody();

    expect(str_contains($html, 'The control panel isn’t protected'))->toBe(!$protected)
        ->and(str_contains($html, 'Control panel: <strong>Not protected</strong>'))->toBe(!$protected);
})->with([
    'the prompt with Protect Site off' => [false, 'password', false],
    'the prompt with Protect Site on' => [true, 'password', true],
    'allowed IPs only with Protect Site off' => [false, 'allowedIpsOnly', true],
    'no protection' => [true, 'off', false],
]);

it('saves a preset for how long access is remembered', function() {
    GateServer::configurePhp("<?php return [];");
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/access', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/access', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['cookieDurationPreset' => '86400', 'cookieDuration' => 'PT12H'],
    ], $jar);

    $stored = fn(string $name) => json_decode((string)(new craft\db\Query())->select('value')->from('{{%projectconfig}}')->where(['path' => "plugins.knock-knock.settings.{$name}"])->scalar(), true);

    expect($response->getStatusCode())->toBe(302)
        ->and((string)$stored('cookieDuration'))->toBe('86400')
        ->and($stored('cookieDurationPreset'))->toBeNull();

    GateServer::syncProjectConfig();
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

it('checks a custom value for how long access is remembered', function(string $value, bool $saves) {
    GateServer::configurePhp("<?php return [];");
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/access', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/access', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['cookieDurationPreset' => 'custom', 'cookieDuration' => $value],
    ], $jar);

    GateServer::syncProjectConfig();
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();

    expect($response->getStatusCode())->toBe($saves ? 302 : 200);

    if (!$saves) {
        expect((string)$response->getBody())->toContain('Enter a number of seconds, or an ISO 8601 duration such as PT12H.');
    }
})->with([
    'words' => ['12 hours', false],
    'an incomplete duration' => ['PT12', false],
    'seconds with a space' => ['43200 ', false],
    'seconds' => ['43200', true],
    'an ISO 8601 duration' => ['PT12H', true],
]);

it('saves a settings page without changing the others', function() {
    GateServer::configurePhp("<?php return [];");
    Craft::$app->getPlugins()->savePluginSettings(KnockKnock::$plugin, ['password' => 'kept-password', 'protectedUrls' => "members/(.*)"]);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/caching', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/caching', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => [
            'preventIndexing' => '',
            'enableStaticCaching' => '',
            'staticCacheCookieName' => '',
        ],
    ], $jar);

    // The server saved it in another process, so read what it stored rather than this process's cached copy
    $stored = fn(string $name) => json_decode((string)(new craft\db\Query())->select('value')->from('{{%projectconfig}}')->where(['path' => "plugins.knock-knock.settings.{$name}"])->scalar(), true);

    expect($response->getStatusCode())->toBe(302)
        ->and($stored('password'))->toBe('kept-password')
        ->and($stored('protectedUrls'))->toBe('members/(.*)')
        ->and((bool)$stored('preventIndexing'))->toBeFalse();

    GateServer::syncProjectConfig();
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

describe('Max Failed Attempts', function() {
    beforeEach(function() {
        GateServer::configurePhp('<?php return [];');
        $this->jar = adminJar();
        $this->submit = function(array $settings) {
            $html = (string)GateServer::get('/admin/knock-knock/settings/security', $this->jar)->getBody();

            return GateServer::post('/admin/knock-knock/settings/security', [
                'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
                'action' => 'knock-knock/settings/save-settings',
                'settings' => $settings,
            ], $this->jar);
        };
    });

    afterEach(function() {
        GateServer::syncProjectConfig();
        Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    });

    it('refuses a blank or zero limit', function(string $value) {
        $response = ($this->submit)(['checkInvalidLogins' => '1', 'maxInvalidLogins' => $value]);

        expect($response->getStatusCode())->toBe(200)
            ->and((string)$response->getBody())->toContain('Enter 1 or more.');
    })->with(['blank' => [''], 'zero' => ['0'], 'negative' => ['-1']]);

    it('saves a limit of 1 or more', function() {
        expect(($this->submit)(['checkInvalidLogins' => '1', 'maxInvalidLogins' => '1'])->getStatusCode())->toBe(302);
    });

    it('ignores the limit while failed attempts aren’t limited', function() {
        expect(($this->submit)(['checkInvalidLogins' => '', 'maxInvalidLogins' => ''])->getStatusCode())->toBe(302);
    });
});

it('shows the Protection page when a closure decides whether the site is protected', function(string $result, string $selected) {
    GateServer::configurePhp("<?php return ['enabled' => fn() => {$result}, 'password' => 'correct-password'];");
    $response = GateServer::get('/admin/knock-knock/settings/protection', adminJar());
    $html = (string)$response->getBody();

    expect($response->getStatusCode())->toBe(200)
        ->and($html)->toMatch('/<select[^>]*name="settings\[enabled\]"[^>]*disabled/')
        ->and($html)->toMatch('/<option value="' . $selected . '"[^>]*selected/');
})->with(['on' => ['true', '1'], 'off' => ['false', '0']]);

it('explains why “Allowed IPs only” was refused, without applying it to the page', function() {
    GateServer::configure(['enabled' => true]);
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/protection', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/protection', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['cpProtectionMode' => 'allowedIpsOnly'],
    ], $jar);

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toContain('Add at least one IP address to Allow IPs before limiting the control panel to them.')
        ->and((string)$response->getBody())->toMatch('/<input[^>]*value="allowedIpsOnly"[^>]*checked/');
});

it('leaves the control panel to enableCpProtection until another mode is chosen', function() {
    GateServer::configurePhp("<?php return ['enableCpProtection' => false];");
    $jar = adminJar();
    $save = function(string $mode) use ($jar) {
        $html = (string)GateServer::get('/admin/knock-knock/settings/protection', $jar)->getBody();
        $response = GateServer::post('/admin/knock-knock/settings/protection', [
            'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
            'action' => 'knock-knock/settings/save-settings',
            'settings' => ['cpProtectionMode' => $mode],
        ], $jar);

        expect($response->getStatusCode())->toBe(302);

        return json_decode((string)(new craft\db\Query())->select('value')->from('{{%projectconfig}}')->where(['path' => 'plugins.knock-knock.settings.cpProtectionMode'])->scalar(), true);
    };

    try {
        expect($save('off'))->toBeNull()
            ->and($save('password'))->toBe('password')
            ->and($save('off'))->toBe('off');
    } finally {
        // A stored mode would change the control panel for every test after this one
        GateServer::syncProjectConfig();
        Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
});

it('shows the Status screen as the section’s home page', function() {
    GateServer::configure(['enabled' => true, 'password' => 'status-password']);
    $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

    expect($html)->toContain('kk-status-table')
        ->and($html)->toContain('Protected')
        ->and($html)->toContain('Checks')
        ->and($html)->toContain('knock-knock/status --expect-protected=');
});

describe('Status checks', function() {
    it('warns when a proxy Craft doesn’t trust hides visitors’ addresses', function() {
        GateServer::configure(['enabled' => true]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar(), ['X-Forwarded-For' => '203.0.113.5'])->getBody();

        expect($html)->toContain('Visitors may all share one IP address')
            ->and($html)->toContain('203.0.113.5');
    });

    it('stays quiet once Craft trusts the proxy', function() {
        GateServer::configure(['enabled' => true], [], true);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar(), ['X-Forwarded-For' => '203.0.113.5'])->getBody();

        expect($html)->not->toContain('Visitors may all share one IP address');
    });

    it('stays quiet when the forwarded address is private', function() {
        GateServer::configure(['enabled' => true]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar(), ['X-Forwarded-For' => '192.168.1.20'])->getBody();

        expect($html)->not->toContain('Visitors may all share one IP address');
    });

    it('warns when the password is saved in project config', function() {
        GateServer::configurePhp("<?php return [];");
        Craft::$app->getPlugins()->savePluginSettings(KnockKnock::$plugin, ['password' => 'literal-password']);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->toContain('is saved in project config');

        GateServer::syncProjectConfig();
        Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    });

    it('doesn’t warn about a password from the config file', function() {
        GateServer::configure(['enabled' => true, 'password' => 'config-password']);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->not->toContain('is saved in project config');
    });

    it('warns when the automation key works from anywhere', function() {
        GateServer::configure(['enabled' => true, 'automationKey' => 'status-automation-key']);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->toContain('The automation key works from any IP address');
    });

    it('doesn’t warn when the automation key is limited to IPs', function() {
        GateServer::configure(['enabled' => true, 'automationKey' => 'status-automation-key', 'automationKeyIps' => ['192.0.2.1']]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->not->toContain('The automation key works from any IP address');
    });
});

it('shows the Activity screen with its tables', function() {
    $html = (string)GateServer::get('/admin/knock-knock/activity', adminJar())->getBody();

    expect($html)->toContain('data-kk-lockouts')
        ->and($html)->toContain('data-kk-attempts')
        ->and($html)->toMatch('#cpresources/[^"]+/js/cp\.js#');
});

it('previews the login page with unsaved appearance values', function() {
    $html = (string)GateServer::get('/admin/actions/knock-knock/settings/preview?heading=Preview%20heading&pattern=grid&backgroundColor=%23223344', adminJar())->getBody();

    expect($html)->toContain('Preview heading')
        ->and($html)->toContain('kk-page--grid')
        ->and($html)->toContain('--kk-bg:#223344')
        ->and($html)->not->toContain('knock-knock/default/answer');
});

it('previews colors without the #, as Craft’s color field submits them', function() {
    $html = (string)GateServer::get('/admin/actions/knock-knock/settings/preview?buttonColor=112233&backgroundColor=223344', adminJar())->getBody();

    expect($html)->toContain('--kk-accent:#112233')
        ->and($html)->toContain('--kk-bg:#223344');
});

it('saves colors without the #, as Craft’s color field submits them', function() {
    GateServer::configurePhp("<?php return [];");
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/appearance', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/appearance', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['loginButtonColor' => '112233', 'loginBackgroundColor' => ''],
    ], $jar);

    $stored = fn(string $name) => json_decode((string)(new craft\db\Query())->select('value')->from('{{%projectconfig}}')->where(['path' => "plugins.knock-knock.settings.{$name}"])->scalar(), true);

    expect($response->getStatusCode())->toBe(302)
        ->and($stored('loginButtonColor'))->toBe('#112233')
        ->and((string)$stored('loginBackgroundColor'))->toBe('');

    GateServer::syncProjectConfig();
    Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

it('keeps the Activity screen from users without plugin access', function() {
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);

    expect(GateServer::get('/admin/knock-knock', $jar)->getStatusCode())->toBeIn([302, 403]);
});

it('says which setting on another page stopped a save', function() {
    GateServer::configurePhp("<?php return ['allowIps' => ['10.0.0.*']];");
    $jar = adminJar();
    $html = (string)GateServer::get('/admin/knock-knock/settings/general', $jar)->getBody();

    $response = GateServer::post('/admin/knock-knock/settings/general', [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => ['pluginName' => 'Knock Knock'],
    ], $jar);

    // The notice is JSON in the page's script
    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toContain('Allow IPs: ')
        ->and((string)$response->getBody())->toContain('10.0.0.*');
});

it('names the plugin in the nav and breadcrumbs', function() {
    GateServer::configure(['enabled' => false, 'pluginName' => 'Site Gate']);
    $html = (string)GateServer::get('/admin/knock-knock/settings', adminJar())->getBody();

    expect($html)->toContain('Site Gate');
});

/**
 * Stores settings in project config, then runs a callback and removes them again.
 */
function withStoredSettings(array $stored, callable $callback): void
{
    $projectConfig = Craft::$app->getProjectConfig();
    $projectConfig->set('plugins.knock-knock.settings', $stored);
    $projectConfig->saveModifiedConfigData();

    try {
        $callback();
    } finally {
        GateServer::syncProjectConfig();
        $projectConfig->remove('plugins.knock-knock.settings');
        $projectConfig->saveModifiedConfigData();
    }
}

function saveSettingsPage(string $page, array $settings): int
{
    $jar = adminJar();
    $html = (string)GateServer::get("/admin/knock-knock/settings/{$page}", $jar)->getBody();

    return GateServer::post("/admin/knock-knock/settings/{$page}", [
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'action' => 'knock-knock/settings/save-settings',
        'settings' => $settings,
    ], $jar)->getStatusCode();
}

describe('settings from the config file', function() {
    it('are read-only on every page', function(string $path) {
        GateServer::configure([
            'pluginName' => 'Knock Knock', 'enabled' => true, 'protectedUrls' => ['members/(.*)'], 'unprotectedUrls' => ['public'], 'cpProtectionMode' => 'off',
            'accessCodes' => ['reviewers' => 'code'], 'cookieDuration' => 99, 'shareAccessAcrossSites' => true, 'loginPath' => 'enter', 'forcedRedirect' => '/',
            'ipMode' => 'bypass', 'allowIps' => ['127.0.0.1'], 'denyIps' => ['198.51.100.1'], 'automationKey' => 'key', 'automationKeyIps' => ['127.0.0.1'],
            'checkInvalidLogins' => true, 'maxInvalidLogins' => 9, 'invalidLoginWindowDuration' => 300, 'lockoutDuration' => 900, 'activityRetention' => 'P1D', 'useRemoteIp' => true,
            'template' => '', 'loginHeading' => 'Heading', 'loginMessage' => 'Message', 'showLogo' => true, 'loginButtonColor' => '#112233', 'loginBackgroundColor' => '#445566', 'loginBackgroundPattern' => 'grid',
            'preventIndexing' => true, 'enableStaticCaching' => false, 'staticCacheCookieName' => 'cookie',
        ]);
        $response = GateServer::get($path, adminJar());
        $html = (string)$response->getBody();
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $editable = [];

        foreach ((new DOMXPath($document))->query('//*[starts-with(@name, "settings[") and not(@disabled)]') as $field) {
            $editable[] = $field->getAttribute('name');
        }

        // Fields with suggestions are drawn by a script, from JSON in the page that only mentions `disabled` when it's on
        preg_match_all('/"inputProps":(\{.*?\}),"limit"/s', $html, $suggestFields);

        foreach ($suggestFields[1] as $props) {
            if (str_contains($props, '"name":"settings[') && !str_contains($props, '"disabled":true')) {
                $editable[] = $props;
            }
        }

        expect($response->getStatusCode())->toBe(200)
            ->and($editable)->toBe([])
            // These pages have one of those fields, so finding none means the pattern above no longer fits
            ->and($suggestFields[1] !== [])->toBe((bool)preg_match('/(access|exceptions|appearance)$/', $path));
    })->with('settings pages');

    it('aren’t stored when their page is saved', function() {
        GateServer::configurePhp("<?php return ['enabled' => false, 'protectedUrls' => ['config'], 'denyIps' => null];");

        withStoredSettings(['enabled' => '1', 'protectedUrls' => 'members/(.*)', 'unprotectedUrls' => ''], function() {
            // A page that was open before the config file changed still submits every field
            $status = saveSettingsPage('protection', ['enabled' => '0', 'urlScope' => 'except', 'protectedUrls' => 'config', 'unprotectedUrls' => 'public/new', 'denyIps' => '']);
            GateServer::syncProjectConfig();
            $stored = Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings');

            expect($status)->toBe(302)
                ->and($stored['enabled'])->toBe('1')
                ->and($stored['protectedUrls'])->toBe('members/(.*)')
                ->and($stored['unprotectedUrls'])->toBe('public/new')
                ->and($stored)->not->toHaveKey('denyIps');
        });
    });

    it('don’t stop a page saving when the stored values would lock this address out', function(string $config, string $page, array $submitted, array $expected) {
        GateServer::configurePhp("<?php return {$config};");

        withStoredSettings(['cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => '203.0.113.5'], function() use ($page, $submitted, $expected) {
            $status = saveSettingsPage($page, $submitted);
            GateServer::syncProjectConfig();

            expect($status)->toBe(302)
                ->and(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings'))->toMatchArray($expected + ['cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => '203.0.113.5']);
        });
    })->with([
        'the mode in the config file' => ["['cpProtectionMode' => 'off']", 'protection', ['unprotectedUrls' => 'public/new'], ['unprotectedUrls' => 'public/new']],
        'the addresses in the config file' => ["['allowIps' => ['127.0.0.1', '::1']]", 'exceptions', ['ipMode' => 'only'], ['ipMode' => 'only']],
    ]);

    it('don’t let a page save stored values that would lock everyone out', function(string $config, array $stored, string $page, array $submitted) {
        GateServer::configurePhp("<?php return {$config};");

        withStoredSettings($stored, function() use ($stored, $page, $submitted) {
            $status = saveSettingsPage($page, $submitted);
            GateServer::syncProjectConfig();

            expect($status)->toBe(200)
                ->and(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings'))->toEqual($stored);
        });
    })->with([
        'emptying Allow IPs' => ["['cpProtectionMode' => 'off']", ['cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => '203.0.113.5'], 'exceptions', ['allowIps' => '']],
        'choosing the mode with Allow IPs saved as blank' => ["['allowIps' => ['127.0.0.1', '::1']]", ['enabled' => '1', 'allowIps' => ''], 'protection', ['cpProtectionMode' => 'allowedIpsOnly']],
    ]);

    it('explain a value of null', function() {
        GateServer::configurePhp("<?php return ['password' => null];");

        expect((string)GateServer::get('/admin/knock-knock/settings/access', adminJar())->getBody())->toContain('This is being overridden by the <code>password</code> setting in the <code>config/knock-knock.php</code> file.');
    });

    it('store nothing when they’re the whole page', function() {
        GateServer::configure(['pluginName' => 'From the file']);

        try {
            expect(saveSettingsPage('general', ['pluginName' => 'Submitted']))->toBe(302);
            GateServer::syncProjectConfig();
            expect(Craft::$app->getProjectConfig()->get('plugins.knock-knock.settings'))->toBeEmpty();
        } finally {
            Craft::$app->getProjectConfig()->remove('plugins.knock-knock.settings');
            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        }
    });

    it('still refuse a blank attempt limit when the config file turns limiting on', function() {
        GateServer::configurePhp("<?php return ['checkInvalidLogins' => true];");

        expect(saveSettingsPage('security', ['maxInvalidLogins' => '', 'invalidLoginWindowDuration' => '300']))->toBe(200);
    });
});

it('keeps an environment variable that isn’t yes or no here selected in the menu', function(string $setting, string $page, string $variable) {
    GateServer::configurePhp("<?php \$_SERVER['KK_TEST_TEXT'] = 'staging'; return [];");

    withStoredSettings([$setting => $variable], function() use ($setting, $page, $variable) {
        $html = (string)GateServer::get("/admin/knock-knock/settings/{$page}", adminJar())->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $selected = (new DOMXPath($document))->query("//select[@name='settings[{$setting}]']//option[@selected]");

        expect($selected->length)->toBe(1)
            ->and($selected->item(0)->getAttribute('value'))->toBe($variable);
    });
})->with([
    'Protect Site' => ['enabled', 'protection', '$KK_TEST_MISSING'],
    'Protect Site, set to text' => ['enabled', 'protection', '$KK_TEST_TEXT'],
    'Prevent Indexing' => ['preventIndexing', 'caching', '$KK_TEST_MISSING'],
    'Enable Static Caching' => ['enableStaticCaching', 'caching', '$KK_TEST_MISSING'],
]);

describe('what Status counts', function() {
    it('counts “Only allowed IPs” as protected without a password', function() {
        GateServer::configure(['enabled' => true, 'password' => '', 'ipMode' => 'only', 'allowIps' => ['203.0.113.5']]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->toContain('<pk-status-label status="green">Protected')
            ->and($html)->not->toContain('has no password or access code')
            ->and(GateServer::get('/members/secret')->getStatusCode())->toBe(404);
    });

    it('leaves out URL rules for another site', function() {
        GateServer::configure(['enabled' => true, 'protectedUrls' => ['https://other.test/about']]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect($html)->toContain('No URLs')
            ->and($html)->toContain('No protected URLs are for')
            ->and((string)GateServer::get('/members/secret')->getBody())->toBe('SECRET-MEMBERS-PAGE');

        GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['public/page', 'https://other.test/about']]);

        expect((string)GateServer::get('/admin/knock-knock', adminJar())->getBody())->toContain('except 1 URL')->not->toContain('No protected URLs are for');
    });

    it('warns when the only site’s own protection isn’t used', function(array $settings, string $own, bool $warns) {
        $handle = Craft::$app->getSites()->getPrimarySite()->handle;
        GateServer::configure($settings + ['siteSettings' => [$handle => ['enabled' => $own]]]);
        $html = (string)GateServer::get('/admin/knock-knock', adminJar())->getBody();

        expect(str_contains($html, 'using its own protection settings'))->toBe($warns);
    })->with([
        'not protected' => [[], '1', true],
        'protected on All Sites' => [['enabled' => true], '1', false],
        'turned off for the site' => [[], '0', false],
    ]);
});
