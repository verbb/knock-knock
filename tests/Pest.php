<?php

declare(strict_types=1);

use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

uses(Tests\General\TestCase::class)
    ->in('Unit', 'Services', 'Gate', 'Performance');

uses()
    ->beforeEach(function() {
        GateFixtures::ensure();
        GateFixtures::clearLogins();
        GateServer::bootstrapWith(null);
        GateServer::configure(['enabled' => true]);
    })
    ->in('Gate', 'Performance');

/**
 * Whether a response asks for the password rather than serving the page. The site sends visitors to its prompt, and
 * the control panel shows its own prompt in place.
 */
function isChallenged(Psr\Http\Message\ResponseInterface $response): bool
{
    if ($response->getStatusCode() === 302) {
        return GateServer::path($response) === '/knock-knock/who-is-there';
    }

    return isCpPrompt($response);
}

/**
 * Whether a response is the control panel's password prompt, shown at the URL the visitor asked for.
 */
function isCpPrompt(Psr\Http\Message\ResponseInterface $response): bool
{
    $html = (string)$response->getBody();

    return $response->getStatusCode() === 200 && str_contains($html, 'Control panel locked') && str_contains($html, 'value="knock-knock/default/answer"');
}

function isNoCache(Psr\Http\Message\ResponseInterface $response): bool
{
    return str_contains($response->getHeaderLine('Cache-Control'), 'no-store');
}

/**
 * Builds a cookie the way Craft signs it, around a token built from the documented formula rather than the plugin's
 * own code, so a refactor that changes the format is caught.
 */
function signedCookie(string $name, string $value): GuzzleHttp\Cookie\SetCookie
{
    $key = Craft::$app->getConfig()->getGeneral()->securityKey;

    return new GuzzleHttp\Cookie\SetCookie([
        'Name' => $name,
        'Value' => rawurlencode(Craft::$app->getSecurity()->hashData(serialize([$name, $value]), $key)),
        'Domain' => '127.0.0.1',
        'Path' => '/',
    ]);
}

function siteUid(): string
{
    return Craft::$app->getSites()->getPrimarySite()->uid;
}

/**
 * Builds a default-mode access cookie from the documented formula: `v1` for the password, `v2` for a named code.
 */
function accessTokenCookie(string $code, int $issuedAt, int $duration, ?string $handle = null): GuzzleHttp\Cookie\SetCookie
{
    $key = Craft::$app->getConfig()->getGeneral()->securityKey;

    if ($handle === null) {
        $payload = implode("\0", ['knock-knock.site-access', 'v1', siteUid(), (string)$issuedAt, (string)$duration, $code]);
        $token = implode('.', ['v1', $issuedAt, $duration, hash_hmac('sha256', $payload, $key)]);
    } else {
        $payload = implode("\0", ['knock-knock.site-access', 'v2', siteUid(), $handle, (string)$issuedAt, (string)$duration, $code]);
        $token = implode('.', ['v2', $handle, $issuedAt, $duration, hash_hmac('sha256', $payload, $key)]);
    }

    return signedCookie('siteAccessToken-' . hash('sha256', siteUid()), $token);
}
