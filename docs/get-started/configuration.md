# Configuration

You can customise Knock Knock’s settings using a PHP configuration file. This is optional: each setting has a default, so you only need to include the values you want to change.

To override a setting, create `knock-knock.php` in your Craft project’s `/config` directory and return an array of setting names and values. For example, the following will read the password from an environment variable:

```php
<?php

return [
    'password' => '$KNOCK_KNOCK_PASSWORD',
];
```

All other settings keep their defaults. Add any further settings you want to change to the same array. The options below explain the available settings and their defaults. You can also manage many of these settings in the control panel under **Knock Knock → Settings**. A setting at the top level of this file wins, and its field there is read-only on any environment the file sets it for.

## Configuration Options

### General Settings

::: reference
#### `pluginName`

**Type:** `string` · **Default:** `'Knock Knock'`

The section's name in the control panel sidebar and breadcrumbs, up to 52 characters.
:::

### Protection

::: reference
#### `enabled`

**Type:** `bool|string|Closure` · **Default:** `false`

Whether visitors need a password to see the site. Use an environment variable, such as `'$KNOCK_KNOCK_ENABLED'`, or Craft's multi-environment config to turn protection on for staging and off for production. A closure is called on each request and should return `true` or `false`. See [Protecting a Site](../feature-tour/protecting-a-site.md).
:::

::: reference
#### `protectedUrls`

**Type:** `array|string|null` · **Default:** `[]`

The only URLs to protect. Leave it empty to protect the whole site. When it lists any URLs, every other page stays public. Entries can be relative paths, absolute URLs on the current site, aliases such as `@web/members`, or regular expressions. [URL Rules](../feature-tour/url-rules.md) explains how each kind of entry matches.
:::

::: reference
#### `unprotectedUrls`

**Type:** `array|string|null` · **Default:** `[]`

URLs that stay public while the rest of the site is protected, such as a webhook endpoint or a holding page. An unprotected URL stays public even when it also matches `protectedUrls`. Entries use the same formats as `protectedUrls`.
:::

::: reference
#### `cpProtectionMode`

**Type:** `string|null` · **Default:** `null`

How the control panel is protected. Use `'off'`, `'password'` to ask for the site password before every control panel page, Craft's login page included, or `'allowedIpsOnly'` to return a plain 404 for the whole control panel to every IP address outside `allowIps`, signed-in users included. It hides the control panel but doesn't block Craft's front-end action URLs, such as sign-in. The `'allowedIpsOnly'` mode works whether or not `enabled` is on. When this is `null`, `enableCpProtection` decides between `'off'` and `'password'`.

The control panel refuses to save `'allowedIpsOnly'` when `allowIps` is empty or doesn't include your own IP address. A config file can't check that, so make sure `allowIps` is right before you set it there. See [Control Panel Protection](../feature-tour/control-panel-protection.md).
:::

::: reference
#### `enableCpProtection`

**Type:** `bool|string` · **Default:** `false`

Whether the control panel asks for the site password, when `cpProtectionMode` isn't set. It accepts an environment variable.
:::

### Access

::: reference
#### `password`

**Type:** `string` · **Default:** `''`

The password every visitor can use. Use an environment variable, such as `'$KNOCK_KNOCK_PASSWORD'`, so the password isn't committed with your project config. Changing it signs out the visitors who used the old one.

When protection is on and there's no password or access code, the login page refuses every attempt, so a missing environment variable never leaves the site open.
:::

::: reference
#### `accessCodes`

**Type:** `array` · **Default:** `[]`

Named codes visitors can enter instead of the password, keyed by handle. Each code can have a `label` for your own reference, and its `code` can be an environment variable. Removing or changing one code signs out only the visitors who used it. A code whose environment variable isn't set is ignored. Put quotes around a code that's only numbers, because PHP reads a number that starts with a zero differently, so `0123` without quotes becomes `83`.

```php
'accessCodes' => [
    'clientA' => ['label' => 'Client A', 'code' => '$CLIENT_A_CODE'],
    'reviewers' => '$REVIEWER_CODE',
],
```

Handles start with a letter and contain only letters, numbers, dashes and underscores. Codes set under `siteSettings` apply to that site alongside these, and replace a code with the same handle. See [Passwords & Access Codes](../feature-tour/passwords-access-codes.md).
:::

::: reference
#### `cookieDuration`

**Type:** `string|int` · **Default:** `3600`

How long a visitor stays unlocked before being asked again, as a number of seconds or a duration Craft understands, such as `'P1D'` for a day. Set it to `0` for access that lasts until the visitor closes their browser, or a day at most. The duration runs from when the visitor unlocks the site, and browsing doesn't extend it. Changing it signs out everyone who's unlocked the site.

