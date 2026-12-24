# Staging Sites

Most problems with Knock Knock show up on a staging or production server rather than locally, because settings, environment variables and the network in front of the site all differ there. Start with the [Status](../feature-tour/checking-protection.md) screen on the affected server, or run `php craft knock-knock/status` there. It shows whether each site is protected and where each value comes from.

## The Site Isn't Protected on Staging

If protection works locally but staging shows the site without a login page, check these causes in order.

### You're Signed In to Craft

Signed-in users can browse a protected site without the password. Open the site in a private browser window to see what a visitor sees.

### The Environment Doesn't Match Your Config

Craft picks the environment for multi-environment config files from the `CRAFT_ENVIRONMENT` environment variable, and only uses `ENVIRONMENT` when that isn't set. If your `.env` sets `ENVIRONMENT=staging` but `CRAFT_ENVIRONMENT` is set to something else, in the same file or by your host, a `'staging'` key in `config/knock-knock.php` is never used. Set `CRAFT_ENVIRONMENT` to match the key, or use an environment variable for `enabled` instead.

The file also needs a `'*'` key for settings that apply to every environment, even when it's empty. Without one, Craft doesn't treat the file as a multi-environment config, and the `'staging'` settings are ignored.

```php
<?php

return [
    '*' => [],
    'staging' => [
        'enabled' => true,
    ],
];
```

### An Environment Variable Isn't Set

If **Protect Site** uses an environment variable that's missing on the server, protection is off. The Status screen marks the value as coming from an environment variable, so check the server's `.env`.

### The Site URL Doesn't Match the Domain

If a site's base URL in **Settings → Sites** still points to an old domain, such as the host's temporary address, Craft may not match requests on the real domain to the site you expect, so another site's settings apply, and absolute URL rules won't match. Update the base URL, or its environment variable, to the domain visitors use.

### Your IP Address Is Allowed

If your address is in **Allow IPs**, you won't see the login page. **Your Access** on the Status screen shows whether it is.

## Entering the Password Shows a 403 Error

If the login page appears but submitting the password returns a `403` page from your CDN or firewall, it's blocking the form's `POST` request. On AWS CloudFront, allow `POST` for the behaviour that covers the login path, `knock-knock/who-is-there` by default. Other firewalls may need a rule for the same path.

## The Login Page Keeps Coming Back

If visitors enter the right password but are asked again on the next page, check whether a cache in front of the site is storing pages. Without [static caching](../feature-tour/static-caching.md) turned on, Knock Knock sends no-cache headers, but some caches ignore them. Exclude the site from the cache, or set it up for static caching.

Remembered access also ends after **Remember Access For**, an hour by default, and whenever you change the password, the access codes or that duration.

## Everyone Is Locked Out at Once

If one visitor's wrong guesses lock out everyone, Knock Knock is seeing every visitor at the same address, usually your proxy or load balancer's. Add the proxy to Craft's `trustedHosts` setting so Knock Knock can read the visitor's real address, as [Sites Behind a Proxy](../feature-tour/ip-rules.md#sites-behind-a-proxy) explains. Then unblock the address on the [Activity](../feature-tour/lockouts-activity.md) screen.

## Lockouts Never Happen

If wrong passwords never lead to a lockout, and the Activity screen stays empty, Craft's `storeUserIps` setting is probably off. Knock Knock only records IP addresses when Craft does. The Status screen warns when it's off, and [How Lockouts Work](../feature-tour/lockouts-activity.md#how-lockouts-work) shows how to turn it on.
