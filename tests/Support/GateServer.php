<?php

declare(strict_types=1);

namespace Tests\Support;

use Craft;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Serves the disposable test app over HTTP, so gate tests run through Craft's real web request lifecycle.
 *
 * The gate runs during application initialisation and ends the request itself, which an in-process console
 * test can't exercise. PHP's built-in server runs each request in a fresh Craft web application instead.
 */
final class GateServer
{
    private static mixed $process = null;
    private static ?string $baseUrl = null;
    private static ?string $originalGeneralConfig = null;
    private static ?string $bootstrap = null;

    public static function baseUrl(): string
    {
        self::start();

        return self::$baseUrl;
    }

    public static function client(?CookieJar $jar = null): Client
    {
        return new Client([
            'base_uri' => self::baseUrl(),
            'allow_redirects' => false,
            'http_errors' => false,
            'cookies' => $jar ?? new CookieJar(),
            'timeout' => 30,
        ]);
    }

    public static function get(string $path, ?CookieJar $jar = null, array $headers = []): ResponseInterface
    {
        return self::client($jar)->request('GET', $path, ['headers' => $headers]);
    }

    public static function post(string $path, array $body, ?CookieJar $jar = null, array $headers = []): ResponseInterface
    {
        return self::client($jar)->request('POST', $path, ['form_params' => $body, 'headers' => $headers]);
    }

    /**
     * Writes the plugin's config file, and any general config overrides, for the next requests.
     *
     * With `$trustedProxy`, Craft trusts `X-Forwarded-For` from the local peer, so a test can choose the
     * visitor's IP address. Otherwise every request comes from 127.0.0.1.
     */
    public static function configure(array $settings, array $general = [], bool $trustedProxy = false): void
    {
        $settings += ['password' => 'correct-password'];
        self::configurePhp('<?php return ' . var_export($settings, true) . ";\n", $general, $trustedProxy);
    }

    /**
     * Writes the plugin's config file as PHP source, for settings `var_export()` can't express, such as closures.
     * A null source removes the file, so the plugin's stored settings apply on their own.
     */
    public static function configurePhp(?string $source, array $general = [], bool $trustedProxy = false): void
    {
        self::start();

        if ($source === null) {
            @unlink(CRAFT_CONFIG_PATH . '/knock-knock.php');
        } else {
            self::writeConfig('knock-knock.php', $source);
        }

        $trustedHosts = $trustedProxy ? "\$config['trustedHosts'] = ['127.0.0.1/32' => ['X-Forwarded-For']];" : '';
        $bootstrap = self::$bootstrap !== null ? "'bootstrap' => [function(\$app) { " . self::$bootstrap . " }]," : '';

        self::writeConfig('app.web.php', <<<PHP
<?php
return [
    'components' => [
        'request' => function() {
            \$config = craft\\helpers\\App::webRequestConfig();
            {$trustedHosts}

            return Craft::createObject(\$config);
        },
    ],
    {$bootstrap}
];

PHP);

        // Every test request comes from one address, so Craft's per-IP rate limits would trip on sign-ins. Blitz is
        // installed for its own tests, which turn it on by passing an empty `disabledPlugins`.
        $general = $general + ['omitScriptNameInUrls' => true, 'storeUserIps' => true, 'defaultRateLimit' => false, 'disabledPlugins' => ['blitz']];
        $calls = '';

        foreach ($general as $name => $value) {
            $calls .= '->' . $name . '(' . var_export($value, true) . ')';
        }

        $base = rtrim(trim(preg_replace('/^<\?php\s*return\s*/', '', self::$originalGeneralConfig)), ";\n ");
        self::writeConfig('general.php', "<?php\nreturn " . $base . $calls . ";\n");
    }

    /**
     * Runs PHP during the server's application bootstrap, before the gate decides each request. The code receives
     * `$app`. Applies from the next `configure()` call, and is cleared before each test.
     */
    public static function bootstrapWith(?string $php): void
    {
        self::$bootstrap = $php;
    }

    /**
     * Catches this process up with project config the server has saved. Craft refuses to write project config
     * once another request has changed it, by comparing the stored config version with the one it loaded.
     */
    public static function syncProjectConfig(): void
    {
        Craft::$app->getInfo()->configVersion = (string)(new \craft\db\Query())->select(['configVersion'])->from([\craft\db\Table::INFO])->scalar();
        Craft::$app->getCache()->flush();
        Craft::$app->getProjectConfig()->reset();
    }

