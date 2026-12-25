# Multi-Site

On a multi-site install, each site can have its own protection. You might lock a new site while it's being built and leave the others live, or give a site in another language its own password and login page wording.

## Settings for Each Site

**Protect Site**, **Password**, the login page template, and the login page's heading, message and logo can differ for each site. Choose a site from the menu next to the settings heading on the Protection, Access and Appearance pages, then set its values. **All Sites** sets a value for every site.

A value set on All Sites applies to every site and wins over a site's own value. Those fields show **All Sites value applies** on each site and can't be edited there. To give sites different values, clear the field on All Sites first, then set it on each site.

More settings can differ between sites in a config file, including access codes for one site, the login path and static caching. [Settings for Each Site](../get-started/configuration.md#settings-for-each-site) lists them, with an example.

Settings for one site are stored by its handle. If you change a site's handle in Craft, its control panel settings move to the new handle, but you need to update the handle under `siteSettings` in a config file yourself.

Settings for one site only apply while there's more than one site. If you delete the others, turn protection on again for the one that's left.

URL rules apply to every site. An absolute URL in a rule only applies to sites on the same host, so you can write a rule for one site when each has its own domain. See [Writing a URL Rule](url-rules.md#writing-a-url-rule).

## How Access Works Across Sites

Access is remembered for each site separately. A visitor who unlocks one site is asked again on another, even when both sites use the same password. This keeps a client who can see one site's preview from seeing another.

## Sharing Access Between Sites

When sites share a domain and the same people review them, such as an English site at `example.com` and a German site at `example.com/de`, asking for the password on each site gets tiresome. Turn on **Share Access Across Sites** in **Knock Knock → Settings → Access**, and a visitor who unlocks one site can reach the others on the same domain that accept the same password or access code. Sites with different credentials still ask for their own.

Browsers never share cookies between unrelated domains, such as `example.com` and `example.de`, so each domain needs its own unlock. For subdomains, such as `en.example.com` and `de.example.com`, set Craft's [`defaultCookieDomain`](https://craftcms.com/docs/5.x/reference/config/general.html#defaultcookiedomain) setting to `.example.com`, and Knock Knock shares access across them.

Turning this setting on or off signs everyone out once.
