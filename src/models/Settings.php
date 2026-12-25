<?php
namespace verbb\knockknock\models;

use verbb\knockknock\helpers\IpHelper;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\helpers\ConfigHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\web\Request;

use yii\base\Exception;
use yii\validators\IpValidator;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Throwable;

class Settings extends Model
{
    // Constants
    // =========================================================================

    public const IP_MODE_BYPASS = 'bypass';
    public const IP_MODE_PASSWORD = 'password';
    public const IP_MODE_ONLY = 'only';

    public const CP_PROTECTION_OFF = 'off';
    public const CP_PROTECTION_PASSWORD = 'password';
    public const CP_PROTECTION_ALLOWED_IPS_ONLY = 'allowedIpsOnly';

    public const PATTERN_NONE = 'none';
    public const PATTERN_DOTS = 'dots';
    public const PATTERN_GRID = 'grid';

    // Used when the window setting is empty or invalid, as it was the default before 3.1
    public const FALLBACK_INVALID_LOGIN_WINDOW = 3600;

    // The default access duration, also used when the setting can't be read
    public const FALLBACK_COOKIE_DURATION = 3600;


    // Properties
    // =========================================================================

    public string $pluginName = 'Knock Knock';
    public bool|string|Closure $enabled = false;
    public string $password = '';
    public array $accessCodes = [];
    public string $loginPath = '';
    public string $template = '';
    public string $forcedRedirect = '';
    public string|int $cookieDuration = self::FALLBACK_COOKIE_DURATION;
    public array $siteSettings = [];
    public bool|string $enableCpProtection = false;
    public ?string $cpProtectionMode = null;
    public bool|string $enableStaticCaching = false;
    public bool|string $shareAccessAcrossSites = false;
    public string $staticCacheCookieName = '';

    public bool $checkInvalidLogins = true;
    public string $invalidLoginWindowDuration = '300';
    public int $maxInvalidLogins = 5;
    public string|int|null $lockoutDuration = '900';
    public string|int|null $activityRetention = 'P7D';
    public array|string|null $allowIps = [];
    public array|string|null $denyIps = [];
    public bool $useRemoteIp = false;
    public string $automationKey = '';
    public array|string|null $automationKeyIps = [];
    public bool|string $preventIndexing = true;
    public string $ipMode = self::IP_MODE_BYPASS;

    public array|string|null $protectedUrls = [];
    public array|string|null $unprotectedUrls = [];

    // The default login page's appearance. The heading, message and logo can differ per site.
    public string $loginHeading = '';
    public string $loginMessage = '';
    public bool|string $showLogo = true;
    public string $loginButtonColor = '';
    public string $loginBackgroundColor = '';
    public string $loginBackgroundPattern = self::PATTERN_DOTS;


    // Public Methods
    // =========================================================================

    public function setAttributes($values, $safeOnly = true): void
    {
        // `App::env()` gives null for a variable that isn't set. Craft casts that for a property with one type, but
        // not for one with several, which would then refuse it with a type error on every request.
        foreach (['enabled', 'enableCpProtection', 'enableStaticCaching', 'shareAccessAcrossSites', 'preventIndexing', 'showLogo'] as $name) {
            if (array_key_exists($name, $values) && $values[$name] === null) {
                $values[$name] = false;
            }
        }

        if (array_key_exists('cookieDuration', $values) && $values['cookieDuration'] === null) {
            unset($values['cookieDuration']);
        }

        parent::setAttributes($values, $safeOnly);
    }

    public function getEnabled(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('enabled', $parse);
    }

    public function getDefaultTemplate(): string
    {
        // Cacheable responses can’t use the control panel layout, as it sets a CSRF cookie
        if ($this->getEnableStaticCaching()) {
            return 'knock-knock/ask-static';
        }

        if (version_compare(Craft::$app->getInfo()->version, '5.6.0', '>=')) {
            return 'knock-knock/ask-craft-5-6';
        }

        return 'knock-knock/ask';
    }

