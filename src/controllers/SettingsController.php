<?php
namespace verbb\knockknock\controllers;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\Settings;
use verbb\knockknock\variables\KnockKnockVariable;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\validators\ColorValidator;

use yii\web\NotFoundHttpException;
use yii\web\Response;

use DateInterval;
use Throwable;

use verbb\base\controllers\SettingsController as BaseSettingsController;

class SettingsController extends BaseSettingsController
{
    // Constants
    // =========================================================================

    // Settings that can differ per site. Every other setting applies to all sites.
    public const SITE_SETTINGS = ['enabled', 'password', 'template', 'loginHeading', 'loginMessage', 'showLogo'];

    // Pages from before 3.1, and where their settings live now
    private const PAGE_ALIASES = ['urls' => 'protection'];


    // Public Methods
    // =========================================================================

    public function actionIndex(?Settings $settings = null): Response
    {
        /* @var Settings $settings */
        $settings ??= KnockKnock::$plugin->getSettings();
        $page = Craft::$app->getRequest()->getSegment(3) ?: 'protection';

        if (isset(self::PAGE_ALIASES[$page])) {
            return $this->redirect(UrlHelper::cpUrl('knock-knock/settings/' . self::PAGE_ALIASES[$page]));
        }

        $pages = KnockKnock::$plugin->getSettingsNavItems();

        if (!isset($pages[$page])) {
            throw new NotFoundHttpException();
        }

        $site = ($pages[$page]['siteMenu'] ?? false) ? $this->_getRequestedSite() : null;
        $ip = IpHelper::getUserIp();

        return $this->renderTemplate('knock-knock/settings', [
            'settings' => $settings,
            'selectedTab' => $page,
            'site' => $site,
            'siteValues' => $site ? ($settings->siteSettings[$site->handle] ?? []) : [],
            'enabledResult' => $this->_getEnabledResult($site),
            'fileConfig' => Craft::$app->getConfig()->getConfigFromFile('knock-knock'),
            'overridden' => $this->_getOverriddenSettings(),
            'currentIp' => $ip,
            'currentIpAllowed' => $ip !== '' && IpHelper::ipInCidrList($ip, $settings->getAllowIps()),
        ]);
    }

    public function actionSaveSettings(): ?Response
    {
        $submitted = $this->request->getBodyParam('settings', []);
        $current = KnockKnock::$plugin->getSettings()->getAttributes();

        $errors = is_array($submitted) ? $this->_getSubmittedErrors($submitted) : [];

        if ($errors) {
            $this->requirePostRequest();

            /* @var Settings $settings */
            $settings = KnockKnock::$plugin->getSettings();
            $settings->setAttributes($this->prepareSubmittedSettings($submitted), false);
            $settings->addErrors($errors);

            $this->setFailFlash(Craft::t('knock-knock', 'Couldn’t save settings.'));
            $this->_showRefusedSettings($current);

            return null;
        }

        // With nothing submitted or stored yet, Craft would store every setting, including the config file's values
        if (is_array($submitted) && !$this->prepareSubmittedSettings($submitted)) {
            $this->requirePostRequest();

            $this->setSuccessFlash(Craft::t('knock-knock', 'Settings saved.'));

            return $this->redirectToPostedUrl();
        }

        $response = parent::actionSaveSettings();

        if (!$response) {
            if (is_array($submitted)) {
                $this->_explainOtherErrors($submitted);
            }

            $this->_showRefusedSettings($current);
        }

        return $response;
    }

