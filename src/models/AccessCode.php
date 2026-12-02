<?php
namespace verbb\knockknock\models;

use craft\base\Model;

/**
 * One credential a visitor can enter at the prompt. The `password` setting is the unnamed credential, with no
 * handle. Named codes have a handle, which ties remembered access to the code so it can be revoked on its own.
 * Labels and handles are for administrators, not identities.
 */
class AccessCode extends Model
{
    // Properties
    // =========================================================================

    public ?string $handle = null;
    public string $label = '';
    public string $code = '';


    // Public Methods
    // =========================================================================

    public function getIsPassword(): bool
    {
        return $this->handle === null;
    }
}
