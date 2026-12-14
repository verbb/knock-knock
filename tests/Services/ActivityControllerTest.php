<?php

use craft\elements\User;
use Tests\Support\CpRequestContext;
use verbb\knockknock\KnockKnock;
use verbb\knockknock\controllers\ActivityController;
use yii\web\ForbiddenHttpException;

/**
 * Signs in a user who holds exactly the given permissions, without depending on the Craft edition.
 */
function signInWith(array $permissions): void
{
    $user = new class extends User {
        public array $granted = [];

        public function can($permission): bool
        {
            return in_array(strtolower($permission), array_map('strtolower', $this->granted), true);
        }
    };
    $user->id = 999999;
    // Craft requires control panel access for every CP action, before the action's own permission
    $user->granted = $permissions ? ['accessCp', 'accessPlugin-knock-knock', ...$permissions] : [];
    Craft::$app->getUser()->setIdentity($user);
}

function activityAction(string $id, string $method = 'GET', array $body = []): mixed
{
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $_POST = $body;
    CpRequestContext::activate('actions/knock-knock/activity/' . $id, $method);
    Craft::$app->getRequest()->setBodyParams($body);

    $controller = new ActivityController('activity', KnockKnock::$plugin);
    $controller->enableCsrfValidation = false;

    return $controller->runAction($id);
}

beforeEach(function() {
    Craft::$app->getDb()->createCommand()->delete('{{%knockknock_logins}}')->execute();
    KnockKnock::$plugin->getLogins()->recordFailedAttempt('198.51.100.1', null, '/members/secret');
});

afterEach(function() {
    Craft::$app->getUser()->setIdentity(null);
    $_POST = [];
});

it('refuses users without the view permission', function() {
    signInWith([]);

    expect(fn() => activityAction('attempts'))->toThrow(ForbiddenHttpException::class);
});

it('lists attempts for users who can view activity', function() {
    signInWith(['knock-knock-viewActivity']);
    $data = activityAction('attempts')->data;

    expect($data['total'])->toBe(1)
        ->and($data['attempts'][0]['ipAddress'])->toBe('198.51.100.1')
        ->and($data['attempts'][0]['path'])->toBe('/members/secret');
});

it('needs the manage permission to unblock or clear', function() {
    signInWith(['knock-knock-viewActivity']);

    expect(fn() => activityAction('unblock', 'POST', ['network' => '198.51.100.1']))->toThrow(ForbiddenHttpException::class)
        ->and(fn() => activityAction('clear', 'POST'))->toThrow(ForbiddenHttpException::class);
});

it('unblocks and clears for users who can manage activity', function() {
    signInWith(['knock-knock-viewActivity', 'knock-knock-manageActivity']);

    expect(activityAction('unblock', 'POST', ['network' => '198.51.100.1'])->data['removed'])->toBe(1);

    KnockKnock::$plugin->getLogins()->recordFailedAttempt('198.51.100.2');

    expect(activityAction('clear', 'POST')->data['removed'])->toBe(1);
});
