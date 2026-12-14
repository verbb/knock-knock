<?php
namespace verbb\knockknock\records;

use verbb\knockknock\db\Table;

use craft\db\ActiveRecord;

class Login extends ActiveRecord
{
    // Public Methods
    // =========================================================================

    public static function tableName(): string
    {
        return Table::LOGINS;
    }
}
