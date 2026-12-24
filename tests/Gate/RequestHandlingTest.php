<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;
use craft\helpers\App;
use craft\helpers\FileHelper;

describe('indexing', function() {
    it('keeps protected pages out of search results for visitors with access', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);

        expect(GateServer::get('/members/secret', $jar)->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');
    });

    it('does the same for exemptions and static caching', function() {
        $jar = new CookieJar();
        GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);

        expect(GateServer::get('/members/secret', $jar)->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');

        GateServer::configure(['enabled' => true, 'enableStaticCaching' => true]);
        $static = new CookieJar();
        staticUnlock($static);
        $response = GateServer::get('/members/secret', $static);

        expect($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow')
            ->and(isNoCache($response))->toBeFalse();
    });

    it('leaves unprotected pages and disabled sites alone', function() {
        GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['public/page']]);

        expect(GateServer::get('/public/page')->getHeaderLine('X-Robots-Tag'))->toBe('');

        GateServer::configure(['enabled' => false]);

        expect(GateServer::get('/members/secret')->getHeaderLine('X-Robots-Tag'))->toBe('');
    });

    it('can be turned off for protected pages', function() {
        GateServer::configure(['enabled' => true, 'preventIndexing' => false]);
        $jar = new CookieJar();
        GateServer::unlock($jar);

        expect(GateServer::get('/members/secret', $jar)->getHeaderLine('X-Robots-Tag'))->toBe('')
            ->and(GateServer::get('/knock-knock/who-is-there')->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');
    });
});

