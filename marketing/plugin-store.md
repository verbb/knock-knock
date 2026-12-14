Knock Knock puts a password in front of your site, so clients and reviewers can see a staging site or an unreleased section before launch, without needing a Craft account.

Visitors enter the password once and Knock Knock remembers them, while signed-in users, Craft's draft previews and your own networks get straight through. Lock the whole site or only some sections, give each client their own access code, and check that a site is protected before you share the link.

## Features

- Protect the whole site with a few public exceptions, or protect only some sections and leave the rest live.
- Give each person or team their own access code alongside the password, and remove one without signing out everyone else.
- Change the login page's wording, logo and colours with a live preview, or use your own Twig template.
- Let allowed IP addresses skip the password, or make a site visible only to them, with a 404 for everyone else.
- Let test runners, uptime monitors and screenshot tools through with an automation key sent in a request header.
- Ask for a password before Craft's login page, or hide the control panel from every address outside your allowed networks.
- Lock out addresses after too many wrong passwords, and see lockouts and failed attempts on the Activity screen, with permissions for who can unblock them.
- Check how each site is protected, and where each value comes from, on the Status screen or with a console command that can stop a deploy.
- Keep the login page and protected pages out of search results.
- Answer GraphQL, JSON and Ajax requests with a `401` instead of a redirect to an HTML page.
- Give each site its own password, codes and login page, or let one unlock cover every site on the same domain.
- Use environment variables for the password, access codes and the protection switch, so staging stays locked and production stays open.
- Allow the login page and protected pages to be statically cached, such as on Craft Cloud.
- Check access, link to the login page and add a sign-out link from Twig templates.
