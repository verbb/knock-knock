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

it('keeps the original rule when no lockout period is set', function() {
    GateServer::configure(['enabled' => true, 'maxInvalidLogins' => 2, 'invalidLoginWindowDuration' => '3600', 'lockoutDuration' => '']);
    failAttempts(2);
    $response = GateServer::answer(new CookieJar());

    expect($response->getStatusCode())->toBe(429)
        ->and((int)$response->getHeaderLine('Retry-After'))->toBeGreaterThan(3500);
});
