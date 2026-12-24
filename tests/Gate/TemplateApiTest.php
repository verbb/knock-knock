<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

const STATE_TEMPLATE = "{{ craft.knockKnock.isProtected ? 'protected' : 'public' }}|{{ craft.knockKnock.hasAccess ? 'access' : 'no-access' }}|{{ craft.knockKnock.loginUrl }}|{{ craft.knockKnock.getLogoutUrl('/public/state') }}";

function pageState(string $path, ?CookieJar $jar = null, array $headers = []): array
{
    return explode('|', (string)GateServer::get($path, $jar, $headers)->getBody());
}

function relativeUrl(string $url): string
{
    $parts = parse_url(html_entity_decode($url));

    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

beforeEach(function() {
    GateServer::writeTemplate('public/state.twig', STATE_TEMPLATE);
    GateServer::writeTemplate('members/state.twig', STATE_TEMPLATE);
    GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['public/state']]);
});

it('reports a public page and a guest without access', function() {
    [$protection, $access] = pageState('/public/state');

    expect($protection)->toBe('public')
        ->and($access)->toBe('no-access');
});

it('reports access once the visitor has entered the password', function() {
    $jar = new CookieJar();
    GateServer::unlock($jar);

    expect(pageState('/public/state', $jar)[1])->toBe('access')
        ->and(array_slice(pageState('/members/state', $jar), 0, 2))->toBe(['protected', 'access']);
});

it('counts exemptions as access', function() {
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);

    expect(pageState('/public/state', $jar)[1])->toBe('access');

    GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['public/state'], 'allowIps' => ['203.0.113.5']], [], true);

    expect(pageState('/public/state', null, ['X-Forwarded-For' => '203.0.113.5'])[1])->toBe('access');
});

it('counts the automation key as access', function() {
    GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['public/state'], 'automationKey' => 'automation-secret']);

    expect(pageState('/public/state', null, ['X-Knock-Knock-Key' => 'automation-secret'])[1])->toBe('access')
        ->and(pageState('/public/state', null, ['X-Knock-Knock-Key' => 'wrong-secret'])[1])->toBe('no-access');
});

it('reports everything as accessible when protection is off', function() {
    GateServer::configure(['enabled' => false]);

    expect(array_slice(pageState('/members/state'), 0, 2))->toBe(['public', 'access']);
});

it('links to the prompt, returning the visitor to the page they were on', function() {
    $jar = new CookieJar();
    $loginUrl = relativeUrl(pageState('/public/state', $jar)[2]);

    expect($loginUrl)->toStartWith('/knock-knock/who-is-there?return=');

    GateServer::get($loginUrl, $jar);

    expect(GateServer::path(GateServer::answer($jar)))->toBe('/public/state');
});

it('keeps the prompt’s return URL on this site', function() {
    $jar = new CookieJar();
    GateServer::get('/knock-knock/who-is-there?return=' . rawurlencode('https://evil.test/'), $jar);

    expect(GateServer::path(GateServer::answer($jar)))->toBe('/');
});

it('accepts absolute URLs on this site in both links', function(string $argument, string $return) {
    // Each case has its own template, as Twig keeps a compiled template that's rewritten within the same second
    $path = 'public/links-' . md5($argument);
    GateServer::writeTemplate("{$path}.twig", "{{ craft.knockKnock.getLoginUrl({$argument}) | raw }}|{{ craft.knockKnock.getLogoutUrl({$argument}) | raw }}");
    GateServer::configure(['enabled' => true, 'unprotectedUrls' => [$path]]);

    foreach (pageState("/{$path}") as $link) {
        parse_str((string)parse_url($link, PHP_URL_QUERY), $params);

        expect($params['return'])->toBe($return);
    }
})->with([
    'url()' => ["url('members/secret')", '/members/secret'],
    'siteUrl() with a query' => ["siteUrl('members/secret', { page: 2 })", '/members/secret?page=2'],
    'another host' => ["'https://other.test/members/secret'", '/'],
    'another host after the site’s' => ["siteUrl() | trim('/', 'right') ~ '.other.test/members/secret'", '/'],
    'a double slash after the host' => ["siteUrl() ~ '/other.test/members/secret'", '/'],
]);

it('signs the visitor out of Knock Knock only, and returns them', function() {
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);
    GateServer::unlock($jar);

    $logoutUrl = relativeUrl(pageState('/public/state', $jar)[3]);
    $response = GateServer::get($logoutUrl, $jar);

    expect(GateServer::path($response))->toBe('/public/state')
        ->and(isNoCache($response))->toBeTrue()
        ->and(implode("\n", $response->getHeader('Set-Cookie')))->toMatch('/siteAccessToken-[^;]*=;|siteAccessToken-[^;]*=deleted/i')
        ->and(pageState('/public/state', $jar)[1])->toBe('access');
});

it('ends access for a visitor who isn’t signed in to Craft', function() {
    $jar = new CookieJar();
    GateServer::unlock($jar);
    GateServer::get('/actions/knock-knock/default/logout', $jar);

    expect(isChallenged(GateServer::get('/members/secret', $jar)))->toBeTrue();
});

it('keeps the logout return URL on this site', function() {
    expect(GateServer::path(GateServer::get('/actions/knock-knock/default/logout?return=' . rawurlencode('//evil.test/path'))))->toBe('/');
});

it('ends static caching access too', function() {
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true]);
    $jar = new CookieJar();
    staticUnlock($jar);
    GateServer::get('/actions/knock-knock/default/logout', $jar);

    expect((string)GateServer::get('/members/secret', $jar)->getBody())->toContain('name="redirect"');
});
