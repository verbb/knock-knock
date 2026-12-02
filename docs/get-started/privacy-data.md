# Privacy & Data

Knock Knock runs entirely inside your own Craft install. Verbb never receives, stores or processes your site’s content or your visitors’ personal data, so you don’t need a data processing agreement with Verbb to use Knock Knock.

Knock Knock doesn’t collect analytics or send usage data to Verbb or anyone else.

Information you share with Verbb directly, such as support requests, is covered by our [privacy policy](https://verbb.io/privacy).

## External Services

Knock Knock doesn’t connect to any external services.

## Stored Data

When a visitor enters a wrong password or access code, Knock Knock records the attempt with the visitor's IP address, the site, the page they were trying to reach and the time. It uses these records to lock out IP addresses that make too many wrong attempts, and shows them on the [Activity](../feature-tour/lockouts-activity.md) screen. What the visitor typed is never stored.

Attempts are only recorded while **Limit Failed Attempts** is on (the [`checkInvalidLogins`](configuration.md#checkinvalidlogins) setting) and Craft's [storeUserIps](https://craftcms.com/docs/5.x/reference/config/general.html#storeuserips) setting is on. Attempts from addresses in **Allow IPs** are never recorded. Records are deleted once they're older than **Keep Activity For** (the [`activityRetention`](configuration.md#activityretention) setting, 7 days by default), except for attempts that still count towards a lockout. Knock Knock also keeps no more than 10,000 attempts in total, removing the oldest first. You can remove every record at once with **Clear activity** on the Activity screen, or with the [`knock-knock/lockouts/clear`](../developers/console-commands.md#knock-knock-lockouts-clear) console command.

Visitors who unlock the site get a cookie that remembers their access. It holds a signed token and, for an access code, the code's handle. It holds nothing that identifies the visitor.

## Craft Plugin Store

Knock Knock is listed on the Craft Plugin Store, which is run by Pixel & Tonic, the makers of Craft. Craft contacts Pixel & Tonic to check for updates and licences for your installed plugins, and their [privacy policy](https://craftcms.com/privacy) covers that information.
