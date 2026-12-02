<?php
namespace verbb\knockknock\models;

use craft\base\Model;

/**
 * What the gate decided for a request, and why. Applying it (redirecting, rendering the prompt or setting
 * headers) is left to the plugin, so the decision itself can be inspected and tested without ending the request.
 */
class AccessDecision extends Model
{
    // Constants
    // =========================================================================

    public const OUTCOME_ALLOW = 'allow';
    public const OUTCOME_CHALLENGE = 'challenge';
    public const OUTCOME_DEFER = 'defer';
    public const OUTCOME_DENY = 'deny';

    public const REASON_DISABLED = 'disabled';
    public const REASON_CONSOLE = 'console';
    public const REASON_TOKEN = 'token';
    public const REASON_ACTION = 'action';
    public const REASON_PREVIEW = 'preview';
    public const REASON_SIGNED_IN = 'signedIn';
    public const REASON_UNGATED_REQUEST = 'ungatedRequest';
    public const REASON_PROMPT_PATH = 'promptPath';
    public const REASON_ACCOUNT_PATH = 'accountPath';
    public const REASON_ALLOWED_IP = 'allowedIp';
    public const REASON_ACCESS_COOKIE = 'accessCookie';
    public const REASON_UNPROTECTED_PATH = 'unprotectedPath';
    public const REASON_PROTECTED_PATH = 'protectedPath';
    public const REASON_IP_NOT_ALLOWED = 'ipNotAllowed';
    public const REASON_AUTOMATION_KEY = 'automationKey';


    // Properties
    // =========================================================================

    public string $outcome = self::OUTCOME_ALLOW;
    public string $reason = self::REASON_UNPROTECTED_PATH;
    public bool $protectedPath = false;
    public bool $preventCaching = false;
    public bool $promptInPlace = false;


    // Public Methods
    // =========================================================================

    public function getIsAllowed(): bool
    {
        return $this->outcome === self::OUTCOME_ALLOW;
    }

    public function getIsChallenged(): bool
    {
        return $this->outcome === self::OUTCOME_CHALLENGE;
    }

    public function getIsDenied(): bool
    {
        return $this->outcome === self::OUTCOME_DENY;
    }

    public function getIsDeferred(): bool
    {
        return $this->outcome === self::OUTCOME_DEFER;
    }
}
