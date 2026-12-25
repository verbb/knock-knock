<?php
namespace verbb\knockknock\services;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\events\AccessDecisionEvent;
use verbb\knockknock\helpers\AccessTokenHelper;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\AccessCode;
use verbb\knockknock\models\AccessDecision;
use verbb\knockknock\models\Settings;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\models\Site;

use yii\base\InvalidArgumentException;

/**
 * Decides whether the current request may continue, needs the password prompt, or should wait until an action
 * renders a page. This is the single source of truth for the gate; it never redirects or ends the request itself.
 */
class Access extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_ACCESS_DECISION = 'beforeAccessDecision';
    public const EVENT_AFTER_ACCESS_DECISION = 'afterAccessDecision';
    public const AUTOMATION_KEY_HEADER = 'X-Knock-Knock-Key';

    private const URL_RULE_INVALID = -1;
    private const URL_RULE_NO_MATCH = 0;
    private const URL_RULE_MATCH = 1;


    // Public Methods
    // =========================================================================

    /**
     * Returns the decision for the current request. With `$deferActionRequests`, action requests are deferred so
     * the gate can run again if the action renders a site page.
     */
    public function getRequestDecision(bool $deferActionRequests = true): AccessDecision
    {
        // The command line isn't gated, and a handler can expect a web request, such as to read its headers
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return $this->_allow(AccessDecision::REASON_CONSOLE);
        }

        $decision = null;

        // A handler can decide the request itself, such as for a trusted header or another sign-in system
        if ($this->hasEventHandlers(self::EVENT_BEFORE_ACCESS_DECISION)) {
            $event = new AccessDecisionEvent();
            $this->trigger(self::EVENT_BEFORE_ACCESS_DECISION, $event);
            $decision = $event->decision;
        }

        $decision ??= $this->_decide($deferActionRequests);

        if ($this->hasEventHandlers(self::EVENT_AFTER_ACCESS_DECISION)) {
            $event = new AccessDecisionEvent(['decision' => $decision]);
            $this->trigger(self::EVENT_AFTER_ACCESS_DECISION, $event);
            $decision = $event->decision ?? $decision;
        }

        return $decision;
    }

    /**
     * Returns whether a decoded request path is the login page on the current site.
     */
    public function isPromptPath(string $path): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return trim($path, '/') === $this->_normalizePath($settings->getLoginPath());
    }

    /**
     * Returns whether the gate covers a decoded request path on the current site.
     */
    public function isProtectedPath(string $path): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        // Craft can serve a protected page at a path that no rule would match, so keep those paths gated
        if (!$this->isCanonicalPath($path)) {
            return true;
        }

        // An explicitly unprotected URL is public, even when it also matches a protected rule
        if ($settings->getUnprotectedUrls() && $this->_matchesUrlRules($path, $settings->getUnprotectedUrls()) === self::URL_RULE_MATCH) {
            return false;
        }

        // With protected URLs listed, only those are gated. An invalid protected rule keeps the gate on.
        if ($settings->getProtectedUrls() && $this->_matchesUrlRules($path, $settings->getProtectedUrls(), true) === self::URL_RULE_NO_MATCH) {
            return false;
        }

        return true;
    }

    /**
     * Returns whether URL rules can evaluate the decoded request path exactly as Craft will route it.
     *
     * Template routing resolves `.` and `..` segments and backslashes, and URL rules accept a trailing newline,
     * so these paths can render a page whose own path a rule protects.
     */
    public function isCanonicalPath(string $path): bool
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
     * Summarises how a site is protected, and where its main values come from: `config` for the config file,
     * `env` for an environment variable, or `settings` for the control panel. Used by the status command.
     */
    public function getSiteStatus(Site $site): array
    {
        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $sites->setCurrentSite($site);

        try {
            /* @var Settings $settings */
            $settings = KnockKnock::$plugin->getSettings();
            $fileConfig = Craft::$app->getConfig()->getConfigFromFile('knock-knock');
            $sourceOf = function(string $name, mixed $raw) use ($fileConfig, $settings, $site) {
                // The site's own value only applies while the value for every site is off or blank
                $isSiteValue = !$settings->$name && Craft::$app->getIsMultiSite() && isset($settings->siteSettings[$site->handle][$name]);

                if ($isSiteValue ? isset($fileConfig['siteSettings'][$site->handle][$name]) : array_key_exists($name, $fileConfig)) {
                    return 'config';
                }

                return is_string($raw) && str_starts_with($raw, '$') ? 'env' : 'settings';
            };

            $credentials = $settings->getCredentials();
            $enabled = (bool)$settings->getEnabled();
            $hasPassword = (string)$settings->getPassword() !== '';
            $protectedUrls = $settings->getProtectedUrls();

            // A URL rule can be for one site only, so count just those that apply to this one
            $countRules = fn(array $rules) => count(array_filter($rules, fn(string $rule) => $this->_ruleBelongsToCurrentSite($rule)));

            return [
                'site' => $site->handle,
                'enabled' => $enabled,
                'enabledSource' => $sourceOf('enabled', $settings->getEnabled(false)),
                // Only letting allowed IPs in needs no password
                'protected' => $enabled && ($credentials !== [] || $settings->getIpMode() === Settings::IP_MODE_ONLY),
                'credentials' => count($credentials),
                'hasPassword' => $hasPassword,
                'accessCodes' => max(0, count($credentials) - ($hasPassword ? 1 : 0)),
                'passwordSource' => $sourceOf('password', $settings->getPassword(false)),
                'scope' => $protectedUrls ? 'listed URLs' : 'whole site',
                'protectedUrls' => $countRules($protectedUrls),
                'unprotectedUrls' => $countRules($settings->getUnprotectedUrls()),
                'cpProtection' => $settings->getCpProtectionMode(),
                'ipMode' => $settings->getIpMode(),
                'staticCaching' => (bool)$settings->getEnableStaticCaching(),
                'staticCacheCookie' => $settings->getStaticCacheCookieName(),
                'lockouts' => $settings->checkInvalidLogins && Craft::$app->getConfig()->getGeneral()->storeUserIps,
                'automationKey' => $settings->getAutomationKey() !== '',
            ];
        } finally {
            $sites->setCurrentSite($originalSite);
        }
    }

    /**
     * Returns whether the visitor can see protected pages on the current site, through a code, an exemption, or
     * because protection is off. This doesn't depend on whether the current page is protected.
     */
    public function hasAccess(): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $request = Craft::$app->getRequest();

        if (!$settings->getEnabled() || $request->getIsConsoleRequest() || $request->getToken() !== null || Craft::$app->getUser()->getIdentity()) {
            return true;
        }

        if ($this->_hasAutomationKey($settings)) {
            return true;
        }

        $ipAccessStatus = IpHelper::getAccessStatus(IpHelper::getUserIp(), $settings->getAllowIps(), $settings->getDenyIps());
        $ipMode = $settings->getIpMode();

        if ($ipAccessStatus === IpHelper::ACCESS_ALLOWED && $ipMode !== Settings::IP_MODE_PASSWORD) {
            return true;
        }

        if (($ipAccessStatus !== IpHelper::ACCESS_ALLOWED && $ipMode !== Settings::IP_MODE_BYPASS) || $ipAccessStatus === IpHelper::ACCESS_DENIED) {
            return false;
        }

        return $this->hasValidAccessCookie();
    }

    /**
     * Returns whether the visitor's IP address is in Allow IPs.
     */
    public function isAllowedIp(): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return IpHelper::ipInCidrList(IpHelper::getUserIp(), $settings->getAllowIps());
    }

    /**
     * Returns whether the visitor may use the password prompt. With an IP mode other than the default, only
     * allowed IPs can.
     */
    public function canUsePrompt(): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return $settings->getIpMode() === Settings::IP_MODE_BYPASS || $this->isAllowedIp();
    }

    /**
     * Returns whether the request carries a valid access cookie for the current site and mode.
     */
    public function hasValidAccessCookie(): bool
    {
        return $this->getAccessCodeFromCookie() !== null;
    }

    /**
     * Returns the credential the request's access cookie was issued for, if it's still valid.
     */
    public function getAccessCodeFromCookie(): ?AccessCode
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $credentials = $settings->getCredentials();

        if (!$credentials) {
            return null;
        }

        if ($settings->getEnableStaticCaching()) {
            return AccessTokenHelper::validateStaticForCodes($credentials, $settings->getStaticCacheCookieName());
        }

        return AccessTokenHelper::validateForCodes($credentials, $settings->getCookieDuration());
    }


    // Private Methods
    // =========================================================================

    private function _decide(bool $deferActionRequests): AccessDecision
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        $request = Craft::$app->getRequest();

        // An allowed-IPs-only control panel is hidden from everyone else, signed-in users included, whether or not
        // the site itself is protected
        if ($request->getIsCpRequest() && $settings->getCpProtectionMode() === Settings::CP_PROTECTION_ALLOWED_IPS_ONLY) {
            return $this->isAllowedIp() ? $this->_allow(AccessDecision::REASON_ALLOWED_IP) : $this->_deny();
        }

        if (!$settings->getEnabled()) {
            return $this->_allow(AccessDecision::REASON_DISABLED);
        }

        if ($this->_isResourceRequest()) {
            return $this->_allow(AccessDecision::REASON_UNGATED_REQUEST);
        }

        // Craft has already decoded the request path, so its punctuation is not a query or fragment
        $currentPath = trim($request->getPathInfo(), '/');
        $user = Craft::$app->getUser()->getIdentity();

        // Craft validates tokens before exposing them, so a token request is a genuine preview or share link
        if ($request->getToken() !== null) {
            return $this->_allow(AccessDecision::REASON_TOKEN, $currentPath);
        }

        // Action responses stay available, but a site page an action renders must run the gate again
        if ($deferActionRequests && $request->getIsActionRequest()) {
            return new AccessDecision([
                'outcome' => AccessDecision::OUTCOME_DEFER,
                'reason' => AccessDecision::REASON_ACTION,
            ]);
        }

        if ($user && ($request->getIsLivePreview() || $request->getIsPreview())) {
            return $this->_allow(AccessDecision::REASON_PREVIEW, $currentPath);
        }

        // Signed-in users and requests other than site pages pass, except the control panel when it's protected.
        // Signed-in users are still challenged on a protected control panel.
        if ((!$request->getIsSiteRequest() || $user) && !($settings->getCpProtectionMode() === Settings::CP_PROTECTION_PASSWORD && $request->getIsCpRequest())) {
            if ($user && $request->getIsSiteRequest()) {
                return $this->_allow(AccessDecision::REASON_SIGNED_IN, $currentPath);
            }

            return $this->_allow(AccessDecision::REASON_UNGATED_REQUEST);
        }

        // Test runners, monitors and other tools can send the automation key instead of a cookie
        if ($this->_hasAutomationKey($settings)) {
            return $this->_allow(AccessDecision::REASON_AUTOMATION_KEY, $currentPath);
        }

        // The prompt and Craft's account routes stay reachable, but only at their exact paths on the site. The
        // control panel's own paths can share them, such as `login`.
        $isCpRequest = $request->getIsCpRequest();

        if (!$isCpRequest && $this->isPromptPath($currentPath)) {
            return $this->_allow(AccessDecision::REASON_PROMPT_PATH);
        }

        if (!$isCpRequest && $this->_isCraftAccountPath($currentPath)) {
            return $this->_allow(AccessDecision::REASON_ACCOUNT_PATH);
        }

        // URL rules describe site paths, so a protected control panel is always gated
        $protectedPath = $isCpRequest || $this->isProtectedPath($currentPath);

        $ipAccessStatus = IpHelper::getAccessStatus(IpHelper::getUserIp(), $settings->getAllowIps(), $settings->getDenyIps());
        $ipMode = $settings->getIpMode();

        // Allowed IPs skip the password, unless they must also enter it
        if ($ipAccessStatus === IpHelper::ACCESS_ALLOWED && $ipMode !== Settings::IP_MODE_PASSWORD) {
            return $this->_allow(AccessDecision::REASON_ALLOWED_IP, $currentPath);
        }

        // When only allowed IPs may reach protected pages, everyone else gets a 404 rather than the prompt
        if ($ipAccessStatus !== IpHelper::ACCESS_ALLOWED && $ipMode !== Settings::IP_MODE_BYPASS) {
            return $protectedPath ? $this->_deny() : $this->_allow(AccessDecision::REASON_UNPROTECTED_PATH);
        }

        // A denied IP can't use a cookie it was given before being denied
        if ($ipAccessStatus !== IpHelper::ACCESS_DENIED && $this->hasValidAccessCookie()) {
            // Only the opt-in static cookie can safely distinguish protected cached responses, and only at URLs
            // a static cache rule can be relied on to key on the cookie
            $cacheable = !$isCpRequest && $settings->getEnableStaticCaching() && $this->_isCacheableUrl($currentPath, $settings);

            return $this->_allow(AccessDecision::REASON_ACCESS_COOKIE, $currentPath, $cacheable);
        }

        if (!$protectedPath) {
            return $this->_allow(AccessDecision::REASON_UNPROTECTED_PATH);
        }

        return new AccessDecision([
            'outcome' => AccessDecision::OUTCOME_CHALLENGE,
            'reason' => AccessDecision::REASON_PROTECTED_PATH,
            'protectedPath' => true,
            'preventCaching' => true,
            // With static caching, the prompt is shown at the protected URL itself so it can be cached for
            // visitors without the access cookie, rather than redirecting and storing the URL in the session
            'promptInPlace' => $settings->getEnableStaticCaching() && $request->getIsSiteRequest() && $request->getIsGet() && !$request->getIsActionRequest(),
        ]);
    }

    private function _deny(): AccessDecision
    {
        return new AccessDecision([
            'outcome' => AccessDecision::OUTCOME_DENY,
            'reason' => AccessDecision::REASON_IP_NOT_ALLOWED,
            'preventCaching' => true,
        ]);
    }

    /**
     * Allows the request. Pass the path whenever the request might be for a protected page, which must not be
     * indexed, and must not be cached unless a static cache rule keys on the access cookie (`$cacheable`).
     */
    private function _allow(string $reason, ?string $currentPath = null, bool $cacheable = false): AccessDecision
    {
        // URL rules describe site paths, so a control panel page always counts as protected
        $protectedPath = $currentPath !== null && (Craft::$app->getRequest()->getIsCpRequest() || $this->isProtectedPath($currentPath));

        return new AccessDecision([
            'outcome' => AccessDecision::OUTCOME_ALLOW,
            'reason' => $reason,
            'protectedPath' => $protectedPath,
            'preventCaching' => $protectedPath && !$cacheable,
        ]);
    }

    /**
     * Returns whether a static cache can store a cookie holder's response under the request URL.
     *
     * A cache rule that keys on the access cookie can cover only some paths, so a protected response is cacheable
     * only at the URL such a rule would match. Craft also serves a page at its `p` query parameter, at repeated or
     * encoded slashes, and at other letter cases or database-equivalent paths, and a path-scoped rule could store
     * those under a key without the cookie.
     */
    private function _isCacheableUrl(string $currentPath, Settings $settings): bool
    {
        if (!$this->isCanonicalPath($currentPath) || !$this->_isCanonicalUrl($currentPath)) {
            return false;
        }

        // The path must match a protected rule as written, not through letter case or an equivalent element URI
        $protectedUrls = $settings->getProtectedUrls();

        return !$protectedUrls || $this->_matchesUrlRules($currentPath, $protectedUrls, false, true) === self::URL_RULE_MATCH;
    }

    /**
     * Returns whether the request URL is the one Craft generates for the path, so its path can be compared to a
     * cache rule as written.
     */
    private function _isCanonicalUrl(string $currentPath): bool
    {
        $request = Craft::$app->getRequest();
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        // The URL the browser and any cache in front of the site saw. Not `getUrl()`, which an `X-Rewrite-Url`
        // header can replace when Craft trusts every host, as it does by default.
        $requestUri = $_SERVER['REQUEST_URI'] ?? null;
        $urlPath = (string)parse_url(is_string($requestUri) ? $requestUri : $request->getUrl(), PHP_URL_PATH);

        // An encoded ASCII character, such as `%2F`, can stand in for a slash or letter a cache rule matches on. The
        // rare page whose URL needs one, such as for a space, just isn't cached.
        if (str_contains($urlPath, '//') || preg_match('/%[0-7][0-9a-f]/i', $urlPath)) {
            return false;
        }

        // Pagination segments are part of the URL but not of the path Craft gives the gate
        $path = $currentPath;
        $pageTrigger = $generalConfig->getPageTrigger();

        if ($request->getPageNum() > 1 && !str_starts_with($pageTrigger, '?')) {
            $path .= ($path !== '' ? '/' : '') . $pageTrigger . $request->getPageNum();
        }

        // Comparing the URL path rules out a path parameter that overrides it. Sites without pretty URLs give the
        // path in that parameter, so there it must match too. Web server rewrites can add it to every request.
        $url = UrlHelper::siteUrl($path);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $expectedParam = $query[$generalConfig->pathParam] ?? null;

        if ($expectedParam !== null && $request->getQueryParam($generalConfig->pathParam) !== $expectedParam) {
            return false;
        }

        return trim(rawurldecode($urlPath), '/') === trim(rawurldecode((string)parse_url($url, PHP_URL_PATH)), '/');
    }

    /**
     * Returns whether the request carries the automation key, from an IP address it's allowed from.
     */
    private function _hasAutomationKey(Settings $settings): bool
    {
        $key = $settings->getAutomationKey();
        $submitted = Craft::$app->getRequest()->getHeaders()->get(self::AUTOMATION_KEY_HEADER);

        if ($key === '' || !is_string($submitted) || !Craft::$app->getSecurity()->compareString($key, $submitted)) {
            return false;
        }

        $ips = $settings->getAutomationKeyIps();

        return !$ips || IpHelper::ipInCidrList(IpHelper::getUserIp(), $ips);
    }

    /**
     * Matches a path against URL rules. Regex rules ignore letter case unless `$matchCase` is set. With
     * `$matchEquivalentPaths`, exact rules also ignore letter case, and a path matches when it reaches the same
     * element as a rule.
     */
    private function _matchesUrlRules(string $currentPath, array $rules, bool $matchEquivalentPaths = false, bool $matchCase = false): int
    {
        $canonicalPath = false;
        $exactRulePaths = [];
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

                $fullPathPattern = $this->_urlRulePattern($this->_matchLeadingSlashes($rulePath), true, $matchCase);
                $match = $this->_matchUrlRule($fullPathPattern, $currentPath);

                // A database-equivalent URL can route to a protected element without matching its regex.
                // Use Craft's cached routing result so site, headless and route-less element handling agree.
                if ($match === self::URL_RULE_NO_MATCH && $matchEquivalentPaths) {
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

            if ($currentPath === $rulePath || ($matchEquivalentPaths && mb_strtolower($currentPath) === mb_strtolower($rulePath))) {
                return self::URL_RULE_MATCH;
            }

            if ($matchEquivalentPaths) {
                $exactRulePaths[] = $rulePath;
            }
        }

        // Check every exact protected rule against the requested element in one lookup, rather than one per rule
        if ($exactRulePaths && $this->_pathResolvesToElementAt($currentPath, $exactRulePaths)) {
            return self::URL_RULE_MATCH;
        }

        return $result;
    }

    /**
     * Returns whether the request path and any of the rule paths are URIs of the same element on the current site.
     */
    private function _pathResolvesToElementAt(string $currentPath, array $rulePaths): bool
    {
        // MySQL's default Craft collations can treat more than letter case as equivalent.
        if (!Craft::$app->getDb()->getIsMysql()) {
            return false;
        }

        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $toUri = fn(string $path) => $path === '' ? Element::HOMEPAGE_URI : $path;

        $elementId = $this->_createElementUriQuery($siteId)
            ->andWhere(['elements_sites.uri' => $toUri($currentPath)])
            ->scalar();

        if (!$elementId) {
            return false;
        }

        // The element's own URI on this site decides equivalence, using the same collation Craft routes with
        return $this->_createElementUriQuery($siteId)
            ->andWhere([
                'elements.id' => $elementId,
                'elements_sites.uri' => array_values(array_unique(array_map($toUri, $rulePaths))),
            ])
            ->exists();
    }

    /**
     * Mirrors the element lookup in `Elements::getElementByUri()` for live, enabled elements, selecting only the ID.
     */
    private function _createElementUriQuery(int $siteId): Query
    {
        return (new Query())
            ->select(['elements.id'])
            ->from(['elements' => Table::ELEMENTS])
            ->innerJoin(['elements_sites' => Table::ELEMENTS_SITES], '[[elements_sites.elementId]] = [[elements.id]]')
            ->where([
                'elements.draftId' => null,
                'elements.revisionId' => null,
                'elements.dateDeleted' => null,
                'elements.enabled' => true,
                'elements.archived' => false,
                'elements_sites.siteId' => $siteId,
                'elements_sites.enabled' => true,
            ]);
    }

    /**
     * Lets a slash at the start of a regex rule match the start of the path, as paths are compared without their leading
     * slash. The slash isn't always the rule's first character, such as in `^/members/(.*)$` or `(/blog|/news)`.
     */
    private function _matchLeadingSlashes(string $rulePath): string
    {
        // Split into escaped characters, character classes, options such as `(?i)`, starts of groups, and the rest
        preg_match_all('/\\\\.|\[\^?\]?(?:\[:\^?\w+:\]|\\\\.|[^\]\\\\])*\]|\(\?[a-z-]+\)|\((?:\?(?:<?[=!]|[a-z-]*:|P?<\w+>|[>|]))?|./is', $rulePath, $matches);
        $tokens = $matches[0];

        // A lookbehind could read the slash that isn't there
        if (preg_grep('/^\(\?<[=!]$/', $tokens)) {
            return $rulePath;
        }

        $atStart = true;

        // Whether each open group's alternatives are at the start
        $groups = [true];

        foreach ($tokens as $i => $token) {
            if ($token === '|') {
                $atStart = end($groups);
            } elseif ($token === ')' && count($groups) > 1) {
                // An optional group can be skipped
                $atStart = array_pop($groups) && in_array($tokens[$i + 1] ?? '', ['?', '*'], true);
            } elseif (preg_match('/^\(\?[=!]$/', $token)) {
                // Leave slashes in and after a lookahead alone, as an exclusion would cover more or less than it does now
                $groups[] = $atStart = false;
            } elseif ($token[0] === '(' && !str_ends_with($token, ')')) {
                $groups[] = $atStart;
            } elseif ($token !== '^' && $token[0] !== '(') {
                if ($atStart && ($token === '/' || $token === '\\/')) {
                    $tokens[$i] = '(?>/|\\A)';
                }

                // A quantifier belongs to what's before it
                $atStart = $atStart && in_array($token, ['?', '*'], true);
            }
        }

        return implode('', $tokens);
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

    /**
     * Returns the regex for a rule. It matches characters rather than bytes, so accented letters in a path work.
     */
    private function _urlRulePattern(string $rulePath, bool $fullPath = false, bool $matchCase = false): ?string
    {
        foreach (['`', '~', '#', '%', '!', '@', ';', '=', ':', ','] as $delimiter) {
            if (!str_contains($rulePath, $delimiter)) {
                $expression = $fullPath ? '\\A(?:' . $rulePath . ')\\z' : $rulePath;

                return $delimiter . $expression . $delimiter . ($matchCase ? 'u' : 'iu');
            }
        }

        return null;
    }

    /**
     * Returns whether Craft will send a control panel resource for the request, publishing it first if it isn't on this
     * server yet. For one that doesn't exist, Craft shows the site's error page, which must stay behind the gate.
     */
    private function _isResourceRequest(): bool
    {
        $resourceBasePath = parse_url((string)Craft::getAlias(Craft::$app->getConfig()->getGeneral()->resourceBaseUrl), PHP_URL_PATH);
        $path = '/' . Craft::$app->getRequest()->getFullPath();

        // Craft 5.9.15 added the lookup that Craft itself uses
        if (!is_string($resourceBasePath) || $resourceBasePath === '' || !str_starts_with($path, $resourceBasePath . '/') || !method_exists(App::class, 'resourcePathByUri')) {
            return false;
        }

        try {
            return is_file(App::resourcePathByUri(substr($path, strlen($resourceBasePath) + 1)));
        } catch (InvalidArgumentException) {
            return false;
        }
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
        // `parse_url()` can replace some bytes of accented letters, depending on the server's locale
        $url = (string)preg_replace_callback('/[\x80-\xFF]+/', fn(array $match) => rawurlencode($match[0]), $url);

        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path)) {
            // A URL rule that's only a host, such as `https://example.com` or `@web`, is the home page
            $path = $relativeToSite && is_string(parse_url($url, PHP_URL_HOST)) ? '' : $url;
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
}
