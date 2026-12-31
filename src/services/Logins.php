<?php
namespace verbb\knockknock\services;

use verbb\knockknock\KnockKnock;
use verbb\knockknock\db\Table;
use verbb\knockknock\helpers\IpHelper;
use verbb\knockknock\models\Login;
use verbb\knockknock\models\Settings;
use verbb\knockknock\records\Login as LoginRecord;

use Craft;
use craft\db\Query;
use craft\helpers\Db;

use yii\base\Component;
use yii\base\Exception;

use DateTime;
use DateTimeZone;

/**
 * Failed password attempts: recording them, deciding lockouts from them, and listing them for the Activity screen.
 * Attempts are operational metadata only. The submitted password is never stored.
 */
class Logins extends Component
{
    // Constants
    // =========================================================================

    private const MAX_LOGIN_RECORDS = 10000;


    // Public Methods
    // =========================================================================

    /**
     * @return Login[]
     */
    public function getAllLogins(): array
    {
        return array_map(fn(array $row) => $this->_createLogin($row), $this->_createLoginQuery()->all());
    }

    public function getLoginsByIp($ipAddress): ?Login
    {
        $result = $this->_createLoginQuery()
            ->where(['ipAddress' => $ipAddress])
            ->one();

        return $result ? $this->_createLogin($result) : null;
    }

    /**
     * Returns the most recent failed attempts, newest first.
     *
     * @return Login[]
     */
    public function getRecentAttempts(int $limit = 100, int $offset = 0, string $search = '', ?int $siteId = null): array
    {
        $rows = $this->_createAttemptQuery($search, $siteId)
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return array_map(fn(array $row) => $this->_createLogin($row), $rows);
    }

    public function getAttemptCount(string $search = '', ?int $siteId = null): int
    {
        return (int)$this->_createAttemptQuery($search, $siteId)->count();
    }

    /**
     * Returns the networks currently locked out, with their attempt count, latest attempt and lockout end.
     */
    public function getLockouts(): array
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        // Attempts from before these were turned off can't lock anyone out
        if (!$settings->checkInvalidLogins || !Craft::$app->getConfig()->getGeneral()->storeUserIps) {
            return [];
        }

        $now = time();
        $since = $this->_lockoutHistoryStart($settings, $now);

        // Only networks with enough recent attempts can be locked out, so narrow to those first
        $candidates = (new Query())
            ->select(['network', 'attempts' => 'COUNT(*)', 'lastAttempt' => 'MAX([[dateCreated]])'])
            ->from([Table::LOGINS])
            ->where(['>=', 'dateCreated', $this->_utcTimestamp($since)])
            ->andWhere(['not', ['network' => null]])
            ->groupBy(['network'])
            ->having(['>=', 'COUNT(*)', max(1, $settings->maxInvalidLogins)])
            ->all();

        // An address allowed since its attempts is let straight in
        $allowIps = $settings->getAllowIps();
        $candidates = array_filter($candidates, fn(array $candidate) => !$this->_isNetworkAllowed($candidate['network'], $allowIps));

        // One query for every candidate's attempts, as the control panel's Activity badge counts lockouts on every page
        $times = $candidates ? $this->_attemptTimes(array_column($candidates, 'network'), $since) : [];
        $lockouts = [];

        foreach ($candidates as $candidate) {
            $lockedUntil = $this->_lockoutExpiry($times[$candidate['network']] ?? [], $settings, $now);

            if ($lockedUntil) {
                $lockouts[] = [
                    'network' => $candidate['network'],
                    'attempts' => (int)$candidate['attempts'],
                    'lastAttempt' => $this->_toDateTime($candidate['lastAttempt']),
                    'lockedUntil' => $lockedUntil,
                ];
            }
        }

        usort($lockouts, fn(array $a, array $b) => $b['lastAttempt'] <=> $a['lastAttempt']);

