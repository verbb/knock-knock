<?php

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

beforeEach(function() {
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true]);
});

function staticUnlock(CookieJar $jar, string $path = '/members/secret', string $password = 'correct-password', array $headers = []): Psr\Http\Message\ResponseInterface
{
    $html = (string)GateServer::get($path, $jar, $headers)->getBody();
    preg_match('/name="redirect" value="([^"]+)"/', $html, $matches);

    return GateServer::answer($jar, $password, ['redirect' => html_entity_decode($matches[1] ?? '')], $headers);
}

function staticCookie(CookieJar $jar, string $name = 'knockKnockAccess'): ?string
{
    return $jar->getCookieByName($name)?->getValue();
}

it('shows a cacheable prompt at the protected URL itself', function() {
    $response = GateServer::get('/members/secret');
    $html = (string)$response->getBody();

    expect($response->getStatusCode())->toBe(200)
        ->and($html)->toContain('name="redirect"')
        ->and($html)->toContain('craft-csrf-input')
        ->and($response->getHeader('Set-Cookie'))->toBe([])
        ->and(isNoCache($response))->toBeFalse()
        ->and($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('keeps the prompt uncached when the request carries the access cookie', function() {
    $jar = new CookieJar(false, [new SetCookie(['Name' => 'knockKnockAccess', 'Value' => 'not-valid', 'Domain' => '127.0.0.1'])]);
    $response = GateServer::get('/members/secret', $jar);

    expect($response->getStatusCode())->toBe(200)
        ->and(isNoCache($response))->toBeTrue();
});

it('returns visitors to the signed URL they started from, with a shared access cookie', function() {
    $first = new CookieJar();
    $second = new CookieJar();
    $response = staticUnlock($first, '/members/secret?page=2');
    staticUnlock($second);

    expect(GateServer::path($response))->toBe('/members/secret?page=2')
        ->and(rawurldecode((string)staticCookie($first)))->toContain('"s1.')
        ->and(staticCookie($first))->toBe(staticCookie($second))
        ->and(staticCookie($first, 'siteAccessToken-' . hash('sha256', Craft::$app->getSites()->getPrimarySite()->uid)))->toBeNull();
});

it('keeps braces in the return URL encoded', function() {
    // Guzzle encodes braces itself, so request the page without it
    $html = file_get_contents(GateServer::baseUrl() . '/members/secret?filter={page}');
    preg_match('/name="redirect" value="([^"]+)"/', $html, $matches);
    $redirect = html_entity_decode($matches[1] ?? '');

    expect($redirect)->toContain('/members/secret?filter=%7Bpage%7D')
        ->and($redirect)->not->toContain('{')
        ->and(GateServer::path(GateServer::answer(new CookieJar(), 'correct-password', ['redirect' => $redirect])))->toBe('/members/secret?filter=%7Bpage%7D');
});

it('rejects an unsigned return URL without setting a cookie', function() {
    $jar = new CookieJar();
    $response = GateServer::answer($jar, 'correct-password', ['redirect' => '/members/secret']);

    expect($response->getStatusCode())->toBe(400)
        ->and(staticCookie($jar))->toBeNull();
});

it('serves protected pages to cookie holders without no-cache headers', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    $response = GateServer::get('/members/secret', $jar);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeFalse();
});

it('sends no-cache headers to cookie holders at a non-canonical path', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    $response = GateServer::get('/?p=x/../members/secret', $jar);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeTrue();
});

it('sends no-cache headers to cookie holders at URL variants a path-scoped cache rule would miss', function() {
    $jar = new CookieJar();
    staticUnlock($jar);

    foreach (['/?p=members/secret', '/public/page?p=members/secret', '//members/secret', '/members//secret', '/members%2Fsecret', '/%6Dembers/secret'] as $url) {
        $response = GateServer::get(GateServer::baseUrl() . $url, $jar);

        expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE', $url)
            ->and(isNoCache($response))->toBeTrue($url);
    }
});

it('sends no-cache headers when a rewrite header replaces the requested URL', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    $response = GateServer::get('/public/page', $jar, ['X-Rewrite-Url' => '/members/secret']);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeTrue();
});

it('keeps protected pages cacheable when a web server rewrite adds the path parameter', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    $response = GateServer::get('/members/secret?p=members/secret', $jar);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeFalse();
});

