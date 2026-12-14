# Lockouts & Activity

A shared password can be guessed, so Knock Knock limits how many wrong attempts one address can make. An address that makes too many is locked out for a while. The **Activity** screen shows who's locked out and recent wrong attempts, so you can let a client back in when they've mistyped the password a few times.

## How Lockouts Work

With the default settings, an IP address that enters a wrong password or code 5 times within 5 minutes is locked out for 15 minutes. While it's locked out, the login page's form is disabled and tells the visitor how many minutes to wait, and the response has a `429` status with a `Retry-After` header, so well-behaved tools know when to try again.

![The login page during a lockout, with the form disabled and a message to try again in 15 minutes](../../screenshots/login-page-lockout.png)

IPv6 addresses are counted by their /64 network, which is usually one household or office, so a visitor can't get around the limit by switching to another address in the same network. Addresses in **Allow IPs** are never counted or locked out.

Change the limits in **Knock Knock → Settings → Security**. **Max Failed Attempts** and the period they're counted over set how many wrong attempts lead to a lockout, and **Lockout Duration** sets how long it lasts. Choose **Until its attempts are older than the window** to lock an address out only while it has too many recent attempts, with no fixed lockout period. Turn off **Limit Failed Attempts** to stop recording attempts and locking addresses out.

Lockouts need Craft's [storeUserIps](https://craftcms.com/docs/5.x/reference/config/general.html#storeuserips) setting, because Knock Knock only stores IP addresses when Craft does. While it's off, the settings still save but nothing is recorded, and both the Security settings and the [Status](checking-protection.md) screen say so. Turn it on in `config/general.php`.

```php
<?php

use craft\config\GeneralConfig;

return GeneralConfig::create()
    ->storeUserIps(true);
```

Lockouts depend on knowing each visitor's real address. Behind a proxy or load balancer, check [Sites Behind a Proxy](ip-rules.md#sites-behind-a-proxy), or every visitor could share one address and one lockout.

## Seeing Lockouts and Failed Attempts

Open **Knock Knock → Activity** in the control panel's sidebar. Its sidebar item shows how many addresses are currently locked out.

**Current Lockouts** lists each locked-out address or IPv6 network, with its number of attempts, its last attempt and how long until the lockout ends. To let someone back in early, click **Unblock** on their row. This removes that address's recorded attempts.

![The Activity screen with two current lockouts above a list of failed attempts](../../screenshots/activity.png)

**Failed Attempts** lists wrong passwords and codes, newest first, with the IP address, site, page and date of each. Search by IP address or path to find one visitor's attempts, and on a multi-site install, filter by site. What the visitor typed is never stored.

**Clear activity** at the top of the screen removes every recorded attempt and ends all lockouts.

## Keeping Activity

Failed attempts are kept for 7 days, then removed. Change this with **Keep Activity For** in the Security settings. Attempts that still count towards a lockout are always kept, so shortening the period never ends a lockout early. [Privacy & Data](../get-started/privacy-data.md#stored-data) explains what's stored.

## Letting Others Manage Lockouts

Admins can always see and manage the Activity screen. To let a project manager or support person unblock clients without access to Knock Knock's settings, give them the [Knock Knock permissions](permissions.md). You can also list, unblock and clear lockouts from the command line with the [lockouts console commands](../developers/console-commands.md#lockouts).
