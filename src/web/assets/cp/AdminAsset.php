<?php
namespace verbb\knockknock\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

use verbb\base\web\assets\cp\CpAsset as VerbbCpAsset;

class AdminAsset extends AssetBundle
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';

        $this->depends = [
            VerbbCpAsset::class,
            CpAsset::class,
        ];

        // Plugin Kit's styles load with the bundle in the page head, never through a dynamic import
        $this->css = ['css/cp.css'];
        $this->js = ['js/cp.js'];
        $this->jsOptions = ['type' => 'module'];

        parent::init();
    }
}
