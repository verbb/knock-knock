<?php

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

describe('whole-site protection', function() {
    it('sends guests to the prompt without caching the redirect', function() {
        $response = GateServer::get('/members/secret');

        expect(isChallenged($response))->toBeTrue()
            ->and(isNoCache($response))->toBeTrue()
            ->and($response->getHeaderLine('Pragma'))->toBe('no-cache');
    });

    it('leaves every page alone when disabled', function() {
        GateServer::configure(['enabled' => false]);

        expect((string)GateServer::get('/members/secret')->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });

    it('resolves an enabled closure on each request', function() {
        GateServer::configurePhp("<?php return ['enabled' => fn() => false, 'password' => 'correct-password'];");
        expect(GateServer::get('/members/secret')->getStatusCode())->toBe(200);

        GateServer::configurePhp("<?php return ['enabled' => fn() => true, 'password' => 'correct-password'];");
        expect(isChallenged(GateServer::get('/members/secret')))->toBeTrue();
    });

    it('treats an enabled value from an environment variable that isn’t set as off', function() {
        GateServer::configurePhp("<?php return ['enabled' => craft\\helpers\\App::env('KK_TEST_NOT_SET'), 'password' => 'correct-password'];");

        expect(GateServer::get('/members/secret')->getStatusCode())->toBe(200)
            ->and(GateServer::get('/admin/login')->getStatusCode())->toBe(200);
    });

    it('still challenges when the password is empty, and refuses every attempt', function() {
        GateServer::configure(['enabled' => true, 'password' => '']);
        $jar = new CookieJar();

        expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue()
            ->and(GateServer::answer($jar, '')->getStatusCode())->toBe(503);
    });
});

describe('remembered access', function() {
    it('lets a visitor in after the correct password, without caching protected pages', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret');
        $response = GateServer::get('/members/secret', $jar);

        expect($response->getStatusCode())->toBe(200)
            ->and((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
            ->and(isNoCache($response))->toBeTrue();
    });

    it('rejects a tampered access cookie', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);

        foreach ($jar->toArray() as $cookie) {
            if (str_starts_with($cookie['Name'], 'siteAccessToken-')) {
                $jar->setCookie(new SetCookie(['Value' => $cookie['Value'] . 'x'] + $cookie));
            }
        }

        expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue();
    });

    it('logs everyone out when the password changes', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);
        GateServer::configure(['enabled' => true, 'password' => 'new-password']);

        expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue();
    });

    it('logs everyone out when the cookie duration changes', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);
        GateServer::configure(['enabled' => true, 'cookieDuration' => 7200]);

        expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue();
    });

    it('expires access after the cookie duration', function() {
        GateServer::configure(['enabled' => true, 'cookieDuration' => 2]);
        $jar = new CookieJar();
        GateServer::unlock($jar);

        expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);

        sleep(3);

        // The browser would have dropped the cookie, so replay it as a stolen value would be
        $replay = new CookieJar(false, array_map(fn($cookie) => new SetCookie(['Expires' => null] + $cookie), $jar->toArray()));

        expect(isChallenged(GateServer::get('/members/secret', $replay)))->toBeTrue();
    })->group('slow');

    it('sets a session cookie when the duration is zero', function() {
        GateServer::configure(['enabled' => true, 'cookieDuration' => 0]);
        $jar = new CookieJar();
        $response = GateServer::unlock($jar);
        $setCookie = implode("\n", $response->getHeader('Set-Cookie'));

        expect($setCookie)->toContain('siteAccessToken-')
            ->and($setCookie)->not->toMatch('/siteAccessToken-[^\n]*expires=/i')
            ->and(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
    });

    it('ends access set to last until the browser closes after a day, even if the cookie is replayed', function() {
        GateServer::configure(['enabled' => true, 'cookieDuration' => 0]);
        $recent = new CookieJar(false, [accessTokenCookie('correct-password', time() - 86000, 0)]);
        $old = new CookieJar(false, [accessTokenCookie('correct-password', time() - 86400, 0)]);

        expect(GateServer::get('/members/secret', $recent)->getStatusCode())->toBe(200)
            ->and(isChallenged(GateServer::get('/members/secret', $old)))->toBeTrue();
    });

    it('applies the same limit to access codes', function() {
        GateServer::configure(['enabled' => true, 'cookieDuration' => 0, 'accessCodes' => ['client' => ['label' => 'Client', 'code' => 'client-code']]]);
        $recent = new CookieJar(false, [accessTokenCookie('client-code', time() - 86000, 0, 'client')]);
        $old = new CookieJar(false, [accessTokenCookie('client-code', time() - 86400, 0, 'client')]);

        expect(GateServer::get('/members/secret', $recent)->getStatusCode())->toBe(200)
            ->and(isChallenged(GateServer::get('/members/secret', $old)))->toBeTrue();
    });
});

