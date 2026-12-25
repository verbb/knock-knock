# Checking Protection

Knock Knock's settings can come from the control panel, a config file or environment variables, and can differ between sites and environments. That makes it easy to think a staging site is locked when it isn't. You can check what's in effect on the **Status** screen, or from the command line during a deploy.

## The Status Screen

**Knock Knock → Status** is the first screen in the plugin's section. It has a row for each site, showing whether it's protected, what it covers (the whole site, or a number of URLs), and what it accepts, such as a password and two access codes. Values that come from a config file or an environment variable are marked with where they come from, which helps when a site doesn't behave the way its settings page suggests.

![The Status screen with two sites, their protection and a list of checks](../../screenshots/status.png)

Under the sites, **Checks** lists anything worth looking at, with a **Review** link to the setting when something needs attention. For example, it warns when a protected site has no password or access code, so its login page refuses everyone, when a site isn't protected, when every protected URL is on another domain, or when lockouts can't work because Craft's `storeUserIps` setting is off. Other warnings cover a password saved in project config instead of an environment variable, an [automation key](automation-key.md) that works from any IP address, and a proxy Craft doesn't trust, which makes every visitor share the proxy's IP address for lockouts and IP rules. It also says whether the control panel is protected, whether search engines are kept away from protected pages, and what your cache rules need when static caching is on.

**Your Access** shows your own IP address, whether it's in Allow IPs, and whether you'd reach the site and the control panel. Check it before choosing [Allowed IPs only](control-panel-protection.md#hiding-the-control-panel-from-everyone-else) for the control panel.

Click **Check again** after changing an environment variable or config file.

## Checking From a Deploy

The `knock-knock/status` console command prints the same summary for each site, and can stop a deploy when a site that should be protected isn't. Add it after your deploy's other steps, with the handles of the sites you expect to be protected, or `"*"` for every site. The quotes stop shells such as zsh, the default on macOS, from reading the asterisk as a file name pattern.

```shell
php craft knock-knock/status --expect-protected="*"
```

The command exits with an error when one of those sites isn't protected, so a CI job or deploy script stops before anyone assumes the site is safe to share. A site counts as protected when **Protect Site** is on and it has a password or access code, or when **IP Mode** is **Only allowed IPs**, which doesn't need one. The Status screen shows this command with a **Copy the command** button, and [Console Commands](../developers/console-commands.md#knock-knock-status) covers its options.
