# Login Page

The login page is what visitors see when they reach a protected page without access. It's a small form with a password field, in Craft's own style, and you can change its wording, logo and colours to suit the project without writing a template. Change it in **Knock Knock → Settings → Appearance**, where a preview shows your changes before you save, at desktop, tablet and phone sizes.

![The default login page with a heading, a short message and a password field](../../screenshots/login-page.png)

## Changing the Wording

The page is headed “Site locked” unless you enter your own **Heading**. Add a **Message** to tell visitors who to ask for the password, such as “Ask your project manager for the password.” It's shown under the heading.

On a multi-site install, the heading, message and logo can differ for each site. Choose the site from the menu next to the settings heading, then edit its values. A field set for **All Sites** applies to every site and shows **All Sites value applies** on each site, so clear the All Sites value first if you want each site to have its own.

![Appearance settings with the heading, message, colours and pattern beside a live preview](../../screenshots/settings-appearance.png)

## Adding a Logo

Turn on **Show Logo** to show the login page logo uploaded in Craft's **Settings → General**. It's the same logo Craft shows on its own login page, so you upload it once and it's the same in every environment. The logo needs Craft Pro, and nothing is shown until a logo is uploaded.

## Colours and Background

**Button Color** sets the colour of the Unlock button, and **Background Color** sets the page colour, each as a six-digit hex colour such as `#e5422b`. Leave them blank for Craft's red button and light gray background. **Background Pattern** adds faint dots or a grid behind the form, drawn in a tint of the text colour, or in white on a dark background, so it suits any background colour. Choose **None** for a plain background.

![A customised login page with a dark background, a grid pattern and an orange button](../../screenshots/login-page-custom.png)

## Messages Visitors See

A visitor who enters a wrong password or code sees “That password isn't right. Check it and try again.” and can try again. After too many wrong attempts, the form is disabled and says how many minutes to wait. [Lockouts & Activity](lockouts-activity.md) explains how lockouts work. A visitor from an address in **Deny IPs** sees “This IP address can't unlock the site.”

## Using Your Own Template

To match the site's own design, choose **Custom template** under **Login Page** and enter the path to a template in your site's `templates` folder. The appearance settings don't apply to a custom template. [Custom Login Page](../template-guides/custom-login-page.md) shows how to build one.

The control panel's login page, used when [Control Panel Protection](control-panel-protection.md) asks for the password, is always Craft's plain style, headed “Control panel locked”.
