<?php
namespace verbb\knockknock\models;

use craft\base\Model;

use DateTime;

class Login extends Model
{
    // Properties
    // =========================================================================

    public ?string $id = null;
    public ?string $ipAddress = null;
    public ?int $siteId = null;
    public ?string $network = null;
    public ?string $path = null;
    public ?string $loginPath = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;


    // Public Methods
    // =========================================================================

    /**
     * @deprecated Attempted passwords are no longer retained.
     */
    public function getPassword(): null
    {
        return null;
    }

    /**
     * @deprecated Attempted passwords are no longer retained.
     */
    public function setPassword(mixed $value): void
    {
    }

}
