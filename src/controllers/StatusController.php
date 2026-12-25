<?php
namespace verbb\knockknock\controllers;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\Settings;

use Craft;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;

use yii\web\Response;

/**
 * The section's home page: whether each site is protected, where each value comes from, and anything worth
 * checking. Anyone with access to the section can see it.
 */
class StatusController extends BaseCpController
{
    // Public Methods
    // =========================================================================

    public function actionIndex(): Response
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $access = KnockKnock::$plugin->getAccess();
        $sites = Craft::$app->getSites()->getAllSites();
        $statuses = array_map(fn($site) => $access->getSiteStatus($site) + ['name' => Craft::t('site', $site->getName()), 'baseUrl' => $site->getBaseUrl()], $sites);
        $ip = IpHelper::getUserIp();
        $inAllowIps = $ip !== '' && IpHelper::ipInCidrList($ip, $settings->getAllowIps());
        $user = Craft::$app->getUser();

        return $this->renderTemplate('knock-knock/status/index', [
            'statuses' => $statuses,
            'checks' => $this->_getChecks($settings, $statuses, $ip),
            'ip' => $ip,
            'inAllowIps' => $inAllowIps,
            'signedInOnEverySite' => $this->_isSignedInOnEverySite($sites),
            'cpProtection' => $this->_getCpProtection($settings),
            'ipMode' => $settings->getIpMode(),
            'protectedHandles' => array_column(array_filter($statuses, fn($status) => $status['protected']), 'site'),
            'canEditSettings' => $user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns how the control panel is protected right now. Its password prompt only applies while Protect Site is on.
     */
    private function _getCpProtection(Settings $settings): string
    {
        $mode = $settings->getCpProtectionMode();

        return $mode === Settings::CP_PROTECTION_PASSWORD && !$settings->getEnabled() ? Settings::CP_PROTECTION_OFF : $mode;
    }

    /**
     * Returns whether the only site has protection turned on under `siteSettings`, such as from before the other sites
     * were deleted. Those settings only apply while there's more than one site.
     */
    private function _hasUnusedSiteProtection(Settings $settings): bool
    {
        if (Craft::$app->getIsMultiSite() || $settings->getEnabled()) {
            return false;
        }

        $handle = Craft::$app->getSites()->getPrimarySite()->handle;

        return App::parseBooleanEnv($settings->siteSettings[$handle]['enabled'] ?? null) ?? false;
    }

    /**
     * Returns whether signing in to the control panel signs in to every site as well. Craft's cookies only reach a site
     * on another domain when `defaultCookieDomain` covers it.
     */
    private function _isSignedInOnEverySite(array $sites): bool
    {
        $currentHost = strtolower((string)$this->request->getHostName());
        $cookieDomain = strtolower(ltrim(Craft::$app->getConfig()->getGeneral()->defaultCookieDomain, '.'));

        foreach ($sites as $site) {
            $host = strtolower((string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST));
            $sharesCookies = $cookieDomain !== '' && str_ends_with(".$host", ".$cookieDomain");

            if ($host !== '' && $host !== $currentHost && !$sharesCookies) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns things worth knowing about the current setup, most important first. Each has a `tone` of `bad`,
     * `warn`, `info` or `good`, a `title`, a `description` (Markdown), and an optional settings page `link`.
     */
    private function _getChecks(Settings $settings, array $statuses, string $ip): array
    {
        $checks = [];
        $storeUserIps = Craft::$app->getConfig()->getGeneral()->storeUserIps;

        foreach ($statuses as $status) {
            if ($status['enabled'] && !$status['protected']) {
                $checks[] = [
                    'tone' => 'bad',
                    'title' => Craft::t('knock-knock', '{site} has no password or access code', ['site' => $status['name']]),
                    'description' => Craft::t('knock-knock', 'Protection is on, but there’s nothing to unlock it with, so the login page refuses every attempt.'),
                    'link' => 'access',
                ];
            }

            if ($status['protected'] && $status['scope'] === 'listed URLs' && !$status['protectedUrls']) {
                $checks[] = [
                    'tone' => 'warn',
                    'title' => Craft::t('knock-knock', 'No protected URLs are for {site}', ['site' => $status['name']]),
                    'description' => Craft::t('knock-knock', 'Every URL under **Protected URLs** is on a different domain, so visitors see this site without a password.'),
                    'link' => 'protection',
                ];
            }
        }

        if ($this->_hasUnusedSiteProtection($settings)) {
            $checks[] = [
                'tone' => 'warn',
                'title' => Craft::t('knock-knock', '{site} isn’t using its own protection settings', ['site' => $statuses[0]['name']]),
                'description' => Craft::t('knock-knock', 'Protection was turned on for this site on its own, which only applies while there’s more than one site. To protect it again, turn on **Protect Site** and set a password. Otherwise, remove its `siteSettings` from project config or the config file.'),
                'link' => 'protection',
            ];
        }

        // Without IP addresses, failed attempts can't be counted, whether or not lockouts are turned on
        if (!$storeUserIps) {
            $checks[] = [
                'tone' => 'warn',
                'title' => Craft::t('knock-knock', 'Lockouts aren’t active'),
                'description' => Craft::t('knock-knock', 'Craft’s `storeUserIps` config setting is off, so failed attempts can’t be counted against an IP address. Turn it on in `config/general.php`.'),
            ];
        }

        if ($proxyClientIp = $this->_getProxyClientIp($ip)) {
            $checks[] = [
                'tone' => 'warn',
                'title' => Craft::t('knock-knock', 'Visitors may all share one IP address'),
                'description' => $settings->useRemoteIp
                    ? Craft::t('knock-knock', '**Use Remote IP** is on, so Knock Knock sees your proxy’s address (`{ip}`) instead of yours (`{clientIp}`). Lockouts and IP rules apply to everyone behind the proxy.', ['ip' => $ip, 'clientIp' => $proxyClientIp])
                    : Craft::t('knock-knock', 'This request came through a proxy that says you’re at `{clientIp}`, but Knock Knock sees `{ip}`. Until Craft trusts the proxy with `trustedHosts` in `config/app.web.php`, lockouts and IP rules apply to everyone behind it.', ['ip' => $ip, 'clientIp' => $proxyClientIp]),
                'link' => $settings->useRemoteIp ? 'security' : null,
            ];
        }

        $literalPasswords = array_column(array_filter($statuses, fn($status) => $status['hasPassword'] && $status['passwordSource'] === 'settings'), 'name');

        if ($literalPasswords) {
            $checks[] = [
                'tone' => 'warn',
                'title' => count($literalPasswords) === count($statuses)
                    ? Craft::t('knock-knock', 'The password is saved in project config')
                    : Craft::t('knock-knock', 'The password for {sites} is saved in project config', ['sites' => implode(', ', $literalPasswords)]),
                'description' => Craft::t('knock-knock', 'It’s committed with your project files. Use an environment variable, such as `$KNOCK_KNOCK_PASSWORD`, instead.'),
                'link' => 'access',
            ];
        }

        if ($settings->getAutomationKey() !== '' && !$settings->getAutomationKeyIps()) {
            $checks[] = [
                'tone' => 'warn',
                'title' => Craft::t('knock-knock', 'The automation key works from any IP address'),
                'description' => Craft::t('knock-knock', 'Anyone with the key can get past the login page from anywhere. List the addresses your tools connect from under **Limit to IPs**.'),
                'link' => 'exceptions',
            ];
        }

        $unprotected = array_column(array_filter($statuses, fn($status) => !$status['enabled']), 'name');

        if ($unprotected) {
            $checks[] = [
                'tone' => 'info',
                'title' => Craft::t('knock-knock', '{sites} {count, plural, =1{isn’t} other{aren’t}} protected', ['sites' => implode(', ', $unprotected), 'count' => count($unprotected)]),
                'description' => Craft::t('knock-knock', '{count, plural, =1{Visitors see it without a password.} other{Visitors see them without a password.}}', ['count' => count($unprotected)]),
                'link' => 'protection',
            ];
        }

        if ($this->_getCpProtection($settings) === Settings::CP_PROTECTION_OFF) {
            $checks[] = [
                'tone' => 'info',
                'title' => Craft::t('knock-knock', 'The control panel isn’t protected'),
                'description' => $settings->getCpProtectionMode() === Settings::CP_PROTECTION_PASSWORD
                    ? Craft::t('knock-knock', 'Anyone can reach Craft’s login page. The password prompt only applies while **Protect Site** is on.')
                    : Craft::t('knock-knock', 'Anyone can reach Craft’s login page.'),
                'link' => 'protection',
            ];
        }

        // The setting and its cookie can differ for each site, so there's a check for each cookie
        $cookieSites = [];

        foreach ($statuses as $status) {
            if ($status['staticCaching']) {
                $cookieSites[$status['staticCacheCookie']][] = $status['name'];
            }
        }

        foreach ($cookieSites as $cookie => $sites) {
            $checks[] = [
                'tone' => 'warn',
                'title' => count($sites) === count($statuses)
                    ? Craft::t('knock-knock', 'Static caching is on')
                    : Craft::t('knock-knock', 'Static caching is on for {sites}', ['sites' => implode(', ', $sites)]),
                'description' => Craft::t('knock-knock', 'Make sure your cache rules vary on the `{cookie}` cookie for every URL, not just protected paths.', ['cookie' => $cookie]),
                'link' => 'caching',
            ];
        }

        $checks[] = $settings->getPreventIndexing()
            ? [
                'tone' => 'good',
                'title' => Craft::t('knock-knock', 'Search engines are asked not to index protected pages'),
                'description' => Craft::t('knock-knock', 'Protected pages and the login page send `X-Robots-Tag: noindex, nofollow`.'),
            ]
            : [
                'tone' => 'warn',
                'title' => Craft::t('knock-knock', 'Protected pages can be indexed'),
                'description' => Craft::t('knock-knock', '**Prevent Indexing** is off, so only the login page asks search engines to stay away.'),
                'link' => 'caching',
            ];

        if ($settings->checkInvalidLogins && $storeUserIps) {
            $lockout = $settings->getLockoutDuration();

            $checks[] = [
                'tone' => 'good',
                'title' => Craft::t('knock-knock', 'Lockouts after {count} failed attempts', ['count' => $settings->maxInvalidLogins]),
                'description' => $lockout
                    ? Craft::t('knock-knock', 'An IP address that fails {count} times in {window} is locked out for {lockout}.', [
                        'count' => $settings->maxInvalidLogins,
                        'window' => DateTimeHelper::humanDuration($settings->getInvalidLoginWindow()),
                        'lockout' => DateTimeHelper::humanDuration($lockout),
                    ])
                    : Craft::t('knock-knock', 'An IP address that fails {count} times in {window} is locked out until those attempts are older than that.', [
                        'count' => $settings->maxInvalidLogins,
                        'window' => DateTimeHelper::humanDuration($settings->getInvalidLoginWindow()),
                    ]),
                'link' => 'security',
            ];
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2, 'good' => 3];
        usort($checks, fn($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return $checks;
    }

    /**
     * Returns the public address a forwarding header gives for this request when it isn't the address Knock Knock
     * uses. That means a proxy sits in front of the site without Craft trusting it, so every visitor behind it
     * shares the proxy's address. Private and reserved addresses are ignored, so local development stays quiet.
     */
    private function _getProxyClientIp(string $ip): ?string
    {
        $userIp = @inet_pton($ip);

        if ($userIp === false) {
            return null;
        }

        $headers = Craft::$app->getRequest()->getHeaders();
        $forwardedIps = [];

        foreach (['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'True-Client-IP'] as $header) {
            foreach (explode(',', (string)$headers->get($header, '')) as $value) {
                $value = trim($value);

                if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                    $forwardedIps[] = $value;
                }
            }
        }

        foreach ($forwardedIps as $forwardedIp) {
            if (inet_pton($forwardedIp) === $userIp) {
                return null;
            }
        }

        foreach ($forwardedIps as $forwardedIp) {
            if (filter_var($forwardedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return $forwardedIp;
            }
        }

        return null;
    }
}
