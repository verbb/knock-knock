<?php
namespace verbb\knockknock;

use verbb\knockknock\base\PluginTrait;
use verbb\knockknock\controllers\DefaultController;
use verbb\knockknock\helpers\ReturnUrlHelper;
use verbb\knockknock\models\AccessDecision;
use verbb\knockknock\models\Settings;
use verbb\knockknock\variables\KnockKnockVariable;

use Craft;
use craft\base\Plugin;
use craft\db\Query;
use craft\db\Table;
use craft\events\CancelableEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\SiteEvent;
use craft\events\TemplateEvent;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\UrlHelper;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\Sites;
use craft\services\UserPermissions;
use craft\web\Request;
use craft\web\TemplateResponseFormatter;
use craft\web\UrlManager;
use craft\web\View;
use craft\web\twig\variables\CraftVariable;

use yii\base\Application;
use yii\base\Event;
use yii\web\Response;

class KnockKnock extends Plugin
{
    // Properties
    // =========================================================================

    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.2.0';
    public string $minVersionRequired = '1.2.16';

    private bool $_checkAccessAfterAction = false;
    private ?AccessDecision $_appliedDecision = null;
    private array $_oldSiteHandles = [];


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

        $this->_registerVariables();
        $this->_registerPermissions();
        $this->_registerGarbageCollection();
        $this->_registerSiteHandleChanges();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
        }

        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->_registerDeferredAccessCheck();
        }

        // Defer most setup tasks until Craft is fully initialized:
        Craft::$app->onInit(function() {
            $this->_applyAccessDecision($this->getAccess()->getRequestDecision());
        });
    }

    public function getPluginName(): string
    {
        /* @var Settings $settings */
        $settings = $this->getSettings();

        return Craft::t('knock-knock', $settings->pluginName);
    }

    /**
     * Returns the settings pages, in sidebar order.
     */
    public function getSettingsNavItems(): array
    {
        // `siteMenu` marks the pages whose settings can differ per site.
        return [
            'general' => ['title' => Craft::t('knock-knock', 'General Settings')],
            'protection' => ['title' => Craft::t('knock-knock', 'Protection'), 'siteMenu' => true],
            'access' => ['title' => Craft::t('knock-knock', 'Access'), 'siteMenu' => true],
            'exceptions' => ['title' => Craft::t('knock-knock', 'Exceptions')],
            'security' => ['title' => Craft::t('knock-knock', 'Security')],
            'appearance' => ['title' => Craft::t('knock-knock', 'Appearance'), 'siteMenu' => true],
            'caching' => ['title' => Craft::t('knock-knock', 'Caching and Indexing')],
        ];
    }

    public function getCpNavItem(): ?array
    {
        $nav = parent::getCpNavItem();
        $user = Craft::$app->getUser();

        $nav['label'] = $this->getPluginName();
        $nav['url'] = 'knock-knock';
        $nav['subnav']['status'] = ['label' => Craft::t('knock-knock', 'Status'), 'url' => 'knock-knock'];

        if ($user->checkPermission('accessPlugin-knock-knock') && $user->checkPermission('knock-knock-viewActivity')) {
            $nav['subnav']['activity'] = ['label' => Craft::t('knock-knock', 'Activity'), 'url' => 'knock-knock/activity'];

            // The badge only appears while lockouts can happen at all, so the count's query is skipped otherwise
            if ($this->getSettings()->checkInvalidLogins && Craft::$app->getConfig()->getGeneral()->storeUserIps) {
                $lockouts = count($this->getLogins()->getLockouts());

                if ($lockouts) {
                    $nav['subnav']['activity']['badgeCount'] = $lockouts;
                }
            }
        }

        if ($user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['settings'] = ['label' => Craft::t('knock-knock', 'Settings'), 'url' => 'knock-knock/settings'];
        }

        return $nav;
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

    /**
     * Turns the gate's decision into a response: headers for allowed requests, or the prompt for challenged ones.
     */
    private function _applyAccessDecision(AccessDecision $decision): void
    {
        $this->_appliedDecision = $decision;

        if ($decision->getIsDeferred()) {
            $this->_checkAccessAfterAction = true;

            return;
        }

        $response = Craft::$app->getResponse();

        /* @var Settings $settings */
        $settings = $this->getSettings();
        $request = Craft::$app->getRequest();

        if ($decision->getIsAllowed()) {
            if ($decision->preventCaching) {
                $response->setNoCacheHeaders();

                // Set them again once the response is prepared, as a plugin such as Blitz can replace them later
                $response->on(Response::EVENT_AFTER_PREPARE, function() use ($response) {
                    $response->setNoCacheHeaders();
                });
            }

            // A protected page is unreleased content, so keep it out of search results for whoever can see it.
            // Set it once the response is prepared, as SEO plugins set their own robots header while rendering.
            if ($decision->protectedPath && $settings->getPreventIndexing()) {
                $response->on(Response::EVENT_AFTER_PREPARE, function() use ($response) {
                    $response->getHeaders()->set('X-Robots-Tag', 'noindex, nofollow');
                });
            }

            return;
        }

        // A plain 404, so a hidden control panel or IP-only site doesn't reveal what it is
        if ($decision->getIsDenied()) {
            $response->setNoCacheHeaders();
            $response->setStatusCode(404);
            $response->format = Response::FORMAT_RAW;
            $response->content = 'Not Found';
            $this->_end($response);

            return;
        }

        // A CORS preflight carries no cookies, so it can never pass. Answer it without reaching Craft's routing,
        // which could otherwise render a protected page for the OPTIONS method.
        if ($request->getIsOptions()) {
            $response->setNoCacheHeaders();
            $response->setStatusCode(204);
            Craft::$app->end();

            return;
        }

        // API and Ajax clients can't use an HTML prompt, so tell them the site is protected
        if ($this->_isApiRequest($request)) {
            $response->setNoCacheHeaders();
            $response->setStatusCode(401);
            $response->format = Response::FORMAT_JSON;
            $response->data = ['error' => Craft::t('knock-knock', 'This site is password protected.')];
            $this->_end($response);

            return;
        }

        // The control panel's prompt is always shown in place, further down
        if ($decision->promptInPlace && $request->getIsSiteRequest()) {
            $returnUrl = ReturnUrlHelper::sanitize($request->getUrl());

            // An event can ask for this without static caching, and the return URL is then kept in the session
            if (!$settings->getEnableStaticCaching() && $this->_isPageNavigation($request)) {
                ReturnUrlHelper::store($returnUrl);
            }

            /* @var DefaultController $controller */
            $controller = $this->createControllerByID('default');
            Craft::$app->end(0, $controller->renderPrompt($returnUrl));

            return;
        }

        // The control panel's prompt is shown at the page the visitor asked for, so the access cookie is set on the
        // control panel's own host, which can differ from the site's, and they return to that page afterwards. The
        // control panel is never cached, so the return URL can always use the session.
        if ($request->getIsCpRequest() && $this->_isPageNavigation($request)) {
            $returnUrl = ReturnUrlHelper::sanitize($request->getUrl());
            ReturnUrlHelper::store($returnUrl);

            /* @var DefaultController $controller */
            $controller = $this->createControllerByID('default');
            $controller->renderPrompt($returnUrl);
            $response->setNoCacheHeaders();

            // Render it now, as the gate can run while Craft is already sending a page, such as its login page,
            // when Craft won't render a second template response
            (new TemplateResponseFormatter())->format($response);
            $response->format = Response::FORMAT_RAW;
            $this->_end($response);

            return;
        }

        // Only a page the visitor navigated to is worth returning to. Images, scripts and other files the prompt
        // or the protected page loads would otherwise replace it, such as a browser's automatic favicon request.
        if ($request->getIsSiteRequest() && $this->_isPageNavigation($request)) {
            ReturnUrlHelper::store($request->getUrl());
        }

        $response->setNoCacheHeaders();
        $response->redirect(UrlHelper::siteUrl($settings->getLoginPath()));
        Craft::$app->end();
    }

    /**
     * Ends the request with the response the gate prepared. When the gate runs again while Craft is sending a page,
     * `end()` exits without sending anything, so a response other than that page's must be sent first. A redirect
     * keeps the page's template format, and Craft still sends it with the page's response.
     */
    private function _end(Response $response): void
    {
        if (Craft::$app->state === Application::STATE_SENDING_RESPONSE && $response->format !== TemplateResponseFormatter::FORMAT) {
            $response->send();
        }

        Craft::$app->end();
    }

    private function _isApiRequest(Request $request): bool
    {
        // A GraphQL client can send a query without saying it accepts JSON
        if ($request->getAcceptsJson() || $request->getIsAjax() || $request->getIsJson() || $request->getIsGraphql()) {
            return true;
        }

        // `fetch()` accepts anything unless it's told otherwise, so go by the headers browsers and Node add. Node
        // leaves out the destination. A script that wants a page, such as Turbo, asks for HTML. A prefetch or
        // download has another mode.
        $headers = $request->getHeaders();

        return in_array($headers->get('Sec-Fetch-Dest'), [null, 'empty'], true)
            && in_array($headers->get('Sec-Fetch-Mode'), ['cors', 'same-origin'], true)
            && !str_contains((string)$headers->get('Accept'), 'text/html');
    }

    private function _isPageNavigation(Request $request): bool
    {
        $destination = $request->getHeaders()->get('Sec-Fetch-Dest');

        if (is_string($destination) && $destination !== '') {
            return in_array($destination, ['document', 'iframe', 'frame'], true);
        }

        // Without fetch metadata, fall back to what the request looks like
        if (preg_match('/\.(ico|png|jpe?g|gif|svg|webp|avif|css|js|mjs|map|json|xml|txt|woff2?|ttf|eot|mp4|webm|mp3|pdf)$/i', $request->getPathInfo())) {
            return false;
        }

        $accept = $request->getHeaders()->get('Accept');

        return !is_string($accept) || $accept === '' || str_contains($accept, 'text/html') || str_contains($accept, '*/*');
    }

    /**
     * Moves a site's own settings to its new handle when the handle changes, as they're stored by handle. Without this,
     * the site would lose its password and protection. When project config changes are being applied, they already have
     * the settings under the new handle.
     */
    private function _registerSiteHandleChanges(): void
    {
        Event::on(Sites::class, Sites::EVENT_BEFORE_SAVE_SITE, function(SiteEvent $event) {
            if (!$event->isNew) {
                $this->_oldSiteHandles[$event->site->id] = (new Query())
                    ->select(['handle'])
                    ->from([Table::SITES])
                    ->where(['id' => $event->site->id])
                    ->scalar();
            }
        });

        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, function(SiteEvent $event) {
            $oldHandle = $this->_oldSiteHandles[$event->site->id] ?? null;
            unset($this->_oldSiteHandles[$event->site->id]);

            if ($oldHandle && $oldHandle !== $event->site->handle && !Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
                $this->_moveSiteSettings($oldHandle, $event->site->handle);
            }
        });
    }

    private function _moveSiteSettings(string $oldHandle, string $newHandle): void
    {
        $path = ProjectConfig::PATH_PLUGINS . '.' . $this->handle . '.settings.siteSettings';
        $projectConfig = Craft::$app->getProjectConfig();
        $siteSettings = ProjectConfigHelper::unpackAssociativeArray($projectConfig->get($path) ?? []);

        if (!isset($siteSettings[$oldHandle])) {
            return;
        }

        $siteSettings[$newHandle] = $siteSettings[$oldHandle];
        unset($siteSettings[$oldHandle]);

        $projectConfig->set($path, ProjectConfigHelper::packAssociativeArray($siteSettings), "Move Knock Knock settings from the “{$oldHandle}” site to “{$newHandle}”");

        // Keep the settings in use up to date as well, unless the config file sets them
        if (!array_key_exists('siteSettings', Craft::$app->getConfig()->getConfigFromFile('knock-knock'))) {
            $this->getSettings()->siteSettings = $siteSettings;
        }
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('knock-knock', 'Knock Knock'),
                'permissions' => [
                    'knock-knock-viewActivity' => [
                        'label' => Craft::t('knock-knock', 'View failed attempts and lockouts'),
                        'nested' => [
                            'knock-knock-manageActivity' => [
                                'label' => Craft::t('knock-knock', 'Unblock IP addresses and clear activity'),
                            ],
                        ],
                    ],
                ],
            ];
        });
    }

    private function _registerGarbageCollection(): void
    {
        // Attempts are also pruned as new ones are recorded, which may never happen again once they stop
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->getLogins()->pruneAttempts();
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('knockKnock', KnockKnockVariable::class);
        });
    }

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules = array_merge($event->rules, [
                'knock-knock' => 'knock-knock/status/index',
                'knock-knock/status' => 'knock-knock/status/index',
                'knock-knock/activity' => 'knock-knock/activity/index',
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

    /**
     * Runs the gate again when a deferred action request renders a page, so an action's JSON or redirect stays
     * available but its page doesn't. On the control panel that covers Craft's login, set password and verify
     * email pages, whichever URL reaches them.
     */
    private function _registerDeferredAccessCheck(): void
    {
        $templateMode = Craft::$app->getRequest()->getIsCpRequest() ? View::TEMPLATE_MODE_CP : View::TEMPLATE_MODE_SITE;

        // The prompt itself, such as after a wrong password, must keep its message. `requestedAction` can't tell,
        // as Craft's requirements check claims it on the first control panel request after its cache is cleared.
        Event::on(DefaultController::class, DefaultController::EVENT_BEFORE_ACTION, function() {
            $this->_checkAccessAfterAction = false;
        });

        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, function(TemplateEvent $event) use ($templateMode) {
            if (!$this->_checkAccessAfterAction || $event->templateMode !== $templateMode) {
                return;
            }

            // Consume the deferred check before enforcement so nested rendering cannot repeat it.
            $this->_checkAccessAfterAction = false;
            $this->_applyAccessDecision($this->getAccess()->getRequestDecision(false));
        });
    }

    private function _registerSiteEvents(): void
    {
        // Blitz saves pages whatever their cache headers say, and its stored copies can be served without PHP, so
        // it must never store a protected page. Its cache also can't vary on the access cookie. The class is named
        // as a string so Blitz isn't a dependency.
        $blitzCacheRequest = 'putyourlightson\blitz\services\CacheRequestService';

        foreach (['isCacheableRequest', 'beforeSaveAndPrepareResponse'] as $eventName) {
            Event::on($blitzCacheRequest, $eventName, function(CancelableEvent $event) {
                if ($this->_appliedDecision && ($this->_appliedDecision->protectedPath || $this->_appliedDecision->preventCaching)) {
                    $event->isValid = false;
                }

                // The login page has the visitor's own CSRF token in it, unless static caching is on
                /* @var Settings $settings */
                $settings = $this->getSettings();

                if (!$settings->getEnableStaticCaching() && $this->getAccess()->isPromptPath(Craft::$app->getRequest()->getPathInfo())) {
                    $event->isValid = false;
                }
            });
        }
    }
}