    /**
     * Renders the default login page with unsaved appearance values, for the preview on the Appearance page.
     */
    public function actionPreview(): Response
    {
        $this->requireAdmin(false);

        $sites = Craft::$app->getSites();
        $site = $this->_getRequestedSite() ?? $sites->getPrimarySite();
        $originalSite = $sites->getCurrentSite();
        $sites->setCurrentSite($site);

        try {
            $appearance = (new KnockKnockVariable())->getLoginAppearance();
            $request = $this->request;

            foreach (['heading', 'message'] as $key) {
                $value = $request->getQueryParam($key);

                if (is_string($value)) {
                    $appearance[$key] = trim(mb_substr($value, 0, $key === 'heading' ? 100 : 500));
                }
            }

            foreach (['buttonColor', 'backgroundColor'] as $key) {
                $value = $request->getQueryParam($key);

                if (is_string($value)) {
                    $value = $this->_normalizeColor($value);
                    $appearance[$key] = preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : null;
                }
            }

            $pattern = $request->getQueryParam('pattern');

            if (in_array($pattern, [Settings::PATTERN_NONE, Settings::PATTERN_DOTS, Settings::PATTERN_GRID], true)) {
                $appearance['pattern'] = $pattern;
            }

            $showLogo = $request->getQueryParam('showLogo');

            if ($showLogo !== null) {
                $appearance['showLogo'] = (bool)$showLogo;
            }

            $response = $this->renderTemplate('knock-knock/ask-craft-5-6', [
                'appearance' => $appearance,
                'isCpPrompt' => false,
                'preview' => true,
                'redirect' => '',
            ]);
        } finally {
            $sites->setCurrentSite($originalSite);
        }

        $response->getHeaders()->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }


    // Protected Methods
    // =========================================================================