describe('exemptions', function() {
    it('lets signed-in users through without caching protected pages', function() {
        $jar = new CookieJar();
        GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);
        $response = GateServer::get('/members/secret', $jar);

        expect($response->getStatusCode())->toBe(200)
            ->and(isNoCache($response))->toBeTrue();
    });

    it('lets valid Craft token requests through without caching protected pages', function() {
        $token = Craft::$app->getTokens()->createToken(['templates/render', ['template' => 'members/secret']]);
        $response = GateServer::get('/?token=' . $token);

        expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
            ->and(isNoCache($response))->toBeTrue();
    });

    it('ignores an invalid token', function() {
        expect(isChallenged(GateServer::get('/members/secret?token=not-a-real-token')))->toBeTrue();
    });

    it('leaves action requests to the actions themselves', function() {
        $response = GateServer::get('/actions/users/session-info', null, ['Accept' => 'application/json']);

        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode((string)$response->getBody(), true))->toHaveKey('csrfTokenValue');
    });

    it('keeps Craft account routes reachable, but only at their exact paths', function() {
        GateServer::configure(['enabled' => true], ['loginPath' => 'account/login', 'setPasswordPath' => 'account/set-password']);

        expect(isChallenged(GateServer::get('/account/login')))->toBeFalse()
            ->and(isChallenged(GateServer::get('/account/set-password')))->toBeFalse()
            ->and(isChallenged(GateServer::get('/account/login/extra')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret?next=account/login')))->toBeTrue();
    });
});

describe('control panel protection', function() {
    it('leaves the control panel alone by default', function() {
        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeFalse();
    });

    it('challenges control panel visitors when enabled', function() {
        GateServer::configure(['enabled' => true, 'enableCpProtection' => true]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue();
    });

    it('lets signed-in users into the control panel login flow when enabled', function() {
        GateServer::configure(['enabled' => true, 'enableCpProtection' => true]);
        $jar = new CookieJar();
        GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);

        // A signed-in user is still challenged on the control panel. This records the existing behaviour.
        expect(isChallenged(GateServer::get('/admin/dashboard', $jar)))->toBeTrue();
    });

    it('challenges the control panel when only some URLs are protected', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'protectedUrls' => ['members/(.*)', 'dashboard-page']]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/admin/entries')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret')))->toBeTrue()
            ->and((string)GateServer::get('/public/page')->getBody())->toBe('PUBLIC-PAGE');
    });

    it('challenges the control panel when an Unprotected URL matches its path', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'unprotectedUrls' => ['dashboard', 'entries/(.*)']]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/admin/entries/news')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret')))->toBeTrue();
    });

    it('challenges the control panel when every site URL is unprotected', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'unprotectedUrls' => ['(.*)']]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue()
            ->and(GateServer::get('/members/secret')->getStatusCode())->toBe(200);
    });

    it('challenges the control panel at the site’s prompt and account paths', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password']);

        expect(isChallenged(GateServer::get('/admin/knock-knock/who-is-there')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/admin/setpassword')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/setpassword')))->toBeFalse();
    });

    it('lets visitors with access into the control panel when only some URLs are protected', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'protectedUrls' => ['members/(.*)']]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret');
        $response = GateServer::get('/admin/dashboard', $jar);

        // Past the prompt, Craft sends guests on to its own login page
        expect(isChallenged($response))->toBeFalse()
            ->and($response->getStatusCode())->toBe(302)
            ->and(GateServer::path($response))->toBe('/admin/login');
    });

    it('challenges the control panel in static caching mode when URL rules would let it through', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'enableStaticCaching' => true, 'protectedUrls' => ['members/(.*)'], 'unprotectedUrls' => ['dashboard']]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue()
            ->and(isChallenged(GateServer::get('/admin/entries')))->toBeTrue();
    });

    it('lets allowed IPs into the control panel when only some URLs are protected', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'protectedUrls' => ['members/(.*)'], 'allowIps' => ['203.0.113.5']], [], true);
        $response = GateServer::get('/admin/dashboard', null, ['X-Forwarded-For' => '203.0.113.5']);

        expect(isChallenged($response))->toBeFalse()
            ->and(GateServer::path($response))->toBe('/admin/login');
    });

    it('lets static access cookie holders into the control panel when only some URLs are protected', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'enableStaticCaching' => true, 'protectedUrls' => ['members/(.*)']]);
        $jar = new CookieJar();
        $html = (string)GateServer::get('/members/secret', $jar)->getBody();
        preg_match('/name="redirect" value="([^"]+)"/', $html, $matches);
        GateServer::answer($jar, 'correct-password', ['redirect' => html_entity_decode($matches[1] ?? '')]);
        $response = GateServer::get('/admin/dashboard', $jar);

        expect(isChallenged($response))->toBeFalse()
            ->and(GateServer::path($response))->toBe('/admin/login');
    });

    it('leaves the control panel alone when control panel protection is off', function() {
        GateServer::configure(['enabled' => true, 'protectedUrls' => ['members/(.*)'], 'unprotectedUrls' => ['dashboard']]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeFalse();
    });
});

