<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateServer;
use verbb\knockknock\models\Settings;

const CODES = [
    'clientA' => ['label' => 'Client A', 'code' => 'client-a-code'],
    'clientB' => ['label' => 'Client B', 'code' => 'client-b-code'],
];

function withCodes(array $codes = CODES, array $settings = []): void
{
    GateServer::configure(['enabled' => true, 'accessCodes' => $codes] + $settings);
}

function accessCookieValue(CookieJar $jar): string
{
    foreach ($jar->toArray() as $cookie) {
        if (str_starts_with($cookie['Name'], 'siteAccessToken-') || $cookie['Name'] === 'knockKnockAccess') {
            return rawurldecode($cookie['Value']);
        }
    }

    return '';
}

describe('named access codes', function() {
    it('lets visitors in with any code, alongside the password', function() {
        withCodes();

        foreach (['client-a-code', 'client-b-code', 'correct-password'] as $code) {
            $jar = new CookieJar();
            GateServer::unlock($jar, '/members/secret', $code);

            expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200, $code);
        }
    });

    it('works without a password', function() {
        withCodes(CODES, ['password' => '']);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'client-a-code');

        expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200)
            ->and((string)GateServer::answer(new CookieJar(), '')->getBody())->toContain('That password isn’t right.');
    });

    it('refuses every attempt when there is no password and no code', function() {
        withCodes([], ['password' => '']);

        expect(GateServer::answer(new CookieJar(), 'anything')->getStatusCode())->toBe(503);
    });

    it('ties remembered access to the code that was used', function() {
        withCodes();
        $a = new CookieJar();
        $b = new CookieJar();
        $password = new CookieJar();
        GateServer::unlock($a, '/', 'client-a-code');
        GateServer::unlock($b, '/', 'client-b-code');
        GateServer::unlock($password, '/', 'correct-password');

        expect(accessCookieValue($a))->toContain('"v2.clientA.')
            ->and(accessCookieValue($password))->toContain('"v1.');

        withCodes(['clientB' => CODES['clientB']]);

        expect(isChallenged(GateServer::get('/members/secret', $a)))->toBeTrue()
            ->and(GateServer::get('/members/secret', $b)->getStatusCode())->toBe(200)
            ->and(GateServer::get('/members/secret', $password)->getStatusCode())->toBe(200);
    });

    it('signs out a code’s visitors when its value changes', function() {
        withCodes();
        $a = new CookieJar();
        GateServer::unlock($a, '/', 'client-a-code');

        withCodes(['clientA' => ['label' => 'Client A', 'code' => 'rotated-code']] + CODES);

        expect(isChallenged(GateServer::get('/members/secret', $a)))->toBeTrue();
    });

    it('keeps password visitors signed in when codes are added', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);
        withCodes();

        expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
    });

    it('accepts codes saved from the control panel table', function() {
        withCodes(['new1' => ['label' => 'Agency', 'handle' => 'agency', 'code' => 'agency-code']]);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/', 'agency-code');

        expect(accessCookieValue($jar))->toContain('"v2.agency.');
    });

    it('accepts the short handle => code form', function() {
        withCodes(['reviewers' => 'reviewer-code']);
        $jar = new CookieJar();
        GateServer::unlock($jar, '/', 'reviewer-code');

        expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
    });

    it('records a wrong code as a failed attempt', function() {
        withCodes(CODES, ['checkInvalidLogins' => true]);
        GateServer::answer(new CookieJar(), 'client-c-code');

        expect(Tests\Support\GateFixtures::loginCount())->toBe(1);
    });
});

describe('with static caching', function() {
    it('gives each code its own shared token', function() {
        withCodes(CODES, ['enableStaticCaching' => true]);
        $tokens = [];

        foreach (['client-a-code', 'client-a-code', 'client-b-code'] as $i => $code) {
            $jar = new CookieJar();
            staticUnlock($jar, '/members/secret', $code);
            $tokens[$i] = accessCookieValue($jar);

            expect(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
        }

        expect($tokens[0])->toBe($tokens[1])
            ->and($tokens[0])->not->toBe($tokens[2])
            ->and($tokens[0])->toContain('"s2.clientA.');
    });

    it('stops accepting a removed code', function() {
        withCodes(CODES, ['enableStaticCaching' => true]);
        $jar = new CookieJar();
        staticUnlock($jar, '/members/secret', 'client-a-code');
        withCodes(['clientB' => CODES['clientB']], ['enableStaticCaching' => true]);

        expect((string)GateServer::get('/members/secret', $jar)->getBody())->toContain('name="redirect"');
    });
});

describe('access code settings', function() {
    it('leaves out codes whose environment variable is unset', function() {
        putenv('KK_TEST_CODE=from-env');

        try {
            $codes = (new Settings(['accessCodes' => ['a' => '$KK_TEST_CODE', 'b' => '$KK_TEST_MISSING_CODE']]))->getAccessCodes();

            expect(array_map(fn($code) => [$code->handle, $code->code], $codes))->toBe([['a', 'from-env']]);
        } finally {
            putenv('KK_TEST_CODE');
        }
    });

    it('reads a code that’s a number as text', function() {
        $settings = new Settings(['accessCodes' => ['a' => 2468, 'b' => ['label' => 'B', 'code' => 1357], 'c' => ['code' => 0], 'd' => 1.5]]);

        expect(array_map(fn($code) => [$code->handle, $code->code], $settings->getAccessCodes()))->toBe([['a', '2468'], ['b', '1357'], ['c', '0']])
            ->and($settings->validate(['accessCodes']))->toBeTrue();
    });

    it('labels codes with their handle when no label is given', function() {
        expect((new Settings(['accessCodes' => ['reviewers' => 'x']]))->getAccessCodes()[0]->label)->toBe('reviewers');
    });

    it('lists the password first, then the codes', function() {
        $credentials = (new Settings(['password' => 'p', 'accessCodes' => CODES]))->getCredentials();

        expect(array_map(fn($code) => $code->handle, $credentials))->toBe([null, 'clientA', 'clientB']);
    });

    dataset('invalid codes', [
        'a missing handle' => [['new1' => ['label' => 'A', 'handle' => '', 'code' => 'x']]],
        'a handle with a dot' => [['new1' => ['label' => 'A', 'handle' => 'a.b', 'code' => 'x']]],
        'a handle starting with a number' => [['1a' => 'x']],
        'duplicate handles' => [['new1' => ['handle' => 'agency', 'code' => 'x'], 'new2' => ['handle' => 'Agency', 'code' => 'y']]],
        'a missing code' => [['agency' => ['label' => 'Agency', 'code' => '']]],
    ]);

    it('rejects invalid codes', function(array $codes) {
        expect((new Settings(['accessCodes' => $codes]))->validate(['accessCodes']))->toBeFalse();
    })->with('invalid codes');

    it('accepts valid codes', function() {
        expect((new Settings(['accessCodes' => CODES + ['new1' => ['label' => 'Agency', 'handle' => 'agency_team-2', 'code' => '$AGENCY']]]))->validate(['accessCodes']))->toBeTrue();
    });
});
