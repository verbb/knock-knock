# Custom Login Page

The default login page can show your logo and colours, but sometimes a project needs the login page to look like the rest of the site, with its own fonts, layout and wording. You can replace it with a template from your site's `templates` folder.

## Creating the Template

Create a template such as `templates/_knock-knock/login.twig`. The leading underscore keeps Craft from serving it as a page of its own. It also avoids clashing with Craft's own control panel templates, which are used first when they have the same name. A template called `login`, `index`, `error`, `404` or `503` would show Craft's page instead of yours. The template needs a form that posts the visitor's password to Knock Knock, and somewhere to show an error.

```twig
{% set error = errors.password ?? null %}
{% set lockedOut = lockedOut ?? false %}

<!DOCTYPE html>
<html lang="{{ craft.app.language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Coming soon</title>
</head>
<body>
    <h1>Coming soon</h1>

    <form method="post" accept-charset="UTF-8">
        {{ actionInput('knock-knock/default/answer') }}
        {{ csrfInput() }}

        <label for="password">Password</label>
        <input id="password" type="password" name="password" autocomplete="current-password" required {{ lockedOut ? 'disabled' : 'autofocus' }}>

        {% if error %}
            <p class="error">{{ error }}</p>
        {% endif %}

        <button type="submit" {{ lockedOut ? 'disabled' }}>Unlock</button>
    </form>
</body>
</html>
```

Three parts are required. The form posts to the `knock-knock/default/answer` action, includes a CSRF input, and names its password field `password`. Everything else, including the markup, wording and styles, is up to you. If your site has a layout template, you can extend it instead of writing a whole HTML document, as long as the layout doesn't depend on variables only your pages set.

Then go to **Knock Knock → Settings → Appearance**, choose **Custom template** under **Login Page**, and enter `_knock-knock/login` under **Template**. You can also set it with the [`template`](../get-started/configuration.md#template) setting, and give each site its own template on a multi-site install.

To check it, open a protected page in a private browser window. You should see your template. Enter a wrong password to see the error, then the right one to reach the page.

## Variables Available to the Template

Knock Knock renders the template with these variables.

| Variable | What It Holds |
| --- | --- |
| `errors.password` | The message to show after a wrong password or during a lockout, such as “That password isn't right. Check it and try again.” Not set on a first visit. |
| `lockedOut` | `true` while the visitor's IP address is locked out, so you can disable the form. For an address in **Deny IPs**, or any locked-out visitor to a site with static caching on, it's only set after they submit the form. Not set otherwise. |
| `redirect` | The URL the visitor returns to after unlocking the site. Only needed for [static caching](#templates-for-static-caching). |

Knock Knock remembers where to send the visitor, so the form doesn't need a redirect input unless static caching is on.

## Using the Appearance Settings

The Appearance settings don't change a custom template on their own, but your template can read them with `craft.knockKnock.getLoginAppearance()`. That's useful when an editor should be able to change the heading or message without a code change.

```twig
{% set appearance = craft.knockKnock.getLoginAppearance() %}

<h1>{{ appearance.heading ?: 'Coming soon' }}</h1>

{% if appearance.message %}
    <p>{{ appearance.message | nl2br }}</p>
{% endif %}
```

It returns `heading` and `message`, which are empty strings when they aren't set, `showLogo`, `buttonColor` and `backgroundColor`, which are hex colours or `null`, and `pattern`, which is `none`, `dots` or `grid`. The heading, message and logo setting are the current site's.

## Templates for Static Caching

With [static caching](../feature-tour/static-caching.md) on, the login page is cached and shared by every visitor without access, so it can't set any cookies or hold one visitor's CSRF token. A custom template needs three changes.

- Use `{{ csrfInput({ async: true }) }}`, which fetches the token with JavaScript after the page loads, or turn on Craft's [`asyncCsrfInputs`](https://craftcms.com/docs/5.x/reference/config/general.html#asynccsrfinputs) setting.
- Add `{{ redirectInput(redirect) }}` to the form, so visitors return to the page they asked for.
- Make the template a complete HTML document, with `<body>` and `</body>` tags, because Craft adds the script for the async CSRF input before `</body>`. Don't extend a layout or include anything that starts a session or sets a cookie.

```twig
<form method="post" accept-charset="UTF-8">
    {{ actionInput('knock-knock/default/answer') }}
    {{ csrfInput({ async: true }) }}
    {{ redirectInput(redirect) }}

    <label for="password">Password</label>
    <input id="password" type="password" name="password" autocomplete="current-password" required>

    <button type="submit">Unlock</button>
</form>
```

Knock Knock's own [static caching template](https://github.com/verbb/knock-knock/blob/craft-5/src/templates/ask-static.html) is a complete example to start from.