    public function getEnableCpProtection(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('enableCpProtection', $parse);
    }

    /**
     * Returns how the control panel is protected. Without an explicit mode, `enableCpProtection` keeps its
     * original meaning of the password prompt.
     */
    public function getCpProtectionMode(): string
    {
        if (in_array($this->cpProtectionMode, [self::CP_PROTECTION_OFF, self::CP_PROTECTION_PASSWORD, self::CP_PROTECTION_ALLOWED_IPS_ONLY], true)) {
            return $this->cpProtectionMode;
        }

        return $this->getEnableCpProtection() ? self::CP_PROTECTION_PASSWORD : self::CP_PROTECTION_OFF;
    }

    /**
     * Returns how allowed IPs combine with the password on protected site pages. An unrecognised value keeps the
     * original behaviour, where allowed IPs skip the password.
     */
    public function getIpMode(): string
    {
        return in_array($this->ipMode, [self::IP_MODE_PASSWORD, self::IP_MODE_ONLY], true) ? $this->ipMode : self::IP_MODE_BYPASS;
    }

    /**
     * Returns how long failed attempts count towards a lockout, in seconds.
     */
    public function getInvalidLoginWindow(): int
    {
        $seconds = $this->_toSeconds($this->invalidLoginWindowDuration);

        return $seconds > 0 ? $seconds : self::FALLBACK_INVALID_LOGIN_WINDOW;
    }

