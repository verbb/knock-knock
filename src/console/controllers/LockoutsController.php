<?php
namespace verbb\knockknock\console\controllers;

use verbb\knockknock\KnockKnock;

use craft\console\Controller;
use craft\helpers\Console;

use yii\console\ExitCode;

/**
 * Lists and clears lockouts from failed password attempts.
 */
class LockoutsController extends Controller
{
    // Public Methods
    // =========================================================================

    /**
     * Lists the IP addresses and networks currently locked out.
     */
    public function actionIndex(): int
    {
        $lockouts = KnockKnock::$plugin->getLogins()->getLockouts();

        if (!$lockouts) {
            $this->stdout('No IP addresses are locked out.' . PHP_EOL);

            return ExitCode::OK;
        }

        $this->table(['Network', 'Attempts', 'Locked until (UTC)'], array_map(fn(array $lockout) => [
            $lockout['network'],
            $lockout['attempts'],
            $lockout['lockedUntil']->format('Y-m-d H:i:s'),
        ], $lockouts));

        return ExitCode::OK;
    }

    /**
     * Ends the lockout for an IP address or network, such as `203.0.113.5` or `2001:db8::/64`.
     */
    public function actionUnblock(string $ipOrNetwork): int
    {
        $removed = KnockKnock::$plugin->getLogins()->unblock($ipOrNetwork);
        $this->stdout("Removed {$removed} failed attempts for {$ipOrNetwork}." . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Removes every recorded failed attempt, ending all lockouts.
     */
    public function actionClear(): int
    {
        if ($this->interactive && !$this->confirm('Remove every recorded failed attempt?')) {
            return ExitCode::OK;
        }

        $removed = KnockKnock::$plugin->getLogins()->clearAttempts();
        $this->stdout("Removed {$removed} failed attempts." . PHP_EOL, Console::FG_GREEN);

        return ExitCode::OK;
    }
}
