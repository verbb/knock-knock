<!-- feature-intro -->
Knock Knock puts a password in front of your Craft site, so clients and reviewers can see a staging site or an unreleased section before launch, without a Craft account between them and the preview.
<!-- feature-intro-end -->

<!-- feature-section -->
## Lock a staging site with one password

Turn on protection, set a password and send the link. Visitors enter the password once and Knock Knock remembers them, while you, your editors and Craft's draft previews get straight through. Protect the whole site with a few public exceptions, such as a webhook endpoint, or lock only a members area or an unreleased range and leave the rest of the site live.

Set the switch and the password with environment variables, and staging stays locked while production stays open, from the same project config.

![The default login page with a heading, a short message and a password field.](../screenshots/login-page.png)
<!-- feature-section-end -->

<!-- feature-media copy-position="sticky" -->
## Give each client their own access code

When a client and an outside agency are both reviewing the site, give each their own access code alongside the password. Once the agency's work wraps up, remove their code and only the people who used it are asked again. Everyone else carries on, and nobody has to learn a new password.

![Access settings with the password and three named access codes.](../screenshots/settings-access.png)
<!-- feature-media-end -->

<!-- feature-media -->
## A login page that looks like the project

Change the login page's heading, add a message saying who to ask for the password, show your logo, and pick a button colour, background and pattern, all with a live preview at desktop, tablet and phone sizes. Each site can have its own wording. When the page needs to match the site exactly, swap in your own Twig template.

![A login page with a dark grid background and an orange button.](../screenshots/login-page-custom.png)
<!-- feature-media-end -->

<!-- feature-media copy-position="sticky" -->
## Let your team and your tools straight through

Add the office and VPN to Allow IPs, with a note on each line so you remember whose address is whose, and the team skips the password. Your end-to-end tests, uptime monitors and screenshot tools can send an automation key in a request header instead, so protecting staging doesn't mean breaking your test suite. Limit the key to your CI runners' addresses and revoke it whenever you like.

![Allow IPs with a note on each line, and an automation key limited to two IP ranges.](../screenshots/settings-exceptions.png)
<!-- feature-media-end -->

<!-- feature-media -->
## See who's locked out, and let them back in

A shared password can be guessed, so Knock Knock locks out an address after too many wrong attempts, 5 in 5 minutes by default. When a client mistypes it one too many times, the Activity screen shows their lockout and failed attempts, and one click lets them back in. Give a project manager permission to unblock clients without handing over the plugin's settings. What visitors type is never stored.

![Two current lockouts above a list of failed attempts.](../screenshots/activity.png)
<!-- feature-media-end -->

<!-- feature-media -->
## Know a site is locked before you share the link

The Status screen shows whether each site is protected, what it accepts and where each value comes from, whether that's the control panel, a config file or an environment variable. It flags anything worth checking, like a protected site with no password. Add `php craft knock-knock/status --expect-protected=*` to your deploy, and a staging site that comes up unprotected stops the deploy before anyone sees it.

![Two protected sites with their settings sources and a list of checks.](../screenshots/status.png)
<!-- feature-media-end -->

<!-- feature-grid -->
- :icon[layout-dashboard] **Hide the control panel** Ask for the site password before Craft's login page, or return a plain 404 to every address outside your allowed networks.
- :icon[network] **Allowed networks only** Make a site visible only from your company network, with a 404 for everyone else and no login page to find.
- :icon[ban] **Deny IPs** Stop an address unlocking the site, even with the right password or an earlier unlock.
- :icon[eye-off] **Kept out of search results** The login page and protected pages tell search engines not to index them, and SEOmatic's metadata stays off the login page.
- :icon[api] **API-friendly responses** GraphQL, JSON and Ajax requests get a clear `401` instead of a redirect to an HTML page.
- :icon[world] **Multi-site** Give each site its own password, codes and login page, or let one unlock cover every site on the same domain.
- :icon[bolt] **Static caching** Cache the login page and protected pages on Craft Cloud and other static caches, keyed on an access cookie.
- :icon[template] **Template helpers** Check whether a visitor has access, and add a link to the login page or a sign-out link, from any Twig template.
- :icon[code] **Developer events** Decide access your own way, such as from a trusted header or another sign-in system.
<!-- feature-grid-end -->
