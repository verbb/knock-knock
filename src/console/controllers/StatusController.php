<?php
namespace verbb\knockknock\console\controllers;

use verbb\knockknock\KnockKnock;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;

use yii\console\ExitCode;

/**
 * Reports how each site is protected, for checking an environment after a deploy.
 */
class StatusController extends Controller
{
    // Properties
    // =========================================================================

    /**
     * @var string|null Site handles that must be protected, separated by commas, or `*` for every site. The
     * command exits with an error when any of them isn't, so a deploy or CI job can stop.
     */
    public ?string $expectProtected = null;


    // Public Methods
    // =========================================================================

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['expectProtected']);
    }

    /**
     * Shows each site's protection, credentials, modes and where the main values come from.
     */
    public function actionIndex(): int
    {
        $access = KnockKnock::$plugin->getAccess();
        $statuses = array_map(fn($site) => $access->getSiteStatus($site), Craft::$app->getSites()->getAllSites());

        $this->table(['Site', 'Protected', 'Enabled', 'Codes', 'Scope', 'Control panel', 'IP mode', 'Lockouts'], array_map(fn(array $status) => [
            $status['site'],
            $status['protected'] ? 'Yes' : 'No',
            ($status['enabled'] ? 'Yes' : 'No') . " ({$status['enabledSource']})",
            "{$status['credentials']} ({$status['passwordSource']})",
            $status['scope'] . ($status['unprotectedUrls'] ? ", {$status['unprotectedUrls']} unprotected" : ''),
            $status['cpProtection'],
            $status['ipMode'],
            $status['lockouts'] ? 'On' : 'Off',
        ], $statuses));

        if ($this->expectProtected === null || $this->expectProtected === '') {
            return ExitCode::OK;
        }

        $expected = $this->expectProtected === '*' ? array_column($statuses, 'site') : array_map('trim', explode(',', $this->expectProtected));
        $unprotected = [];

        foreach ($expected as $handle) {
            $status = current(array_filter($statuses, fn(array $status) => $status['site'] === $handle));

            if (!$status || !$status['protected']) {
                $unprotected[] = $handle;
            }
        }

        if ($unprotected) {
            $this->stderr('Not protected: ' . implode(', ', $unprotected) . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout('Every expected site is protected.' . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }
}
