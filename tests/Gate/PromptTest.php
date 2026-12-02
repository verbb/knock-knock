<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateServer;

it('renders the default prompt without caching or indexing', function() {
    $response = GateServer::get('/knock-knock/who-is-there');
    $html = (string)$response->getBody();

    expect($response->getStatusCode())->toBe(200)
        ->and($html)->toContain('Site locked')
        ->and($html)->toContain('<meta name="robots" content="noindex, nofollow">')
        ->and($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and(isNoCache($response))->toBeTrue();
});

it('returns a 404 at the login path when protection is disabled', function() {
    GateServer::configure(['enabled' => false]);

    expect(GateServer::get('/knock-knock/who-is-there')->getStatusCode())->toBe(404);
});

it('still shows the prompt to visitors who already have access', function() {
    $jar = new CookieJar();
    GateServer::unlock($jar);

    expect(GateServer::get('/knock-knock/who-is-there', $jar)->getStatusCode())->toBe(200);
});

it('serves the prompt at a custom login path', function() {
    GateServer::configure(['enabled' => true, 'loginPath' => 'private/sign-in']);
    $response = GateServer::get('/members/secret');

    expect(GateServer::path($response))->toBe('/private/sign-in')
        ->and((string)GateServer::get('/private/sign-in')->getBody())->toContain('Site locked');
});

it('renders a custom site template', function() {
    GateServer::configure(['enabled' => true, 'template' => '_gate/custom']);
    $response = GateServer::get('/knock-knock/who-is-there');

    expect((string)$response->getBody())->toContain('CUSTOM-PROMPT')
        ->and($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('shows errors in a custom template', function() {
    GateServer::configure(['enabled' => true, 'template' => '_gate/custom']);

    expect((string)GateServer::answer(new CookieJar(), 'wrong')->getBody())->toContain('CUSTOM-PROMPT That password isn’t right.');
});

it('falls back to the default prompt when the custom template is missing', function() {
    GateServer::configure(['enabled' => true, 'template' => '_gate/missing']);

    expect((string)GateServer::get('/knock-knock/who-is-there')->getBody())->toContain('Site locked');
});

it('includes the CSRF token directly in an uncached prompt, even with async CSRF inputs', function() {
    GateServer::configure(['enabled' => true, 'template' => '_gate/custom'], ['asyncCsrfInputs' => true]);
    $jar = new CookieJar();
    $html = (string)GateServer::get('/knock-knock/who-is-there', $jar)->getBody();
    $token = GateServer::csrf($html);

    expect($token)->not->toBeNull()
        ->and($html)->not->toContain('craft-csrf-input');

    $response = GateServer::post('/knock-knock/who-is-there', ['action' => 'knock-knock/default/answer', 'CRAFT_CSRF_TOKEN' => $token, 'password' => 'correct-password'], $jar);

    expect($response->getStatusCode())->toBe(302);
});