        return $lockouts;
    }

    /**
     * Records a failed attempt from an IP address, with the site and path it was made on.
     */
    public function recordFailedAttempt(string $ipAddress, ?int $siteId = null, ?string $path = null): bool
    {
        $login = new Login([
            'ipAddress' => $ipAddress,
            'siteId' => $siteId,
            'path' => $path !== null ? mb_substr($path, 0, 255) : null,
        ]);

        return $this->saveLogin($login);
    }

    public function saveLogin(Login $login, bool $runValidation = true): bool
    {
        if ($runValidation && !$login->validate()) {
            KnockKnock::info('Login not saved due to validation error.');

            return false;
        }

        $loginRecord = $this->_getLoginRecordById($login->id);
        $loginRecord->ipAddress = $login->ipAddress;
        $loginRecord->siteId = $login->siteId;
        $loginRecord->network = $login->network ?? ($login->ipAddress !== null ? IpHelper::getNetwork($login->ipAddress) : null);
        $loginRecord->path = $login->path;

        if (!$loginRecord->save(false)) {
            return false;
        }

        if (!$login->id) {
            $login->id = $loginRecord->id;
        }

        $this->pruneAttempts();

        return true;
    }

    public function checkLockout($ipAddress): bool
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        $ipAccessStatus = IpHelper::getAccessStatus($ipAddress, $settings->getAllowIps(), $settings->getDenyIps());

        if ($ipAccessStatus === IpHelper::ACCESS_ALLOWED) {
            return false;
        }

        if ($ipAccessStatus === IpHelper::ACCESS_DENIED) {
            return true;
        }

        return $this->getLockoutExpiry($ipAddress) !== null;
    }

    /**
     * Returns when an IP's lockout ends, or null when it isn't locked out.
     */
    public function getLockoutExpiry(string $ipAddress): ?DateTime
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();

        return $this->_getLockoutExpiryForNetwork(IpHelper::getNetwork($ipAddress), $settings);
    }

    /**
     * Removes the attempts from an IP address or network, ending any lockout. Returns how many were removed.
     */
    public function unblock(string $ipOrNetwork): int
    {
        $network = str_contains($ipOrNetwork, '/') ? $ipOrNetwork : IpHelper::getNetwork($ipOrNetwork);

        return Db::delete(Table::LOGINS, ['network' => $network]);
    }

    /**
     * Removes every recorded attempt, ending all lockouts. Returns how many were removed.
     */
    public function clearAttempts(): int
    {
        return Db::delete(Table::LOGINS);
    }

    /**
     * Removes attempts past the retention period, then trims the oldest attempts beyond the global cap. Attempts
     * that still count towards a lockout are never trimmed, or an attacker could clear their own lockout by
     * filling the table from other addresses.
     */
    public function pruneAttempts(): void
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $now = time();

        Db::delete(Table::LOGINS, ['<', 'dateCreated', $this->_utcTimestamp($now - $settings->getActivityRetention())]);

        $excess = (int)(new Query())->from([Table::LOGINS])->count() - self::MAX_LOGIN_RECORDS;

        if ($excess <= 0) {
            return;
        }

        $countingFrom = $this->_utcTimestamp($now - $settings->getInvalidLoginWindow() - ($settings->getLockoutDuration() ?? 0));
        $ids = (new Query())
            ->select(['id'])
            ->from([Table::LOGINS])
            ->where(['<', 'dateCreated', $countingFrom])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($excess)
            ->column();

        if ($ids) {
            Db::delete(Table::LOGINS, ['id' => $ids]);
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns the attempts query narrowed to a site and to IP addresses or paths containing the search text.
     */
    private function _createAttemptQuery(string $search, ?int $siteId): Query
    {
        /* @var Settings $settings */
        $settings = KnockKnock::$plugin->getSettings();
        $search = trim($search);

        // Garbage collection can be some time away on a quiet site, so leave out attempts it's due to remove
        $query = $this->_createLoginQuery()
            ->where(['>=', 'dateCreated', $this->_utcTimestamp(time() - $settings->getActivityRetention())]);

        if ($siteId) {
            $query->andWhere(['siteId' => $siteId]);
        }

        if ($search !== '') {
            // PostgreSQL's LIKE is case-sensitive
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or', [$like, 'ipAddress', $search], [$like, 'path', $search]]);
        }

        return $query;
    }

    private function _createLoginQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'ipAddress',
                'siteId',
                'network',
                'path',
                'dateCreated',
                'dateUpdated',
            ])
            ->from([Table::LOGINS]);
    }

    /**
     * Dates are stored in UTC without a time zone, so read them as UTC rather than the site's time zone.
     */
    private function _createLogin(array $row): Login
    {
        foreach (['dateCreated', 'dateUpdated'] as $attribute) {
            $row[$attribute] = isset($row[$attribute]) ? $this->_toDateTime($row[$attribute]) : null;
        }

        $row['siteId'] = isset($row['siteId']) ? (int)$row['siteId'] : null;

        return new Login($row);
    }

    private function _getLoginRecordById(?int $loginId = null): ?LoginRecord
    {
        if ($loginId !== null) {
            $loginRecord = LoginRecord::findOne(['id' => $loginId]);

            if ($loginRecord === null) {
                throw new Exception(Craft::t('knock-knock', 'No login exists with the ID “{id}”.', ['id' => $loginId]));
            }
        } else {
            $loginRecord = new LoginRecord();
        }

        return $loginRecord;
    }

    private function _getLockoutExpiryForNetwork(string $network, Settings $settings): ?DateTime
    {
        $now = time();
        $times = $this->_attemptTimes([$network], $this->_lockoutHistoryStart($settings, $now))[$network] ?? [];

        return $this->_lockoutExpiry($times, $settings, $now);
    }

    /**
     * Returns whether Allow IPs covers every address in a network.
     */
    private function _isNetworkAllowed(string $network, array $allowIps): bool
    {
        $firstIp = explode('/', $network)[0];

        if (!IpHelper::ipInCidrList($firstIp, $allowIps)) {
            return false;
        }

        // Only IPv6 addresses are counted by network, always a /64
        return $firstIp === $network || IpHelper::ipInCidrList(inet_ntop(substr(inet_pton($firstIp), 0, 8) . str_repeat("\xff", 8)), $allowIps);
    }

    /**
     * Returns the earliest time an attempt can still affect a lockout.
     */
    private function _lockoutHistoryStart(Settings $settings, int $now): int
    {
        return $now - $settings->getInvalidLoginWindow() - ($settings->getLockoutDuration() ?? 0);
    }

    /**
     * Returns when a network's lockout ends, from its attempt times since `_lockoutHistoryStart()`, oldest first.
     */
    private function _lockoutExpiry(array $times, Settings $settings, int $now): ?DateTime
    {
        $window = $settings->getInvalidLoginWindow();
        $lockout = $settings->getLockoutDuration();
        $max = $settings->maxInvalidLogins;

        // Without a lockout period, keep the original rule: locked while the window holds too many attempts
        if ($lockout === null) {
            if ($max < 1) {
                return $this->_fromTimestamp($now + $window);
            }

            if (count($times) < $max) {
                return null;
            }

            // The lockout lasts until the oldest attempt that still counts leaves the window
            return $this->_fromTimestamp($times[count($times) - $max] + $window);
        }

        // With a lockout period, too many attempts inside any window locks the network out for that period from
        // the attempt that tipped it over. Locked attempts aren't recorded, so the period isn't extended by them.
        $max = max(1, $max);
        $lockedUntil = null;

        for ($i = $max - 1, $count = count($times); $i < $count; $i++) {
            if ($times[$i] - $times[$i - $max + 1] <= $window) {
                $lockedUntil = max($lockedUntil ?? 0, $times[$i] + $lockout);
            }
        }

        return $lockedUntil !== null && $lockedUntil > $now ? $this->_fromTimestamp($lockedUntil) : null;
    }

    /**
     * Returns the Unix timestamps of each network's attempts since a time, oldest first, keyed by network.
     */
    private function _attemptTimes(array $networks, int $since): array
    {
        $rows = (new Query())
            ->select(['network', 'dateCreated'])
            ->from([Table::LOGINS])
            ->where(['network' => $networks])
            ->andWhere(['>=', 'dateCreated', $this->_utcTimestamp($since)])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $times = [];

        foreach ($rows as $row) {
            $times[$row['network']][] = $this->_toDateTime($row['dateCreated'])->getTimestamp();
        }

        return $times;
    }

    private function _utcTimestamp(int $timestamp): string
    {
        return Db::prepareDateForDb($this->_fromTimestamp($timestamp));
    }

    private function _fromTimestamp(int $timestamp): DateTime
    {
        return (new DateTime('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
    }

    private function _toDateTime(string $value): DateTime
    {
        return new DateTime($value, new DateTimeZone('UTC'));
    }
}