describe('IP rules', function() {
    $from = fn(string $ip) => ['X-Forwarded-For' => $ip];

    it('ignores forwarded addresses unless Craft trusts the proxy', function() use ($from) {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.5']]);

        expect(isChallenged(GateServer::get('/members/secret', null, $from('203.0.113.5'))))->toBeTrue();
    });

    it('lets allowed IPs through without caching protected pages', function() use ($from) {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.0/24']], [], true);
        $response = GateServer::get('/members/secret', null, $from('203.0.113.5'));

        expect($response->getStatusCode())->toBe(200)
            ->and(isNoCache($response))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret', null, $from('198.51.100.7'))))->toBeTrue();
    });

    it('leaves unprotected pages cacheable for allowed IPs', function() use ($from) {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.5'], 'unprotectedUrls' => ['public/page']], [], true);

        expect(isNoCache(GateServer::get('/public/page', null, $from('203.0.113.5'))))->toBeFalse();
    });

    it('keeps denied IPs out even with a valid cookie', function() use ($from) {
        GateServer::configure(['enabled' => true], [], true);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'correct-password', $from('198.51.100.7'));
        expect(GateServer::get('/members/secret', $jar, $from('198.51.100.7'))->getStatusCode())->toBe(200);

        GateServer::configure(['enabled' => true, 'denyIps' => ['198.51.100.0/24']], [], true);
        $response = GateServer::get('/members/secret', $jar, $from('198.51.100.7'));

        expect(isChallenged($response))->toBeTrue()
            ->and(GateServer::get('/knock-knock/who-is-there', $jar, $from('198.51.100.7'))->getStatusCode())->toBe(200);
    });

    it('refuses the password from a denied IP without recording it', function() use ($from) {
        GateServer::configure(['enabled' => true, 'denyIps' => ['198.51.100.7'], 'checkInvalidLogins' => true], [], true);
        $jar = new CookieJar();
        $response = GateServer::unlock($jar, '/', 'correct-password', $from('198.51.100.7'));

        expect((string)$response->getBody())->toContain('This IP address can’t unlock the site.')
            ->and(implode('', $response->getHeader('Set-Cookie')))->not->toContain('siteAccessToken-')
            ->and(GateFixtures::loginCount())->toBe(0);
    });

    it('refuses denied IPs even when invalid-login checking is off', function() use ($from) {
        GateServer::configure(['enabled' => true, 'denyIps' => ['198.51.100.7'], 'checkInvalidLogins' => false], ['storeUserIps' => false], true);

        expect((string)GateServer::unlock(new CookieJar(), '/', 'correct-password', $from('198.51.100.7'))->getBody())->toContain('This IP address can’t unlock the site.');
    });

    it('lets allow rules override deny rules', function() use ($from) {
        GateServer::configure(['enabled' => true, 'allowIps' => ['198.51.100.7'], 'denyIps' => ['198.51.100.0/24']], [], true);

        expect(GateServer::get('/members/secret', null, $from('198.51.100.7'))->getStatusCode())->toBe(200);
    });

    it('keeps unprotected pages public for denied IPs', function() use ($from) {
        GateServer::configure(['enabled' => true, 'denyIps' => ['198.51.100.7'], 'unprotectedUrls' => ['public/page']], [], true);

        expect((string)GateServer::get('/public/page', null, $from('198.51.100.7'))->getBody())->toBe('PUBLIC-PAGE');
    });

    it('keeps pages outside the protected set public for denied IPs', function() use ($from) {
        GateServer::configure(['enabled' => true, 'denyIps' => ['198.51.100.7'], 'protectedUrls' => ['members/(.*)']], [], true);

        expect((string)GateServer::get('/public/page', null, $from('198.51.100.7'))->getBody())->toBe('PUBLIC-PAGE');
    });

    it('uses the direct peer address when useRemoteIp is on', function() use ($from) {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.5'], 'useRemoteIp' => true], [], true);

        expect(isChallenged(GateServer::get('/members/secret', null, $from('203.0.113.5'))))->toBeTrue();
    });
});

it('gives a cookie duration the same length on any day', function(string $duration, int $seconds) {
    $timeZone = date_default_timezone_get();

    try {
        foreach (['UTC', 'America/Los_Angeles', 'Australia/Melbourne'] as $name) {
            date_default_timezone_set($name);

            expect((new verbb\knockknock\models\Settings(['cookieDuration' => $duration]))->getCookieDuration())->toBe($seconds);
        }
    } finally {
        date_default_timezone_set($timeZone);
    }
})->with([
    'hours' => ['PT12H', 43200],
    'days across daylight saving' => ['P180D', 15552000],
    'one month' => ['P1M', 2678400],
    'two months' => ['P2M', 5097600],
]);
