# Events

Knock Knock provides events for extending its functionality. Modules and plugins can register event listeners, typically in their `init()` methods, to change Knock Knock’s behaviour.

## Access Events

### The `beforeAccessDecision` Event

The event that is triggered before Knock Knock decides whether a request can continue or needs the password. It's triggered on every web request, including control panel requests and requests to a site that isn't protected, but not for console commands.

Set `$event->decision` to an [`AccessDecision`](../reference/access-decision.md) to decide the request yourself. Knock Knock then skips its own rules for that request. Leave it unset for Knock Knock to decide as normal. A decision you set applies even while **Protect Site** is off, so return early when `KnockKnock::$plugin->getSettings()->getEnabled()` is `false` if you only want to challenge or deny visitors on protected sites. Mark an allowed protected page with `preventCaching` so a shared cache doesn't store it for visitors without access.

```php
use verbb\knockknock\events\AccessDecisionEvent;
use verbb\knockknock\models\AccessDecision;
use verbb\knockknock\services\Access;
use yii\base\Event;

Event::on(Access::class, Access::EVENT_BEFORE_ACCESS_DECISION, function(AccessDecisionEvent $event) {
    // Let a trusted monitoring service through without the password
    if (Craft::$app->getRequest()->getHeaders()->get('X-Monitor-Key') === getenv('MONITOR_KEY')) {
        $event->decision = new AccessDecision([
            'outcome' => AccessDecision::OUTCOME_ALLOW,
            'reason' => 'monitor',
            'preventCaching' => true,
        ]);
    }
});
```

### The `afterAccessDecision` Event

The event that is triggered after Knock Knock decides a web request, or after a `beforeAccessDecision` handler does.

`$event->decision` holds the [decision](../reference/access-decision.md), with its `outcome` and `reason`. You can change its properties or replace it. An `allow` lets the request continue, a `challenge` sends the visitor to the login page, a `deny` returns a plain 404, and `defer` lets an action request continue until it renders a page.

```php
use verbb\knockknock\events\AccessDecisionEvent;
use verbb\knockknock\models\AccessDecision;
use verbb\knockknock\services\Access;
use yii\base\Event;

Event::on(Access::class, Access::EVENT_AFTER_ACCESS_DECISION, function(AccessDecisionEvent $event) {
    // Keep a public press page open, whatever the URL rules say
    if ($event->decision->getIsChallenged() && Craft::$app->getRequest()->getPathInfo() === 'press') {
        $event->decision->outcome = AccessDecision::OUTCOME_ALLOW;
    }
});
```