it('keeps paginated protected pages cacheable for cookie holders', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    $response = GateServer::get('/members/secret/p2', $jar);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeFalse();
});

it('only caches protected URLs that match a rule with the same letter case', function() {
    // MySQL matches an entry's URI in any letter case, where a template path depends on the server's file system
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'protectedUrls' => ['members/(.*)', 'some-channel/(.*)']]);
    $jar = new CookieJar();
    staticUnlock($jar);
    $exact = GateServer::get('/some-channel/news', $jar);
    $variant = GateServer::get('/SOME-CHANNEL/news', $jar);

    expect((string)$exact->getBody())->toContain('ENTRY-PAGE')
        ->and((string)$variant->getBody())->toBe((string)$exact->getBody())
        ->and(isNoCache($exact))->toBeFalse()
        ->and(isNoCache($variant))->toBeTrue();
});

it('caches the query string form on sites without pretty URLs', function() {
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true], ['omitScriptNameInUrls' => false]);
    $jar = new CookieJar();
    staticUnlock($jar);

    expect(isNoCache(GateServer::get('/index.php?p=members/secret', $jar)))->toBeFalse()
        ->and(isNoCache(GateServer::get('/?p=members/secret', $jar)))->toBeTrue();
});

it('uses a configured cookie name', function() {
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'staticCacheCookieName' => 'previewAccess']);
    $jar = new CookieJar();
    staticUnlock($jar);

    expect(staticCookie($jar, 'previewAccess'))->not->toBeNull()
        ->and(staticCookie($jar))->toBeNull()
        ->and(GateServer::get('/members/secret', $jar)->getStatusCode())->toBe(200);
});

it('does not accept the default-mode cookie', function() {
    GateServer::configure(['enabled' => true]);
    $jar = new CookieJar();
    GateServer::unlock($jar);
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true]);

    expect((string)GateServer::get('/members/secret', $jar)->getBody())->toContain('name="redirect"');
});

it('stops accepting the cookie after the password changes', function() {
    $jar = new CookieJar();
    staticUnlock($jar);
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'password' => 'new-password']);

    expect((string)GateServer::get('/members/secret', $jar)->getBody())->toContain('name="redirect"');
});

it('uses the redirect flow for requests that are not GET requests', function() {
    $response = GateServer::post('/members/secret', ['field' => 'value']);

    expect(isChallenged($response) || $response->getStatusCode() === 400)->toBeTrue()
        ->and((string)$response->getBody())->not->toContain('SECRET-MEMBERS-PAGE');
});

it('keeps unprotected pages public and cacheable', function() {
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'unprotectedUrls' => ['public/page']]);
    $response = GateServer::get('/public/page');

    expect((string)$response->getBody())->toBe('PUBLIC-PAGE')
        ->and(isNoCache($response))->toBeFalse();
});

describe('exemptions', function() {
    it('sends no-cache headers to signed-in users on protected pages', function() {
        $jar = new CookieJar();
        GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);
        $response = GateServer::get('/members/secret', $jar);

        expect($response->getStatusCode())->toBe(200)
            ->and(isNoCache($response))->toBeTrue();
    });

    it('sends no-cache headers to token requests', function() {
        $token = Craft::$app->getTokens()->createToken(['templates/render', ['template' => 'members/secret']]);

        expect(isNoCache(GateServer::get('/?token=' . $token)))->toBeTrue();
    });

    it('sends no-cache headers to allowed IPs on protected pages', function() {
        GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'allowIps' => ['203.0.113.5']], [], true);
        $response = GateServer::get('/members/secret', null, ['X-Forwarded-For' => '203.0.113.5']);

        expect($response->getStatusCode())->toBe(200)
            ->and(isNoCache($response))->toBeTrue();
    });

    it('shows denied IPs an uncached prompt, even with a valid cookie', function() {
        GateServer::configure(['enabled' => true, 'enableStaticCaching' => true], [], true);
        $jar = new CookieJar();
        staticUnlock($jar, '/members/secret', 'correct-password', ['X-Forwarded-For' => '198.51.100.7']);

        GateServer::configure(['enabled' => true, 'enableStaticCaching' => true, 'denyIps' => ['198.51.100.7']], [], true);
        $response = GateServer::get('/members/secret', $jar, ['X-Forwarded-For' => '198.51.100.7']);

        expect((string)$response->getBody())->toContain('name="redirect"')
            ->and(isNoCache($response))->toBeTrue();
    });
});
