<?php
namespace verbb\knockknock\controllers;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\AccessTokenHelper;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\helpers\ReturnUrlHelper;
use verbb\knockknock\models\AccessCode;
use verbb\knockknock\models\Settings;

use Craft;
use craft\web\Controller;

use yii\web\Cookie;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class DefaultController extends Controller
{
    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['ask', 'answer', 'logout'];


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        // Craft lets people sign in to the control panel while the system is off, so its prompt has to work then too
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->allowAnonymous = [
                'ask' => self::ALLOW_ANONYMOUS_LIVE,
                'answer' => self::ALLOW_ANONYMOUS_LIVE | self::ALLOW_ANONYMOUS_OFFLINE,
                'logout' => self::ALLOW_ANONYMOUS_LIVE,
            ];
        }

        parent::init();
    }

    public function actionAsk(): Response
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        // Don't show a convincing prompt on a site that isn't protected, such as production, or to an IP that
        // may only reach the site from an allowed address
        if (!$settings->getEnabled() || !KnockKnock::$plugin->getAccess()->canUsePrompt()) {
            throw new NotFoundHttpException();
        }

        // A login link from a template can say where to return to. It's limited to this site like any return URL.
        $returnUrl = $this->request->getQueryParam('return');

        if (is_string($returnUrl) && $returnUrl !== '') {
            if ($settings->getEnableStaticCaching()) {
                return $this->renderPrompt(ReturnUrlHelper::sanitize($returnUrl));
            }

            ReturnUrlHelper::store($returnUrl);
        }

        return $this->renderPrompt($this->_getPromptRedirect($settings));
    }

    /**
     * Ends the visitor's Knock Knock access on the current site, leaving their Craft session and other sites
     * alone, then returns them to a URL on this site.
     */
    public function actionLogout(): Response
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $cookies = $this->response->getCookies();

        foreach ([AccessTokenHelper::getCookieName(), $settings->getStaticCacheCookieName()] as $name) {
            $cookies->remove(new Cookie(Craft::cookieConfig(['name' => $name])));
        }

        $this->response->setNoCacheHeaders();

        return $this->redirect(ReturnUrlHelper::sanitize($this->request->getQueryParam('return')));
    }

    /**
     * Renders the password prompt, for a visitor who should be returned to the given URL once they’ve entered
     * the password.
     *
     * @internal
     */
    public function renderPrompt(string $redirect): Response
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        $template = $this->_getPromptTemplate($settings);

        return $this->renderTemplate($template, [
            'redirect' => $redirect,
        ], $this->getView()->getTemplateMode());
    }

    public function actionAnswer(): Response
    {
        $this->requirePostRequest();

        $data = [];

        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        if (!$settings->getEnabled() || !KnockKnock::$plugin->getAccess()->canUsePrompt()) {
            throw new NotFoundHttpException();
        }

        $credentials = $settings->getCredentials();

        if (!$credentials) {
            Craft::warning('Knock Knock refused an access attempt because no password or access code is set.', __METHOD__);

            throw new HttpException(503);
        }

        $template = $this->_getPromptTemplate($settings);
        $ipAddress = IpHelper::getUserIp();
        $ipAccessStatus = IpHelper::getAccessStatus($ipAddress, $settings->getAllowIps(), $settings->getDenyIps());

        $password = $this->request->getBodyParam('password', '');

        if (!is_string($password)) {
            $password = '';
        }

        $hasLockout = $ipAccessStatus === IpHelper::ACCESS_DENIED;
        $lockedUntil = null;

        // Check dynamic lockouts only when no static IP policy applies.
        if ($ipAccessStatus === IpHelper::ACCESS_NEUTRAL && Craft::$app->getConfig()->getGeneral()->storeUserIps && $settings->checkInvalidLogins) {
            $lockedUntil = KnockKnock::$plugin->getLogins()->getLockoutExpiry($ipAddress);
            $hasLockout = $lockedUntil !== null;
        }

        if ($hasLockout) {
            $data['redirect'] = $this->_getPromptRedirect($settings);
            $data['lockedOut'] = true;
            $data['errors']['password'] = $lockedUntil
                ? Craft::t('knock-knock', 'Too many attempts. Try again in {minutes, plural, =1{# minute} other{# minutes}}.', [
                    'minutes' => max(1, (int)ceil(($lockedUntil->getTimestamp() - time()) / 60)),
                ])
                : Craft::t('knock-knock', 'This IP address can’t unlock the site.');
            $response = $this->renderTemplate($template, $data);

            // Tell well-behaved clients when they can try again
            if ($lockedUntil) {
                $response->setStatusCode(429);
                $response->getHeaders()->set('Retry-After', (string)max(1, $lockedUntil->getTimestamp() - time()));
            }

            return $response;
        }

        $credential = $this->_findCredential($credentials, $password);

        if ($credential) {
            // Resolve the return URL first, so an invalid one doesn’t leave an access cookie behind
            $redirect = $this->_getRedirect($settings);
            $duration = $settings->getCookieDuration();
            $staticCaching = $settings->getEnableStaticCaching();

            $cookie = new Cookie(Craft::cookieConfig([
                'name' => $staticCaching ? $settings->getStaticCacheCookieName() : AccessTokenHelper::getCookieName(),
                'value' => $staticCaching ? AccessTokenHelper::createStaticForCode($credential) : AccessTokenHelper::createForCode($credential, $duration),
                'expire' => $duration ? time() + $duration : 0,
            ]));

            Craft::$app->getResponse()->getCookies()->add($cookie);
            Craft::$app->getResponse()->setNoCacheHeaders();

            if (!$staticCaching || $this->request->getIsCpRequest()) {
                ReturnUrlHelper::forget();
            }

            return $this->redirect($redirect);
        }

        $data['redirect'] = $this->_getPromptRedirect($settings);
        $data['errors']['password'] = Craft::t('knock-knock', 'That password isn’t right. Check it and try again.');

        // Record the failed attempt for lockouts and the Activity screen. Allowed IPs are never locked out.
        if (Craft::$app->getConfig()->getGeneral()->storeUserIps && $settings->checkInvalidLogins && !IpHelper::ipInCidrList($ipAddress, $settings->getAllowIps())) {
            $returnPath = parse_url($this->_getReturnUrl($settings), PHP_URL_PATH);

            KnockKnock::$plugin->getLogins()->recordFailedAttempt(
                $ipAddress,
                Craft::$app->getSites()->getCurrentSite()->id,
                is_string($returnPath) ? $returnPath : null,
            );
        }

        return $this->renderTemplate($template, $data);
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the credential matching the submitted value. Every credential is compared, rather than stopping at
     * the first match, so response time doesn't reveal which one matched or how many there are before it.
     *
     * @param AccessCode[] $credentials
     */
    private function _findCredential(array $credentials, string $submitted): ?AccessCode
    {
        $match = null;

        foreach ($credentials as $credential) {
            if (Craft::$app->getSecurity()->compareString($credential->code, $submitted)) {
                $match ??= $credential;
            }
        }

        return $match;
    }

    /**
     * Returns where the visitor goes after unlocking. The forced redirect is for the site's visitors, so the control
     * panel's prompt returns to the page that asked for it.
     */
    private function _getRedirect(Settings $settings): string
    {
        if ($settings->forcedRedirect && !$this->request->getIsCpRequest()) {
            return $settings->forcedRedirect;
        }

        return $this->_getReturnUrl($settings);
    }

    /**
     * Returns the redirect for the prompt's template. With static caching, the form posts it back as the page the
     * visitor asked for, so it can't be the forced redirect.
     */
    private function _getPromptRedirect(Settings $settings): string
    {
        return $settings->getEnableStaticCaching() ? $this->_getReturnUrl($settings) : $this->_getRedirect($settings);
    }

    /**
     * Returns the page the visitor asked for.
     */
    private function _getReturnUrl(Settings $settings): string
    {
        // The control panel's prompt is never cached, so its return URL is always in the session
        if ($this->request->getIsCpRequest()) {
            return ReturnUrlHelper::get();
        }

        // When static caching is enabled, the return URL is passed through the prompt’s form rather than the
        // session, so that the prompt doesn’t start a session (which would prevent it from being cached)
        if ($settings->getEnableStaticCaching()) {
            $redirect = $this->request->getIsPost() ? $this->request->getValidatedBodyParam('redirect') : null;

            return ReturnUrlHelper::sanitize($redirect);
        }

        return ReturnUrlHelper::get();
    }

    /**
     * Returns the prompt's template. The control panel's prompt is always Craft's plain login page, and it's never
     * cached, so it doesn't need the static template either.
     */
    private function _getPromptTemplate(Settings $settings): string
    {
        if ($this->request->getIsCpRequest()) {
            return $this->_getTemplate('knock-knock/ask-craft-5-6');
        }

        return $this->_getTemplate($settings->getDefaultTemplate(), $settings->getTemplate());
    }

    private function _getTemplate($defaultTemplate, $template = ''): string
    {
        $template = $template ?: $defaultTemplate;

        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        // Set “no-cache” headers for Craft Cloud, unless static caching is enabled. Even then, the prompt
        // must only be cached for visitors without the access cookie, as the cookie’s value is part of the
        // cache key for the protected pages (and a visitor could have a valid cookie but a denied IP).
        if (
            !$settings->getEnableStaticCaching() ||
            $this->request->getIsCpRequest() ||
            !$this->request->getIsGet() ||
            AccessTokenHelper::hasCookie($settings->getStaticCacheCookieName())
        ) {
            $this->response->setNoCacheHeaders();

            // An uncached prompt can include its CSRF token directly. Otherwise, with `asyncCsrfInputs`
            // enabled, a custom template that's just a form has no `</body>` for Craft to add its token
            // script to, so the form can never be submitted.
            Craft::$app->getConfig()->getGeneral()->asyncCsrfInputs = false;
        }

        $this->_preventIndexing();

        $view = $this->getView();
        $view->setTemplateMode($view::TEMPLATE_MODE_CP);

        // Try CP template first
        if ($view->doesTemplateExist($template)) {
            return $template;
        }

        // Try site template if cp template does not exist
        $view->setTemplateMode($view::TEMPLATE_MODE_SITE);

        if ($view->doesTemplateExist($template)) {
            return $template;
        }

        // Reset back to CP just in case to return the default template
        $view->setTemplateMode($view::TEMPLATE_MODE_CP);

        return $defaultTemplate;
    }

    private function _preventIndexing(): void
    {
        $this->response->getHeaders()->set('X-Robots-Tag', 'noindex, nofollow');

        // SEOmatic adds the site's metadata to every page, which would expose an unreleased site's
        // Open Graph image and description on the prompt, and replace the robots header
        $seomatic = Craft::$app->getPlugins()->getPlugin('seomatic');

        if ($seomatic && property_exists($seomatic, 'settings') && isset($seomatic::$settings->renderEnabled)) {
            $seomatic::$settings->renderEnabled = false;
        }
    }
}
