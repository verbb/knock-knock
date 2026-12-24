<?php

use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

/**
 * Submits the control panel's prompt shown in the given response, to the URL its form posts to.
 */
function answerCpPrompt(ResponseInterface $prompt, CookieJar $jar, string $password = 'correct-password'): ResponseInterface
{
    $html = (string)$prompt->getBody();
    preg_match('/<form[^>]*\saction="([^"]+)"/', $html, $matches);

    return GateServer::post(html_entity_decode($matches[1]), [
        'action' => 'knock-knock/default/answer',
        'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
        'password' => $password,
    ], $jar);
}

function cpPasswordMode(array $settings = [], array $general = []): void
{
    GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password'] + $settings, $general);
}

describe('Craft’s control panel login', function() {
    it('asks for the password before Craft’s login page, whichever URL reaches it', function(string $url) {
        cpPasswordMode();
        $response = GateServer::get($url);

        expect(isCpPrompt($response))->toBeTrue()
            ->and((string)$response->getBody())->not->toContain('Craft.LoginForm')
            ->and(isNoCache($response))->toBeTrue();
    })->with([
        'login path' => '/admin/login',
        'action URL' => '/admin/actions/users/login',
        'action param' => '/admin/dashboard?action=users/login',
    ]);

    it('accepts the password while the system is off, on the control panel only', function() {
        cpPasswordMode([], ['isSystemLive' => false]);
        $jar = new CookieJar();
        $answer = answerCpPrompt(GateServer::get('/admin/login', $jar), $jar);

        expect(GateServer::path($answer))->toBe('/admin/login')
            ->and((string)GateServer::get('/admin/login', $jar)->getBody())->toContain('Craft.LoginForm')
            ->and(GateServer::answer(new CookieJar())->getStatusCode())->toBe(503);
    });

    it('asks for the password before a set password link', function() {
        cpPasswordMode();
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail(GateFixtures::ADMIN_USERNAME);
        $url = Craft::$app->getUsers()->getPasswordResetUrl($user);
        $path = parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
        $jar = new CookieJar();

        $prompt = GateServer::get($path, $jar);
        $answer = answerCpPrompt($prompt, $jar);

        expect(isCpPrompt($prompt))->toBeTrue()
            ->and((string)$prompt->getBody())->not->toContain('newPassword')
            ->and($answer->getStatusCode())->toBe(302)
            ->and(GateServer::path($answer))->toBe($path)
            ->and((string)GateServer::get($path, $jar)->getBody())->toContain('newPassword');
    });

    it('asks for the password after a sign-in form posted without it', function() {
        cpPasswordMode();
        $jar = new CookieJar();

        $response = GateServer::post('/admin/login', [
            'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar),
            'loginName' => GateFixtures::ADMIN_USERNAME,
            'password' => 'wrong-password',
        ], $jar);

        expect(isCpPrompt($response))->toBeTrue();
    });

    it('answers JSON and Ajax requests for the login page with a 401', function(array $headers) {
        cpPasswordMode();
        $response = GateServer::get('/admin/login', null, $headers);

        expect($response->getStatusCode())->toBe(401)
            ->and(json_decode((string)$response->getBody(), true))->toBe(['error' => 'This site is password protected.']);
    })->with([
        'JSON' => [['Accept' => 'application/json']],
        'Ajax' => [['X-Requested-With' => 'XMLHttpRequest']],
    ]);

    it('leaves Craft’s action responses alone', function() {
        cpPasswordMode();
        $jar = new CookieJar();

        // Signing in through an action still works, as it does on the front end, but the control panel's pages
        // still ask for the password
        $signIn = GateServer::post('/admin/actions/users/login', [
            'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar),
            'loginName' => GateFixtures::ADMIN_USERNAME,
            'password' => GateFixtures::ADMIN_PASSWORD,
        ], $jar, ['Accept' => 'application/json']);

        $sessionInfo = GateServer::get('/admin/actions/users/session-info', $jar, ['Accept' => 'application/json']);

        expect($signIn->getStatusCode())->toBe(200)
            ->and(json_decode((string)$sessionInfo->getBody(), true)['isGuest'])->toBeFalse()
            ->and(isCpPrompt(GateServer::get('/admin/dashboard', $jar)))->toBeTrue()
            ->and(GateServer::path(GateServer::get('/admin/logout', $jar)))->toBe('/admin/login');
    });

    it('leaves control panel action URLs alone in headless mode', function() {
        cpPasswordMode([], ['headlessMode' => true]);
        $response = GateServer::get('/admin/actions/users/session-info', null, ['Accept' => 'application/json']);

        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode((string)$response->getBody(), true))->toHaveKey('isGuest');
    });
});

