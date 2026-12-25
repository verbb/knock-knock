<?php

use Tests\Support\GateServer;
use verbb\knockknock\models\AccessDecision;
use verbb\knockknock\services\Access;

/**
 * Registers a decision event handler in the server, written as PHP source because it runs in another process.
 */
function onDecision(string $event, string $body): void
{
    GateServer::bootstrapWith("yii\\base\\Event::on(verbb\\knockknock\\services\\Access::class, verbb\\knockknock\\services\\Access::{$event}, function(\$event) { {$body} });");
    GateServer::configure(['enabled' => true]);
}

it('lets a handler decide a request before Knock Knock does', function() {
    onDecision('EVENT_BEFORE_ACCESS_DECISION', "if (Craft::\$app->getRequest()->getHeaders()->get('X-Trusted-Robot') === 'yes') { \$event->decision = new verbb\\knockknock\\models\\AccessDecision(['outcome' => 'allow', 'reason' => 'robot', 'preventCaching' => true]); }");

    $response = GateServer::get('/members/secret', null, ['X-Trusted-Robot' => 'yes']);

    expect((string)$response->getBody())->toBe('SECRET-MEMBERS-PAGE')
        ->and(isNoCache($response))->toBeTrue()
        ->and(isChallenged(GateServer::get('/members/secret')))->toBeTrue();
});

it('lets a handler change Knock Knock’s decision afterwards', function() {
    onDecision('EVENT_AFTER_ACCESS_DECISION', "if (\$event->decision->reason === 'protectedPath' && str_starts_with(Craft::\$app->getRequest()->getPathInfo(), 'public')) { \$event->decision->outcome = 'allow'; }");

    expect((string)GateServer::get('/public/page')->getBody())->toBe('PUBLIC-PAGE')
        ->and(isChallenged(GateServer::get('/members/secret')))->toBeTrue();
});

it('returns the visitor to the page they asked for when a handler shows the prompt in place', function() {
    onDecision('EVENT_AFTER_ACCESS_DECISION', "if (\$event->decision->getIsChallenged()) { \$event->decision->promptInPlace = true; }");
    $jar = new GuzzleHttp\Cookie\CookieJar();
    $prompt = GateServer::get('/members/secret?x=1', $jar);

    expect($prompt->getStatusCode())->toBe(200)
        ->and(GateServer::path(GateServer::answer($jar)))->toBe('/members/secret?x=1');
});

it('returns the visitor to the control panel page they asked for when a handler shows the prompt in place', function(bool $staticCaching) {
    onDecision('EVENT_AFTER_ACCESS_DECISION', "if (\$event->decision->getIsChallenged()) { \$event->decision->promptInPlace = true; }");
    GateServer::configure(['enabled' => true, 'cpProtectionMode' => 'password', 'enableStaticCaching' => $staticCaching]);
    $jar = new GuzzleHttp\Cookie\CookieJar();

    expect((string)GateServer::get('/admin/login', $jar)->getBody())->toContain('name="password"')
        ->and(GateServer::path(answerCpPrompt(GateServer::get('/admin/entries', $jar), $jar)))->toBe('/admin/entries');
})->with(['static caching off' => [false], 'static caching on' => [true]]);

it('doesn’t trigger the events for console commands', function() {
    // Unlike the server, the process running these tests is a console application
    $access = new Access();
    $triggered = [];

    foreach ([Access::EVENT_BEFORE_ACCESS_DECISION, Access::EVENT_AFTER_ACCESS_DECISION] as $event) {
        $access->on($event, function() use (&$triggered, $event) {
            $triggered[] = $event;
        });
    }

    expect($access->getRequestDecision()->reason)->toBe(AccessDecision::REASON_CONSOLE)
        ->and($triggered)->toBe([]);
});

it('gives handlers the decision and its reason', function() {
    onDecision('EVENT_AFTER_ACCESS_DECISION', "Craft::\$app->getResponse()->getHeaders()->set('X-Decision', \$event->decision->outcome . ':' . \$event->decision->reason);");

    expect(GateServer::get('/members/secret')->getHeaderLine('X-Decision'))->toBe('challenge:protectedPath')
        ->and(GateServer::get('/knock-knock/who-is-there')->getHeaderLine('X-Decision'))->toBe('allow:promptPath');
});
