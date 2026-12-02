<?php

use verbb\knockknock\helpers\IpHelper;

dataset('access statuses', [
    'an allow rule allows' => ['203.0.113.10', ['203.0.113.10'], [], IpHelper::ACCESS_ALLOWED],
    'a deny rule denies' => ['203.0.113.10', [], ['203.0.113.10'], IpHelper::ACCESS_DENIED],
    'allow beats deny' => ['203.0.113.10', ['203.0.113.10'], ['203.0.113.10'], IpHelper::ACCESS_ALLOWED],
    'no match is neutral' => ['203.0.113.10', ['198.51.100.0/24'], ['192.0.2.0/24'], IpHelper::ACCESS_NEUTRAL],
    'deny rules accept CIDR ranges' => ['203.0.113.10', [], ['203.0.113.0/24'], IpHelper::ACCESS_DENIED],
    'a universal allow beats a universal deny' => ['203.0.113.10', ['0.0.0.0/0'], ['0.0.0.0/0'], IpHelper::ACCESS_ALLOWED],
    'a universal deny denies' => ['203.0.113.10', [], ['0.0.0.0/0'], IpHelper::ACCESS_DENIED],
]);

it('resolves allow and deny rules', function(string $ip, array $allow, array $deny, int $status) {
    expect(IpHelper::getAccessStatus($ip, $allow, $deny))->toBe($status);
})->with('access statuses');

dataset('CIDR matches', [
    'IPv4 zero prefix matches every IPv4 address' => ['203.0.113.10', '0.0.0.0/0', true],
    'IPv6 zero prefix matches every IPv6 address' => ['2001:db8::1', '::/0', true],
    'IPv6 zero prefix ignores IPv4 addresses' => ['203.0.113.10', '::/0', false],
    'IPv4 zero prefix ignores IPv6 addresses' => ['2001:db8::1', '0.0.0.0/0', false],
    'an exact IPv4 rule matches itself' => ['203.0.113.10', '203.0.113.10', true],
    'an exact IPv4 rule matches nothing else' => ['203.0.113.11', '203.0.113.10', false],
    'a /32 matches exactly' => ['203.0.113.10', '203.0.113.10/32', true],
    'a /128 matches exactly' => ['2001:db8::1', '2001:db8::1/128', true],
    'a /24 matches its range' => ['203.0.113.200', '203.0.113.0/24', true],
    'a /24 matches nothing outside it' => ['203.0.114.1', '203.0.113.0/24', false],
    'an empty mask matches exactly' => ['203.0.113.10', '203.0.113.10/', true],
    'a malformed IPv4 suffix is not universal' => ['198.51.100.23', '203.0.113.7/0/24', false],
    'a malformed IPv6 suffix is not universal' => ['2001:db8::2', '2001:db8::1/0/64', false],
    'an invalid address never matches' => ['not-an-ip', '0.0.0.0/0', false],
]);

it('matches CIDR rules', function(string $ip, string $rule, bool $matches) {
    expect(IpHelper::ipInCidrList($ip, [$rule]))->toBe($matches);
})->with('CIDR matches');