    /**
     * Returns how long an IP stays locked out, in seconds, or null to keep the behaviour from before 3.1, where an
     * IP is locked out only while it has too many attempts inside the window.
     */
    public function getLockoutDuration(): ?int
    {
        $seconds = $this->_toSeconds($this->lockoutDuration);

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Returns how long failed attempts are kept for the Activity screen, in seconds. Attempts that still count
     * towards a lockout are always kept, so this is never shorter than the lockout needs.
     */
    public function getActivityRetention(): int
    {
        $minimum = $this->getInvalidLoginWindow() + ($this->getLockoutDuration() ?? 0);

        return max($this->_toSeconds($this->activityRetention) ?? 0, $minimum);
    }

    /**
     * Returns how long failed attempts are kept, in words.
     */
    public function getActivityRetentionLabel(): string
    {
        $retention = $this->getActivityRetention();

        // Craft turns seconds into months and days counted from today, so keep the setting's own units when it applies
        $isOwnDuration = is_string($this->activityRetention) && !is_numeric($this->activityRetention) && $this->_toSeconds($this->activityRetention) === $retention;

        return DateTimeHelper::humanDuration($isOwnDuration ? $this->activityRetention : $retention);
    }

    public function getAutomationKey(): string
    {
        return App::parseEnv($this->automationKey) ?? '';
    }

    public function getAutomationKeyIps(): array
    {
        return $this->_normalizeIpList($this->automationKeyIps);
    }

    public function getPreventIndexing(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('preventIndexing', $parse);
    }

    public function getShareAccessAcrossSites(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('shareAccessAcrossSites', $parse);
    }

    public function getEnableStaticCaching(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('enableStaticCaching', $parse);
    }

    public function getStaticCacheCookieName(): string
    {
        return $this->_getSettingValue('staticCacheCookieName') ?? 'knockKnockAccess';
    }

    public function getTemplate(): string
    {
        return $this->_getSettingValue('template') ?? '';
    }

    /**
     * Returns the default login page's heading for the current site, or an empty string for the built-in one.
     */
    public function getLoginHeading(): string
    {
        return trim((string)($this->_getSettingValue('loginHeading') ?? ''));
    }

    public function getLoginMessage(): string
    {
        return trim((string)($this->_getSettingValue('loginMessage') ?? ''));
    }

    /**
     * Returns whether the default login page shows the login page logo uploaded in Craft's General settings.
     */
    public function getShowLogo(bool $parse = true): bool|string
    {
        return $this->_getBooleanSettingValue('showLogo', $parse);
    }

    public function getLoginButtonColor(): ?string
    {
        return $this->_normalizeColor($this->loginButtonColor);
    }

    public function getLoginBackgroundColor(): ?string
    {
        return $this->_normalizeColor($this->loginBackgroundColor);
    }

    public function getLoginBackgroundPattern(): string
    {
        return in_array($this->loginBackgroundPattern, [self::PATTERN_NONE, self::PATTERN_GRID], true) ? $this->loginBackgroundPattern : self::PATTERN_DOTS;
    }

    public function getPassword(bool $parse = true): string
    {
        $password = $this->_getSettingValue('password') ?? '';

        return $parse ? App::parseEnv($password) ?? '' : $password;
    }

    /**
     * Returns the named access codes for the current site: those set for every site, plus the site's own under
     * `siteSettings`. A site code replaces a global code with the same handle. Codes whose value is empty after
     * parsing environment variables are left out, so an unset variable never becomes a valid code.
     *
     * @return AccessCode[]
     */
    public function getAccessCodes(): array
    {
        $codes = $this->_normalizeAccessCodes($this->accessCodes);

        try {
            $site = Craft::$app->getSites()->getCurrentSite();

            if (Craft::$app->getIsMultiSite() && isset($this->siteSettings[$site->handle]['accessCodes'])) {
                $codes = array_merge($codes, $this->_normalizeAccessCodes((array)$this->siteSettings[$site->handle]['accessCodes']));
            }
        } catch (Throwable) {
            // In the case where a primary site might not be available yet
        }

        return array_values(array_filter($codes, fn(AccessCode $code) => $code->code !== ''));
    }

    /**
     * Returns the configured access codes as unparsed table rows, for the settings screen.
     */
    public function getAccessCodeRows(): array
    {
        return array_map(fn(array $row) => [
            'label' => (string)($row['label'] ?? ''),
            'handle' => (string)($row['handle'] ?? ''),
            'code' => (string)($row['code'] ?? ''),
        ], $this->_accessCodeRows($this->accessCodes));
    }

    /**
     * Returns every credential a visitor can enter on the current site: the password, if set, then the named codes.
     *
     * @return AccessCode[]
     */
    public function getCredentials(): array
    {
        $credentials = [];
        $password = $this->getPassword();

        if ($password !== '') {
            $credentials[] = new AccessCode(['label' => 'Password', 'code' => $password]);
        }

        return array_merge($credentials, $this->getAccessCodes());
    }

    public function getLoginPath(): string
    {
        return $this->_getSettingValue('loginPath') ?? 'knock-knock/who-is-there';
    }

    public function getCookieDuration(): int
    {
        $duration = $this->cookieDuration;

        try {
            // Measure a duration such as `P1M` from a fixed date. Measured from today, its length would change with the
            // month or daylight saving, and an access cookie is only valid for the duration it was issued with.
            if ($duration && is_string($duration)) {
                $duration = (new DateTimeImmutable('@0'))->add(new DateInterval($duration))->getTimestamp();
            }

            $duration = ConfigHelper::durationInSeconds($duration);
        } catch (Throwable) {
            // An unreadable duration would otherwise fail every protected page
            $duration = self::FALLBACK_COOKIE_DURATION;
        }

        // A zero duration means a session cookie, which expires when the browser closes
        return max($duration, 0);
    }

    public function getSettingAsMultiline(string $setting): string
    {
        if (is_array($this->$setting)) {
            return implode(PHP_EOL, $this->$setting);
        }

        if (is_string((string)$this->$setting)) {
            return (string)$this->$setting;
        }

        return '';
    }

    public function getAllowIps(): array
    {
        return $this->_normalizeIpList($this->allowIps);
    }

    public function getDenyIps(): array
    {
        return $this->_normalizeIpList($this->denyIps);
    }

    public function getProtectedUrls(): array
    {
        return $this->_normalizeUrls($this->protectedUrls);
    }

    public function getUnprotectedUrls(): array
    {
        return $this->_normalizeUrls($this->unprotectedUrls);
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        // Must be a valid cookie name (RFC 6265 token), without dots, which PHP converts to underscores
        $rules[] = [['staticCacheCookieName'], 'match', 'pattern' => '/^[!#$%&\'*+\-^_`|~0-9A-Za-z]*$/'];
        $rules[] = [['pluginName'], 'trim'];
        $rules[] = [['pluginName'], 'required'];
        $rules[] = [['pluginName'], 'string', 'max' => 52];
        $rules[] = [['accessCodes'], 'validateAccessCodes'];
        $rules[] = [['allowIps', 'denyIps', 'automationKeyIps'], 'validateIpList'];
        $rules[] = [['ipMode'], 'in', 'range' => [self::IP_MODE_BYPASS, self::IP_MODE_PASSWORD, self::IP_MODE_ONLY]];
        $rules[] = [['cpProtectionMode'], 'in', 'range' => [self::CP_PROTECTION_OFF, self::CP_PROTECTION_PASSWORD, self::CP_PROTECTION_ALLOWED_IPS_ONLY], 'skipOnEmpty' => true];
        $rules[] = [['cpProtectionMode'], 'validateCpProtectionMode'];
        $rules[] = [['loginHeading', 'loginMessage', 'loginButtonColor', 'loginBackgroundColor'], 'trim'];
        $rules[] = [['loginHeading'], 'string', 'max' => 100];
        $rules[] = [['loginMessage'], 'string', 'max' => 500];
        $rules[] = [['loginButtonColor', 'loginBackgroundColor'], 'match', 'pattern' => '/^#[0-9a-fA-F]{6}$/', 'message' => Craft::t('knock-knock', 'Use a six-digit hex color, such as #e5422b.')];
        $rules[] = [['loginBackgroundPattern'], 'in', 'range' => [self::PATTERN_NONE, self::PATTERN_DOTS, self::PATTERN_GRID]];

        return $rules;
    }


    /**
     * Returns the names the settings pages use, for errors shown away from their field.
     */
    public function attributeLabels(): array
    {
        return [
            'accessCodes' => Craft::t('knock-knock', 'Access Codes'),
            'staticCacheCookieName' => Craft::t('knock-knock', 'Access Cookie Name'),
            'allowIps' => Craft::t('knock-knock', 'Allow IPs'),
            'denyIps' => Craft::t('knock-knock', 'Deny IPs'),
            'automationKeyIps' => Craft::t('knock-knock', 'Limit to IPs'),
            'ipMode' => Craft::t('knock-knock', 'IP Mode'),
            'cpProtectionMode' => Craft::t('knock-knock', 'Protect Control Panel'),
            'loginHeading' => Craft::t('knock-knock', 'Heading'),
            'loginMessage' => Craft::t('knock-knock', 'Message'),
            'loginButtonColor' => Craft::t('knock-knock', 'Button Color'),
            'loginBackgroundColor' => Craft::t('knock-knock', 'Background Color'),
            'loginBackgroundPattern' => Craft::t('knock-knock', 'Background Pattern'),
        ];
    }

    /**
     * Refuses an allowed-IPs-only control panel that would shut out everyone, or the administrator saving it. Craft
     * validates twice when saving, first with the config file's values and then with only the stored ones.
     */
    public function validateCpProtectionMode(string $attribute): void
    {
        // The stored values are used by other environments, so an empty list is wrong whatever the config file has here
        if ($this->getCpProtectionMode() === self::CP_PROTECTION_ALLOWED_IPS_ONLY && !$this->getAllowIps()) {
            $this->addError($attribute, Craft::t('knock-knock', 'Add at least one IP address to Allow IPs before limiting the control panel to them.'));

            return;
        }

        // Whether this administrator is locked out depends on the values in use here
        $config = Craft::$app->getConfig()->getConfigFromFile('knock-knock');
        $settings = clone $this;
        $settings->setAttributes(array_intersect_key($config, array_flip(['cpProtectionMode', 'enableCpProtection', 'allowIps'])), false);

        if ($settings->getCpProtectionMode() !== self::CP_PROTECTION_ALLOWED_IPS_ONLY) {
            return;
        }

        $request = Craft::$app->getRequest();

        if ($request instanceof Request && $request->getIsCpRequest()) {
            $ip = IpHelper::getUserIp();

            if (!IpHelper::ipInCidrList($ip, $settings->getAllowIps())) {
                $this->addError($attribute, Craft::t('knock-knock', 'Your IP address ({ip}) isn’t in Allow IPs, so this would lock you out of the control panel.', ['ip' => $ip]));
            }
        }
    }

    public function validateIpList(string $attribute): void
    {
        $validator = new IpValidator(['subnet' => null, 'normalize' => false]);
        $ips = $this->_normalizeIpList($this->$attribute);

        foreach ($ips as $ip) {
            if (!is_string($ip) || !$validator->validate($ip)) {
                $this->addError($attribute, Craft::t('knock-knock', '“{ip}” isn’t a valid IP address or CIDR range.', ['ip' => is_string($ip) ? $ip : '']));

                return;
            }
        }
    }

    public function validateAccessCodes(string $attribute): void
    {
        $handles = [];

        foreach ($this->_accessCodeRows($this->accessCodes) as $row) {
            $handle = $row['handle'];

            // Handles are part of the access cookie, which separates its parts with dots
            if (!is_string($handle) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $handle)) {
                $this->addError($attribute, Craft::t('knock-knock', 'Each access code needs a handle that starts with a letter and contains only letters, numbers, dashes and underscores.'));

                return;
            }

            if (isset($handles[strtolower($handle)])) {
                $this->addError($attribute, Craft::t('knock-knock', 'Access code handles must be unique.'));

                return;
            }

            $handles[strtolower($handle)] = true;

            if (!is_string($row['code']) || trim($row['code']) === '') {
                $this->addError($attribute, Craft::t('knock-knock', 'Each access code needs a code.'));

                return;
            }
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Reads a duration given as seconds (`300` or `'300'`) or as a duration string Craft understands (`'PT5M'`),
     * returning null when it's empty or can't be read.
     */
    private function _toSeconds(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int)$value;
        }

        try {
            $interval = DateTimeHelper::toDateInterval($value);
        } catch (Throwable) {
            return null;
        }

        return $interval ? DateTimeHelper::intervalToSeconds($interval) : null;
    }

