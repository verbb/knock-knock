<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateServer;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\models\Settings;

/**
 * Saves settings the way the control panel does, then removes the config file so only stored settings apply.
 */
function storeSettings(array $settings): void
{
    // Saving merges onto the current settings, so start from the defaults to keep tests independent
    Craft::$app->getPlugins()->savePluginSettings(KnockKnock::$plugin, $settings + (new Settings())->toArray());

    // Craft writes project config changes at the end of a request, which a console test never reaches
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    GateServer::configurePhp(null);
}

afterEach(function() {
    Craft::$app->getPlugins()->savePluginSettings(KnockKnock::$plugin, (new Settings())->toArray());
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
});

describe('stored settings from earlier versions', function() {
    it('applies settings saved in the control panel', function() {
        storeSettings(['enabled' => '1', 'password' => 'stored-password']);
        $jar = new CookieJar();

        expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue()
            ->and(GateServer::answer($jar, 'stored-password')->getStatusCode())->toBe(302)
            ->and(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
    });

    it('reads URL and IP lists in their older stored shapes', function() {
        storeSettings([
            'enabled' => '1',
            'password' => 'stored-password',
            'unprotectedUrls' => "public/page\nanother/page",
            'allowIps' => ["203.0.113.5\n203.0.113.6"],
        ]);

        expect((string)GateServer::get('/public/page')->getBody())->toBe('PUBLIC-PAGE')
            ->and(isChallenged(GateServer::get('/members/secret')))->toBeTrue();
    });

    it('treats an off value saved by the control panel as disabled', function() {
        storeSettings(['enabled' => '', 'password' => 'stored-password']);

        expect(GateServer::get('/members/secret')->getStatusCode())->toBe(200);
    });
});

describe('access cookies from earlier versions', function() {
    it('accepts a default-mode cookie in the documented format', function() {
        storeSettings(['enabled' => '1', 'password' => 'stored-password', 'cookieDuration' => 3600]);
        $issuedAt = time() - 60;
        $payload = implode("\0", ['knock-knock.site-access', 'v1', siteUid(), (string)$issuedAt, '3600', 'stored-password']);
        $token = implode('.', ['v1', $issuedAt, 3600, hash_hmac('sha256', $payload, Craft::$app->getConfig()->getGeneral()->securityKey)]);
        $jar = new CookieJar(false, [signedCookie('siteAccessToken-' . hash('sha256', siteUid()), $token)]);

        expect((string)GateServer::get('/members/secret', $jar)->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });

    it('accepts a static-mode cookie in the documented format', function() {
        storeSettings(['enabled' => '1', 'password' => 'stored-password', 'enableStaticCaching' => '1']);
        $payload = implode("\0", ['knock-knock.static-site-access', 's1', siteUid(), 'stored-password']);
        $token = 's1.' . hash_hmac('sha256', $payload, Craft::$app->getConfig()->getGeneral()->securityKey);
        $jar = new CookieJar(false, [signedCookie('knockKnockAccess', $token)]);

        expect((string)GateServer::get('/members/secret', $jar)->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });
});
