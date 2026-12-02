<?php

use craft\models\Site;
use verbb\knockknock\helpers\AccessTokenHelper;

it('derives the same versioned token for every visitor', function() {
    $token = AccessTokenHelper::createStatic('correct-password');

    expect($token)->toBe(AccessTokenHelper::createStatic('correct-password'))
        ->and($token)->toMatch('/^s1\.[0-9a-f]{64}$/')
        ->and($token)->not->toContain('correct-password');
});

it('changes with the password', function() {
    expect(AccessTokenHelper::createStatic('correct-password'))->not->toBe(AccessTokenHelper::createStatic('another-password'));
});

it('depends on the security key', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $original = $general->securityKey;
    $token = AccessTokenHelper::createStatic('correct-password');

    try {
        $general->securityKey = 'another-security-key';

        expect(AccessTokenHelper::createStatic('correct-password'))->not->toBe($token);
    } finally {
        $general->securityKey = $original;
    }
});

it('is specific to each site', function() {
    $sites = Craft::$app->getSites();
    $original = $sites->getCurrentSite();
    $token = AccessTokenHelper::createStatic('correct-password');

    try {
        $other = new Site(['uid' => craft\helpers\StringHelper::UUID(), 'handle' => 'other', 'name' => 'Other', 'language' => 'en-US']);
        $sites->setCurrentSite($other);

        expect(AccessTokenHelper::createStatic('correct-password'))->not->toBe($token);
    } finally {
        $sites->setCurrentSite($original);
    }
});

it('uses a different version prefix to the default token', function() {
    expect(AccessTokenHelper::createStatic('correct-password'))->not->toStartWith('v1.')
        ->and(AccessTokenHelper::create('correct-password', 3600))->toStartWith('v1.');
});

it('detects the cookie whatever its value', function() {
    $original = $_COOKIE;

    try {
        $_COOKIE = ['knockKnockAccess' => 'anything'];

        expect(AccessTokenHelper::hasCookie('knockKnockAccess'))->toBeTrue()
            ->and(AccessTokenHelper::hasCookie('anotherCookie'))->toBeFalse();
    } finally {
        $_COOKIE = $original;
    }
});
