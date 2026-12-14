<?php
namespace verbb\knockknock\controllers;

use craft\web\Controller;

/**
 * Control panel screens need access to the plugin's section, then each action's own permission.
 */
abstract class BaseCpController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-knock-knock');

        return true;
    }
}
