<?php
namespace verbb\knockknock;

use verbb\knockknock\base\PluginTrait;
use verbb\knockknock\controllers\DefaultController;
use verbb\knockknock\helpers\AccessTokenHelper;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\helpers\ReturnUrlHelper;
use verbb\knockknock\models\Settings;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\events\CancelableEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\TemplateEvent;
use craft\helpers\UrlHelper;
use craft\services\Plugins;
use craft\web\Application;
use craft\web\Response;
use craft\web\UrlManager;
use craft\web\View;

use yii\base\Event;

class KnockKnock extends Plugin
{
    // Constants
    // =========================================================================

    private const URL_RULE_INVALID = -1;
    private const URL_RULE_NO_MATCH = 0;
    private const URL_RULE_MATCH = 1;


    // Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.1.3';
    public string $minVersionRequired = '1.2.16';

    private bool $_testAccessAfterAction = false;


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            $this->_registerSiteRoutes();
            $this->_registerSiteEvents();
        }

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
        }

        // Defer most setup tasks until Craft is fully initialized:
        Craft::$app->onInit(function() {
            $this->_testAccess();
        });
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('knock-knock/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _testAccess(bool $allowActionRequests = true): void
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        // Only care if the plugin is enabled
        if (!$settings->getEnabled()) {
            return;
        }

        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();
        $token = $request->getToken();

        // Console requests and cross-site preview tokens remain outside the gate.
        if ($request->getIsConsoleRequest()) {
            return;
        }

        if ($token !== null) {
            $this->_preventStaticCaching($settings);

            return;
        }

        // Action responses stay available, but a later site-page render must run the gate again.
        if ($allowActionRequests && $request->getIsActionRequest()) {
            $this->_testAccessAfterAction = true;

            return;
        }

        // Live Preview requests are fine, but only for authenticated users
        if ($user && ($request->getIsLivePreview() || $request->getIsPreview())) {
            $this->_preventStaticCaching($settings);

            return;
        }

        // Only site requests are blocked and for guests
        if (!$request->getIsSiteRequest() || $user) {
            // Only CP requests are blocked if we're checking against that
            if ($settings->getEnableCpProtection() && $request->getIsCpRequest()) {
                // We want to show the login screen
            } else {
                if ($user && $request->getIsSiteRequest()) {
                    $this->_preventStaticCaching($settings);
                }

                return;
            }
        }

        // Craft has already decoded the request path; its punctuation is not a query or fragment.
        $currentPath = trim($request->getPathInfo(), '/');
        $loginPath = $this->_normalizePath($settings->getLoginPath());
        $isCpRequest = $request->getIsCpRequest();

        // Challenge and account routes remain reachable, but their URL in a query string grants nothing. They're
        // site paths, and control panel paths can share them, such as `login`.
        if (!$isCpRequest && ($currentPath === $loginPath || $this->_isCraftAccountPath($currentPath))) {
            return;
        }

        $ipAddress = IpHelper::getUserIp();
        $ipAccessStatus = IpHelper::getAccessStatus($ipAddress, $settings->getAllowIps(), $settings->getDenyIps());

        if ($ipAccessStatus === IpHelper::ACCESS_ALLOWED) {
            $this->_preventStaticCaching($settings);

            return;
        }

        $accessPassword = $settings->getPassword();

        if ($ipAccessStatus !== IpHelper::ACCESS_DENIED && $accessPassword !== '' && $this->_hasValidAccessCookie($settings, $accessPassword)) {
            // Only the opt-in static cookie can safely distinguish protected cached responses, and only at
            // paths a static cache rule can be relied on to key on the cookie.
            if ($isCpRequest || !$settings->getEnableStaticCaching() || !$this->_isCanonicalPath($currentPath)) {
                $this->_preventStaticCaching($settings);
            }

            return;
        }

        // URL rules describe site paths, so a protected control panel is always gated
        if (!$isCpRequest && !$this->_isProtectedPath($currentPath, $settings)) {
            return;
        }

        // When static caching is enabled, show the prompt at the protected URL itself, rather than redirecting
        // and storing the URL in the session, so it can be cached for visitors without the access cookie
        if ($settings->getEnableStaticCaching() && $request->getIsSiteRequest() && $request->getIsGet() && !$request->getIsActionRequest()) {
            /* @var DefaultController $controller */
            $controller = $this->createControllerByID('default');
            $response = $controller->renderPrompt(ReturnUrlHelper::sanitize($request->getUrl()));
            Craft::$app->end(0, $response);

            return;
        }

        // Images, scripts and the browser's favicon request can reach Craft while the prompt is open. Only a page
        // navigation sets where the visitor returns to, so they don't land on an asset after entering the password.
        if ($request->getIsSiteRequest() && $this->_isPageNavigation()) {
            ReturnUrlHelper::store($request->getUrl());
        }

        Craft::$app->getResponse()->setNoCacheHeaders();
        Craft::$app->getResponse()->redirect(UrlHelper::siteUrl($settings->getLoginPath()));
        Craft::$app->end();
    }

    private function _isPageNavigation(): bool
    {
        $request = Craft::$app->getRequest();
        $destination = $request->getHeaders()->get('Sec-Fetch-Dest');

        // Modern browsers say what a request is for
        if (is_string($destination) && $destination !== '') {
            return in_array($destination, ['document', 'iframe', 'frame'], true);
        }

        if (preg_match('/\.(ico|png|jpe?g|gif|svg|webp|avif|css|js|mjs|map|json|xml|txt|woff2?|ttf|eot|mp4|webm|mp3|pdf)$/i', $request->getPathInfo())) {
            return false;
        }

        $accept = $request->getHeaders()->get('Accept');

        return !is_string($accept) || $accept === '' || str_contains($accept, 'text/html') || str_contains($accept, '*/*');
    }

    private function _hasValidAccessCookie(Settings $settings, string $accessPassword): bool
    {
        if ($settings->getEnableStaticCaching()) {
            return AccessTokenHelper::validateStatic($accessPassword, $settings->getStaticCacheCookieName());
        }

        return AccessTokenHelper::validate($accessPassword, $settings->getCookieDuration());
    }

    private function _isProtectedPath(string $currentPath, Settings $settings): bool
    {
        // Craft can serve a protected page at a path that no rule would match, so keep those paths gated
        if (!$this->_isCanonicalPath($currentPath)) {
            return true;
        }

        // Check if the requested URL is explicitly unprotected. If yes, allow the request.
        if ($settings->getUnprotectedUrls()) {
            if ($this->_matchesUrlRules($currentPath, $settings->getUnprotectedUrls()) === self::URL_RULE_MATCH) {
                return false;
            }
        }

        // Check to see if we're watching only specific URLs. By default, protect everything though
        if ($settings->getProtectedUrls()) {
            if ($this->_matchesUrlRules($currentPath, $settings->getProtectedUrls(), true) === self::URL_RULE_NO_MATCH) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns whether URL rules can evaluate the decoded request path exactly as Craft will route it.
     *
     * Template routing resolves `.` and `..` segments and backslashes, and URL rules accept a trailing
     * newline, so these paths can render a page whose own path a rule protects.
     */
    private function _isCanonicalPath(string $path): bool
    {
        if (preg_match('/[\\x00-\\x1F\\x7F\\\\]/', $path)) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Keeps protected responses out of shared caches in default mode and when access bypasses the
     * static cookie. Public URLs retain their existing cache policy in either mode.
     */
    private function _preventStaticCaching(Settings $settings): void
    {
        $request = Craft::$app->getRequest();
        $currentPath = trim($request->getPathInfo(), '/');

        // URL rules describe site paths, so a control panel page always counts as protected
        if ($request->getIsCpRequest() || $this->_isProtectedPath($currentPath, $settings)) {
            $response = Craft::$app->getResponse();
            $response->setNoCacheHeaders();

            // Set them again once the response is prepared, as a plugin such as Blitz can replace them later
            $response->on(Response::EVENT_AFTER_PREPARE, function() use ($response) {
                $response->setNoCacheHeaders();
            });
        }
    }

    /**
     * Returns whether the request is for a protected page that Knock Knock serves to someone with access, or
     * shows the prompt at. Paths the gate always leaves open, such as the login path, aren't included.
     */
    private function _isProtectedRequest(): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        if (!$settings->getEnabled()) {
            return false;
        }

        $currentPath = trim(Craft::$app->getRequest()->getPathInfo(), '/');

        if ($currentPath === $this->_normalizePath($settings->getLoginPath()) || $this->_isCraftAccountPath($currentPath)) {
            return false;
        }

        return $this->_isProtectedPath($currentPath, $settings);
    }

    private function _matchesUrlRules(string $currentPath, array $rules, bool $caseInsensitive = false): int
    {
        $elementIds = [];
        $canonicalPath = false;
        $result = self::URL_RULE_NO_MATCH;

        foreach ($rules as $rule) {
            if (!$this->_ruleBelongsToCurrentSite($rule)) {
                continue;
            }

            $rulePath = $this->_normalizePath($rule, true);

            // Preserve the plugin's established convention that rules containing `(` are regexes.
            if (str_contains($rulePath, '(')) {
                // Once recognised as a regex, retain query/fragment characters as expression syntax.
                // Start from the original rule so encoded paths are still decoded only once.
                $rulePath = $this->_normalizePath(str_replace(['?', '#'], ['%3F', '%23'], $rule), true);
                $pattern = $this->_urlRulePattern($rulePath);

                // Validate the configured expression before placing it inside the full-path wrapper.
                // Otherwise, unmatched grouping syntax could escape the wrapper and restore substring matching.
                if ($pattern === null || @preg_match($pattern, '') === false) {
                    $result = self::URL_RULE_INVALID;
                    Craft::warning("Knock Knock could not evaluate the URL regular expression “{$rulePath}”.", __METHOD__);

                    continue;
                }

                $fullPathPattern = $this->_urlRulePattern($rulePath, true);
                $match = $this->_matchUrlRule($fullPathPattern, $currentPath);

                // A database-equivalent URL can route to a protected element without matching its regex.
                // Use Craft's cached routing result so site, headless and route-less element handling agree.
                if ($match === self::URL_RULE_NO_MATCH && $caseInsensitive) {
                    if ($canonicalPath === false) {
                        $element = Craft::$app->getUrlManager()->getMatchedElement();
                        $canonicalPath = $element ? $element->uri : null;

                        if ($canonicalPath === Element::HOMEPAGE_URI) {
                            $canonicalPath = '';
                        } elseif ($canonicalPath !== null) {
                            // Compare the canonical URL exactly as we compare a direct request for it.
                            $canonicalPath = trim(rawurldecode($canonicalPath), '/');
                        }
                    }

                    if ($canonicalPath !== null && $canonicalPath !== $currentPath) {
                        $match = $this->_matchUrlRule($fullPathPattern, $canonicalPath);
                    }
                }

                if ($match === self::URL_RULE_MATCH) {
                    return self::URL_RULE_MATCH;
                }

                if ($match === self::URL_RULE_INVALID) {
                    $result = self::URL_RULE_INVALID;
                    Craft::warning("Knock Knock could not evaluate the URL regular expression “{$rulePath}”.", __METHOD__);
                }

                continue;
            }

            if ($currentPath === $rulePath || ($caseInsensitive && mb_strtolower($currentPath) === mb_strtolower($rulePath))) {
                return self::URL_RULE_MATCH;
            }

            if ($caseInsensitive && $this->_pathsResolveToSameElement($currentPath, $rulePath, $elementIds)) {
                return self::URL_RULE_MATCH;
            }
        }

        return $result;
    }

    private function _matchUrlRule(string $pattern, string $path): int
    {
        $match = @preg_match($pattern, $path, $matches, PREG_OFFSET_CAPTURE);

        if ($match === false) {
            return self::URL_RULE_INVALID;
        }

        if ($match === 1) {
            [$matchedPath, $offset] = $matches[0];

            // PCRE control verbs can report success before the closing anchor is evaluated.
            if ($offset === 0 && strlen($matchedPath) === strlen($path)) {
                return self::URL_RULE_MATCH;
            }
        }

        return self::URL_RULE_NO_MATCH;
    }

    private function _urlRulePattern(string $rulePath, bool $fullPath = false): ?string
    {
        foreach (['`', '~', '#', '%', '!', '@', ';', '=', ':', ','] as $delimiter) {
            if (!str_contains($rulePath, $delimiter)) {
                $expression = $fullPath ? '\\A(?:' . $rulePath . ')\\z' : $rulePath;

                return $delimiter . $expression . $delimiter . 'i';
            }
        }

        return null;
    }

    private function _pathsResolveToSameElement(string $currentPath, string $rulePath, array &$elementIds): bool
    {
        // MySQL's default Craft collations can treat more than letter case as equivalent.
        if (!Craft::$app->getDb()->getIsMysql()) {
            return false;
        }

        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $currentElementId = $this->_elementIdForPath($currentPath, $siteId, $elementIds);

        if (!$currentElementId) {
            return false;
        }

        $ruleElementId = $this->_elementIdForPath($rulePath, $siteId, $elementIds);

        return $currentElementId === $ruleElementId;
    }

    private function _elementIdForPath(string $path, int $siteId, array &$elementIds): ?int
    {
        if (!array_key_exists($path, $elementIds)) {
            $elementIds[$path] = Craft::$app->getElements()->getElementByUri($path, $siteId, true)?->id;
        }

        return $elementIds[$path];
    }

    private function _isCraftAccountPath(string $currentPath): bool
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $paths = [
            $generalConfig->getLoginPath(),
            $generalConfig->getSetPasswordPath(),
            $generalConfig->getVerifyEmailPath(),
        ];

        foreach ($paths as $path) {
            if (is_string($path) && $currentPath === $this->_normalizePath($path)) {
                return true;
            }
        }

        return false;
    }

    private function _ruleBelongsToCurrentSite(string $rule): bool
    {
        $ruleHost = parse_url($rule, PHP_URL_HOST);

        if ($ruleHost === null) {
            return true;
        }

        $siteHost = parse_url(UrlHelper::siteUrl(), PHP_URL_HOST);

        return is_string($siteHost) && strcasecmp($ruleHost, $siteHost) === 0;
    }

    private function _normalizePath(string $url, bool $relativeToSite = false): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path)) {
            $path = $url;
        }

        $path = trim(rawurldecode($path), '/');

        if ($relativeToSite && parse_url($url, PHP_URL_HOST) !== null) {
            $sitePath = trim((string)parse_url(UrlHelper::siteUrl(), PHP_URL_PATH), '/');

            if ($sitePath !== '' && ($path === $sitePath || str_starts_with($path, $sitePath . '/'))) {
                $path = ltrim(substr($path, strlen($sitePath)), '/');
            }
        }

        return $path;
    }

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules = array_merge($event->rules, [
                'knock-knock/settings' => 'knock-knock/settings/index',
                'knock-knock/settings/<settingsNavItem:{handle}>' => 'knock-knock/settings/index',
            ]);
        });
    }

    private function _registerSiteRoutes(): void
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $loginPath = $settings->getLoginPath();

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) use ($loginPath) {
            $event->rules = array_merge($event->rules, [
                $loginPath => 'knock-knock/default/ask',
            ]);
        });
    }

    private function _registerSiteEvents(): void
    {
        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, function(TemplateEvent $event) {
            if (!$this->_testAccessAfterAction || $event->templateMode !== View::TEMPLATE_MODE_SITE) {
                return;
            }

            // Consume the deferred check before enforcement so nested rendering cannot repeat it.
            $this->_testAccessAfterAction = false;
            $this->_testAccess(false);
        });

        // Blitz saves pages whatever their cache headers say, and its stored copies can be served without PHP, so
        // it must never store a protected page. Its cache also can't vary on the access cookie. The class is named
        // as a string so Blitz isn't a dependency.
        $blitzCacheRequest = 'putyourlightson\blitz\services\CacheRequestService';

        foreach (['isCacheableRequest', 'beforeSaveAndPrepareResponse'] as $eventName) {
            Event::on($blitzCacheRequest, $eventName, function(CancelableEvent $event) {
                if ($this->_isProtectedRequest()) {
                    $event->isValid = false;
                }
            });
        }
    }
}
