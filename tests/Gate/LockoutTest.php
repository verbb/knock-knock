<?php

use craft\db\Query;
use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateServer;
use verbb\knockknock\KnockKnock;

function failAttempts(int $count, array $headers = []): void
{
    for ($i = 0; $i < $count; $i++) {
        GateServer::answer(new CookieJar(), 'wrong', [], $headers);
    }
}

it('locks an IP out after five wrong passwords on a new install', function() {
    failAttempts(5);
    $response = GateServer::answer(new CookieJar());

    expect($response->getStatusCode())->toBe(429)
        ->and((int)$response->getHeaderLine('Retry-After'))->toBeGreaterThan(800)->toBeLessThanOrEqual(900)
        ->and((string)$response->getBody())->toContain('Too many attempts. Try again in');
});

it('shows the lockout on the attempt that starts it, and whenever the login page is opened', function() {
    failAttempts(4);

    expect(GateServer::get('/knock-knock/who-is-there')->getStatusCode())->toBe(200);

    $responses = [GateServer::answer(new CookieJar(), 'wrong'), GateServer::get('/knock-knock/who-is-there')];

    foreach ($responses as $response) {
        expect($response->getStatusCode())->toBe(429)
            ->and((int)$response->getHeaderLine('Retry-After'))->toBeGreaterThan(800)->toBeLessThanOrEqual(900)
            ->and((string)$response->getBody())->toContain('Too many attempts. Try again in');
    }
});

it('leaves the shared login page alone with static caching', function() {
    failAttempts(5);
    GateServer::configure(['enabled' => true, 'enableStaticCaching' => true]);
    $response = GateServer::get('/members/secret');

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->not->toContain('Too many attempts');
});

it('lets the IP back in once unblocked', function() {
    failAttempts(5);
    KnockKnock::$plugin->getLogins()->unblock('127.0.0.1');

    expect(GateServer::answer(new CookieJar())->getStatusCode())->toBe(302);
});

it('counts an IPv6 visitor’s attempts across their /64', function() {
    GateServer::configure(['enabled' => true], [], true);

    for ($i = 1; $i <= 5; $i++) {
        GateServer::answer(new CookieJar(), 'wrong', [], ['X-Forwarded-For' => "2001:db8:aa:bb::{$i}"]);
    }

    expect(GateServer::answer(new CookieJar(), 'correct-password', [], ['X-Forwarded-For' => '2001:db8:aa:bb::99'])->getStatusCode())->toBe(429)
        ->and(GateServer::answer(new CookieJar(), 'correct-password', [], ['X-Forwarded-For' => '2001:db8:aa:cc::1'])->getStatusCode())->toBe(302);
});

it('records the site and the page the visitor was trying to reach', function() {
    $jar = new CookieJar();
    GateServer::unlock($jar, '/members/secret', 'wrong');
    $row = (new Query())->from('{{%knockknock_logins}}')->one();

    expect($row['path'])->toBe('/members/secret')
        ->and((int)$row['siteId'])->toBe(Craft::$app->getSites()->getPrimarySite()->id)
        ->and($row['network'])->toBe('127.0.0.1');
});

it('records the page the visitor asked for when a redirect is set', function(bool $staticCaching) {
    GateServer::configure(['enabled' => true, 'forcedRedirect' => '/public/page', 'enableStaticCaching' => $staticCaching]);
    $jar = new CookieJar();
    $response = GateServer::get('/members/secret', $jar);

    // The second attempt uses the form shown after the first
    for ($i = 0; $i < 2; $i++) {
        preg_match('/name="redirect" value="([^"]+)"/', (string)$response->getBody(), $matches);
        $extra = $staticCaching ? ['redirect' => html_entity_decode($matches[1] ?? '')] : [];
        $response = GateServer::answer($jar, 'wrong', $extra);
    }

    expect((new Query())->select('path')->from('{{%knockknock_logins}}')->column())->toBe(['/members/secret', '/members/secret'])
        ->and(GateServer::path(GateServer::answer($jar, 'correct-password', $extra)))->toBe('/public/page');
})->with(['without static caching' => [false], 'with static caching' => [true]]);

it('keeps the original rule when no lockout period is set', function() {
    GateServer::configure(['enabled' => true, 'maxInvalidLogins' => 2, 'invalidLoginWindowDuration' => '3600', 'lockoutDuration' => '']);
    failAttempts(2);
    $response = GateServer::answer(new CookieJar());

    expect($response->getStatusCode())->toBe(429)
        ->and((int)$response->getHeaderLine('Retry-After'))->toBeGreaterThan(3500);
});
