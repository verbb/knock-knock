# IP Rules

IP rules let you treat visitors differently depending on where they connect from. You might let your office skip the password, block an address that keeps guessing, or make a site reachable only from your company network. Set them in **Knock Knock → Settings → Exceptions**.

## Allowing Trusted Addresses

List trusted addresses under **Allow IPs**, one per line. Each line is an IP address, such as `203.0.113.5`, or a CIDR range that covers a network, such as `203.0.113.0/24` or `2001:db8::/32`. Add a note after `#` so everyone knows whose address it is.

![Exceptions settings with noted Allow IPs and an automation key limited to two IP ranges](../../screenshots/settings-exceptions.png)

```
203.0.113.5 # Office
198.51.100.0/24 # Agency VPN
```

Click **Add my IP** to add the address you're connecting from, with your name as its note. The settings show your current IP address, and check every line is a valid address or range when you save.

Allowed IPs are never locked out after wrong passwords.

## Choosing an IP Mode

**IP Mode** decides what Allow IPs do on protected pages.

| IP Mode | Allowed IPs | Everyone Else |
| --- | --- | --- |
| **Allowed IPs skip the password** | Reach protected pages without the password. | See the login page. |
| **Allowed IPs also need the password** | See the login page and enter the password. | Get a 404. |
| **Only allowed IPs** | Reach protected pages without the password. | Get a 404. |

The first is the default, and suits a staging site that clients reach from anywhere while your team works from the office. The other two hide the site from anyone outside your networks, so it doesn't even show a login page. Use **Allowed IPs also need the password** when the office network is shared and you still want a password, and **Only allowed IPs** for an internal site that only your company should see.

In every mode, unprotected URLs stay public, and signed-in Craft users and previews still get through. The 404 is a plain “Not Found” response, so it doesn't reveal that the site is protected.

## Blocking Addresses

List addresses under **Deny IPs** to stop them unlocking the site. A denied visitor sees the login page, but entering the password only shows “This IP address can't unlock the site.”, and access they were given before being denied stops working. Unprotected URLs stay public to them.

When an address matches both lists, Allow IPs wins.

## Sites Behind a Proxy

IP rules depend on knowing the visitor's real address. When a site sits behind a proxy, load balancer or CDN, the connection comes from the proxy, and the visitor's address is in a header such as `X-Forwarded-For`. Knock Knock only reads that header when the connection comes from a proxy you've listed in Craft's [`trustedHosts`](https://craftcms.com/docs/5.x/reference/config/general.html#trustedhosts) setting as a specific IP address or range, and the header is allowed by that entry and Craft's `ipHeaders` setting. Craft's default `trustedHosts` value of `any` isn't treated as a trusted proxy, because anyone could send the header.

If your site isn't behind a proxy, turn on **Use Remote IP** in **Knock Knock → Settings → Security**. Knock Knock then always uses the connecting address and ignores forwarded headers.

To check what Knock Knock sees, look at **Your Access** on the [Status](checking-protection.md) screen. If every visitor shows the same address, it's the proxy's, so add the proxy to `trustedHosts`.
