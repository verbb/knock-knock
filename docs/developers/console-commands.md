# Console Commands

Knock Knock includes console commands you can run from your Craft project’s directory.

## Status

::: reference
### `knock-knock/status`

Shows how each site is protected: whether it's enabled, how many passwords and codes it accepts, what's covered, the control panel and IP modes, and whether lockouts are on. For the enabled setting and the password, it also shows where the value comes from: `config` for `config/knock-knock.php`, `env` for an environment variable, or `settings` for the control panel. Run it after a deploy to confirm a staging site is locked.

| Option | Description | Default |
| --- | --- | --- |
| `--expect-protected` | Site handles that must be protected, separated by commas, or `*` for every site. The command exits with an error if any of them isn't, so a deploy or CI job can stop. A site counts as protected when it's enabled and has at least one password or code, or only lets allowed IPs in. | |

```shell
php craft knock-knock/status
php craft knock-knock/status --expect-protected="*"
php craft knock-knock/status --expect-protected=default,staging
```
:::

## Lockouts

::: reference
### `knock-knock/lockouts`

Lists the IP addresses and IPv6 networks currently locked out after too many wrong passwords, with their attempt count and when each lockout ends.

```shell
php craft knock-knock/lockouts
```
:::

::: reference
### `knock-knock/lockouts/unblock`

Ends the lockout for an IP address or IPv6 network by removing its recorded attempts. Pass an IPv6 address to unblock its whole /64 network.

```shell
php craft knock-knock/lockouts/unblock 203.0.113.5
php craft knock-knock/lockouts/unblock 2001:db8:aa:bb::/64
```
:::

::: reference
### `knock-knock/lockouts/clear`

Removes every recorded failed attempt, ending all lockouts. It asks for confirmation unless you pass `--interactive=0`.

| Option | Description | Default |
| --- | --- | --- |
| `--interactive` | Whether to ask before removing attempts. | `1` |

```shell
php craft knock-knock/lockouts/clear --interactive=0
```
:::
