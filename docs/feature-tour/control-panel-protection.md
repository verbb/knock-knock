# Control Panel Protection

Craft's login page is public by default, so anyone who finds `/admin` can try to sign in. Control panel protection puts something in front of it. Choose how under **Protect Control Panel** in **Knock Knock → Settings → Protection**.

| Option | What Happens |
| --- | --- |
| **Off** | Craft's login page is open to everyone. |
| **Password prompt** | Visitors enter the site password, or an access code, before they reach Craft's login page. |
| **Allowed IPs only** | Only addresses in Allow IPs can reach the control panel. Everyone else gets a 404, signed-in users included. |

## Asking for the Password First

**Password prompt** shows a login page, headed “Control panel locked”, in place of every control panel page until the visitor enters the password. That includes Craft's own login page and the set password and email verification links Craft sends to control panel users. Once the password is right, the visitor carries on to the page they asked for. It uses the same password and access codes as the site, and asks signed-in users too until they've entered it. It only applies while **Protect Site** is on, so it suits staging sites where the whole site is locked anyway.

![The control panel's password prompt, headed “Control panel locked”, in Craft's plain style](../../screenshots/control-panel-prompt.png)

On a multi-site install, the control panel uses the primary site's settings, so its password, access codes and **Protect Site** come from the primary site.

Entering the password on the control panel remembers access at the control panel's own address. When the control panel has its own domain, set with Craft's `baseCpUrl` setting, visitors enter the password there and on the site separately, unless both share cookies through Craft's `defaultCookieDomain` setting.

The prompt covers pages. Requests sent straight to Craft's actions, such as a webhook or a sign-in form posted to `/admin/actions/users/login`, still reach Craft, as they do on the front end, so integrations and headless front ends keep working. Someone who knows a Craft password can still sign in that way, but every control panel page asks them for the site password before it shows anything. JSON and Ajax requests for a control panel page get a `401` response rather than the prompt.

## Hiding the Control Panel From Everyone Else

**Allowed IPs only** suits a live site whose editors always work from known networks. Anyone outside [Allow IPs](ip-rules.md#allowing-trusted-addresses) gets a plain “Not Found” response for every control panel URL, so the control panel doesn't reveal it exists. Signed-in users outside those networks can't open the control panel either. This works whether or not the site itself is protected.

This hides the control panel. It doesn't block accounts. Craft's sign-in and other actions sent to the front end, such as `/actions/users/login`, still work from any address, so a stolen password or session can still be used through them, within that user's permissions. Keep strong passwords and two-step verification for control panel users.

Sites using Craft's `headlessMode` send their front-end forms and webhooks to control panel action URLs, so with this option those get a 404 from any address outside Allow IPs too.

Add your addresses to **Allow IPs** on the Exceptions page before choosing this option. The settings refuse to save it while Allow IPs is empty, or while it doesn't include the address you're connecting from, so you can't lock yourself out. The [Status](checking-protection.md) screen's **Your Access** shows whether your address would reach the control panel.

If your address changes and you're locked out, set the [`cpProtectionMode`](../get-started/configuration.md#cpprotectionmode) setting to `'off'` in `config/knock-knock.php` on the server. The config file overrides the saved setting, so you can sign in and fix Allow IPs. Before you remove the override, check that **Your Access** on the Status screen says your address is in Allow IPs, because the settings don't check that while the override is there.

```php
<?php

return [
    'cpProtectionMode' => 'off',
];
```

Front-end requests to Craft's account pages, such as a site login form, aren't affected by either option.
