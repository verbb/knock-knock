# URL Rules

URL rules decide which pages ask for the password. By default the whole site is protected, and you can leave some pages public, or protect only some pages and leave the rest public. Set them under **What to Protect** in **Knock Knock → Settings → Protection**, or with the [`protectedUrls`](../get-started/configuration.md#protectedurls) and [`unprotectedUrls`](../get-started/configuration.md#unprotectedurls) settings.

## Leaving Some Pages Public

Choose **The whole site, except some URLs**, then list the pages that should stay public under **Unprotected URLs**, one per line. This suits a staging site where a payment provider's webhook, a status page or a holding page needs to stay reachable.

```
/coming-soon
/api/webhooks/(.*)
```

## Protecting Only Some Pages

Choose **Only some URLs**, then list the pages to protect under **Protected URLs**. Every other page stays public. This suits a live site with a members area or an unreleased section.

![Protection settings with Only some URLs chosen and three protected URLs listed](../../screenshots/settings-protection.png)

```
/members/(.*)
/products/autumn-range
```

You can still list exceptions under **Except these URLs**, such as a public introduction page inside the members area. An unprotected URL stays public even when it also matches a protected URL. The settings won't save **Only some URLs** with an empty list, because that would protect nothing.

## Writing a URL Rule

Each line is one rule. A rule can be a path such as `/about`, an absolute URL such as `https://example.com/about`, or an alias such as `@web/about`. Knock Knock compares the path part only, so query strings and fragments are ignored, and leading and trailing slashes don't matter.

On a multi-site install, an absolute URL only applies to sites on the same host. `https://example.com/about` covers `/about` on the site at `example.com`, and a site at `example.de` ignores it.

Sites that share a host need more care. When one site is at `example.com` and another is at `example.com/de`, a rule for `https://example.com/about` covers `/about` on both. A rule for `https://example.com/de/about` only covers the page on the site at `example.com/de`. An `@web` alias in a rule covers every site, unless your project sets `@web` to a fixed URL.

Exact protected URLs ignore letter case, so `/About` and `/about` are the same page. They also match a page Craft would serve at another spelling of the same URI, such as a different letter case on a MySQL database. Exact unprotected URLs are case-sensitive, so a page can't become public through a different spelling.

## Matching Sections With Regular Expressions

A rule that contains `(` is treated as a regular expression. It must match the whole path, ignoring letter case, and doesn't need delimiters. For example, `/news/(.*)` matches `/news/today` and `/news/2026/today`, but not `/news` or `/archive/news/today`. To cover a section's index page as well, add it as its own line, or use a pattern such as `/news(/.*)?`.

Two patterns don't work the way they look.

- **A `?` before the first `(`** is read as the start of a query string, so `/members?/(.*)` only matches `/members`. Put the `?` inside brackets instead, as in `/(members?)/(.*)`.
- **An exclusion at the start of a rule** never matches when it begins with `/`, because paths are compared without their leading slash. `(?!/members).*` covers `/members` as well. Leave that slash out, as in `(?!members).*`, to cover everything except paths that start with `members`. Later in a rule, keep it, as in `/news(?!/private).*`.

You don't need a regular expression to cover other spellings of a protected URL, such as a different letter case. If your site also shows the same content at a different path, such as through a custom route, add that path as its own line.

If a protected regular expression can't be read, Knock Knock keeps the gate on for every page rather than guessing, and logs a warning. Check Craft's logs if more of the site asks for the password than you expect.

## Paths That Are Always Protected

Some request paths can reach a page in a way no rule would predict, such as paths with `.` or `..` segments, backslashes or control characters. Knock Knock always treats these as protected, even when they would otherwise match an unprotected URL. Ordinary links on your site never look like this.
