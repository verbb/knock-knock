<?php

use craft\db\Query;
use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

function accessCookieSet(Psr\Http\Message\ResponseInterface $response, string $name = 'siteAccessToken-'): bool
{
    return str_contains(implode("\n", $response->getHeader('Set-Cookie')), $name);
}

describe('a correct password', function() {
    it('sets the access cookie and returns the visitor to the page they asked for', function() {
        $jar = new CookieJar();
        $response = GateServer::unlock($jar, '/members/secret');

        expect($response->getStatusCode())->toBe(302)
            ->and(GateServer::path($response))->toBe('/members/secret')
            ->and(accessCookieSet($response))->toBeTrue()
            ->and(isNoCache($response))->toBeTrue();
    });

    it('falls back to the site when there is no return URL', function() {
        $response = GateServer::answer(new CookieJar());

        expect(GateServer::path($response))->toBe('/');
    });

    it('forgets the return URL once used', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret');

        expect(GateServer::path(GateServer::answer($jar)))->toBe('/');
    });

    it('keeps the return URL query string', function() {
        $jar = new CookieJar();

        expect(GateServer::path(GateServer::unlock($jar, '/members/secret?page=2')))->toBe('/members/secret?page=2');
    });

    it('ignores images and scripts requested while the prompt is open', function() {
        $jar = new CookieJar();
        GateServer::get('/members/secret', $jar);

        // A browser's automatic favicon request, and a missing script, both reach Craft on many servers
        GateServer::get('/favicon.ico', $jar, ['Sec-Fetch-Dest' => 'image', 'Accept' => 'image/avif,image/webp,*/*;q=0.8']);
        GateServer::get('/assets/site.js', $jar, ['Accept' => '*/*']);
        GateServer::get('/members/data', $jar, ['Accept' => 'application/xml']);

        expect(GateServer::path(GateServer::answer($jar)))->toBe('/members/secret');
    });

    it('remembers pages opened in a frame', function() {
        $jar = new CookieJar();
        GateServer::get('/members/secret', $jar, ['Sec-Fetch-Dest' => 'iframe']);

        expect(GateServer::path(GateServer::answer($jar)))->toBe('/members/secret');
    });

    it('uses a forced redirect over the return URL', function() {
        GateServer::configure(['enabled' => true, 'forcedRedirect' => '/public/page']);

        expect(GateServer::path(GateServer::unlock(new CookieJar(), '/members/secret')))->toBe('/public/page');
    });

    it('is not recorded as a failed attempt', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true]);
        GateServer::unlock(new CookieJar());

        expect(GateFixtures::loginCount())->toBe(0);
    });

    it('reads the password only from the request body', function() {
        $jar = new CookieJar();
        $response = GateServer::post('/knock-knock/who-is-there?password=correct-password', [
            'action' => 'knock-knock/default/answer',
            'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar),
            'password' => 'wrong',
        ], $jar);

        expect((string)$response->getBody())->toContain('That password isn’t right.')
            ->and(accessCookieSet($response))->toBeFalse();
    });
});