    /**
     * @return AccessCode[]
     */
    private function _normalizeAccessCodes(array $value): array
    {
        $codes = [];

        foreach ($this->_accessCodeRows($value) as $row) {
            if (!is_string($row['handle']) || $row['handle'] === '' || !is_string($row['code'])) {
                continue;
            }

            $codes[strtolower($row['handle'])] = new AccessCode([
                'handle' => $row['handle'],
                'label' => is_string($row['label']) && $row['label'] !== '' ? $row['label'] : $row['handle'],
                'code' => App::parseEnv($row['code']) ?? '',
            ]);
        }

        return $codes;
    }

    /**
     * Reads access codes in any shape they're configured in: `handle => code`, `handle => [label, code]`, or the
     * control panel's table rows of `[label, handle, code]`. A code that's a number, such as `2468`, is read as text,
     * the same as a password.
     */
    private function _accessCodeRows(array $value): array
    {
        $rows = [];

        foreach ($value as $key => $item) {
            if (is_string($item) || is_int($item)) {
                $rows[] = ['handle' => is_string($key) ? $key : null, 'label' => null, 'code' => (string)$item];
            } elseif (is_array($item)) {
                $code = $item['code'] ?? null;

                $rows[] = [
                    // Table rows always carry their own handle. Their keys are row IDs, not handles.
                    'handle' => array_key_exists('handle', $item) ? $item['handle'] : (is_string($key) ? $key : null),
                    'label' => $item['label'] ?? null,
                    'code' => is_int($code) ? (string)$code : $code,
                ];
            }
        }

        return $rows;
    }

