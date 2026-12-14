# Passwords & Access Codes

Visitors unlock a protected site by entering the password or an access code on the login page. The password is the one everyone can use. Access codes let you give a person or team their own way in, so you can take one away without changing it for everyone else.

## Setting the Password

Go to **Knock Knock → Settings → Access** and enter a **Password**. Use an environment variable, such as `$KNOCK_KNOCK_PASSWORD`, so the password isn't committed with your project config. The settings warn you when a plain password is saved in project config.

Changing the password signs out everyone who unlocked the site with the old one. Visitors who used an access code stay signed in.

## Giving People Their Own Code

Suppose you're sharing a staging site with a client and an outside agency. Give each their own access code alongside the password. When the agency's work is finished, remove their code, and only the people who used it are asked again. The client isn't affected.

![Access settings with the site password and three access codes, each read from an environment variable](../../screenshots/settings-access.png)

Add codes under **Access Codes**, with a **Label** for your own reference, a **Handle** and the **Code** itself. Handles start with a letter and contain only letters, numbers, dashes and underscores. The code can be an environment variable, and a code whose variable isn't set is ignored. Changing a code's value signs out the people who used it, the same as removing it.

Codes added in the control panel apply to every site. To add codes for one site on a multi-site install, use the [`accessCodes`](../get-started/configuration.md#accesscodes) setting under `siteSettings` in a config file.

```php
<?php

return [
    'accessCodes' => [
        'client' => ['label' => 'Client', 'code' => '$CLIENT_CODE'],
        'agency' => ['label' => 'Agency', 'code' => '$AGENCY_CODE'],
    ],
];
```

The login page doesn't say whether someone entered the password or a code. Both go in the same field.

## Remembering Access

Once a visitor unlocks the site, a cookie remembers them until **Remember Access For** runs out, an hour by default. The time runs from when they unlocked the site, and browsing doesn't extend it. Choose **Until the browser closes** to make visitors enter the password again in each browser session. Browsers that restore sessions can keep that cookie for days, so access ends after a day either way. Changing this setting signs everyone out.

Access is remembered for each site separately. On a multi-site install where several sites share a domain, [Share Access Across Sites](multi-site.md#sharing-access-between-sites) lets one unlock cover them all.

Remembered access is a browser cookie, so a visitor on another browser or device enters the password again. You can add a sign-out link to your templates with [`craft.knockKnock.getLogoutUrl()`](../template-guides/checking-access.md#letting-visitors-sign-out).

## Where Visitors Go After Unlocking

Visitors return to the page they asked for. To send everyone to one page instead, such as a welcome page for reviewers, enter it under **Redirect After Unlocking**.

The login page lives at `knock-knock/who-is-there`. To use another path, such as `preview-login`, change **Login Path**.
