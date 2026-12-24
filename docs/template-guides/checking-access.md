# Checking Access

Templates can show different content depending on whether the visitor has unlocked the site, and link to the password prompt or a sign-out page. This is useful on pages you've left public with `unprotectedUrls`, such as a holding page that offers a way in.

Everything here comes from `craft.knockKnock`, which uses the same rules as the gate itself.

## Showing Content to Visitors With Access

`craft.knockKnock.hasAccess` is true when the visitor can see protected pages. That covers visitors who've entered the password or an access code, signed-in Craft users, allowed IP addresses, Craft preview links and requests with the automation key. It's also true when protection is off, so a template behaves normally on a live site.

`craft.knockKnock.isProtected` is true when the gate covers the current page, which helps on a page that's only public through an [unprotected URL](../feature-tour/url-rules.md#leaving-some-pages-public).

```twig
{% if craft.knockKnock.hasAccess %}
    <a href="{{ url('preview') }}">See the new site</a>
{% else %}
    <p>The new site is coming soon.</p>
{% endif %}
```

## Linking to the Password Prompt

`craft.knockKnock.getLoginUrl()` returns the prompt's URL. Once the visitor enters a code, they come back to the current page. To send them somewhere else, pass a URL on the same site, such as `craft.knockKnock.getLoginUrl('/preview')`.

```twig
{% if not craft.knockKnock.hasAccess %}
    <a href="{{ craft.knockKnock.getLoginUrl() }}">Enter your access code</a>
{% endif %}
```

## Letting Visitors Sign Out

`craft.knockKnock.getLogoutUrl()` returns a URL that ends the visitor's Knock Knock access on the current site, then sends them to the home page. Pass a URL on the same site to send them there instead. Signing out of Knock Knock doesn't sign a visitor out of Craft. It doesn't affect access to your other sites either, unless they [share access](../feature-tour/multi-site.md#sharing-access-between-sites) with this one, in which case the visitor is signed out of those too.

```twig
{% if craft.knockKnock.hasAccess %}
    <a href="{{ craft.knockKnock.getLogoutUrl('/') }}">Sign out of the preview</a>
{% endif %}
```

Return URLs passed to either method must be on the same site. Anything else, such as a URL on another domain, falls back to the home page.