describe('a wrong password', function() {
    it('shows the prompt again with an error and no cookie', function() {
        $response = GateServer::answer(new CookieJar(), 'wrong');

        expect($response->getStatusCode())->toBe(200)
            ->and((string)$response->getBody())->toContain('That password isn’t right.')
            ->and(accessCookieSet($response))->toBeFalse()
            ->and(isNoCache($response))->toBeTrue();
    });

    it('keeps the return URL for the next attempt', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar, '/members/secret', 'wrong');

        expect(GateServer::path(GateServer::answer($jar)))->toBe('/members/secret');
    });

    it('records only the IP address when invalid-login checking is on', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true]);
        GateServer::answer(new CookieJar(), 'wrong-secret-value');
        $row = (new Query())->from('{{%knockknock_logins}}')->one();

        expect(GateFixtures::loginCount())->toBe(1)
            ->and($row['ipAddress'])->toBe('127.0.0.1')
            ->and(json_encode($row))->not->toContain('wrong-secret-value')
            ->and(Craft::$app->getDb()->columnExists('{{%knockknock_logins}}', 'password'))->toBeFalse();
    });

    it('treats a missing or non-string password as wrong', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true]);
        $jar = new CookieJar();

        foreach ([[], ['password' => ['correct-password']]] as $body) {
            $response = GateServer::post('/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar)] + $body, $jar);

            expect((string)$response->getBody())->toContain('That password isn’t right.');
        }

        expect(GateFixtures::loginCount())->toBe(2);
    });

    it('is not recorded when invalid-login checking is off', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => false]);
        GateServer::answer(new CookieJar(), 'wrong');

        expect(GateFixtures::loginCount())->toBe(0);
    });

    it('is not recorded when Craft does not store user IPs', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true], ['storeUserIps' => false]);
        GateServer::answer(new CookieJar(), 'wrong');

        expect(GateFixtures::loginCount())->toBe(0);
    });

    it('is not recorded for an allowed IP', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true, 'allowIps' => ['203.0.113.5']], [], true);
        GateServer::answer(new CookieJar(), 'wrong', [], ['X-Forwarded-For' => '203.0.113.5']);

        expect(GateFixtures::loginCount())->toBe(0);
    });
});

describe('lockouts', function() {
    beforeEach(function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true, 'maxInvalidLogins' => 2]);
    });

    it('locks an IP out after too many wrong passwords, even for the right one', function() {
        $jar = new CookieJar();
        GateServer::answer($jar, 'wrong');
        GateServer::answer($jar, 'wrong');
        $response = GateServer::answer($jar);

        expect((string)$response->getBody())->toContain('Too many attempts. Try again in')
            ->and(accessCookieSet($response))->toBeFalse()
            ->and(GateFixtures::loginCount())->toBe(2);
    });

    it('counts attempts per IP', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true, 'maxInvalidLogins' => 2], [], true);
        GateServer::answer(new CookieJar(), 'wrong', [], ['X-Forwarded-For' => '198.51.100.1']);
        GateServer::answer(new CookieJar(), 'wrong', [], ['X-Forwarded-For' => '198.51.100.1']);

        expect(accessCookieSet(GateServer::answer(new CookieJar(), 'correct-password', [], ['X-Forwarded-For' => '198.51.100.2'])))->toBeTrue();
    });

    it('only counts attempts inside the window', function() {
        Craft::$app->getDb()->createCommand()->batchInsert('{{%knockknock_logins}}', ['ipAddress', 'dateCreated', 'dateUpdated', 'uid'], [
            ['127.0.0.1', '2000-01-01 00:00:00', '2000-01-01 00:00:00', craft\helpers\StringHelper::UUID()],
            ['127.0.0.1', '2000-01-01 00:00:00', '2000-01-01 00:00:00', craft\helpers\StringHelper::UUID()],
        ])->execute();

        expect(accessCookieSet(GateServer::answer(new CookieJar())))->toBeTrue();
    });

    it('falls back to a one hour window when the window setting is invalid', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true, 'maxInvalidLogins' => 2, 'invalidLoginWindowDuration' => 'not a duration']);
        $jar = new CookieJar();
        GateServer::answer($jar, 'wrong');
        GateServer::answer($jar, 'wrong');

        expect((string)GateServer::answer($jar)->getBody())->toContain('Too many attempts. Try again in');
    });
});

describe('the answer action', function() {
    it('rejects GET requests without reading credentials', function() {
        GateServer::configure(['enabled' => true, 'checkInvalidLogins' => true]);
        $response = GateServer::get('/actions/knock-knock/default/answer?password=wrong');

        expect($response->getStatusCode())->toBe(405)
            ->and(accessCookieSet($response))->toBeFalse()
            ->and(GateFixtures::loginCount())->toBe(0);
    });

    it('requires a CSRF token', function() {
        $response = GateServer::post('/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'password' => 'correct-password']);

        expect($response->getStatusCode())->toBe(400)
            ->and(accessCookieSet($response))->toBeFalse();
    });

    it('returns a 404 when protection is disabled', function() {
        GateServer::configure(['enabled' => false]);

        expect(GateServer::answer(new CookieJar())->getStatusCode())->toBe(404);
    });
});
