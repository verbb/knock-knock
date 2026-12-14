# Access Decision

An `AccessDecision` is Knock Knock's answer to whether a request can continue. You work with one in the [access decision events](../developers/events.md#access-events), where you can read the decision Knock Knock made, change it, or make your own.

```php
use verbb\knockknock\models\AccessDecision;

$decision = new AccessDecision([
    'outcome' => AccessDecision::OUTCOME_ALLOW,
    'reason' => 'monitor',
    'preventCaching' => true,
]);
```

## Properties

::: reference
### `outcome`

**Type:** `string` · **Default:** `'allow'`

The result for the request. `'allow'` (`AccessDecision::OUTCOME_ALLOW`) lets it continue, `'challenge'` (`OUTCOME_CHALLENGE`) sends the visitor to the login page, `'deny'` (`OUTCOME_DENY`) returns a plain 404, and `'defer'` (`OUTCOME_DEFER`) lets an action request continue and checks again if it renders a page.
:::

::: reference
### `reason`

**Type:** `string` · **Default:** `'unprotectedPath'`

The reason the request got its outcome. Knock Knock's own reasons are the `REASON_*` constants, such as `'signedIn'`, `'allowedIp'`, `'accessCookie'`, `'automationKey'` and `'protectedPath'`. A decision you make can use any string, which is useful for telling your own decisions apart in an `afterAccessDecision` listener.
:::

::: reference
### `protectedPath`

**Type:** `bool` · **Default:** `false`

Whether the requested page is covered by the URL rules. When an allowed request is for a protected page, Knock Knock sends the `noindex` header, unless **Prevent Indexing** is off.
:::

::: reference
### `preventCaching`

**Type:** `bool` · **Default:** `false`

Whether the response gets no-cache headers. Set it when you allow a protected page, so a shared cache doesn't store it and serve it to visitors without access.
:::

::: reference
### `promptInPlace`

**Type:** `bool` · **Default:** `false`

Whether a challenged request shows the login page at the requested URL, rather than redirecting to the login path. Knock Knock sets this for page requests when static caching is on.
:::

## Methods

::: reference
### `getIsAllowed()`

**Returns:** `bool`

Returns whether the outcome is `'allow'`.
:::

::: reference
### `getIsChallenged()`

**Returns:** `bool`

Returns whether the outcome is `'challenge'`.
:::

::: reference
### `getIsDenied()`

**Returns:** `bool`

Returns whether the outcome is `'deny'`.
:::

::: reference
### `getIsDeferred()`

**Returns:** `bool`

Returns whether the outcome is `'defer'`.
:::
