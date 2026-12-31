# Changelog

## Unreleased

### Fixed
- Fixed code that’s deprecated in PHP 8.4 and later.

## 3.2.0 - 2026-12-28

### Changed
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed a high-severity template injection vulnerability affecting sites with static caching enabled.
- Fixed regular expression URL rules not matching when the path’s leading slash comes after `(`, `|` or `^`. Check any rules like these after updating, as the pages they name are now protected or public as written.
- Fixed regular expression URL rules not matching accented letters in some patterns, or in a different letter case.
- Fixed URL rules for the home page not matching when written as a site URL or alias without a trailing slash.
- Fixed an error on protected pages when **Remember Access For** was set to a duration that couldn’t be read. The settings now refuse one.
- Fixed visitors not being able to unlock a site when Blitz had cached the login page. If you use Blitz, clear its cache after updating.
- Fixed the control panel’s password prompt not accepting the password while Craft’s system status is off.
- Fixed saving the Protection settings page stopping `enableCpProtection` from deciding whether the control panel is protected. If you want `enableCpProtection` to decide and have saved that page since 3.1.0, remove `cpProtectionMode` from Knock Knock’s settings in project config.
- Fixed an error on every request when a setting in the config file used `App::env()` with an environment variable that isn’t set.
- Fixed failed attempts from every IPv4 address being counted together, and IPv4 rules not matching, on servers that report IPv4 addresses in IPv6 form.
- Fixed an error where clearing **Max Failed Attempts** saved it as 0, which locked visitors out after a single wrong password.
- Fixed visitors being asked for the password early when `cookieDuration` was set in months, or in days around a daylight saving change.
- Fixed `craft.knockKnock.getLogoutUrl()` not signing visitors out on sites with a subfolder in their base URL.
- Fixed `fetch()` and GraphQL requests to protected pages being redirected to the login page, rather than getting a `401` response.
- Fixed the login page not showing a lockout until the next attempt.
- Fixed visitors not returning to the page they asked for when an event sets `promptInPlace`.
- Fixed the access decision events being triggered for console commands, which could stop every command from running when a listener read the request’s headers.
- Fixed logos being stretched on the login page.
- Fixed the login page losing styles when Craft had to publish its files on demand, such as on load-balanced sites.
- Fixed `craft.knockKnock.getLoginUrl()` and `getLogoutUrl()` ignoring absolute URLs on the same site, such as `entry.url`.
- Fixed `craft.knockKnock.hasAccess` being false for requests with the automation key.
- Fixed settings pages not saying why they couldn’t be saved when the problem was a setting on another page.
- Fixed an error on the Protection settings page when `enabled` is set to a closure in the config file.
- Fixed **Button Color** and **Background Color** not saving, or showing in the preview, on the Appearance settings page.
- Fixed a “Not Found” page appearing instead of the reason when **Allowed IPs only** couldn’t be saved.
- Fixed the Security settings page showing an error when `lockoutDuration` is 0.
- Fixed the login page preview not updating when **Show Logo** is changed, or showing saved values after a save is refused.
- Fixed the automation key’s **Copy** button not working when the control panel isn’t on HTTPS.
- Fixed an error in dev mode when a list in the config file has a single item with a custom key.
- Fixed failed attempts being kept and listed past the **Keep Activity For** setting until another wrong password was entered.
- Fixed failed attempts recording the **Redirect After Unlocking** URL instead of the page the visitor was trying to reach.
- Fixed Activity showing no attempts, or skipping the newest, after choosing a site or unblocking an address from a later page.
- Fixed Activity listing lockouts for allowed IP addresses, or while lockouts were turned off.
- Fixed searching failed attempts being case-sensitive on PostgreSQL.
- Fixed Activity describing how long attempts are kept in odd units, such as “2 months, 27 days, and 23 hours” for 90 days.
- Fixed Status reporting the control panel’s password prompt as active while **Protect Site** is off.
- Fixed Status reporting the config file as the source of a value when a control panel setting was the one in use.
- Fixed Status not showing the static caching cookie for every site.
- Fixed the command shown on the Status screen failing in some shells when no site is protected.
- Fixed Status saying site pages are open on domains where you aren’t signed in.
- Fixed saving a settings page storing the config file’s values from that environment in project config. Settings from the config file are now read-only on **All Sites**.
- Fixed the yes or no settings switching to **Yes** when saved with an environment variable that isn’t set to yes or no on that environment.
- Fixed a site losing its own password and protection settings when its handle is changed. If they’re in the config file, change the handle there as well.
- Fixed access codes being ignored when they’re written as a number in the config file. Those codes now unlock the site.
- Fixed `knock-knock/status --expect-protected` and Status reporting a site as unprotected when **IP Mode** is **Only allowed IPs** and it has no password.
- Fixed Status counting URL rules that are for another site, and not warning when none of the protected URLs are for a site.
- Fixed Status not warning when the only site’s own protection settings aren’t in use, such as after deleting the other sites.
- Fixed settings pages not saving when the config file overrides **Allowed IPs only** or **Allow IPs**, and the saved values wouldn’t let you in.

