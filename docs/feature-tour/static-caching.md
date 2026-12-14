# Static Caching

A static cache or CDN, such as [Craft Cloud's static caching](https://craftcms.com/docs/cloud/static-caching.html), serves stored copies of pages without running Craft. That's a problem for a protected site, because a cached protected page could be shown to someone who hasn't entered the password. So by default, Knock Knock sends no-cache headers with the login page, protected pages and redirects to the login page. Public URLs keep their normal caching.

If your protected pages need to be cached, for example because a large pre-launch site is being reviewed by many people, you can turn on static caching. It changes how access works, so read this page before turning it on.

## What Changes With Static Caching

With static caching on, everyone who unlocks the site gets an access cookie with the same value, named `knockKnockAccess` by default. The value is derived from the password or access code and your Craft security key, so it can't be guessed without one of them. Your static cache includes the cookie in its cache keys, so visitors without it share one cached copy of each page (the login page), and visitors with it share another (the protected page).

Visitors without access see the login page at the protected URL itself, with a `200` status, rather than being redirected. The login page doesn't start a session or set cookies, so it can be cached too.

Some things work differently because cached responses never reach Craft.

- **Remembered access** is only limited by the cookie's expiry in the visitor's browser. There's no expiry on the server, so someone who keeps the cookie can keep using it, and changing **Remember Access For** doesn't sign anyone out.
- **Changing the password or a code** changes the cookie's value. Requests that reach Craft need the new value straight away, but the old cookie can still fetch pages cached under it until those caches are cleared.
- **Allowed IPs, signed-in users and previews** keep their exemptions when their requests reach Craft, and those responses get no-cache headers. They don't bypass a page that's already cached, so an allowed IP without the cookie can be served the cached login page. If you rely on these exemptions, set up your cache to skip those requests, or leave static caching off.
- **Denied IPs** see the login page when their requests reach Craft, but a static cache serves cached protected pages to anyone with a valid cookie, whatever their address.
- **JavaScript is required** to enter the password, because the login page fetches each visitor's CSRF token after it loads, so the token isn't in the cached HTML.
- **Existing visitors** enter the password again after you turn static caching on or off, because each mode uses its own cookie.

## Setting Up Your Cache

Your static cache **must** include the access cookie in its cache keys for every URL before you turn this on. Otherwise, the first copy of a page to be cached is shown to everyone, either the login page to visitors who've unlocked the site, or the protected page to visitors who haven't.

For Craft Cloud, add a [cache rule](https://craftcms.com/docs/cloud/static-caching.html#customizing-cache-keys) to `craft-cloud.yaml` that includes the cookie for every URL.

```yaml
cache:
  rules:
    - pattern: "/*?"
      cookies:
        - knockKnockAccess
```

Use one catch-all rule like this, rather than rules for your protected sections only. Craft can serve the same page at more than one URL, such as `/?p=members/secret`, `//members/secret` or the same path in different letter case, and a rule that lists only your protected paths won't cover those. Knock Knock sends no-cache headers with a protected page served at one of those other URLs, so it's only cached at the URL Craft itself links to. When you protect only some URLs, that URL must also match one of them in the same letter case. Cloud uses the first rule that matches a URL, so add the cookie to any other rule whose pattern could match a protected page. A pattern of `/` only matches the home page.

Server rewrites that serve cached files straight from disk can't include a cookie's value in the cache key, so they can't be used to cache protected pages. See [Blitz](#blitz) below.

## Turning On Static Caching

1. Deploy your cache rules.
2. Go to **Knock Knock → Settings → Caching and Indexing** and turn on **Enable Static Caching**, or set [`enableStaticCaching`](../get-started/configuration.md#enablestaticcaching) in a config file. **Access Cookie Name** appears once it's on, if your cache rules use another name.
3. Clear your static caches. On Craft Cloud, clear **Cloud Static Caches** from **Utilities → Clear Caches**.
4. Check the home page and a nested protected page in two private browser windows, one where you've entered the password and one where you haven't. Load each page twice, so you see the cached copy as well as the first response.

Clear your static caches again whenever you change the password, access codes, **Protect Site**, URL rules, the access cookie name or the static caching setting itself. Until the caches are cleared, cached pages and login pages can still reflect the old settings.

## Custom Templates and Multiple Sites

A [custom login page](../template-guides/custom-login-page.md#templates-for-static-caching) must not set any cookies, or it won't be cached, and has a few more requirements.

On a multi-site install where sites share a domain, give each site its own cookie name with `staticCacheCookieName` under `siteSettings`, and add each name to your cache rules, so each site's access is remembered separately.

## Blitz

[Blitz](https://putyourlightson.com/plugins/blitz) saves pages whatever their cache headers say, so Knock Knock tells it not to cache protected pages, whoever they're shown to, including pages fetched by Blitz's own cache generator. Public URLs are cached as normal.

Blitz can't include the access cookie in its cache keys, so it can't cache protected pages with static caching on either. Use a cache that can, such as Craft Cloud, for those.

If Blitz cached protected pages before Knock Knock 3.0.19, clear Blitz's cache from **Utilities → Blitz Cache**, so none of them stay in it.
