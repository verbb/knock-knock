<?php
namespace verbb\knockknock\variables;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\helpers\ReturnUrlHelper;
use verbb\knockknock\models\Settings;

use Craft;
use craft\helpers\UrlHelper;

/**
 * Read-only access state for templates, available as `craft.knockKnock`. Every answer comes from the same
 * `Access` service the gate uses, so templates never duplicate cookie or URL rule logic.
 */
class KnockKnockVariable
{
    // Public Methods
    // =========================================================================

    public function getPluginName(): string
    {
        return KnockKnock::$plugin->getPluginName();
    }

    /**
     * Returns the default login page's appearance for the current site: `heading` and `message` (empty for the
     * built-in wording), `showLogo`, `buttonColor` and `backgroundColor` (hex, or null for the default), and
     * `pattern` (`none`, `dots` or `grid`).
     */
    public function getLoginAppearance(): array
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return [
            'heading' => $settings->getLoginHeading(),
            'message' => $settings->getLoginMessage(),
            'showLogo' => (bool)$settings->getShowLogo(),
            'buttonColor' => $settings->getLoginButtonColor(),
            'backgroundColor' => $settings->getLoginBackgroundColor(),
            'pattern' => $settings->getLoginBackgroundPattern(),
        ];
    }

    /**
     * Returns whether a hex colour is dark enough to need light text or patterns on top of it.
     *
     * @internal
     */
    public function isDarkColor(?string $hex): bool
    {
        if (!is_string($hex) || !preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $match)) {
            return false;
        }

        return (0.299 * hexdec($match[1]) + 0.587 * hexdec($match[2]) + 0.114 * hexdec($match[3])) < 140;
    }

    /**
     * Returns whether the gate covers the current page.
     */
    public function isProtected(): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        if (!$settings->getEnabled()) {
            return false;
        }

        return KnockKnock::$plugin->getAccess()->isProtectedPath(trim(Craft::$app->getRequest()->getPathInfo(), '/'));
    }

    /**
     * Returns whether the visitor can see protected pages, whether through a code, an exemption or because
     * protection is off.
     */
    public function hasAccess(): bool
    {
        return KnockKnock::$plugin->getAccess()->hasAccess();
    }

    /**
     * Returns the prompt's URL, which brings the visitor back to `$returnUrl` (the current page by default) once
     * they've entered a code.
     */
    public function getLoginUrl(?string $returnUrl = null): string
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return UrlHelper::siteUrl($settings->getLoginPath(), ['return' => $this->_returnUrl($returnUrl)]);
    }

    /**
     * Returns a URL that ends the visitor's Knock Knock access on this site, then sends them to `$returnUrl`
     * (the site's home page by default).
     */
    public function getLogoutUrl(?string $returnUrl = null): string
    {
        $params = $returnUrl !== null ? ['return' => $this->_returnUrl($returnUrl)] : [];

        $generalConfig = Craft::$app->getConfig()->getGeneral();

        // Craft leaves the site's path out of every URL it makes with this setting off
        if (!$generalConfig->omitScriptNameInUrls) {
            return UrlHelper::actionUrl('knock-knock/default/logout', $params);
        }

        // Not `actionUrl()`, which leaves out the site's path, so a site in a subfolder would sign out of another site
        $url = UrlHelper::siteUrl($generalConfig->actionTrigger . '/knock-knock/default/logout', $params);

        // On a shared or preview link, `siteUrl()` adds its token, and Craft would show that page again instead
        return UrlHelper::removeParam($url, $generalConfig->tokenParam);
    }


    // Private Methods
    // =========================================================================

    private function _returnUrl(?string $returnUrl): string
    {
        $returnUrl ??= Craft::$app->getRequest()->getUrl();

        // `url()` and `entry.url` give absolute URLs, so make one on this site root-relative
        if (UrlHelper::isAbsoluteUrl($returnUrl) && strcasecmp(UrlHelper::hostInfo($returnUrl), UrlHelper::hostInfo(UrlHelper::siteUrl())) === 0) {
            $returnUrl = UrlHelper::rootRelativeUrl($returnUrl);
        }

        return ReturnUrlHelper::sanitize($returnUrl);
    }
}