    private function _normalizeList(array|string|null $value): array
    {
        if (is_array($value)) {
            // Handle legacy format: array with a single multi-line string
            $first = reset($value);

            if (count($value) === 1 && is_string($first) && str_contains($first, "\n")) {
                return array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $first)));
            }

            return array_filter($value);
        }

        if (is_string($value)) {
            return array_filter(array_map('trim', explode(PHP_EOL, $value)));
        }

        return [];
    }

    /**
     * Reads an IP list, ignoring `#` comments so entries can be noted, such as `203.0.113.5 # Office`.
     */
    private function _normalizeIpList(array|string|null $value): array
    {
        $ips = array_map(fn($ip) => is_string($ip) ? trim(preg_replace('/#.*$/', '', $ip)) : $ip, $this->_normalizeList($value));

        return array_values(array_filter($ips));
    }

    private function _normalizeUrls(array|string|null $value): array
    {
        $items = $this->_normalizeList($value);

        if (!$items) {
            return [];
        }

        $webAlias = $this->_getUrlRuleWebAlias();
        $originalAlias = Craft::$aliases['@web'] ?? null;

        try {
            if ($webAlias !== null) {
                Craft::setAlias('@web', $webAlias);
            }

            return array_values(array_filter(array_map(fn($item) => App::parseEnv($item), $items), 'is_string'));
        } finally {
            if ($webAlias !== null) {
                Craft::$aliases['@web'] = $originalAlias;
            }
        }
    }

    private function _getUrlRuleWebAlias(): ?string
    {
        $request = Craft::$app->getRequest();

        if (!$request instanceof Request || !$request->isWebAliasSetDynamically) {
            return null;
        }

        // Preserve aliases explicitly replaced by trusted PHP after request initialization.
        if (Craft::getAlias('@web', false) !== rtrim($request->getHostInfo() . $request->getBaseUrl(), '\\/')) {
            return null;
        }

        $siteUrl = parse_url(UrlHelper::siteUrl());

        if (!isset($siteUrl['host'])) {
            return null;
        }

        // Use the site's authority without adding its locale path to the application's base path.
        $authority = isset($siteUrl['scheme']) ? $siteUrl['scheme'] . '://' : '//';
        $authority .= $siteUrl['host'];

        if (isset($siteUrl['port'])) {
            $authority .= ':' . $siteUrl['port'];
        }

        return $authority . $request->getBaseUrl();
    }

    private function _normalizeColor(string $value): ?string
    {
        $value = trim($value);

        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : null;
    }

    private function _getBooleanSettingValue(string $value, bool $parse = true): bool|string
    {
        $setting = $this->_getSettingValue($value);

        if (is_callable($setting)) {
            return (bool)$setting();
        }

        if (!$parse) {
            return $setting ?? false;
        }

        if (is_bool($setting)) {
            return $setting;
        }

        if (is_string($setting)) {
            return App::parseBooleanEnv($setting) ?? filter_var($setting, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    private function _getSettingValue($value)
    {
        try {
            $currentSite = Craft::$app->getSites()->getCurrentSite();
            $siteSettings = $this->siteSettings[$currentSite->handle] ?? [];

            // Allow global override
            if ($this->$value) {
                return $this->$value;
            }

            if (Craft::$app->getIsMultiSite() && $siteSettings && isset($siteSettings[$value])) {
                return $siteSettings[$value];
            }
        } catch (Throwable $e) {
            // In the case where a primary site might not be available yet
            // https://github.com/verbb/knock-knock/issues/75
        }

        return null;
    }
}
