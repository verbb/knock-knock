<?php
namespace verbb\knockknock\migrations;

use verbb\knockknock\helpers\IpHelper;

use Craft;
use craft\db\Migration;
use craft\db\Query;

use yii\db\Expression;

class m261126_000000_add_attempt_details extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $table = '{{%knockknock_logins}}';

        if ($this->db->tableExists($table)) {
            foreach (['siteId' => $this->integer(), 'network' => $this->string(), 'path' => $this->string()] as $column => $type) {
                if (!$this->db->columnExists($table, $column)) {
                    $this->addColumn($table, $column, $type->after('ipAddress'));
                }
            }

            // Lockouts count attempts by network: the address for IPv4, or its /64 for IPv6
            $this->update($table, ['network' => new Expression('[[ipAddress]]')], ['network' => null], [], false);

            $ipv6Rows = (new Query())->select(['id', 'ipAddress'])->from([$table])->where(['like', 'ipAddress', ':'])->all($this->db);

            foreach ($ipv6Rows as $row) {
                $this->update($table, ['network' => IpHelper::getNetwork((string)$row['ipAddress'])], ['id' => $row['id']], [], false);
            }

            $this->createIndexIfMissing($table, ['network', 'dateCreated']);
        }

        // Existing installs keep the lockout behaviour they had. Settings never saved before fell back to the old
        // defaults, so write those defaults now that new installs get stronger ones. Skip this when the change has
        // already arrived through project config.
        $projectConfig = Craft::$app->getProjectConfig();
        $schemaVersion = $projectConfig->get('plugins.knock-knock.schemaVersion', true);

        if ($schemaVersion !== null && version_compare($schemaVersion, '1.2.0', '<')) {
            $settings = $projectConfig->get('plugins.knock-knock.settings') ?? [];
            $previousDefaults = [
                'checkInvalidLogins' => false,
                'maxInvalidLogins' => 10,
                'invalidLoginWindowDuration' => '3600',
                'lockoutDuration' => '',
                'activityRetention' => '',
            ];

            foreach ($previousDefaults as $name => $value) {
                if (!array_key_exists($name, $settings)) {
                    $settings[$name] = $value;
                }
            }

            $projectConfig->set('plugins.knock-knock.settings', $settings, 'Keep Knock Knock’s existing lockout settings');
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261126_000000_add_attempt_details cannot be reverted.\n";

        return false;
    }
}