describe('non-HTML requests', function() {
    it('answers API clients with a JSON 401 instead of a redirect', function() {
        $response = GateServer::get('/members/secret', null, ['Accept' => 'application/json']);

        expect($response->getStatusCode())->toBe(401)
            ->and(json_decode((string)$response->getBody(), true))->toBe(['error' => 'This site is password protected.'])
            ->and(isNoCache($response))->toBeTrue()
            ->and($response->getHeaderLine('Location'))->toBe('');
    });

    it('answers Ajax requests the same way', function() {
        expect(GateServer::get('/members/secret', null, ['X-Requested-With' => 'XMLHttpRequest'])->getStatusCode())->toBe(401);
    });

    it('answers a plain fetch() the same way, but not a script that asks for a page', function() {
        $fetch = ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors'];

        expect(GateServer::get('/members/secret', null, $fetch + ['Accept' => '*/*'])->getStatusCode())->toBe(401)
            // Node
            ->and(GateServer::get('/members/secret', null, ['Sec-Fetch-Mode' => 'cors', 'Accept' => '*/*'])->getStatusCode())->toBe(401)
            ->and(isChallenged(GateServer::get('/members/secret', null, $fetch + ['Accept' => 'text/html, application/xhtml+xml'])))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret', null, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'no-cors', 'Accept' => '*/*'])))->toBeTrue()
            ->and(isChallenged(GateServer::get('/members/secret', null, ['Accept' => '*/*'])))->toBeTrue();
    });

    it('answers a request with a JSON or GraphQL body the same way', function(array $options) {
        $response = GateServer::client()->request('POST', '/members/secret', array_merge_recursive(['headers' => ['Accept' => '*/*']], $options));

        expect($response->getStatusCode())->toBe(401);
    })->with([
        'JSON' => [['json' => ['query' => '{ ping }']]],
        'GraphQL' => [['headers' => ['Content-Type' => 'application/graphql'], 'body' => '{ ping }']],
    ]);

    it('serves API clients that have access', function() {
        $jar = new CookieJar();
        GateServer::unlock($jar);

        expect((string)GateServer::get('/members/secret', $jar, ['Accept' => 'application/json'])->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });

    it('answers CORS preflight requests without reaching the page', function() {
        $response = GateServer::client()->request('OPTIONS', '/members/secret', ['headers' => ['Origin' => 'https://app.example.test', 'Access-Control-Request-Method' => 'POST']]);

        expect($response->getStatusCode())->toBe(204)
            ->and((string)$response->getBody())->toBe('');
    });
});

it('lets Craft publish the login page’s files when they’re missing', function() {
    GateServer::configure(['enabled' => true]);
    preg_match('#(/cpresources/[^/"]+)/[^"?]+\.css#', (string)GateServer::get('/knock-knock/who-is-there')->getBody(), $matches);

    expect(is_file(CRAFT_WEB_ROOT . $matches[0]))->toBeTrue();

    // Craft publishes a whole folder at a time, and only when the folder is missing
    FileHelper::removeDirectory(CRAFT_WEB_ROOT . $matches[1]);

    $response = GateServer::get($matches[0]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('Content-Type'))->toStartWith('text/css')
        ->and(isChallenged(GateServer::get('/cpresources')))->toBeTrue();
})->skip(!method_exists(App::class, 'resourcePathByUri'), 'Needs Craft 5.9.15');

it('keeps the site’s error page behind the gate for resources that don’t exist, and for folders', function() {
    // Craft only uses the site's error templates with Dev Mode off
    GateServer::configure(['enabled' => true], ['devMode' => false]);
    preg_match('#(/cpresources/[^/"]+)/[^"?]+\.css#', (string)GateServer::get('/knock-knock/who-is-there')->getBody(), $matches);
    GateServer::writeTemplate('error.twig', 'SITE-ERROR-PAGE');

    try {
        $responses = [GateServer::get('/cpresources/nothing/here.css'), GateServer::get($matches[1])];
    } finally {
        unlink(CRAFT_BASE_PATH . '/templates/error.twig');
    }

    foreach ($responses as $response) {
        expect(isChallenged($response))->toBeTrue()
            ->and((string)$response->getBody())->not->toContain('SITE-ERROR-PAGE');
    }
});

describe('the automation key', function() {
    $key = ['X-Knock-Knock-Key' => 'automation-secret'];

    it('lets tools through without a cookie, uncached and unindexed', function() use ($key) {
        GateServer::configure(['enabled' => true, 'automationKey' => 'automation-secret']);
        $response = GateServer::get('/members/secret', null, $key);

        expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
            ->and(isNoCache($response))->toBeTrue()
            ->and($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');
    });

    it('rejects a wrong key, or any key when none is set', function() {
        GateServer::configure(['enabled' => true, 'automationKey' => 'automation-secret']);

        expect(isChallenged(GateServer::get('/members/secret', null, ['X-Knock-Knock-Key' => 'automation-secre'])))->toBeTrue();

        GateServer::configure(['enabled' => true]);

        expect(isChallenged(GateServer::get('/members/secret', null, ['X-Knock-Knock-Key' => ''])))->toBeTrue();
    });

    it('can be limited to IP ranges', function() use ($key) {
        GateServer::configure(['enabled' => true, 'automationKey' => 'automation-secret', 'automationKeyIps' => ['192.0.2.0/24']], [], true);

        expect(GateServer::get('/members/secret', null, $key + ['X-Forwarded-For' => '192.0.2.10'])->getStatusCode())->toBe(200)
            ->and(isChallenged(GateServer::get('/members/secret', null, $key + ['X-Forwarded-For' => '198.51.100.7'])))->toBeTrue();
    });

    it('comes before IP rules', function() use ($key) {
        GateServer::configure(['enabled' => true, 'automationKey' => 'automation-secret', 'ipMode' => 'only', 'allowIps' => ['203.0.113.5']], [], true);

        expect(GateServer::get('/members/secret', null, $key + ['X-Forwarded-For' => '198.51.100.7'])->getStatusCode())->toBe(200);
    });

    it('is never accepted at the prompt', function() {
        GateServer::configure(['enabled' => true, 'automationKey' => 'automation-secret']);

        expect((string)GateServer::answer(new CookieJar(), 'automation-secret')->getBody())->toContain('That password isn’t right.');
    });
});