describe('the control panel’s prompt', function() {
    it('returns to the page the visitor asked for', function() {
        cpPasswordMode();
        $jar = new CookieJar();

        $answer = answerCpPrompt(GateServer::get('/admin/entries?source=news', $jar), $jar);

        expect(GateServer::path($answer))->toBe('/admin/entries?source=news')
            ->and(isChallenged(GateServer::get('/admin/entries', $jar)))->toBeFalse();
    });

    it('posts to the control panel rather than an action URL it’s shown at', function() {
        cpPasswordMode();
        $jar = new CookieJar();

        $answer = answerCpPrompt(GateServer::get('/admin/actions/users/login', $jar), $jar);

        expect($answer->getStatusCode())->toBe(302)
            ->and(GateServer::path($answer))->toBe('/admin/actions/users/login')
            ->and((string)GateServer::get('/admin/actions/users/login', $jar)->getBody())->toContain('Craft.LoginForm');
    });

    it('keeps its message after a wrong password', function() {
        cpPasswordMode();
        $jar = new CookieJar();

        $response = answerCpPrompt(GateServer::get('/admin/login', $jar), $jar, 'wrong-password');

        expect(isCpPrompt($response))->toBeTrue()
            ->and((string)$response->getBody())->toContain('That password isn’t right.');
    });

    it('keeps its message when Craft checks its requirements first', function() {
        cpPasswordMode();
        $jar = new CookieJar();
        $prompt = GateServer::get('/admin/login', $jar);

        // Craft runs its requirements check ahead of the first control panel action after its cache is cleared
        Craft::$app->getCache()->delete('basePath');
        $response = answerCpPrompt($prompt, $jar, 'wrong-password');

        expect(isCpPrompt($response))->toBeTrue()
            ->and((string)$response->getBody())->toContain('That password isn’t right.');
    });

    it('locks out an IP address after too many wrong passwords', function() {
        cpPasswordMode(['checkInvalidLogins' => true, 'maxInvalidLogins' => 2]);
        $jar = new CookieJar();
        $response = GateServer::get('/admin/login', $jar);

        foreach (range(1, 3) as $attempt) {
            $response = answerCpPrompt($response, $jar, 'wrong-password');
        }

        expect($response->getStatusCode())->toBe(429)
            ->and((string)$response->getBody())->toContain('Control panel locked');
    });

    it('ignores the forced redirect, which is for the site', function() {
        cpPasswordMode(['forcedRedirect' => '/public/page']);
        $jar = new CookieJar();

        expect(GateServer::path(answerCpPrompt(GateServer::get('/admin/entries', $jar), $jar)))->toBe('/admin/entries');
    });

    it('returns to the page the visitor asked for with static caching', function() {
        cpPasswordMode(['enableStaticCaching' => true]);
        $jar = new CookieJar();
        $prompt = GateServer::get('/admin/entries', $jar);

        expect(isCpPrompt($prompt))->toBeTrue()
            ->and(isNoCache($prompt))->toBeTrue()
            ->and(GateServer::path(answerCpPrompt($prompt, $jar)))->toBe('/admin/entries');
    });

    it('sends the site’s prompt to images and other files', function() {
        cpPasswordMode();

        expect(GateServer::path(GateServer::get('/admin/entries', null, ['Sec-Fetch-Dest' => 'image'])))->toBe('/knock-knock/who-is-there');
    });

    it('unlocks a control panel on its own host', function(?string $cpTrigger) {
        $port = parse_url(GateServer::baseUrl(), PHP_URL_PORT);
        $cpHost = "http://localhost:{$port}";
        $page = $cpTrigger ? '/admin/entries' : '/entries';
        cpPasswordMode([], ['baseCpUrl' => $cpHost, 'cpTrigger' => $cpTrigger]);
        $jar = new CookieJar();

        $answer = answerCpPrompt(GateServer::get($cpHost . $page, $jar), $jar);

        // The access cookie belongs to the control panel's host, so the site still asks for the password
        expect($answer->getHeaderLine('Location'))->toBe($cpHost . $page)
            ->and(isChallenged(GateServer::get($cpHost . $page, $jar)))->toBeFalse()
            ->and(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue();
    })->with([
        'with a trigger' => 'admin',
        'at its root' => null,
    ]);
});

describe('pages an action renders', function() {
    it('challenges a protected page that a failed sign-in renders again', function(array $headers, int $status) {
        $jar = new CookieJar();

        // Craft shows the page the form was on again, with its errors, when a sign-in fails
        $response = GateServer::post('/members/secret', [
            'action' => 'users/login',
            'CRAFT_CSRF_TOKEN' => GateServer::sessionCsrf($jar),
            'loginName' => GateFixtures::USERNAME,
            'password' => 'wrong-password',
        ], $jar, $headers);

        expect($response->getStatusCode())->toBe($status)
            ->and((string)$response->getBody())->not->toContain('SECRET-MEMBERS-PAGE');

        if ($status === 401) {
            expect(json_decode((string)$response->getBody(), true))->toBe(['error' => 'This site is password protected.']);
        } else {
            expect(isChallenged($response))->toBeTrue();
        }
    })->with([
        'from a browser' => [[], 302],
        'from Ajax' => [['X-Requested-With' => 'XMLHttpRequest'], 401],
    ]);
});
