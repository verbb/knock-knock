<?php
namespace verbb\knockknock;

use verbb\knockknock\base\PluginTrait;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\Settings;

use Craft;
use craft\base\Plugin;
use craft\db\Query;
use craft\db\Table;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use craft\services\Plugins;
use craft\web\UrlManager;

use yii\base\Event;

use DateTime;

class KnockKnock extends Plugin
{
    // Public Properties
    // =========================================================================

    public $schemaVersion = '1.1.1';
    public $hasCpSettings = true;


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init()
    {
        parent::init();

        self::$plugin = $this;

        $this->_setPluginComponents();
        $this->_setLogging();
        $this->_registerSiteRoutes();
        $this->_registerCpRoutes();
        $this->_checkDeprecations();

        $this->_testAccess();
    }

    public function getSettingsResponse()
    {
        Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('knock-knock/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _testAccess()
    {
        Event::on(Plugins::class, Plugins::EVENT_AFTER_LOAD_PLUGINS, function(Event $event) {
            /* @var Settings $settings */
            $settings = KnockKnock::$plugin->getSettings();

            // Only care if the plugin is enabled
            if (!$settings->getEnabled()) {
                return;
            }

            $request = Craft::$app->getRequest();

            // Console requests are fine
            if ($request->getIsConsoleRequest()) {
                return;
            }

            $user = Craft::$app->getUser()->getIdentity();

            // Cross-site preview and shared links are fine, but only with a token Craft actually issued
            if ($this->_hasValidToken($request->getToken())) {
                return;
            }

            // Live Preview requests are fine, but only for authenticated users
            if ($user && ($request->getIsLivePreview() || $request->getIsPreview())) {
                return;
            }

            // Only site requests are blocked and for guests
            if (!$request->getIsSiteRequest() || $user) {
                return;
            }

            $url = $request->getAbsoluteUrl();
            $cookie = $request->getCookies()->get('siteAccessToken');
            $loginPath = UrlHelper::siteUrl($settings->getLoginPath());

            // Compare the request path with the login route exactly, so the login URL in a query string grants nothing
            $isLoginPath = trim($request->getPathInfo(), '/') === trim((string)$settings->getLoginPath(), '/');

            // Check for the site access cookie, and check we're not causing a loop
            if ($cookie != '' || $isLoginPath) {
                return;
            }

            $ipAddress = $request->getUserIP();

            if ($settings->useRemoteIp) {
                $ipAddress = $request->getRemoteIP();
            }

            // Check if this IP is in the exclusion list
            if (IpHelper::ipInCidrList($ipAddress, $settings->getAllowIps())) {
                return;
            }

            // Check if the requested URL is explicitly unprotected. If yes, allow the request.
            if ($settings->getUnprotectedUrls()) {
                $match = false;
                $currentUrl = UrlHelper::stripQueryString($url);

                foreach ($settings->getUnprotectedUrls() as $unprotectedUrl) {
                    // See if the URL matches exactly (without query string)
                    if ($currentUrl === $unprotectedUrl) {
                        $match = true;

                        break;
                    }

                    // See if it matches a Regex patten
                    try {
                        if (preg_match('`' . $unprotectedUrl . '`i', $currentUrl) === 1) {
                            $match = true;

                            break;
                        }
                    } catch (\Throwable $e) {
                        continue;
                    }
                }

                if ($match) {
                    return;
                }
            }

            // Check to see if we're watching only specific URLs. By default, protect everything though
            if ($settings->getProtectedUrls()) {
                $noMatch = true;
                $currentUrl = UrlHelper::stripQueryString($url);

                foreach ($settings->getProtectedUrls() as $protectedUrl) {
                    // See if the URL matches exactly (without query string)
                    if ($currentUrl === $protectedUrl) {
                        $noMatch = false;

                        break;
                    }

                    // See if it matches a Regex patten
                    try {
                        if (preg_match('`' . $protectedUrl . '`i', $currentUrl) === 1) {
                            $noMatch = false;

                            break;
                        }
                    } catch (\Throwable $e) {
                        continue;
                    }
                }

                if ($noMatch) {
                    return;
                }
            }

            if ($request->getIsSiteRequest()) {
                Craft::$app->getCache()->set('knockknock-redirect', $url);
            }

            Craft::$app->getResponse()->redirect($loginPath);
            Craft::$app->end();
        });
    }

    private function _hasValidToken($token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        // Craft 3 doesn't validate request tokens, so look for an unexpired one. This reads the table directly,
        // because `Tokens::getTokenRoute()` would count a use and could spend a limited-use link before Craft routes it.
        return (new Query())
            ->from([Table::TOKENS])
            ->where(['token' => $token])
            ->andWhere(['>', 'expiryDate', Db::prepareDateForDb(new DateTime())])
            ->exists();
    }

    private function _registerCpRoutes()
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules = array_merge($event->rules, [
                'knock-knock/settings' => 'knock-knock/default/settings',
            ]);
        });
    }

    private function _registerSiteRoutes()
    {
        $settings = KnockKnock::$plugin->getSettings();
        $loginPath = $settings->getLoginPath();

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) use ($loginPath) {
            $event->rules = array_merge($event->rules, [
                $loginPath => 'knock-knock/default/ask',
            ]);
        });
    }

    private function _checkDeprecations()
    {
        $settings = $this->getSettings();

        // Check for renamed settings
        $renamedSettings = [
            'whitelistIps' => 'allowIps',
            'blacklistIps' => 'denyIps',
        ];

        foreach ($renamedSettings as $old => $new) {
            if (property_exists($settings, $old) && isset($settings->$old)) {
                Craft::$app->getDeprecator()->log($old, "The {$old} config setting has been renamed to {$new}.");
                $settings[$new] = $settings[$old];
                unset($settings[$old]);
            }
        }
    }
}
