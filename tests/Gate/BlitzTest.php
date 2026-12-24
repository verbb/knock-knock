<?php

use craft\helpers\FileHelper;
use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

/**
 * Blitz saves pages whatever their cache headers say, and can serve its stored copies without PHP, so it must never
 * store a protected page, whoever is shown it.
 */
function blitzCacheFolder(): string
{
    return CRAFT_WEB_ROOT . '/cache/blitz';
}

function blitzHasCached(string $uri): bool
{
    if (!is_dir(blitzCacheFolder())) {
        return false;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(blitzCacheFolder(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with(str_replace('\\', '/', $file->getPathname()), '/' . $uri . '/index.html')) {
            return true;
        }
    }

    return false;
}

/**
 * Configures the gate server with Blitz turned on. The test runtime's seed installs it, and the gate server
 * otherwise disables it.
 */
function configureWithBlitz(array $settings): void
{
    GateServer::configure($settings + ['enabled' => true, 'unprotectedUrls' => ['public/page']], ['disabledPlugins' => []]);
}

beforeEach(function() {
    // Cache every page, and send a public cache header by default, as a site using a CDN would
    file_put_contents(CRAFT_CONFIG_PATH . '/blitz.php', "<?php\nreturn " . var_export([
        'cachingEnabled' => true,
        'includedUriPatterns' => [['siteId' => '', 'uriPattern' => '.*']],
        'defaultCacheControlHeader' => 'public, max-age=600',
    ], true) . ";\n");

    FileHelper::removeDirectory(blitzCacheFolder());
    configureWithBlitz([]);
});

afterEach(function() {
    copy(dirname(__DIR__) . '/_craft/config/blitz.php', CRAFT_CONFIG_PATH . '/blitz.php');
    FileHelper::removeDirectory(blitzCacheFolder());
    GateServer::configure(['enabled' => true]);
});

it('still lets Blitz cache unprotected pages', function() {
    $response = GateServer::get('/public/page');

    expect((string)$response->getBody())->toContain('PUBLIC-PAGE')
        ->and(blitzHasCached('public/page'))->toBeTrue();
});

it('keeps protected pages out of Blitz for signed-in users, with no-cache headers', function() {
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::USERNAME, GateFixtures::USER_PASSWORD);
    $response = GateServer::get('/members/secret', $jar);

    expect((string)$response->getBody())->toContain('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeTrue()
        ->and(blitzHasCached('members/secret'))->toBeFalse();
});

it('keeps protected pages out of Blitz for password holders', function() {
    $jar = new CookieJar();
    GateServer::unlock($jar, '/members/secret');
    $response = GateServer::get('/members/secret', $jar);

    expect((string)$response->getBody())->toContain('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeTrue()
        ->and(blitzHasCached('members/secret'))->toBeFalse();
});

it('keeps protected pages out of Blitz when its cache generator fetches them', function() {
    $tokens = Craft::$app->getTokens();
    GateServer::get('/public/page?token=' . $tokens->createToken('blitz/generator/generate'));
    GateServer::get('/members/secret?token=' . $tokens->createToken('blitz/generator/generate'));

    expect(blitzHasCached('public/page'))->toBeTrue()
        ->and(blitzHasCached('members/secret'))->toBeFalse();
});

it('keeps the login page out of Blitz, so each visitor can submit its form', function() {
    foreach ([1, 2] as $visitor) {
        $jar = new CookieJar();
        $html = (string)GateServer::get('/knock-knock/who-is-there', $jar)->getBody();
        $response = GateServer::post('/knock-knock/who-is-there', [
            'action' => 'knock-knock/default/answer',
            'CRAFT_CSRF_TOKEN' => GateServer::csrf($html),
            'password' => 'correct-password',
        ], $jar);

        expect($response->getStatusCode())->toBe(302);
    }

    expect(blitzHasCached('knock-knock/who-is-there'))->toBeFalse();
});

it('keeps the login page out of Blitz for signed-in users when only some URLs are protected', function() {
    configureWithBlitz(['protectedUrls' => ['members/(.*)']]);
    $jar = new CookieJar();
    GateServer::signIn($jar, GateFixtures::ADMIN_USERNAME, GateFixtures::ADMIN_PASSWORD);

    expect(GateServer::get('/knock-knock/who-is-there', $jar)->getStatusCode())->toBe(200)
        ->and(blitzHasCached('knock-knock/who-is-there'))->toBeFalse();
});

it('keeps protected pages out of Blitz with static caching, for the prompt and for cookie holders', function() {
    configureWithBlitz(['enableStaticCaching' => true]);
    $prompt = GateServer::get('/members/secret');
    $jar = new CookieJar();
    staticUnlockForBlitz($jar);
    $page = GateServer::get('/members/secret', $jar);

    expect((string)$prompt->getBody())->toContain('name="redirect"')
        ->and((string)$page->getBody())->toContain('SECRET-MEMBERS-PAGE')
        ->and(blitzHasCached('members/secret'))->toBeFalse();
});

function staticUnlockForBlitz(CookieJar $jar): void
{
    $html = (string)GateServer::get('/members/secret', $jar)->getBody();
    preg_match('/name="redirect" value="([^"]+)"/', $html, $matches);
    GateServer::answer($jar, 'correct-password', ['redirect' => html_entity_decode($matches[1] ?? '')]);
}
