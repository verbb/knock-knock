<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;
use verbb\knockknock\models\Settings;

const OFFICE = ['X-Forwarded-For' => '203.0.113.5'];
const ELSEWHERE = ['X-Forwarded-For' => '198.51.100.7'];

function isPlainNotFound(Psr\Http\Message\ResponseInterface $response): bool
{
    return $response->getStatusCode() === 404 && (string)$response->getBody() === 'Not Found';
}

describe('an allowed-IPs-only control panel', function() {
    beforeEach(function() {
        GateServer::configure(['enabled' => false, 'cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => ['203.0.113.0/24']], [], true);
    });

    it('returns a plain 404 to every other IP', function() {
        expect(isPlainNotFound(GateServer::get('/admin/login', null, ELSEWHERE)))->toBeTrue()
            ->and(isPlainNotFound(GateServer::get('/admin/dashboard', null, ELSEWHERE)))->toBeTrue()
            ->and(isPlainNotFound(GateServer::get('/admin/actions/users/session-info', null, ELSEWHERE + ['Accept' => 'application/json'])))->toBeTrue();
    });

    it('lets allowed IPs reach Craft’s own login', function() {
        $response = GateServer::get('/admin/login', null, OFFICE);

        expect($response->getStatusCode())->toBe(200)
            ->and((string)$response->getBody())->not->toBe('Not Found');
    });

    it('hides the control panel from signed-in users at other IPs', function() {
        $jar = new CookieJar();
        GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);

        expect(isPlainNotFound(GateServer::get('/admin/dashboard', $jar, ELSEWHERE)))->toBeTrue();
    });

    it('leaves the site open when site protection is off', function() {
        expect((string)GateServer::get('/members/secret', null, ELSEWHERE)->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });

    it('still protects the site when site protection is on', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => ['203.0.113.0/24']], [], true);

        expect(isChallenged(GateServer::get('/members/secret', null, ELSEWHERE)))->toBeTrue()
            ->and(isPlainNotFound(GateServer::get('/admin/dashboard', null, ELSEWHERE)))->toBeTrue();
    });
});

describe('control panel modes', function() {
    it('keeps enableCpProtection working as the password prompt', function() {
        GateServer::configure(['enabled' => true, 'enableCpProtection' => true]);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue();
    });

    it('lets an explicit mode override enableCpProtection', function() {
        GateServer::configure(['enabled' => true, 'enableCpProtection' => true, 'cpProtectionMode' => 'off']);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeFalse();
    });

    it('supports the password prompt as an explicit mode', function() {
        GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password']);

        expect(isChallenged(GateServer::get('/admin/dashboard')))->toBeTrue();
    });
});

describe('site IP modes', function() {
    it('lets only allowed IPs in, with a 404 for others', function() {
        GateServer::configure(['enabled' => true, 'ipMode' => 'only', 'allowIps' => ['203.0.113.5']], [], true);

        expect((string)GateServer::get('/members/secret', null, OFFICE)->getBody())->toBe('SECRET-MEMBERS-PAGE')
            ->and(isPlainNotFound(GateServer::get('/members/secret', null, ELSEWHERE)))->toBeTrue()
            ->and(GateServer::get('/knock-knock/who-is-there', null, ELSEWHERE)->getStatusCode())->toBe(404);
    });

    it('keeps unprotected pages public for every IP', function() {
        GateServer::configure(['enabled' => true, 'ipMode' => 'only', 'allowIps' => ['203.0.113.5'], 'unprotectedUrls' => ['public/page']], [], true);

        expect((string)GateServer::get('/public/page', null, ELSEWHERE)->getBody())->toBe('PUBLIC-PAGE');
    });

    it('asks allowed IPs for the password too, with a 404 for others', function() {
        GateServer::configure(['enabled' => true, 'ipMode' => 'password', 'allowIps' => ['203.0.113.5']], [], true);
        $jar = new CookieJar();

        expect(isChallenged(GateServer::get('/members/secret', $jar, OFFICE)))->toBeTrue()
            ->and(GateServer::answer($jar, 'correct-password', [], OFFICE)->getStatusCode())->toBe(302)
            ->and(GateServer::get('/members/secret', $jar, OFFICE)->getStatusCode())->toBe(200)
            ->and(isPlainNotFound(GateServer::get('/members/secret', null, ELSEWHERE)))->toBeTrue();
    });

    it('refuses the password from other IPs, even when it’s right', function() {
        GateServer::configure(['enabled' => true, 'ipMode' => 'password', 'allowIps' => ['203.0.113.5']], [], true);
        $response = GateServer::answer(new CookieJar(), 'correct-password', [], ELSEWHERE);

        expect($response->getStatusCode())->toBe(404)
            ->and(implode('', $response->getHeader('Set-Cookie')))->not->toContain('siteAccessToken-');
    });

    it('ignores a valid cookie from an IP that is no longer allowed', function() {
        GateServer::configure(['enabled' => true, 'ipMode' => 'password', 'allowIps' => ['203.0.113.5', '198.51.100.7']], [], true);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'correct-password', ELSEWHERE);

        GateServer::configure(['enabled' => true, 'ipMode' => 'password', 'allowIps' => ['203.0.113.5']], [], true);

        expect(isPlainNotFound(GateServer::get('/members/secret', $jar, ELSEWHERE)))->toBeTrue();
    });

    it('keeps the default of allowed IPs skipping the password', function() {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.5']], [], true);

        expect(GateServer::get('/members/secret', null, OFFICE)->getStatusCode())->toBe(200)
            ->and(isChallenged(GateServer::get('/members/secret', null, ELSEWHERE)))->toBeTrue();
    });
});

describe('mode settings', function() {
    it('derives the control panel mode from enableCpProtection', function() {
        expect((new Settings())->getCpProtectionMode())->toBe('off')
            ->and((new Settings(['enableCpProtection' => true]))->getCpProtectionMode())->toBe('password')
            ->and((new Settings(['enableCpProtection' => true, 'cpProtectionMode' => 'allowedIpsOnly']))->getCpProtectionMode())->toBe('allowedIpsOnly');
    });

    it('treats an unknown IP mode as the default', function() {
        expect((new Settings(['ipMode' => 'nonsense']))->getIpMode())->toBe('bypass')
            ->and((new Settings(['ipMode' => 'nonsense']))->validate(['ipMode']))->toBeFalse();
    });

    it('refuses an allowed-IPs-only control panel without any allowed IPs', function() {
        expect((new Settings(['cpProtectionMode' => 'allowedIpsOnly']))->validate(['cpProtectionMode']))->toBeFalse()
            ->and((new Settings(['cpProtectionMode' => 'allowedIpsOnly', 'allowIps' => ['203.0.113.5']]))->validate(['cpProtectionMode']))->toBeTrue();
    });
});