    public static function writeTemplate(string $path, string $contents): void
    {
        $file = CRAFT_BASE_PATH . '/templates/' . $path;

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }

        file_put_contents($file, $contents);
    }

    public static function writeRoutes(array $routes): void
    {
        self::writeConfig('routes.php', '<?php return ' . var_export($routes, true) . ";\n");
    }

    public static function csrf(string $html): ?string
    {
        return preg_match('/name="CRAFT_CSRF_TOKEN" value="([^"]+)"/', $html, $matches) ? html_entity_decode($matches[1]) : null;
    }

    /**
     * Returns a CSRF token for the cookie jar, the way Craft's async CSRF script fetches one.
     */
    public static function sessionCsrf(CookieJar $jar): string
    {
        $response = self::get('/actions/users/session-info', $jar, ['Accept' => 'application/json']);

        return json_decode((string)$response->getBody(), true)['csrfTokenValue'];
    }

    /**
     * Submits the prompt with the given password, as a visitor holding the given cookie jar.
     */
    public static function answer(CookieJar $jar, string $password = 'correct-password', array $extra = [], array $headers = []): ResponseInterface
    {
        return self::post('/knock-knock/who-is-there', [
            'action' => 'knock-knock/default/answer',
            'CRAFT_CSRF_TOKEN' => self::sessionCsrf($jar),
            'password' => $password,
        ] + $extra, $jar, $headers);
    }

    /**
     * Visits a protected URL, then enters the password, as a real visitor would.
     */
    public static function unlock(CookieJar $jar, string $startPath = '/', string $password = 'correct-password', array $headers = []): ResponseInterface
    {
        self::get($startPath, $jar, $headers);

        return self::answer($jar, $password, [], $headers);
    }

    public static function signIn(CookieJar $jar, string $username, string $password): ResponseInterface
    {
        return self::post('/actions/users/login', [
            'CRAFT_CSRF_TOKEN' => self::sessionCsrf($jar),
            'loginName' => $username,
            'password' => $password,
        ], $jar, ['Accept' => 'application/json']);
    }

    public static function path(ResponseInterface $response): ?string
    {
        $location = $response->getHeaderLine('Location');

        if ($location === '') {
            return null;
        }

        $parts = parse_url($location);

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private static function start(): void
    {
        if (self::$process !== null) {
            return;
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if (!$socket) {
            throw new RuntimeException('Could not reserve a port for the gate server: ' . $errorMessage);
        }

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        self::$baseUrl = 'http://' . $address;
        self::$originalGeneralConfig = (string)file_get_contents(CRAFT_CONFIG_PATH . '/general.php');

        $webRoot = CRAFT_WEB_ROOT;
        $bootstrap = dirname(__DIR__) . '/runtime/bootstrap.php';

        file_put_contents($webRoot . '/index.php', <<<PHP
<?php
// Generated by the gate tests. Serves files that exist, and everything else through Craft.
\$requested = __DIR__ . parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (PHP_SAPI === 'cli-server' && is_file(\$requested) && !str_ends_with(\$requested, '.php')) {
    return false;
}

require '{$bootstrap}';

\$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';
\$app->run();

PHP);

        $log = dirname(CRAFT_BASE_PATH) . '/gate-server.log';
        $server = implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'variables_order=EGPCS', '-S', $address, '-t', $webRoot, $webRoot . '/index.php']));

        // The server must not inherit the test runner's pipes, or the runner waits on it forever. A watchdog
        // stops it when this process ends, however the test run exits.
        $script = 'for fd in $(seq 3 63); do eval "exec $fd>&-"; done; '
            . $server . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null & server=$!; '
            . 'while kill -0 ' . getmypid() . ' 2>/dev/null && kill -0 $server 2>/dev/null; do sleep 1; done; '
            . 'kill $server 2>/dev/null';
        self::$process = proc_open(['bash', '-c', $script], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if (!is_resource(self::$process)) {
            throw new RuntimeException('Could not start the gate server.');
        }

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @fsockopen('127.0.0.1', (int)substr(strrchr($address, ':'), 1), $errorCode, $errorMessage, 0.1);

            if ($connection) {
                fclose($connection);

                return;
            }

            usleep(50000);
        }

        throw new RuntimeException('The gate server did not start. See ' . $log);
    }

    private static function writeConfig(string $file, string $contents): void
    {
        file_put_contents(CRAFT_CONFIG_PATH . '/' . $file, $contents);
    }
}
