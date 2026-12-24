<?php

use verbb\knockknock\models\Settings;

it('reads null as off for on or off settings', function(string $name, string $getter) {
    $settings = new Settings();
    $settings->setAttributes([$name => null], false);

    expect($settings->$name)->toBeFalse()
        ->and($settings->$getter())->toBeFalse();
})->with([
    ['enabled', 'getEnabled'],
    ['enableCpProtection', 'getEnableCpProtection'],
    ['enableStaticCaching', 'getEnableStaticCaching'],
    ['shareAccessAcrossSites', 'getShareAccessAcrossSites'],
    ['preventIndexing', 'getPreventIndexing'],
    ['showLogo', 'getShowLogo'],
]);

it('keeps the default cookie duration for null', function() {
    $settings = new Settings();
    $settings->setAttributes(['cookieDuration' => null], false);

    expect($settings->getCookieDuration())->toBe(3600);
});
