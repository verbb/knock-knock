<?php

use GuzzleHttp\Cookie\CookieJar;
use Tests\Support\GateFixtures;
use Tests\Support\GateServer;

/**
 * Query counts for gate decisions, which must not grow. The 3.1 access core batches the element lookups for exact
 * rules: on 3.0.17 the second case took 118 queries and the last 129, because each exact rule ran its own lookup.
 */
const QUERY_BASELINE = [
    'guest, whole site' => 6,
    'guest, 100 exact rules on an entry' => 6,
    'guest, equivalent path, 100 exact rules on an entry' => 8,
    'guest, 100 regex rules on an entry' => 24,
    'visitor with access, 100 exact rules on an entry' => 28,
];

function serverQuestions(): int
{
    return (int)Craft::$app->getDb()->createCommand("SHOW GLOBAL STATUS LIKE 'Questions'")->queryOne()['Value'];
}

/**
 * Counts the queries one request makes, from MySQL's own counter. The test database serves only this suite, and
 * the count excludes the status query itself. The first request warms Craft's caches.
 */
function measureQueries(array $settings, string $path, ?CookieJar $jar = null): int
{
    GateServer::configure(['enabled' => true] + $settings);
    GateServer::get($path, $jar);
    $before = serverQuestions();
    GateServer::get($path, $jar);

    return serverQuestions() - $before - 1;
}

function rules(string $pattern, int $count): array
{
    return array_map(fn($i) => sprintf($pattern, $i), range(1, $count));
}

beforeEach(function() {
    GateFixtures::ensure();
});

it('measures queries per gated request', function() {
    $exact = [...rules('unrelated-%d', 99), 'some-channel/news'];
    $regex = [...rules('unrelated-%d/(.*)', 99), 'some-channel/(.*)'];

    GateServer::configure(['enabled' => true, 'protectedUrls' => $exact]);
    $jar = new CookieJar();
    GateServer::unlock($jar);

    $measured = [
        'guest, whole site' => measureQueries([], '/members/secret'),
        'guest, 100 exact rules on an entry' => measureQueries(['protectedUrls' => $exact], '/some-channel/news'),
        'guest, equivalent path, 100 exact rules on an entry' => measureQueries(['protectedUrls' => $exact], '/som%C3%A9-channel/news'),
        'guest, 100 regex rules on an entry' => measureQueries(['protectedUrls' => $regex], '/some-channel/news'),
        'visitor with access, 100 exact rules on an entry' => measureQueries(['protectedUrls' => $exact], '/some-channel/news', $jar),
    ];

    fwrite(STDERR, "\nGate query counts: " . json_encode($measured) . "\n");

    foreach ($measured as $case => $count) {
        expect($count)->toBeLessThanOrEqual(QUERY_BASELINE[$case], $case);
    }

    expect($measured)->toHaveCount(count(QUERY_BASELINE));
})->group('perf');

it('measures request time with 1,000 rules', function() {
    $rules = [...rules('unrelated-%d', 500), ...rules('unrelated-%d/(.*)', 500)];
    $timings = [];

    foreach (['no rules' => [], '1,000 rules' => ['protectedUrls' => $rules]] as $case => $settings) {
        GateServer::configure(['enabled' => true] + $settings);
        GateServer::get('/members/secret');
        $start = hrtime(true);

        for ($i = 0; $i < 10; $i++) {
            GateServer::get('/members/secret');
        }

        $timings[$case] = round((hrtime(true) - $start) / 1e7, 1);
    }

    fwrite(STDERR, "\nMean gated request time (ms): " . json_encode($timings) . "\n");

    expect($timings['1,000 rules'])->toBeLessThan(1000);
})->group('perf');