With `enableStaticCaching` on, this only sets the browser cookie's expiry, and changing it doesn't sign anyone out. See [Static Caching](../feature-tour/static-caching.md#what-changes-with-static-caching).
:::

::: reference
#### `shareAccessAcrossSites`

**Type:** `bool|string` · **Default:** `false`

Whether a visitor who unlocks one site can reach the other sites on the same domain that accept the same password or access code. Remembered access is then tied to the domain rather than the site, using Craft's `defaultCookieDomain` when it's set. Sites with different credentials still ask for their own. Changing this setting signs everyone out once. See [Multi-Site](../feature-tour/multi-site.md#sharing-access-between-sites).
:::

::: reference
#### `loginPath`

**Type:** `string` · **Default:** `''`

The path where visitors enter the password. Leave it empty to use `knock-knock/who-is-there`.
:::

::: reference
#### `forcedRedirect`

**Type:** `string` · **Default:** `''`

Where to send visitors once they've unlocked the site. Leave it empty to return each visitor to the page they asked for.
:::

### Exceptions

::: reference
#### `ipMode`

**Type:** `string` · **Default:** `'bypass'`

How `allowIps` combine with the password on protected pages. `'bypass'` lets allowed IPs skip the password and shows everyone else the login page. `'password'` asks allowed IPs for the password too, and returns a 404 to everyone else. `'only'` lets allowed IPs in without the password, and returns a 404 to everyone else. Unprotected URLs stay public in every mode, and signed-in Craft users can still reach the site. See [IP Rules](../feature-tour/ip-rules.md#choosing-an-ip-mode).
:::

::: reference
#### `allowIps`

**Type:** `array|string|null` · **Default:** `[]`

IP addresses or CIDR ranges that are treated as trusted, as `ipMode` describes. Allowed IPs are never locked out after wrong passwords, and an allow entry wins when the same address also matches `denyIps`.

You can add a note to any line after `#`, such as `203.0.113.5 # Office`. Entries must be IP addresses or CIDR ranges.
:::

::: reference
#### `denyIps`

**Type:** `array|string|null` · **Default:** `[]`

IP addresses or CIDR ranges that can never unlock protected pages. A denied visitor can't enter the password or use access they were given earlier, but unprotected URLs stay public to them.
:::

::: reference
#### `automationKey`

**Type:** `string` · **Default:** `''`

A secret that test runners, uptime monitors, screenshot tools and other automated clients can send in an `X-Knock-Knock-Key` header to reach protected pages without the password. Use an environment variable, such as `'$KNOCK_KNOCK_AUTOMATION_KEY'`. Change or remove it to revoke it. See [Automation Key](../feature-tour/automation-key.md).
:::

::: reference
#### `automationKeyIps`

**Type:** `array|string|null` · **Default:** `[]`

IP addresses or CIDR ranges the automation key is accepted from. Leave it empty to accept the key from anywhere.
:::

### Security

::: reference
#### `checkInvalidLogins`

**Type:** `bool` · **Default:** `true`

Whether to record wrong passwords and lock out IP addresses that make too many. Craft's [storeUserIps](https://craftcms.com/docs/5.x/reference/config/general.html#storeuserips) setting must also be on, as Knock Knock only stores IP addresses when Craft does. See [Lockouts & Activity](../feature-tour/lockouts-activity.md).
:::

::: reference
#### `maxInvalidLogins`

**Type:** `int` · **Default:** `5`

The number of wrong passwords an IP address can make inside `invalidLoginWindowDuration` before it's locked out.
:::

::: reference
#### `invalidLoginWindowDuration`

**Type:** `string|int` · **Default:** `'300'`

How long wrong passwords count towards a lockout, in seconds or as a duration such as `'PT5M'`. An empty or unreadable value uses one hour.
:::

::: reference
#### `lockoutDuration`

**Type:** `string|int|null` · **Default:** `'900'`

How long an IP address stays locked out once it makes too many wrong attempts inside `invalidLoginWindowDuration`, in seconds or as a duration. While it's locked out, the login page responds with a `429` status and a `Retry-After` header. Leave it empty to lock an IP address out only for as long as it has too many attempts inside the window.
:::

::: reference
#### `activityRetention`

**Type:** `string|int|null` · **Default:** `'P7D'`

How long failed attempts are kept for the Activity screen, in seconds or as a duration. Attempts that still count towards a lockout are always kept, however this is set. Leave it empty to keep attempts only while they count.
:::

::: reference
#### `useRemoteIp`

**Type:** `bool` · **Default:** `false`

Whether to use the connecting IP address and ignore forwarded headers such as `X-Forwarded-For`. This is the strictest option, but behind a proxy or load balancer it identifies the proxy, so every visitor shares one address.

When this is off, Knock Knock still uses the connecting address unless it matches a specific proxy IP address or CIDR range in Craft's `trustedHosts` setting, and the forwarded header is permitted by that entry and Craft's `ipHeaders` setting. Craft's default `trustedHosts` value of `any` isn't treated as a trusted proxy. See [IP Rules](../feature-tour/ip-rules.md#sites-behind-a-proxy).
:::

### Appearance

::: reference
#### `template`

**Type:** `string` · **Default:** `''`

A site template to show instead of the default login page, such as `_knock-knock/login`. The appearance settings below don't apply to a custom template. See [Custom Login Page](../template-guides/custom-login-page.md).
:::

::: reference
#### `loginHeading`

**Type:** `string` · **Default:** `''`

The default login page's heading, up to 100 characters. Leave it empty for “Site locked”.
:::

::: reference
#### `loginMessage`

**Type:** `string` · **Default:** `''`

A short message under the default login page's heading, such as who to ask for the password, up to 500 characters.
:::

::: reference
#### `showLogo`

**Type:** `bool|string` · **Default:** `true`

Whether the default login page shows the login page logo uploaded in Craft's **Settings → General**, which needs Craft Pro. Nothing is shown until a logo is uploaded.
:::

::: reference
#### `loginButtonColor`

**Type:** `string` · **Default:** `''`

The default login page's button colour, as a six-digit hex colour such as `#e5422b`. Leave it empty for Craft's red.
:::

::: reference
#### `loginBackgroundColor`

**Type:** `string` · **Default:** `''`

The default login page's background colour, as a six-digit hex colour. Leave it empty for Craft's light gray.
:::

::: reference
#### `loginBackgroundPattern`

**Type:** `string` · **Default:** `'dots'`

A faint pattern behind the default login page's form, either `'none'`, `'dots'` or `'grid'`. It's drawn in a tint of the text colour, or in white on a dark background colour.
:::

### Caching and Indexing

::: reference
#### `preventIndexing`

**Type:** `bool|string` · **Default:** `true`

Whether protected pages ask search engines not to index them, with an `X-Robots-Tag: noindex, nofollow` header, when they're served to someone with access. The login page always sends it.
:::

::: reference
#### `enableStaticCaching`

**Type:** `bool|string` · **Default:** `false`

Whether the login page and protected pages can be cached by a static cache or CDN, such as [Craft Cloud's](https://craftcms.com/docs/cloud/static-caching.html). When it's off, Knock Knock sends no-cache headers with the login page and protected pages.

When it's on, everyone who unlocks the site gets an access cookie with the same value, and your static cache must include that cookie in its cache keys for every URL. **Only turn this on once your cache rules include the cookie.** Read [Static Caching](../feature-tour/static-caching.md) before turning it on.
:::

::: reference
#### `staticCacheCookieName`

**Type:** `string` · **Default:** `''`

The name of the access cookie your cache rules include when `enableStaticCaching` is on. Leave it empty to use `knockKnockAccess`. Cookie names may only contain letters, numbers and the characters `` !#$%&'*+-^_`|~ ``.
:::

### Multi-Site

::: reference
#### `siteSettings`

**Type:** `array` · **Default:** `[]`

Settings for individual sites, keyed by site handle. See [Settings for Each Site](#settings-for-each-site) below.
:::

## Settings for Each Site

On a multi-site install, these settings can differ between sites: `enabled`, `password`, `accessCodes`, `loginPath`, `template`, `loginHeading`, `loginMessage`, `showLogo`, `enableCpProtection`, `enableStaticCaching`, `staticCacheCookieName`, `preventIndexing` and `shareAccessAcrossSites`. Set them under `siteSettings`, keyed by site handle.

A value set at the top level of the file applies to every site and wins over the same setting in `siteSettings`. A top-level value that's `false` or empty leaves each site to its own. So to give sites different values, leave the setting out of the top level, or set it to `false` or `''` there.

A top-level environment variable, such as `'enabled' => '$KNOCK_KNOCK_ENABLED'`, always counts as a value, even when the variable is off or isn't set. If only some sites should use a variable, set it under each of those sites in `siteSettings` instead.

[`accessCodes`](#accesscodes) works differently. A site's codes are added to the top-level ones, and replace a code with the same handle.

`showLogo` and `preventIndexing` are on by default, so leaving them out isn't enough. Set them to `false` at the top level, then to `true` for each site that should keep them on.

```php
<?php

return [
    'siteSettings' => [
        'default' => [
            'enabled' => true,
            'password' => '$KNOCK_KNOCK_PASSWORD',
        ],
        'shop' => [
            'enabled' => true,
            'password' => '$SHOP_PASSWORD',
            'loginHeading' => 'Shop preview',
        ],
    ],
];
```

Here the `default` and `shop` sites each have their own password, and any other site isn't protected. [Multi-Site](../feature-tour/multi-site.md) explains how access works across sites.
