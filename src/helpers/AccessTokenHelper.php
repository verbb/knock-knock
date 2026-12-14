<?php
namespace verbb\knockknock\helpers;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\models\AccessCode;
use verbb\knockknock\models\Settings;

use Craft;

class AccessTokenHelper
{
    // Constants
    // =========================================================================

    private const COOKIE_NAME_PREFIX = 'siteAccessToken-';
    private const TOKEN_PURPOSE = 'knock-knock.site-access';
    private const TOKEN_VERSION = 'v1';
    private const STATIC_TOKEN_PURPOSE = 'knock-knock.static-site-access';
    private const STATIC_TOKEN_VERSION = 's1';
    private const CODE_TOKEN_VERSION = 'v2';
    private const STATIC_CODE_TOKEN_VERSION = 's2';

    // A browser can keep a session cookie for days through session restore, and the token itself doesn't end
    // with the session, so access set to last until the browser closes still ends after this many seconds
    private const SESSION_TOKEN_MAX_AGE = 86400;


    // Static Methods
    // =========================================================================

    public static function getCookieName(): string
    {
        return self::COOKIE_NAME_PREFIX . hash('sha256', self::_getAccessScope());
    }

    /**
     * Returns the remembered-access token for a credential. The password keeps its original `v1` format, so
     * existing cookies stay valid. Named codes use `v2`, which includes the code's handle, so changing or removing
     * one code ends only the access it granted.
     */
    public static function createForCode(AccessCode $code, int $duration): string
    {
        if ($code->getIsPassword()) {
            return self::create($code->code, $duration);
        }

        return self::_buildCodeToken($code, time(), $duration);
    }

    /**
     * Returns the credential the request's access cookie was issued for, or null when the cookie is missing,
     * expired, tampered with, or issued for a credential that no longer exists.
     *
     * @param AccessCode[] $codes
     */
    public static function validateForCodes(array $codes, int $duration): ?AccessCode
    {
        $value = self::_getCookieValue(self::getCookieName());

        if ($value === null) {
            return null;
        }

        $parts = explode('.', $value);

        if ($parts[0] === self::TOKEN_VERSION) {
            foreach ($codes as $code) {
                if ($code->getIsPassword() && self::validate($code->code, $duration)) {
                    return $code;
                }
            }

            return null;
        }

        if (count($parts) !== 5 || $parts[0] !== self::CODE_TOKEN_VERSION || !ctype_digit($parts[2]) || !ctype_digit($parts[3])) {
            return null;
        }

        $code = self::_findNamedCode($codes, $parts[1]);
        $issuedAt = (int)$parts[2];
        $issuedDuration = (int)$parts[3];

        if (!$code || !self::_isCurrent($issuedAt, $issuedDuration, $duration)) {
            return null;
        }

        return Craft::$app->getSecurity()->compareString(self::_buildCodeToken($code, $issuedAt, $issuedDuration), $value) ? $code : null;
    }

    /**
     * Returns the shared static-caching token for a credential. Everyone who enters the same credential gets the
     * same value, so a static cache can share their responses. The password keeps its original `s1` format.
     */
    public static function createStaticForCode(AccessCode $code): string
    {
        if ($code->getIsPassword()) {
            return self::createStatic($code->code);
        }

        $payload = implode("\0", [
            self::STATIC_TOKEN_PURPOSE,
            self::STATIC_CODE_TOKEN_VERSION,
            self::_getAccessScope(),
            $code->handle,
            $code->code,
        ]);

        return implode('.', [self::STATIC_CODE_TOKEN_VERSION, $code->handle, self::_sign($payload)]);
    }

    /**
     * @param AccessCode[] $codes
     */
    public static function validateStaticForCodes(array $codes, string $cookieName): ?AccessCode
    {
        $value = self::_getCookieValue($cookieName);

        if ($value === null) {
            return null;
        }

        foreach ($codes as $code) {
            if (Craft::$app->getSecurity()->compareString(self::createStaticForCode($code), $value)) {
                return $code;
            }
        }

        return null;
    }

    public static function create(string $password, int $duration): string
    {
        return self::_buildToken($password, time(), $duration);
    }

