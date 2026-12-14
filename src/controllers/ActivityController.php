<?php
namespace verbb\knockknock\controllers;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\models\Login;
use verbb\knockknock\models\Settings;

use Craft;
use craft\helpers\DateTimeHelper;

use yii\web\Response;

/**
 * Failed attempts and current lockouts for the control panel. Viewing and unblocking are separate permissions, so
 * a non-admin can unblock a client without access to the plugin's settings.
 */
class ActivityController extends BaseCpController
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission('knock-knock-viewActivity');

        return true;
    }

    public function actionIndex(): Response
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $user = Craft::$app->getUser();

        return $this->renderTemplate('knock-knock/activity/index', [
            'canManage' => $user->checkPermission('knock-knock-manageActivity'),
            'canEditSettings' => $user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'storeUserIps' => Craft::$app->getConfig()->getGeneral()->storeUserIps,
            'retention' => DateTimeHelper::humanDuration($settings->getActivityRetention()),
        ]);
    }

    public function actionAttempts(): Response
    {
        $this->requireAcceptsJson();

        $limit = min(500, max(1, (int)$this->request->getParam('limit', 100)));
        $offset = max(0, (int)$this->request->getParam('offset', 0));
        $search = mb_substr((string)$this->request->getParam('search', ''), 0, 100);
        $siteId = (int)$this->request->getParam('siteId') ?: null;
        $logins = KnockKnock::$plugin->getLogins();

        return $this->asJson([
            'total' => $logins->getAttemptCount($search, $siteId),
            'attempts' => array_map(fn(Login $login) => [
                'id' => (int)$login->id,
                'ipAddress' => $login->ipAddress,
                'network' => $login->network,
                'site' => $login->siteId ? Craft::$app->getSites()->getSiteById($login->siteId)?->getName() : null,
                'path' => $login->path,
                'dateCreated' => DateTimeHelper::toIso8601($login->dateCreated),
            ], $logins->getRecentAttempts($limit, $offset, $search, $siteId)),
        ]);
    }

    public function actionLockouts(): Response
    {
        $this->requireAcceptsJson();

        return $this->asJson([
            'lockouts' => array_map(fn(array $lockout) => [
                'network' => $lockout['network'],
                'attempts' => $lockout['attempts'],
                'lastAttempt' => DateTimeHelper::toIso8601($lockout['lastAttempt']),
                'lockedUntil' => DateTimeHelper::toIso8601($lockout['lockedUntil']),
            ], KnockKnock::$plugin->getLogins()->getLockouts()),
        ]);
    }

    public function actionUnblock(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('knock-knock-manageActivity');

        $network = $this->request->getRequiredBodyParam('network');
        $removed = KnockKnock::$plugin->getLogins()->unblock((string)$network);

        return $this->asSuccess(Craft::t('knock-knock', 'Unblocked {network}.', ['network' => $network]), ['removed' => $removed]);
    }

    public function actionClear(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('knock-knock-manageActivity');

        $removed = KnockKnock::$plugin->getLogins()->clearAttempts();

        return $this->asSuccess(Craft::t('knock-knock', 'Activity cleared.'), ['removed' => $removed]);
    }
}
