<?php

use Tests\Support\GateServer;

/**
 * Requests a path under a set of URL rules and reports whether the gate challenged it.
 */
function challengedUnder(array $rules, string $path, array $headers = []): bool
{
    GateServer::configure(['enabled' => true] + $rules);

    return isChallenged(GateServer::get($path, null, $headers));
}

/**
 * Returns an absolute URL on the primary site, as Craft sees it rather than as the test server is addressed.
 */
function site(string $path = ''): string
{
    return rtrim(Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/') . $path;
}

dataset('protected rules', [
    'exact rules ignore case' => [['public'], '/Public', true],
    'regexes ignore case' => [['some-channel/(.*)'], '/SOME-CHANNEL/NEWS', true],
    'regexes match the complete path' => [['some-channel/(.*)'], '/some-channel/news', true],
    'regexes do not match an inner boundary' => [['some-channel/(.*)'], '/private/some-channel/news', false],
    'grouped alternatives match the first' => [['(foo|bar)'], '/foo', true],
    'grouped alternatives match the second' => [['(foo|bar)'], '/bar', true],
    'grouped alternatives do not match a prefix' => [['(foo|bar)'], '/prefix/foo', false],
    'grouped alternatives do not match a suffix' => [['(foo|bar)'], '/bar/suffix', false],
    'a slash inside a group matches the first' => [['(/members/(.*)|/news)'], '/members/secret', true],
    'a slash inside a group matches the second' => [['(/members/(.*)|/news)'], '/news', true],
    'a slash inside a group matches complete paths only' => [['(/members/(.*)|/news)'], '/archive/news', false],
    'a slash after an alternative matches the first' => [['/members/(.*)|/news'], '/members/secret', true],
    'a slash after an alternative matches the second' => [['/members/(.*)|/news'], '/news', true],
    'a slash after an anchor' => [['^/members/(.*)$'], '/members/secret', true],
    'a slash after an anchor matches complete paths only' => [['^/members/(.*)$'], '/archive/members/secret', false],
    'an escaped slash after an anchor' => [['^\\/members\\/(.*)$'], '/members/secret', true],
    'an escaped slash inside a group' => [['(\\/members\\/(.*)|\\/news)'], '/news', true],
    'an anchor inside a group' => [['(^/members/(.*)$|^/news$)'], '/members/secret', true],
    'a slash in a later group' => [['/members/(.*)|(/news)'], '/news', true],
    'a slash after a later anchor' => [['/members/(.*)|^/news$'], '/news', true],
    'a slash in only the second alternative' => [['members/(.*)|/news'], '/news', true],
    'a slash after an optional group' => [['(/en)?/members/(.*)'], '/members/secret', true],
    'a slash after an optional group that is there' => [['(/en)?/members/(.*)'], '/en/members/secret', true],
    'a slash after an optional group still needs its slash' => [['(/en)?/members/(.*)'], '/enmembers/secret', false],
    'an optional group at the end' => [['news(/.*)?'], '/newsroom', false],
    'a slash in a character class' => [['([/|]news)'], '/news', false],
    'an exclusion with a leading slash' => [['/(?!members).*'], '/members/secret', false],
    'an exclusion without one' => [['(?!members).*'], '/members/secret', false],
    'a slash after a wildcard still needs a parent' => [['(.*)/secret'], '/secret', false],
    'regexes ignore case in accented letters' => [['ÜBER-(.*)'], '/%C3%BCber-uns', true],
    'accented letters are word characters' => [['(\\w+)'], '/caf%C3%A9', true],
    'accented letters match in a class' => [['(caf[éè])'], '/caf%C3%A9', true],
    'accented letters are one character' => [['caf(.)'], '/caf%C3%A9', true],
    'backreferences keep their numbering' => [['(news)/\\1'], '/news/news', true],
    'control verbs cannot end the match early' => [['some-channel/(*ACCEPT)news'], '/some-channel/evil', false],
    'a literal backtick is not a delimiter' => [['(literal`/value)'], '/literal%60/value', true],
    'an optional trailing group covers the parent' => [['members(/.*)?'], '/members', true],
    'an optional trailing group covers children' => [['members(/.*)?'], '/members/article', true],
    'optional characters stay optional' => [['(member|staff)-pages?'], '/member-page', true],
    'non-capturing groups work' => [['(?:members)'], '/members', true],
    'regex comments work' => [['(?#comment)members'], '/members', true],
    'lookaheads work' => [['(?=members)members'], '/members', true],
    'encoded regex markers are decoded once' => [['some-channel/%28.*%29'], '/some-channel/news', true],
    'encoded regex syntax is decoded once' => [['%28%3F%3Amembers%29'], '/members', true],
    'double-encoded grouping is not regex syntax' => [['%2528members%2529'], '/members', false],
    'parentheses in a literal query are not a regex' => [['members?filter=(other)'], '/members', true],
    'parentheses in a literal fragment are not a regex' => [['members#(other)'], '/members', true],
    'a malformed regex keeps the gate on' => [['private/('], '/private', true],
    'a malformed regex cannot restore substring matching' => [['x)|some-channel/(.*'], '/private/some-channel/news', true],
    'invalid syntax after a quantifier keeps the gate on' => [['members(/.*)?('], '/members', true],
    'a valid rule still matches beside a malformed one' => [['private/(', 'members'], '/members', true],
    'a database-equivalent path to a protected entry' => [['some-channel/(.*)'], '/som%C3%A9-channel/news', true],
    'a database-equivalent path to an exact protected entry' => [['some-channel/news'], '/som%C3%A9-channel/news', true],
    'a database-equivalent path among many exact rules' => [[...array_map(fn($i) => "unrelated-$i", range(1, 20)), 'some-channel/news'], '/som%C3%A9-channel/news', true],
    'an exact rule for a different page' => [['some-channel/other'], '/som%C3%A9-channel/news', false],
    'later rules still check the canonical path' => [['unrelated/(.*)', 'another/(.*)', 'some-channel/(.*)'], '/som%C3%A9-channel/news', true],
    'template routes keep direct matching' => [['unrelated/(.*)'], '/members/secret', false],
]);

it('evaluates protected URL rules', function(array $rules, string $path, bool $challenged) {
    expect(challengedUnder(['protectedUrls' => $rules], $path))->toBe($challenged);
})->with('protected rules');

dataset('unprotected rules', [
    'exact rules keep their case' => [['public'], '/Public', false],
    'exact rules match' => [['public/page'], '/public/page', true],
    'regexes keep optional syntax' => [['members(/.*)?'], '/members', true],
    'regexes do not drop a required suffix' => [['members/(.*)#section'], '/members/article', false],
    'regex hash literals match the actual path' => [['members/(.*)#section'], '/members/%23section', true],
    'a valid rule still matches beside a malformed one' => [['private/(', 'public/page'], '/public/page', true],
    'a slash inside a group' => [['(/members/(.*)|/news)'], '/news', true],
    'a slash after an anchor' => [['^/members/(.*)$'], '/members/secret', true],
    'an exclusion does not match through the slash' => [['(?!members).*'], '/members/secret', false],
    'an exclusion beside a slash in a group' => [['(/blog|(?!members).*)'], '/members/secret', false],
    'an exclusion beside a slash in an alternative' => [['/blog/(.*)|/news|(?!members).*'], '/members/secret', false],
    'a slash after an exclusion that has one' => [['^(?!/members)/(.*)$'], '/members/secret', false],
    'a slash before an exclusion that looks back' => [['^/(.*)(?<!/secret)$'], '/members/secret', false],
    'a slash before an exclusion still matches other pages' => [['^/(?!members)(.*)$'], '/public/page', true],
    'a slash before an exclusion' => [['^/(?!members)(.*)$'], '/members/secret', false],
    'a negated class beside a slash' => [['/blog/(.*)|/news|[^m].*'], '/members/secret', false],
    'accented letters match a class' => [['(caf[éè])'], '/caf%C3%A9', true],
    'a malformed rule unprotects nothing' => [['private/('], '/private', false],
    'canonical matching does not widen unprotected regexes' => [['some-channel/(.*)'], '/som%C3%A9-channel/news', false],
]);

it('evaluates unprotected URL rules', function(array $rules, string $path, bool $public) {
    expect(challengedUnder(['unprotectedUrls' => $rules], $path))->toBe(!$public);
})->with('unprotected rules');

describe('absolute and alias rules', function() {
    it('treats a same-site absolute rule as a path', function() {
        expect(challengedUnder(['protectedUrls' => [site('/members/(.*)')]], '/members/secret'))->toBeTrue();
    });

    it('covers the home page with or without a trailing slash', function(string $rule) {
        expect(challengedUnder(['protectedUrls' => [$rule]], '/'))->toBeTrue()
            ->and(challengedUnder(['protectedUrls' => [$rule]], '/members/secret'))->toBeFalse()
            ->and(challengedUnder(['unprotectedUrls' => [$rule]], '/'))->toBeFalse()
            ->and(challengedUnder(['unprotectedUrls' => [$rule]], '/members/secret'))->toBeTrue();
    })->with([
        'a URL without one' => [fn() => site()],
        'a URL with one' => [fn() => site('/')],
        'an alias without one' => ['@web'],
        'an alias with one' => ['@web/'],
    ]);

    it('ignores rules for another host', function() {
        expect(challengedUnder(['protectedUrls' => ['https://other.test/members/(.*)']], '/members/secret'))->toBeFalse()
            ->and(challengedUnder(['protectedUrls' => ['//other.test/members(/.*)?']], '/members'))->toBeFalse();
    });

    it('supports protocol-relative rules for this host', function() {
        expect(challengedUnder(['protectedUrls' => ['//' . parse_url(site(), PHP_URL_HOST) . '/members(/.*)?']], '/members'))->toBeTrue();
    });

    it('resolves @web against the site, not the request host', function() {
        expect(challengedUnder(['protectedUrls' => ['@web/members/(.*)']], '/members/secret'))->toBeTrue()
            ->and(challengedUnder(['protectedUrls' => ['@web/members/(.*)']], '/members/secret', ['Host' => 'other.test']))->toBeTrue()
            ->and(challengedUnder(['unprotectedUrls' => ['@web/members/(.*)']], '/members/secret', ['Host' => 'other.test']))->toBeFalse();
    });

    it('ignores the query string when matching', function() {
        expect(challengedUnder(['protectedUrls' => ['members/secret']], '/members/secret?page=2'))->toBeTrue()
            ->and(challengedUnder(['unprotectedUrls' => ['public/page']], '/public/page?members/secret'))->toBeFalse();
    });
});

describe('paths Craft routes differently from how they read', function() {
    dataset('non-canonical paths', [
        'a parent segment through a protected regex' => [['protectedUrls' => ['members/(.*)']], '/?p=x/../members/secret'],
        'a parent segment through a protected literal' => [['protectedUrls' => ['members/secret']], '/?p=x/../members/secret'],
        'a parent segment through an unprotected regex' => [['unprotectedUrls' => ['blog/(.*)']], '/?p=blog/../members/secret'],
        'an encoded parent segment' => [['unprotectedUrls' => ['blog/(.*)']], '/?p=blog/%2e%2e/members/secret'],
        'an encoded slash' => [['unprotectedUrls' => ['blog/(.*)']], '/blog/..%2fmembers/secret'],
        'a current-directory segment' => [['unprotectedUrls' => ['blog/(.*)']], '/?p=blog/./x'],
        'a backslash through a protected literal' => [['protectedUrls' => ['members/secret']], '/?p=members%5Csecret'],
        'an encoded backslash' => [['unprotectedUrls' => ['blog/(.*)']], '/?p=blog/..%5cmembers/secret'],
        'a trailing newline on a routed page' => [['protectedUrls' => ['members/dashboard']], '/members/dashboard%0A'],
        'a trailing newline through a regex' => [['protectedUrls' => ['members/(.*)']], '/members/dashboard%0A'],
    ]);

    it('keeps them behind the gate', function(array $rules, string $path) {
        expect(challengedUnder($rules, $path))->toBeTrue();
    })->with('non-canonical paths');

    it('still serves ordinary paths with dots in a segment', function() {
        expect(challengedUnder(['unprotectedUrls' => ['blog/(.*)']], '/blog/v1.2/notes'))->toBeFalse();
    });

    it('still lets visitors with access reach the page', function() {
        GateServer::configure(['enabled' => true, 'unprotectedUrls' => ['blog/(.*)']]);
        $jar = new GuzzleHttp\Cookie\CookieJar();
        GateServer::unlock($jar);

        expect((string)GateServer::get('/?p=blog/../members/secret', $jar)->getBody())->toBe('SECRET-MEMBERS-PAGE');
    });
});
