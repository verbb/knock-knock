# Protecting a Site

Knock Knock puts a login page in front of your site, so only people with the password can see it. It's for sites that are still being built or reviewed, such as a staging site you're sharing with a client, or a new site waiting for launch day. Visitors don't need a Craft account, and unlocking the site doesn't sign them in to Craft.

## Turning On Protection

Protection needs two things, a way in and a switch to turn it on.

1. Go to **Knock Knock → Settings → Access** and enter a **Password**. You can add [access codes](passwords-access-codes.md) for different people later.
2. Go to **Knock Knock → Settings → Protection**, turn on **Protect Site** and save.

To check it's working, open the site in a private browser window, where you aren't signed in to Craft. You should see the login page. Enter a wrong password to see the error, then the right one, and you'll land on the page you first asked for. The [Status](checking-protection.md) screen also shows whether each site is protected.

Most sites only want protection on staging, never on production. Set **Protect Site** and **Password** to environment variables, such as `$KNOCK_KNOCK_ENABLED` and `$KNOCK_KNOCK_PASSWORD`, and give each environment its own values in `.env`. You can also turn protection on with a [config file](../get-started/configuration.md#enabled).

```php
<?php

return [
    'enabled' => '$KNOCK_KNOCK_ENABLED',
    'password' => '$KNOCK_KNOCK_PASSWORD',
];
```

If protection is on but there's no password or access code, for example because an environment variable is missing, the login page refuses every attempt. The site stays locked rather than open.

## Choosing What to Protect

**What to Protect** on the Protection settings has two options. **The whole site, except some URLs** suits staging and pre-launch sites, and you can list pages that stay public, such as a webhook endpoint. **Only some URLs** locks one section, such as a members area or an unreleased product range, and leaves the rest of the site public. [URL Rules](url-rules.md) explains how to write these lists.

Knock Knock protects the pages Craft renders. Files your web server sends without running Craft, such as uploaded images and PDFs in a public folder, aren't protected. Keep sensitive files in a private volume, or protect them with your web server or host.

## Who Gets Through Without the Password

Some requests reach protected pages without the login page, so the people building the site can keep working.

- Signed-in Craft users can browse the whole site.
- Previews of drafts and revisions work, along with any other link that carries a valid Craft token.
- Requests with the [automation key](automation-key.md) get through, for test runners and monitoring tools.
- Allowed IP addresses skip the password by default. [IP Rules](ip-rules.md) covers the other options.
- Visitors who've already unlocked the site are remembered until their access expires.

Knock Knock checks these in that order, and the first match decides. If none match and the page is protected, the visitor sees the login page. **Knock Knock → Settings → Exceptions** shows the same order.

Craft's own login, set password and email verification pages always stay reachable, so people can sign in. Action requests, such as a form submission or a plugin's webhook, aren't blocked, because many integrations rely on them. If an action renders a page, that page is protected like any other. Treat action endpoints as public and give them their own authentication where they need it.

## What Visitors and Clients See

A visitor without access is redirected to the login page, and back to the page they asked for once they've entered the password. You can [change how the login page looks](login-page.md) or use your own template.

Requests that can't use a login page get a plain answer. A JSON or Ajax request to a protected page, such as a GraphQL query or a `fetch()` call, gets a `401` response with a JSON error, rather than a redirect to HTML. A CORS preflight request gets an empty `204` response.

```json
{
    "error": "This site is password protected."
}
```

## Keeping Protected Pages Out of Search Results

The login page always tells search engines not to index it, with an `X-Robots-Tag: noindex, nofollow` header. When SEOmatic is installed, Knock Knock also stops it adding the site's metadata, such as its Open Graph image, to the login page.

Protected pages send the same header when they're served to someone with access, such as a signed-in user, so a crawler that gets in can't add an unreleased page to its index. To turn this off, go to **Knock Knock → Settings → Caching and Indexing** and turn off **Prevent Indexing**. The login page keeps its header either way.

Protected pages also send no-cache headers, so a CDN or static cache never stores a protected page and shows it to someone without access. If you'd like protected pages to be cached, read [Static Caching](static-caching.md).