    protected function prepareSubmittedSettings(array $settings): array
    {
        // A page shows one site's values at a time, so merge them into the stored values for every site rather
        // than replacing the lot
        if (isset($settings['siteSettings']) && is_array($settings['siteSettings'])) {
            $stored = Craft::$app->getPlugins()->getStoredPluginInfo('knock-knock')['settings']['siteSettings'] ?? [];
            $stored = is_array($stored) ? $stored : [];

            foreach ($settings['siteSettings'] as $handle => $values) {
                if (!is_array($values) || !Craft::$app->getSites()->getSiteByHandle((string)$handle)) {
                    continue;
                }

                $stored[$handle] = array_merge($stored[$handle] ?? [], array_intersect_key($values, array_flip(self::SITE_SETTINGS)));
            }

            $settings['siteSettings'] = $stored;
        }

        // The URL scope choice decides which list applies. Protected URLs only mean something for "only some URLs".
        if (array_key_exists('urlScope', $settings)) {
            if ($settings['urlScope'] === 'except') {
                $settings['protectedUrls'] = '';
            }

            unset($settings['urlScope']);
        }

        // The login page choice: the default page doesn't use a template
        if (array_key_exists('loginPageMode', $settings)) {
            if ($settings['loginPageMode'] === 'default') {
                $settings['template'] = '';
            }

            unset($settings['loginPageMode']);
        }

        // Presets for how long access is remembered, with a custom value as a fallback
        if (array_key_exists('cookieDurationPreset', $settings)) {
            if ($settings['cookieDurationPreset'] !== 'custom') {
                $settings['cookieDuration'] = $settings['cookieDurationPreset'];
            }

            unset($settings['cookieDurationPreset']);
        }

        foreach (['loginButtonColor', 'loginBackgroundColor'] as $key) {
            if (isset($settings[$key]) && is_string($settings[$key])) {
                $settings[$key] = $this->_normalizeColor($settings[$key]);
            }
        }

        // Without a stored mode, the page shows what `enableCpProtection` gives here. Storing that unchanged would
        // stop `enableCpProtection` deciding, such as when its environment variable differs on another environment.
        if (array_key_exists('cpProtectionMode', $settings)) {
            /* @var Settings $current */
            $current = KnockKnock::$plugin->getSettings();

            if (!$current->cpProtectionMode && $settings['cpProtectionMode'] === $current->getCpProtectionMode()) {
                unset($settings['cpProtectionMode']);
            }
        }

        // A setting in the config file can differ for each environment, so saving its value would give this
        // environment's to all of them
        return array_diff_key($settings, array_flip($this->_getOverriddenSettings()));
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the settings the config file sets for every site. Craft applies one that's set to null as well.
     */
    private function _getOverriddenSettings(): array
    {
        return array_values(array_diff(array_keys(Craft::$app->getConfig()->getConfigFromFile('knock-knock')), ['siteSettings']));
    }

    /**
     * Returns errors for values that only make sense to refuse on the page they were entered on. As model rules,
     * they'd stop other pages from saving when a value like this is already stored.
     */
    private function _getSubmittedErrors(array $submitted): array
    {
        $errors = [];

        // "Only some URLs" with an empty list would protect nothing, which is never what was meant
        if (($submitted['urlScope'] ?? null) === 'only' && trim((string)($submitted['protectedUrls'] ?? '')) === '') {
            $errors['protectedUrls'] = Craft::t('knock-knock', 'The list is blank, so nothing would be protected. Add a URL, or choose “The whole site, except some URLs”.');
        }

        // The switch isn't submitted when the config file sets it
        $limitsAttempts = $submitted['checkInvalidLogins'] ?? KnockKnock::$plugin->getSettings()->checkInvalidLogins;

        // A blank field is saved as 0, which locks visitors out after one wrong password, or before any
        if ($limitsAttempts && array_key_exists('maxInvalidLogins', $submitted) && (int)$submitted['maxInvalidLogins'] < 1) {
            $errors['maxInvalidLogins'] = Craft::t('knock-knock', 'Enter 1 or more. To stop limiting failed attempts, turn off “Limit Failed Attempts”.');
        }

        if (($submitted['cookieDurationPreset'] ?? null) === 'custom' && !$this->_isDuration((string)($submitted['cookieDuration'] ?? ''))) {
            $errors['cookieDuration'] = Craft::t('knock-knock', 'Enter a number of seconds, or an ISO 8601 duration such as PT12H.');
        }

        return $errors;
    }

    /**
     * Returns whether Craft can read a submitted duration. Blank is allowed, and means access ends with the browser session.
     */
    private function _isDuration(string $value): bool
    {
        if ($value === '' || (string)(int)$value === $value) {
            return true;
        }

        try {
            new DateInterval($value);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Returns the site whose own values a page is showing, or null for All Sites.
     */
    private function _getRequestedSite(): ?Site
    {
        if (!Craft::$app->getIsMultiSite()) {
            return null;
        }

        // Not `site`, which Craft adds to every control panel URL to remember the site being edited elsewhere, so
        // it can't tell All Sites apart from a site that was picked
        $handle = $this->request->getQueryParam('siteHandle');

        return is_string($handle) && $handle !== '' ? Craft::$app->getSites()->getSiteByHandle($handle) : null;
    }

    /**
     * Returns whether protection is on for a site, for showing `enabled` when it's a closure. A closure can depend on
     * the current site, which is always the primary site on control panel requests.
     */
    private function _getEnabledResult(?Site $site): bool
    {
        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $sites->setCurrentSite($site ?? $originalSite);

        try {
            return (bool)KnockKnock::$plugin->getSettings()->getEnabled();
        } finally {
            $sites->setCurrentSite($originalSite);
        }
    }

    /**
     * Returns a color with its `#`, which Craft's color field leaves out of the submitted value.
     */
    private function _normalizeColor(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : ColorValidator::normalizeColor($value);
    }

    /**
     * Shows refused settings on the page from a copy, and puts the plugin's own settings back. The access check runs
     * again when the page renders, so it would otherwise apply settings that were never saved.
     */
    private function _showRefusedSettings(array $current): void
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $refused = clone $settings;
        $refused->addErrors($settings->getErrors());

        $settings->setAttributes($current, false);

        Craft::$app->getUrlManager()->setRouteParams(['settings' => $refused]);
    }

    /**
     * Every save checks every setting, but a page only shows errors for its own fields. Names the first error that
     * belongs to another page in the notice, or nothing would say why the save was refused.
     */
    private function _explainOtherErrors(array $submitted): void
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $errors = array_diff_key($settings->getFirstErrors(), $this->prepareSubmittedSettings($submitted));

        if ($errors) {
            $this->setFailFlash(Craft::t('knock-knock', 'Couldn’t save settings. {setting}: {error}', [
                'setting' => $settings->getAttributeLabel(array_key_first($errors)),
                'error' => reset($errors),
            ]));
        }
    }
}