## 3.1.0 - 2026-12-15

### Added
- Added named access codes, so each person or team can have their own code alongside the password. Removing or changing a code signs out only the visitors who used it. ([#14](https://github.com/verbb/knock-knock/issues/14))
- Added an **Activity** screen to the control panel, showing current lockouts and recent failed attempts, with options to unblock an IP address or clear everything. Failed attempts can be searched by IP address or path and filtered by site. Its sidebar item shows how many IP addresses are locked out. ([#4](https://github.com/verbb/knock-knock/issues/4))
- Added failed attempt history with the site and page each attempt was made on, kept for the new `activityRetention` setting, along with permissions to view it and to unblock IP addresses. ([#4](https://github.com/verbb/knock-knock/issues/4))
- Added the `lockoutDuration` setting, so an IP address stays locked out for a set time after too many wrong passwords. Locked-out attempts now get a `429` response with a `Retry-After` header, and IPv6 addresses are counted by their /64 network.
- Added the `knock-knock/lockouts`, `knock-knock/lockouts/unblock` and `knock-knock/lockouts/clear` console commands.
- Added a **Knock Knock** section to the control panel’s sidebar, renamable with the `pluginName` setting. It opens on a **Status** screen that shows whether each site is protected, where each value comes from, anything worth checking, and the command to check protection from a deploy.
- Added the `knock-knock/status` console command, which shows how each site is protected and can fail a deploy when a site that should be protected isn’t.
- Added appearance settings for the default login page: a heading and message, a switch to show the login page logo uploaded in Craft’s General settings, a button colour, a background colour and a background pattern. The heading, message and logo can differ per site, and the Appearance settings show a live preview.
- Added the `cpProtectionMode` setting. Its **Allowed IPs only** option hides the control panel behind a plain 404 for every IP outside Allow IPs, even when the site itself isn’t protected. ([#61](https://github.com/verbb/knock-knock/issues/61))
- Added the `ipMode` setting, so allowed IPs can also be asked for the password, or be the only visitors allowed in, with a 404 for everyone else.
- Added an **Add my IP** button to the Allow IPs setting, which shows your current IP address.
- Added the `automationKey` and `automationKeyIps` settings, so test runners, monitors and other tools can reach protected pages by sending a secret in an `X-Knock-Knock-Key` header.
- Added the `shareAccessAcrossSites` setting, so visitors who unlock one site can reach the other sites on the same domain that accept the same password or code. ([#43](https://github.com/verbb/knock-knock/issues/43))
- Added `craft.knockKnock.hasAccess`, `craft.knockKnock.isProtected`, `craft.knockKnock.getLoginUrl()` and `craft.knockKnock.getLogoutUrl()` for templates, along with a sign-out action that ends a visitor’s Knock Knock access on the current site. ([#38](https://github.com/verbb/knock-knock/issues/38))
- Added the `preventIndexing` setting, on by default, which keeps protected pages out of search results when they’re served to visitors with access.
- Added the `EVENT_BEFORE_ACCESS_DECISION` and `EVENT_AFTER_ACCESS_DECISION` events to the new `Access` service, so projects can decide or change whether a request needs the password.

### Changed
- Reorganised the plugin’s settings into General Settings, Protection, Access, Exceptions, Security, Appearance, and Caching and Indexing pages, with clearer instructions. A site menu on Protection, Access and Appearance replaces the Site Settings table. Setting names in config files are unchanged, and links to the old pages still work.
- What to protect is now one choice, the whole site except some URLs or only some URLs, and can’t be saved as “only some URLs” with an empty list.
- How long access is remembered, how long attempts count and how long lockouts last now use presets, with the option of a custom value.
- Refreshed the default login page. It has a visible Password label, clearer messages for a wrong password and a lockout, and a disabled form while an IP address is locked out.
- The control panel’s password prompt is now Craft’s plain login page, headed “Control panel locked”, shown at the control panel page the visitor asked for. Visitors return to that page once they’ve entered the password, rather than the site’s homepage.
- The password prompt’s field now lets password managers fill it in.
- New installs now check for wrong passwords by default, allowing 5 in 5 minutes before a 15 minute lockout. Existing installs keep their current lockout settings.
- Protected pages now answer JSON and Ajax requests from visitors without access with a `401` response, rather than redirecting them to the password prompt, and answer CORS preflight requests with an empty `204` response.
- IP lists now accept notes after `#`, such as `203.0.113.5 # Office`, and are checked for valid IP addresses and CIDR ranges when saved.
- Protected URL rules now check database-equivalent paths with a single lookup, rather than one per exact rule. With 100 exact rules, a protected page now makes 6 database queries instead of 118.

### Fixed
- Fixed a low-severity access control vulnerability affecting the control panel’s login page.
- Fixed a low-severity access control vulnerability affecting remembered access set to last until the browser closes.
- Fixed a low-severity information disclosure vulnerability affecting protected pages with static caching enabled.
- Fixed a low-severity rate limiting vulnerability affecting failed password attempts.
- Fixed the control panel’s password prompt never letting visitors in when the control panel has its own domain.

## 3.0.20 - 2026-12-02

### Fixed
- Fixed a low-severity access control vulnerability affecting control panel protection.

## 3.0.19 - 2026-12-02

### Fixed
- Fixed a medium-severity information disclosure vulnerability affecting protected pages on sites using Blitz.

## 3.0.18 - 2026-11-29

### Fixed
- Fixed a medium-severity access control vulnerability affecting protected and unprotected URL rules.
- Fixed a medium-severity access control vulnerability affecting protected URL rules for custom routes.
- Fixed custom password prompt templates failing to submit with a “Bad Request” error when Craft’s `asyncCsrfInputs` setting is enabled. ([#80](https://github.com/verbb/knock-knock/issues/80))
- Fixed the password prompt showing the site’s SEOmatic metadata, such as its Open Graph image. The prompt now also tells search engines not to index it. ([#51](https://github.com/verbb/knock-knock/issues/51))
- Fixed the password prompt still being shown at the login path when protection is disabled. It now returns a 404. ([#67](https://github.com/verbb/knock-knock/issues/67))
- Fixed visitors sometimes being sent to an image or script, such as `/favicon.ico`, after entering the password, rather than the page they asked for.

## 3.0.17 - 2026-11-01

### Fixed
- Fixed an error on the password prompt when the Invalid Login Window Duration setting was empty or invalid. It now falls back to the default of one hour.

## 3.0.16 - 2026-10-28

### Added
- Added the `enableStaticCaching` and `staticCacheCookieName` settings, which allow the password prompt and protected pages to be statically cached (e.g. by Craft Cloud), using an access cookie that’s included in the cache keys. ([#86](https://github.com/verbb/knock-knock/pull/86))

### Fixed
- Fixed protected pages missing no-cache headers after successful access when static caching is disabled.

## 3.0.15 - 2026-10-22

### Changed
- Updated the minimum required Craft version to 5.9.12.
- Updated the frontend build toolchain to Vite 8.3.4.

### Fixed
- Fixed a high-severity access control vulnerability. ([GHSA-8q3v-4c8v-fr9g](https://github.com/verbb/knock-knock/security/advisories/GHSA-8q3v-4c8v-fr9g))
- Fixed a medium-severity access control vulnerability affecting protected URL rules. ([GHSA-8q3v-4c8v-fr9g](https://github.com/verbb/knock-knock/security/advisories/GHSA-8q3v-4c8v-fr9g))
- Fixed a medium-severity access control vulnerability affecting URL aliases.
- Fixed a low-severity access control vulnerability affecting regular-expression URL rules.

## 3.0.14 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 3.0.13 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 3.0.12 - 2026-10-05

### Changed
- Updated the required version of `verbb/base` to 3.0.19.
- Replaced the CodeKit stylesheet build with Vite and moved web assets to `src/web`.

### Fixed
- Fixed a high-severity access control vulnerability.
- Fixed a medium-severity cross-site request forgery vulnerability affecting password-gate lockouts.
- Fixed a medium-severity access control vulnerability affecting regular-expression URL rules.
- Fixed a medium-severity open redirect vulnerability.
- Fixed a medium-severity access control vulnerability affecting protected URL matching.
- Fixed a medium-severity access control vulnerability affecting access cookies.
- Fixed a low-severity access control vulnerability.
- Fixed a low-severity access control vulnerability affecting denied IP addresses with access cookies.
- Fixed a low-severity access control vulnerability affecting zero-prefix CIDR rules.
- Fixed a low-severity sensitive data storage vulnerability.
- Fixed a low-severity resource exhaustion vulnerability affecting invalid-login records.

## 3.0.11 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed a high-severity access control vulnerability.

## 3.0.10 - 2026-09-23

### Fixed
- Fix saving one settings page resetting settings on the other pages. (#84).

## 3.0.9 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.

## 3.0.8 - 2026-09-13

### Changed
- Normalize plugin settings.

## 3.0.7 - 2026-08-29

### Added
- Add `cookieDuration` setting to control how long a visitor stays logged in for before being asked for the password again. Previously hard-coded to one hour.

### Fixed
- Fix `enabled` callback functions in config files no longer working after environment variable support was added in 3.0.6. (#83).

## 3.0.6 - 2026-06-05

### Added
- Add support for environment variables in password and enabled settings, including Control Panel autosuggestions.

### Fixed
- Fix password comparison timing vulnerability.

## 3.0.5 - 2025-11-29

### Changed
- Ensure rendering templates set a `no-cache` header for Craft Cloud.

## 3.0.3 - 2025-05-01

### Fixed
- Fix normalization of multi-line settings like URLs and IPs.

## 3.0.2 - 2025-02-05

### Fixed
- Fix layout in Craft 5.6 and match new front-end login theme.

## 3.0.1 - 2024-07-21

### Added
- Allow `enabled` to be set using a callback function in config files.

### Changed
- Update English translations.

### Fixed
- Fix multi-site protected/unprotected URLs not being honoured.
- Fix an error when trying to determine multi-site plugin settings for installs where no primary site exists yet.

## 3.0.0 - 2024-05-13

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

## 2.0.14 - 2025-11-29

### Changed
- Ensure rendering templates set a `no-cache` header for Craft Cloud.

## 2.0.13 - 2025-07-18

### Changed
- Update English translations.

## 2.0.12 - 2024-07-21

### Added
- Allow `enabled` to be set using a callback function in config files.

### Changed
- Update English translations.

### Fixed
- Fix multi-site protected/unprotected URLs not being honoured.

## 2.0.11 - 2023-11-09

### Changed
- Action request endpoints are now no longer protected.

### Fixed
- Fix too-early call on `User::getIdentity()` when plugin is disabled, for better performance.

## 2.0.10 - 2023-06-05

### Fixed
- Fix an error when checking the enabled state of the plugin.

## 2.0.9 - 2023-05-27

### Added
- Add `Cache-Control` headers when redirecting.

### Fixed
- Fix an incorrect check for enabled state for multi-site installs.

## 2.0.8 - 2023-03-02

### Fixed
- Fix `unprotectedUrls` as a config option not working correctly.

## 2.0.7 - 2023-01-18

### Changed
- Only admins are now allowed to access plugin settings.

### Fixed
- Fix Protected URLs/Unprotected URLs not working correctly for multiple values when set via the control panel.

## 2.0.6 - 2022-12-10

### Added
- Add `enableCpProtection` plugin setting.

### Fixed
- Fix login challenge when accessing the control panel.

## 2.0.5 - 2022-11-16

### Fixed
- Fix an error introduced in 2.0.4.

## 2.0.4 - 2022-11-15

### Added
- Add support for Cloudflare remote IP checking.
- Add support to block CP-based pages, not just site-based requests.

## 2.0.3 - 2022-10-19

### Fixed
- Fix an issue with live preview checks for access control.

## 2.0.2 - 2022-07-13

### Fixed
- Fix `protectedUrls`, and `unprotectedUrls` URLs partial-matching incorrectly due to Regex rules.
- Better normalising of `allowIps`, `denyIps`, `protectedUrls`, and `unprotectedUrls` settings.
- Revert infinite loop check, which results in incorrect redirect URLs.

## 2.0.1 - 2022-07-12

### Fixed
- Fix an error when installing the plugin.

## 2.0.0 - 2022-07-10

### Added
- Add resave console command for elements.
- Add checks for registering events for performance.
- Add `archiveTableIfExists()` to install migration.

### Changed
- Now requires PHP `8.0.2+`.
- Now requires Craft `4.0.0+`.
- Now requires Knock Knock `1.2.16` in order to update from Craft 3.
- Rename service classes.
- Rename base plugin methods.
- Use `Application::EVENT_INIT` to test access to ensure Craft is initialized properly.

## 1.2.17 - 2022-07-10

### Added
- Allow arrays in config settings for `allowIps`, `denyIps`, `protectedUrls`, `unprotectedUrls`. (thanks @Diewy).

### Fixed
- Fix a potential infinite redirect loop if changing from `http` to `https`.

## 1.2.16 - 2021-09-17

### Fixed
- Fix site-based custom templates not working correctly.

## 1.2.15 - 2021-06-30

### Added
- Add support for custom CP-based templates. (thanks @seibert-io).
- Add support for IPv4 and IPv6 CIDR blocks in allowIps and denyIps config. (thanks @onstuimig).

### Changed
- Deny access to settings for non-admins.

### Fixed
- Fix redirect URL not using the referrer URL after logging in.

## 1.2.14 - 2020-11-29

### Fixed
- Fix potential error redirecting to non-site URLs after login. In some cases, this caused redirecting to a cpresources asset.
- Fix cookie not respecting the Craft `defaultCookieDomain` config setting.

## 1.2.13 - 2020-09-10

### Fixed
- Fix incorrect `loginUrl` route, causing issues on some site setups (subdirectory installs).

## 1.2.12 - 2020-08-14

### Added
- Allow env variables to be used in allow/deny IPs.

### Fixed
- Fix login path not resolving correctly for some multi-site installs.

## 1.2.11 - 2020-08-10

### Fixed
- Fix challenge URL not being correct for nested URLs.

## 1.2.10 - 2020-07-13

### Added
- Add `useRemoteIp` to opt-in to more stricter IP checks if security is your concern.

### Fixed
- Revert behaviour of using remote IP for checking user IP. Too many issues and edge-cases.

## 1.2.9.2 - 2020-06-22

### Fixed
- Fix potential issue splitting multi-line settings (allowIps, denyIps, protectedUrls).

## 1.2.9.1 - 2020-06-18

### Fixed
- Fix error introduced in 1.2.9.

## 1.2.9 - 2020-06-17

### Deprecated
- Deprecate `whitelistIps`. Use `allowIps` instead.
- Deprecate `blacklistIps`. Use `denyIps` instead.

## 1.2.8 - 2020-05-20 [CRITICAL]

### Fixed
- Fix fetching the IP for a user that could allow spoofing via headers. Vulnerability `IP Whitelist bypass` reported by Paweł Hałdrzyński.
- Ensure redirect param is validated to prevent malicious redirection. For custom forms, please update the redirect input to use `{{ redirect | hash }}` otherwise logins will not work. Vulnerability `Open-redirect` reported by Paweł Hałdrzyński.

## 1.2.7 - 2020-04-21

### Added
- Add `forcedRedirect` to force a redirected URL once logging in.

## 1.2.6 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 1.2.5 - 2020-04-15

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.

## 1.2.4.2 - 2020-04-01

### Fixed
- Realllly fix live preview from cross-domains.

## 1.2.4.1 - 2020-03-31

### Fixed
- Fix error thrown for console requests.

## 1.2.4 - 2020-03-31

### Fixed
- Re-organise access testing code, and support cross-domain live preview (properly, through tokens).

## 1.2.3 - 2020-03-30

### Fixed
- Exclude live preview requests from blocking access.

## 1.2.2 - 2020-03-14

### Fixed
- Fix asset bundles causing style issues in the CP.

## 1.2.1 - 2020-02-25

### Added
- Add support for Regex in protected URLs.

### Fixed
- Fix protected URL comparison taking into account query strings, when it shouldn't.

## 1.2.0 - 2020-01-30

### Added
- Add Craft 3.4 compatibility.

## 1.1.2 - 2020-01-07

### Fixed
- Fix `yii\base\InvalidConfigException` error thrown in some instances.

## 1.1.1 - 2019-11-27

### Added
- Added Custom login path. Thanks @X-Tender.
- Allow IPs to be whitelisted from login protection.
- Add Protected URLs to set specific URLs (and only those) for password protection.

### Fixed
- Update redirect input.
= Fix redirection after login.

## 1.1.0 - 2019-06-05

### Added
- Add lock-out and security behaviour.
- Add multi-site settings.
- Add custom template setting.
- New icon.
- Add override notice for settings fields.

## 1.0.3 - 2019-02-09

### Fixed
- Fix console requests throwing an error.

## 1.0.2 - 2019-02-02

### Changed
- Downgrade requirement to Craft 3.0.x.

### Fixed
- Fix settings not saving.

## 1.0.1 - 2019-01-30

### Added
- Added `enabled` setting.

## 1.0.0 - 2019-01-26

- Initial release.