    public static function validate(string $password, int $duration): bool
    {
        $cookie = Craft::$app->getRequest()->getCookies()->get(self::getCookieName());

        if (!$cookie || !is_string($cookie->value)) {
            return false;
        }

        $parts = explode('.', $cookie->value);

        if (
            count($parts) !== 4 ||
            $parts[0] !== self::TOKEN_VERSION ||
            !ctype_digit($parts[1]) ||
            !ctype_digit($parts[2])
        ) {
            return false;
        }

        $issuedAt = (int)$parts[1];
        $issuedDuration = (int)$parts[2];

        if (!self::_isCurrent($issuedAt, $issuedDuration, $duration)) {
            return false;
        }

        return Craft::$app->getSecurity()->compareString(
            self::_buildToken($password, $issuedAt, $issuedDuration),
            $cookie->value,
        );
    }

    /**
     * Returns the access token used when static caching is enabled.
     *
     * Every visitor who enters the password gets the same token, so that a static cache can share responses
     * between them, by including the cookie in its cache key. The token is derived from the password and
     * Craft’s security key, so it can’t be guessed without the password.
     */
    public static function createStatic(string $password): string
    {
        $payload = implode("\0", [
            self::STATIC_TOKEN_PURPOSE,
            self::STATIC_TOKEN_VERSION,
            self::_getAccessScope(),
            $password,
        ]);
        $securityKey = Craft::$app->getConfig()->getGeneral()->securityKey;

        return implode('.', [self::STATIC_TOKEN_VERSION, hash_hmac('sha256', $payload, $securityKey)]);
    }

    public static function validateStatic(string $password, string $cookieName): bool
    {
        $cookie = Craft::$app->getRequest()->getCookies()->get($cookieName);

        if (!$cookie || !is_string($cookie->value)) {
            return false;
        }

        return Craft::$app->getSecurity()->compareString(self::createStatic($password), $cookie->value);
    }

    /**
     * Returns whether the request includes a cookie by the given name, whether or not its value is valid.
     */
    public static function hasCookie(string $cookieName): bool
    {
        return isset($_COOKIE[$cookieName]);
    }

    private static function _buildToken(string $password, int $issuedAt, int $duration): string
    {
        $payload = implode("\0", [
            self::TOKEN_PURPOSE,
            self::TOKEN_VERSION,
            self::_getAccessScope(),
            (string)$issuedAt,
            (string)$duration,
            $password,
        ]);
        $securityKey = Craft::$app->getConfig()->getGeneral()->securityKey;
        $signature = hash_hmac('sha256', $payload, $securityKey);

        return implode('.', [self::TOKEN_VERSION, $issuedAt, $duration, $signature]);
    }

    private static function _buildCodeToken(AccessCode $code, int $issuedAt, int $duration): string
    {
        $payload = implode("\0", [
            self::TOKEN_PURPOSE,
            self::CODE_TOKEN_VERSION,
            self::_getAccessScope(),
            $code->handle,
            (string)$issuedAt,
            (string)$duration,
            $code->code,
        ]);

        return implode('.', [self::CODE_TOKEN_VERSION, $code->handle, $issuedAt, $duration, self::_sign($payload)]);
    }

    private static function _isCurrent(int $issuedAt, int $issuedDuration, int $duration): bool
    {
        $currentTime = time();

        // A token issued in the future, or under a different duration setting, is never current
        if ($issuedAt > $currentTime || $issuedDuration !== $duration) {
            return false;
        }

        return $currentTime - $issuedAt < ($duration > 0 ? $duration : self::SESSION_TOKEN_MAX_AGE);
    }

    /**
     * @param AccessCode[] $codes
     */
    private static function _findNamedCode(array $codes, string $handle): ?AccessCode
    {
        foreach ($codes as $code) {
            if (!$code->getIsPassword() && strcasecmp($code->handle, $handle) === 0) {
                return $code;
            }
        }

        return null;
    }

    private static function _getCookieValue(string $name): ?string
    {
        $cookie = Craft::$app->getRequest()->getCookies()->get($name);

        return $cookie && is_string($cookie->value) && $cookie->value !== '' ? $cookie->value : null;
    }

    private static function _sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Returns what remembered access is tied to. Normally that's the current site. With `shareAccessAcrossSites`,
     * it's the domain the browser shares the cookie across, so sites on that domain with the same credentials
     * accept each other's cookies. Changing the setting changes every token, so visitors enter the code again.
     */
    private static function _getAccessScope(): string
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $site = Craft::$app->getSites()->getCurrentSite();

        if (!$settings->getShareAccessAcrossSites()) {
            return $site->uid;
        }

        $domain = Craft::$app->getConfig()->getGeneral()->defaultCookieDomain ?: parse_url((string)$site->getBaseUrl(), PHP_URL_HOST);

        return 'domain:' . strtolower(ltrim((string)$domain, '.'));
    }
}
