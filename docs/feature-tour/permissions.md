# Permissions

Knock Knock's permissions let people who aren't admins see failed password attempts and lockouts, and unblock clients who've locked themselves out, without access to the plugin's settings. Set them for a user group in **Settings → Users → User Groups**, or for one person on their account's **Permissions** tab.

| Permission | What It Allows |
| --- | --- |
| View failed attempts and lockouts | See the [Activity](lockouts-activity.md) screen, with recent wrong passwords and the IP addresses currently locked out. |
| Unblock IP addresses and clear activity | End a lockout for an IP address or network, and remove all recorded attempts. |

**Unblock IP addresses and clear activity** is nested under **View failed attempts and lockouts**, so it needs that permission too. Both also need Craft's **Access Knock Knock** permission, under **Access the control panel**, so the plugin's section appears in the sidebar. That permission on its own shows the [Status](checking-protection.md) screen.

Admins always have both. Knock Knock's settings are only available to admins, and only where Craft's `allowAdminChanges` setting is on.
