<?php

use Tests\Support\GateServer;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\models\Settings;

/**
 * Runs the status command in its own process, the way a deploy script would.
 */
function runStatus(string $options = ''): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/runtime/craft.php') . ' knock-knock/status ' . $options . ' 2>&1';
    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

it('reports each site’s protection', function() {
    GateServer::configure(['enabled' => true, 'protectedUrls' => ['members/(.*)'], 'ipMode' => 'only']);
    [$exitCode, $output] = runStatus();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Yes (config)')
        ->and($output)->toContain('listed URLs')
        ->and($output)->toContain('only');
});

it('fails when an expected site isn’t protected', function() {
    GateServer::configure(['enabled' => false]);
    [$exitCode, $output] = runStatus('--expect-protected=*');

    expect($exitCode)->not->toBe(0)
        ->and($output)->toContain('Not protected');
});

it('fails when protection is on but there’s nothing to enter', function() {
    GateServer::configure(['enabled' => true, 'password' => '']);

    expect(runStatus('--expect-protected=*')[0])->not->toBe(0);
});

it('passes without a password when only allowed IPs get in', function(string $ipMode, bool $passes) {
    GateServer::configure(['enabled' => true, 'password' => '', 'ipMode' => $ipMode]);

    expect(runStatus('--expect-protected="*"')[0] === 0)->toBe($passes);
})->with([['only', true], ['password', false], ['bypass', false]]);

it('still passes when every URL rule is for another site', function() {
    GateServer::configure(['enabled' => true, 'protectedUrls' => ['https://other.test/about']]);
    [$exitCode, $output] = runStatus('--expect-protected="*"');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('listed URLs');
});

it('passes when every expected site is protected', function() {
    GateServer::configure(['enabled' => true]);
    [$exitCode, $output] = runStatus('--expect-protected=' . Craft::$app->getSites()->getPrimarySite()->handle);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Every expected site is protected.');
});

it('reports where values come from', function() {
    $status = KnockKnock::$plugin->getAccess()->getSiteStatus(Craft::$app->getSites()->getPrimarySite());

    expect($status)->toHaveKeys(['enabledSource', 'passwordSource', 'credentials', 'cpProtection', 'ipMode', 'lockouts']);
});

describe('IP lists', function() {
    it('reads a list whose only entry has another key', function() {
        $settings = new Settings(['allowIps' => ['office' => '203.0.113.5'], 'protectedUrls' => [1 => 'members'], 'unprotectedUrls' => [2 => "one\ntwo"]]);

        expect($settings->getAllowIps())->toBe(['203.0.113.5'])
            ->and($settings->getProtectedUrls())->toBe(['members'])
            ->and($settings->getUnprotectedUrls())->toBe(['one', 'two']);
    });

    it('ignores # comments', function() {
        $settings = new Settings(['allowIps' => "203.0.113.5 # Office\n# Just a note\n198.51.100.0/24#VPN"]);

        expect($settings->getAllowIps())->toBe(['203.0.113.5', '198.51.100.0/24']);
    });

    it('applies commented entries at the gate', function() {
        GateServer::configure(['enabled' => true, 'allowIps' => ['203.0.113.5 # Office']], [], true);

        expect(GateServer::get('/members/secret', null, ['X-Forwarded-For' => '203.0.113.5'])->getStatusCode())->toBe(200);
    });

    it('rejects entries that aren’t IP addresses or ranges', function() {
        expect((new Settings(['allowIps' => "203.0.113.5\nnot-an-ip"]))->validate(['allowIps']))->toBeFalse()
            ->and((new Settings(['denyIps' => '198.51.100.0/33']))->validate(['denyIps']))->toBeFalse()
            ->and((new Settings(['automationKeyIps' => ['2001:db8::/32 # Monitors', '192.0.2.1']]))->validate(['automationKeyIps']))->toBeTrue();
    });
});
