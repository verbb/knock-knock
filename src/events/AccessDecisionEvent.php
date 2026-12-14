<?php
namespace verbb\knockknock\events;

use verbb\knockknock\models\AccessDecision;

use yii\base\Event;

/**
 * Lets a project decide a request itself before Knock Knock does, or change Knock Knock's decision afterwards.
 */
class AccessDecisionEvent extends Event
{
    // Properties
    // =========================================================================

    public ?AccessDecision $decision = null;
}
