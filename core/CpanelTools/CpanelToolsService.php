<?php

declare(strict_types=1);

namespace CodeVault\CpanelTools;

use CodeVault\Billing\ServiceRepository;
use CodeVault\Provisioning\ServerRepository;

/**
 * Client-area self-service equivalent of WHMCS's "cPanel Extended" addon
 * (email/FTP/database accounts, DNS zone editing, quick logins into
 * cPanel/webmail/phpMyAdmin/File Manager/Softaculous) for services
 * provisioned on a `cpanel` server. Every method resolves the service to
 * its server + cPanel username first — a service that isn't provisioned
 * yet, or isn't on a cPanel server, fails closed with a plain-English
 * reason rather than a stack trace.
 *
 * Domain, email, FTP, database mutations, SSL, quota, and cPanel SSO operations
 * use the documented UAPI/WHM API endpoints. MySQL user listing, cron jobs, SSH
 * keys, DNS zone editing, and subdomain management use cPanel API 2 where cPanel
 * has no equivalent UAPI operation. Calls are isolated by the provisioned
 * service's WHM server and account name.
 */
final class CpanelToolsService
{
    private const APPS = [
        'cpanel' => ['service' => 'cpaneld', 'app' => null],
        'webmail' => ['service' => 'webmaild', 'app' => null],
        'phpmyadmin' => ['service' => 'cpaneld', 'app' => 'phpmyadmin'],
        'filemanager' => ['service' => 'cpaneld', 'app' => 'filemanager'],
        // Softaculous's registered cPanel "app key" isn't perfectly
        // standardized across installs — this is the modern default, but a
        // server with a different Softaculous setup may need a different
        // key. Falls back to the plain cPanel home SSO if it doesn't work.
        'softaculous' => ['service' => 'cpaneld', 'app' => 'softaculous_instant'],
    ];

    private const DNS_RECORD_FIELDS = [
        'A' => 'address',
        'AAAA' => 'address',
        'CNAME' => 'cname',
        'TXT' => 'txtdata',
    ];

    public function __construct(
        private readonly ServiceRepository $services,
        private readonly ServerRepository $servers,
        private readonly CpanelUapiClient $uapi
    ) {
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listEmailAccounts(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Email', 'list_pops_with_disk');

            if (!$result['success']) {
                return $result;
            }

            $accounts = is_array($result['data']) ? $result['data'] : [];

            if (isset($accounts['accounts']) && is_array($accounts['accounts'])) {
                $accounts = $accounts['accounts'];
            }

            $accounts = array_values(array_filter($accounts, 'is_array'));

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static function (array $account) use ($ctx): array {
                    $email = trim((string) ($account['email'] ?? ''));
                    $login = trim((string) ($account['login'] ?? $account['user'] ?? ''));
                    $defaultDomain = trim((string) ($ctx['domain'] ?? ''));
                    $address = str_contains($email, '@')
                        ? $email
                        : (str_contains($login, '@')
                            ? $login
                            : ($login !== '' && $defaultDomain !== '' ? $login . '@' . $defaultDomain : ($login ?: $email)));
                    $quota = $account['diskquota'] ?? $account['_diskquota'] ?? $account['txtdiskquota'] ?? 'unlimited';
                    $used = $account['diskused'] ?? $account['_diskused'] ?? $account['txtdiskused'] ?? '0';
                    $primary = strcasecmp($email, 'Main Account') === 0 || !empty($account['is_primary']);

                    return [
                        'email' => $email !== '' ? $email : $address,
                        'login' => $address,
                        'quota' => is_numeric($quota) && (float) $quota <= 0 ? 'unlimited' : (string) $quota,
                        'used' => (string) $used,
                        'deletable' => !$primary,
                    ];
                }, $accounts),
            ];
        });
    }

    public function createEmailAccount(int $serviceId, string $localPart, string $password, int $quotaMb): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($localPart, $password, $quotaMb) {
            $params = $this->emailAddressParams($localPart, $ctx['domain']);
            $params['password'] = $password;
            $params['quota'] = $quotaMb;

            return $this->uapi->callPost($ctx['server'], $ctx['username'], 'Email', 'add_pop', $params);
        });
    }

    public function deleteEmailAccount(int $serviceId, string $localPart): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($localPart) {
            $params = $this->emailAddressParams($localPart, $ctx['domain']);
            $domain = (string) ($params['domain'] ?? '');

            if (
                strcasecmp((string) $params['email'], $ctx['username']) === 0
                && ($domain === '' || strcasecmp($domain, (string) $ctx['domain']) === 0)
            ) {
                return ['success' => false, 'message' => 'The primary cPanel email account cannot be deleted here.', 'data' => []];
            }

            return $this->uapi->call(
                $ctx['server'],
                $ctx['username'],
                'Email',
                'delete_pop',
                $params
            );
        });
    }

    public function listFtpAccounts(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Ftp', 'list_ftp');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['accounts'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static function (array $account) use ($ctx): array {
                    $user = trim((string) ($account['user'] ?? ''));
                    $localUser = str_contains($user, '@') ? strstr($user, '@', true) : $user;

                    return [
                        'user' => $user,
                        'homedir' => (string) ($account['homedir'] ?? ''),
                        'deletable' => $user !== ''
                            && strtolower((string) ($account['type'] ?? '')) !== 'main'
                            && strcasecmp((string) $localUser, $ctx['username']) !== 0,
                    ];
                }, $rows),
            ];
        });
    }

    public function createFtpAccount(int $serviceId, string $username, string $password, string $homedir, int $quotaMb): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($username, $password, $homedir, $quotaMb) {
            $username = trim($username);
            $domain = trim((string) ($ctx['domain'] ?? ''));
            $at = strrpos($username, '@');

            if ($at !== false) {
                $domain = trim(substr($username, $at + 1));
                $username = trim(substr($username, 0, $at));
            }

            $params = ['user' => $username, 'pass' => $password, 'homedir' => $homedir, 'quota' => $quotaMb];

            if ($domain !== '') {
                $params['domain'] = $domain;
            }

            return $this->uapi->callPost($ctx['server'], $ctx['username'], 'Ftp', 'add_ftp', $params);
        });
    }

    public function deleteFtpAccount(int $serviceId, string $username): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($username) {
            $username = trim($username);
            $domain = trim((string) ($ctx['domain'] ?? ''));
            $at = strrpos($username, '@');

            if ($at !== false) {
                $domain = trim(substr($username, $at + 1));
                $username = trim(substr($username, 0, $at));
            }

            if ($username === '' || strcasecmp($username, $ctx['username']) === 0) {
                return ['success' => false, 'message' => 'The primary cPanel FTP account cannot be deleted here.', 'data' => []];
            }

            $params = ['user' => $username, 'destroy' => 0];

            if ($domain !== '') {
                $params['domain'] = $domain;
            }

            return $this->uapi->call($ctx['server'], $ctx['username'], 'Ftp', 'delete_ftp', $params);
        });
    }

    public function listDatabases(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Mysql', 'list_databases');

            if (!$result['success']) {
                return $result;
            }

            $payload = is_array($result['data']) ? $result['data'] : [];
            $rows = $payload['databases'] ?? $payload['database_list'] ?? $payload;

            if (!is_array($rows)) {
                $rows = [];
            } elseif (isset($rows['database']) || isset($rows['name']) || isset($rows['db'])) {
                $rows = [$rows];
            } elseif (!self::isListArray($rows)) {
                $keyedRows = [];

                foreach ($rows as $databaseName => $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    if (!isset($row['database']) && !isset($row['name']) && !isset($row['db']) && is_string($databaseName)) {
                        $row['database'] = $databaseName;
                    }

                    $keyedRows[] = $row;
                }

                $rows = $keyedRows;
            }

            $databases = [];

            foreach ($rows as $row) {
                if (is_string($row) || is_numeric($row)) {
                    $name = trim((string) $row);

                    if ($name !== '') {
                        $databases[] = ['database' => $name];
                    }

                    continue;
                }

                if (!is_array($row)) {
                    continue;
                }

                $name = trim((string) ($row['database'] ?? $row['name'] ?? $row['db'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $row['database'] = $name;
                $databases[] = $row;
            }

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => $databases,
            ];
        });
    }

    /**
     * API 2 is the only cPanel API that lists database users. Normalize its
     * `dblist` associations so the client page can show each user and the
     * databases it can access.
     *
     * @return array{success: bool, message: string, data: array<int, array{user: string, shortuser: string, databases: array<int, string>}>}
     */
    public function listDatabaseUsers(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx): array {
            $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'MysqlFE', 'listusers');

            if (!$result['success']) {
                return $result;
            }

            $payload = is_array($result['data']) ? $result['data'] : [];
            $rows = $payload['users'] ?? $payload['userlist'] ?? $payload;

            if (!is_array($rows)) {
                $rows = [];
            } elseif (isset($rows['user']) || isset($rows['username'])) {
                $rows = [$rows];
            }

            $usersByName = [];

            foreach ($rows as $rowKey => $row) {
                if (is_string($row) || is_numeric($row)) {
                    $username = trim((string) $row);
                    $row = [];
                } elseif (is_array($row)) {
                    $username = trim((string) ($row['user'] ?? $row['username'] ?? (is_string($rowKey) ? $rowKey : '')));
                } else {
                    continue;
                }

                if ($username === '') {
                    continue;
                }

                $databaseRows = $row['dblist'] ?? $row['databases'] ?? [];

                if (!is_array($databaseRows)) {
                    $databaseRows = [];
                } elseif (isset($databaseRows['db']) || isset($databaseRows['database'])) {
                    $databaseRows = [$databaseRows];
                }

                $databases = [];

                foreach ($databaseRows as $databaseKey => $databaseRow) {
                    if (is_string($databaseRow) || is_numeric($databaseRow)) {
                        $database = trim((string) $databaseRow);

                        // Some legacy hosts key the database map by name and
                        // store the authorized username (or a truthy flag) as
                        // the value instead of returning a list of records.
                        if (is_string($databaseKey)
                            && ($database === '' || strcasecmp($database, $username) === 0 || in_array(strtolower($database), ['1', 'true'], true))) {
                            $database = trim($databaseKey);
                        }
                    } elseif (is_array($databaseRow)) {
                        $database = trim((string) ($databaseRow['db'] ?? $databaseRow['database'] ?? ''));

                        if ($database === '' && is_string($databaseKey)) {
                            $database = trim($databaseKey);
                        }
                    } else {
                        continue;
                    }

                    if ($database !== '') {
                        $databases[] = $database;
                    }
                }

                $shortuser = trim((string) ($row['shortuser'] ?? ''));

                if ($shortuser === '') {
                    $separator = strrpos($username, '_');
                    $shortuser = $separator === false ? $username : substr($username, $separator + 1);
                }

                if (!isset($usersByName[$username])) {
                    $usersByName[$username] = [
                        'user' => $username,
                        'shortuser' => $shortuser,
                        'databases' => [],
                    ];
                }

                $usersByName[$username]['databases'] = array_values(array_unique(array_merge(
                    $usersByName[$username]['databases'],
                    $databases
                )));
            }

            $users = array_values($usersByName);

            foreach ($users as &$user) {
                sort($user['databases'], SORT_NATURAL | SORT_FLAG_CASE);
            }
            unset($user);

            usort($users, static fn (array $left, array $right): int => strnatcasecmp($left['user'], $right['user']));

            return ['success' => true, 'message' => $result['message'], 'data' => $users];
        });
    }

    /**
     * cPanel's MySQL Database Wizard creates the database, creates its user,
     * then grants that user ALL privileges. If a later step fails, compensate
     * for the already-completed work and report any resource that could not be
     * removed instead of claiming the wizard succeeded.
     *
     * @return array{success: bool, message: string, data: array<string, mixed>}
     */
    public function createDatabase(int $serviceId, string $name, string $databaseUser, string $password): array
    {
        $name = trim($name);
        $databaseUser = trim($databaseUser);

        if ($name === '' || $databaseUser === '' || $password === '') {
            return [
                'success' => false,
                'message' => 'Enter a database name, database username, and password to continue.',
                'data' => [],
            ];
        }

        return $this->withContext($serviceId, function (array $ctx) use ($name, $databaseUser, $password): array {
            $databaseResult = $this->uapi->call(
                $ctx['server'],
                $ctx['username'],
                'Mysql',
                'create_database',
                ['name' => $name]
            );

            if (!$databaseResult['success']) {
                return [
                    'success' => false,
                    'message' => 'Database creation failed: ' . $databaseResult['message'],
                    'data' => ['database_created' => false, 'user_created' => false, 'privileges_granted' => false],
                ];
            }

            $userResult = $this->uapi->callPost(
                $ctx['server'],
                $ctx['username'],
                'Mysql',
                'create_user',
                ['name' => $databaseUser, 'password' => $password]
            );

            if (!$userResult['success']) {
                $cleanup = $this->uapi->call(
                    $ctx['server'],
                    $ctx['username'],
                    'Mysql',
                    'delete_database',
                    ['name' => $name]
                );
                $message = 'The database was created, but cPanel could not create the database user: '
                    . $userResult['message'] . '. ';
                $message .= $cleanup['success']
                    ? 'The unused database was removed.'
                    : 'The database could not be removed automatically: ' . $cleanup['message']
                        . '. Delete the partial database from the MySQL Databases page after reviewing it.';

                return [
                    'success' => false,
                    'message' => $message,
                    'data' => [
                        'database_created' => true,
                        'user_created' => false,
                        'privileges_granted' => false,
                        'database_removed' => (bool) $cleanup['success'],
                    ],
                ];
            }

            $privilegeResult = $this->uapi->call(
                $ctx['server'],
                $ctx['username'],
                'Mysql',
                'set_privileges_on_database',
                ['user' => $databaseUser, 'database' => $name, 'privileges' => 'ALL']
            );

            if (!$privilegeResult['success']) {
                $userCleanup = $this->uapi->call(
                    $ctx['server'],
                    $ctx['username'],
                    'Mysql',
                    'delete_user',
                    ['name' => $databaseUser]
                );
                $databaseCleanup = $this->uapi->call(
                    $ctx['server'],
                    $ctx['username'],
                    'Mysql',
                    'delete_database',
                    ['name' => $name]
                );
                $message = 'The database and user were created, but cPanel could not grant ALL privileges: '
                    . $privilegeResult['message'] . '. ';

                if ($userCleanup['success'] && $databaseCleanup['success']) {
                    $message .= 'The partial database and user were removed.';
                } else {
                    $cleanupIssues = [];

                    if (!$userCleanup['success']) {
                        $cleanupIssues[] = 'the database user remains (' . $userCleanup['message'] . ')';
                    }

                    if (!$databaseCleanup['success']) {
                        $cleanupIssues[] = 'the database remains (' . $databaseCleanup['message'] . ')';
                    }

                    $message .= 'Cleanup was incomplete: ' . implode('; ', $cleanupIssues)
                        . '. Review the resources on the MySQL Databases page.';
                }

                return [
                    'success' => false,
                    'message' => $message,
                    'data' => [
                        'database_created' => true,
                        'user_created' => true,
                        'privileges_granted' => false,
                        'database_removed' => (bool) $databaseCleanup['success'],
                        'user_removed' => (bool) $userCleanup['success'],
                    ],
                ];
            }

            return [
                'success' => true,
                'message' => 'The database and user were created, and ALL privileges were granted.',
                'data' => [
                    'database_created' => true,
                    'user_created' => true,
                    'privileges_granted' => true,
                    'database' => $name,
                    'user' => $databaseUser,
                    'privileges' => 'ALL',
                ],
            ];
        });
    }

    /**
     * Change a database user's password without putting the secret in the WHM
     * API query string. The UAPI accepts the full MySQL username returned by
     * MysqlFE::listusers.
     *
     * @return array{success: bool, message: string, data: mixed}
     */
    public function setDatabaseUserPassword(int $serviceId, string $databaseUser, string $password): array
    {
        $databaseUser = trim($databaseUser);

        if ($databaseUser === '' || $password === '') {
            return ['success' => false, 'message' => 'Enter a database user and a new password.', 'data' => []];
        }

        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callPost(
            $ctx['server'],
            $ctx['username'],
            'Mysql',
            'set_password',
            ['user' => $databaseUser, 'password' => $password]
        ));
    }

    public function deleteDatabase(int $serviceId, string $name): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->call(
            $ctx['server'],
            $ctx['username'],
            'Mysql',
            'delete_database',
            ['name' => $name]
        ));
    }

    /** @return array{success: bool, message: string, data: array<int, string>} */
    public function listDnsZones(int $serviceId): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->loadDnsZones($ctx));
    }

    /**
     * Lists records from any zone belonging to the service's cPanel account.
     * The selected zone is always resolved against ZoneEdit::fetchzones before
     * it is read, so a crafted query parameter cannot request another account's
     * zone.
     *
     * @return array{success: bool, message: string, data: array<int, array<string, mixed>>, zones?: array<int, string>, zone?: string}
     */
    public function listDnsRecords(int $serviceId, ?string $requestedZone = null): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($requestedZone) {
            $zones = $this->loadDnsZones($ctx);

            if (!$zones['success']) {
                return [
                    'success' => false,
                    'message' => $zones['message'],
                    'data' => [],
                    'zones' => [],
                    'zone' => '',
                ];
            }

            $domain = $this->selectDnsZone($ctx, $zones['data'], $requestedZone);

            if ($domain === null) {
                $message = $requestedZone !== null && trim($requestedZone) !== ''
                    ? 'The selected DNS zone is not available in this cPanel account. Choose one of the listed zones.'
                    : 'No DNS zones are available in this cPanel account.';

                return [
                    'success' => false,
                    'message' => $message,
                    'data' => [],
                    'zones' => $zones['data'],
                    'zone' => '',
                ];
            }

            $result = $this->loadDnsZone($ctx, $domain);

            if (!$result['success']) {
                return $result + ['zones' => $zones['data'], 'zone' => $domain];
            }

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map([$this, 'normalizeDnsRecord'], $result['data']),
                'zones' => $zones['data'],
                'zone' => $domain,
            ];
        });
    }

    /** Only record types whose data layout is supported by the editor are offered. */
    public function supportedDnsRecordTypes(): array
    {
        return array_keys(self::DNS_RECORD_FIELDS);
    }

    public function addDnsRecord(int $serviceId, string $name, string $type, string $value, int $ttl, ?string $zoneDomain = null): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($name, $type, $value, $ttl, $zoneDomain) {
            $zones = $this->loadDnsZones($ctx);

            if (!$zones['success']) {
                return $zones;
            }

            $domain = $this->selectDnsZone($ctx, $zones['data'], $zoneDomain);

            if ($domain === null) {
                return ['success' => false, 'message' => 'Choose a DNS zone that belongs to this cPanel account.', 'data' => []];
            }

            $type = strtoupper(trim($type));
            $value = trim($value);

            if (!isset(self::DNS_RECORD_FIELDS[$type])) {
                return ['success' => false, 'message' => "Unsupported record type \"{$type}\".", 'data' => []];
            }

            if ($value === '' || $ttl < 60) {
                return ['success' => false, 'message' => 'Enter a record value and a TTL of at least 60 seconds.', 'data' => []];
            }

            $normalizedName = $this->normalizeDnsName($name, $domain);

            if ($normalizedName === null) {
                return ['success' => false, 'message' => 'The DNS name must be the selected zone or a name within that zone.', 'data' => []];
            }

            $params = [
                'domain' => $domain,
                'name' => $normalizedName,
                'type' => $type,
                self::DNS_RECORD_FIELDS[$type] => $value,
                'ttl' => $ttl,
                'class' => 'IN',
            ];

            if ($type === 'CNAME' && strcasecmp(rtrim($normalizedName, '.'), rtrim($domain, '.')) === 0) {
                $params['flatten'] = 1;
            }

            // cPanel has no UAPI function for adding zone records; use its
            // documented ZoneEdit API 2 function rather than a non-existent
            // DNS::mass_edit_zone endpoint.
            return $this->uapi->callApi2($ctx['server'], $ctx['username'], 'ZoneEdit', 'add_zone_record', $params);
        });
    }

    public function deleteDnsRecord(int $serviceId, int $line, string $name, string $type, string $value, ?string $zoneDomain = null): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($line, $name, $type, $value, $zoneDomain) {
            if ($line < 1) {
                return ['success' => false, 'message' => 'This DNS record cannot be deleted because its line number is unavailable.', 'data' => []];
            }

            $zones = $this->loadDnsZones($ctx);

            if (!$zones['success']) {
                return $zones;
            }

            $domain = $this->selectDnsZone($ctx, $zones['data'], $zoneDomain);

            if ($domain === null) {
                return ['success' => false, 'message' => 'Choose a DNS zone that belongs to this cPanel account.', 'data' => []];
            }

            $zone = $this->loadDnsZone($ctx, $domain);

            if (!$zone['success']) {
                return $zone;
            }

            $current = null;

            foreach ($zone['data'] as $record) {
                if (!is_array($record) || (int) ($record['line_index'] ?? $record['line'] ?? $record['Line'] ?? -1) !== $line) {
                    continue;
                }

                $current = $this->normalizeDnsRecord($record);
                break;
            }

            if ($current === null
                || $current['name'] !== $name
                || strcasecmp($current['type'], $type) !== 0
                || $current['value'] !== $value) {
                return ['success' => false, 'message' => 'This DNS record changed since the page loaded. Refresh the zone and try again.', 'data' => []];
            }

            $currentType = strtoupper((string) ($current['type'] ?? ''));

            if ($currentType === 'SOA') {
                return ['success' => false, 'message' => 'The SOA record cannot be deleted from the DNS Zone Editor.', 'data' => []];
            }

            if ($currentType === '' || str_starts_with($currentType, ':') || str_starts_with($currentType, '$')) {
                return ['success' => false, 'message' => 'This DNS zone metadata line cannot be deleted from the editor.', 'data' => []];
            }

            return $this->uapi->callApi2($ctx['server'], $ctx['username'], 'ZoneEdit', 'remove_zone_record', [
                'domain' => $domain,
                'line' => $line,
            ]);
        });
    }

    /** @return array{success: bool, url?: string, message: string} */
    public function ssoUrl(int $serviceId, string $app): array
    {
        [$ctx, $error] = $this->context($serviceId);

        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $target = self::APPS[$app] ?? null;

        if ($target === null) {
            return ['success' => false, 'message' => "Unknown quick-login target \"{$app}\"."];
        }

        $params = ['user' => $ctx['username'], 'service' => $target['service']];

        if ($target['app'] !== null) {
            $params['app'] = $target['app'];
        }

        $result = $this->uapi->callWhm($ctx['server'], 'create_user_session', $params);
        $url = is_array($result['data']) ? trim((string) ($result['data']['url'] ?? '')) : '';

        if ((!$result['success'] || $url === '') && $app === 'softaculous') {
            $fallback = $this->uapi->callWhm($ctx['server'], 'create_user_session', [
                'user' => $ctx['username'],
                'service' => 'cpaneld',
            ]);
            $fallbackUrl = is_array($fallback['data']) ? trim((string) ($fallback['data']['url'] ?? '')) : '';

            if ($fallback['success'] && $fallbackUrl !== '') {
                return ['success' => true, 'url' => $fallbackUrl, 'message' => 'Softaculous SSO is unavailable; opened cPanel home instead.'];
            }

            return [
                'success' => false,
                'message' => 'Softaculous SSO failed (' . ($result['message'] ?? 'no SSO URL returned')
                    . '); the cPanel home fallback failed (' . ($fallback['message'] ?? 'no SSO URL returned') . ').',
            ];
        }

        if (!$result['success'] || $url === '') {
            return ['success' => false, 'message' => $result['message'] ?? 'SSO request failed.'];
        }

        return ['success' => true, 'url' => $url, 'message' => 'SSO link generated.'];
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listAddonDomains(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'AddonDomain', 'listaddondomains');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['addondomains'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return ['success' => true, 'message' => $result['message'], 'data' => $rows];
        });
    }

    public function createAddonDomain(int $serviceId, string $newDomain, string $subdomain, string $dir): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($newDomain, $subdomain, $dir) {
            $params = ['newdomain' => trim($newDomain), 'subdomain' => trim($subdomain)];

            if (trim($dir) !== '') {
                $params['dir'] = trim($dir);
            }

            return $this->uapi->call($ctx['server'], $ctx['username'], 'AddonDomain', 'addaddondomain', $params);
        });
    }

    public function deleteAddonDomain(int $serviceId, string $domain, string $subdomain): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->call(
            $ctx['server'],
            $ctx['username'],
            'AddonDomain',
            'deladdondomain',
            ['domain' => $domain, 'subdomain' => $subdomain]
        ));
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listSubdomains(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            // No equivalent UAPI function exists for this detailed listing.
            $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'SubDomain', 'listsubdomains');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['subdomains'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return ['success' => true, 'message' => $result['message'], 'data' => $rows];
        });
    }

    public function createSubdomain(int $serviceId, string $subdomain, string $rootDomain, string $dir): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($subdomain, $rootDomain, $dir) {
            $rootDomain = trim($rootDomain) ?: trim((string) ($ctx['domain'] ?? ''));
            $params = ['domain' => trim($subdomain), 'rootdomain' => $rootDomain];

            if (trim($dir) !== '') {
                $params['dir'] = trim($dir);
            }

            // cPanel documents no UAPI equivalent for creating subdomains.
            return $this->uapi->callApi2($ctx['server'], $ctx['username'], 'SubDomain', 'addsubdomain', $params);
        });
    }

    public function deleteSubdomain(int $serviceId, string $fullDomain): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callApi2(
            $ctx['server'],
            $ctx['username'],
            'SubDomain',
            'delsubdomain',
            ['domain' => trim($fullDomain)]
        ));
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listRedirects(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Mime', 'list_redirects');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['redirects'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static fn (array $redirect): array => [
                    'domain' => (string) ($redirect['domain'] ?? $redirect['urldomain'] ?? $redirect['displaydomain'] ?? ''),
                    'source' => (string) ($redirect['source'] ?? $redirect['sourceurl'] ?? $redirect['displaysourceurl'] ?? ''),
                    'dest' => (string) ($redirect['targeturl'] ?? $redirect['destination'] ?? $redirect['dest'] ?? ''),
                    'type' => (string) ($redirect['type'] ?? $redirect['statuscode'] ?? ''),
                ], $rows),
            ];
        });
    }

    public function createRedirect(int $serviceId, string $path, string $destination, string $type): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($path, $destination, $type) {
            $domain = trim((string) ($ctx['domain'] ?? ''));

            if ($domain === '') {
                return ['success' => false, 'message' => 'This service has no domain for a redirect.', 'data' => []];
            }

            $params = [
                'domain' => $domain,
                'redirect' => trim($destination),
                'type' => strtolower(trim($type)) === 'temp' ? 'temp' : 'permanent',
                'redirect_wildcard' => 0,
                'redirect_www' => 0,
            ];
            $path = trim($path);

            if ($path !== '' && $path !== '/') {
                $params['src'] = '/' . ltrim($path, '/');
            }

            return $this->uapi->call($ctx['server'], $ctx['username'], 'Mime', 'add_redirect', $params);
        });
    }

    public function deleteRedirect(int $serviceId, string $domain, string $source): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($domain, $source) {
            $domain = trim($domain);
            $source = trim($source);

            if ($domain === '' || $source === '') {
                return ['success' => false, 'message' => 'The redirect domain or source path is missing. Refresh the page and try again.', 'data' => []];
            }

            return $this->uapi->call($ctx['server'], $ctx['username'], 'Mime', 'delete_redirect', [
                'domain' => $domain,
                'src' => $source,
            ]);
        });
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listForwarders(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Email', 'list_forwarders', ['domain' => (string) $ctx['domain']]);

            if (!$result['success']) {
                return $result;
            }

            // Every other lister here filters rows through is_array before the
            // typed array_map callback — this one was the sole holdout, so a
            // cPanel build returning one scalar row in list_forwarders took
            // the whole cPanel Tools page down with a fatal TypeError.
            $rows = is_array($result['data']) ? ($result['data']['forwarders'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static fn (array $row): array => [
                    'source' => (string) ($row['dest'] ?? $row['address'] ?? ''),
                    'destination' => (string) ($row['forward'] ?? $row['fwdemail'] ?? ''),
                ], array_values(array_filter($rows, 'is_array'))),
            ];
        });
    }

    public function createForwarder(int $serviceId, string $localPart, string $destination): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($localPart, $destination) {
            $address = $this->emailAddressParams($localPart, $ctx['domain']);
            $domain = trim((string) ($address['domain'] ?? ''));

            if ($domain === '') {
                return ['success' => false, 'message' => 'This service has no email domain for a forwarder.', 'data' => []];
            }

            return $this->uapi->call($ctx['server'], $ctx['username'], 'Email', 'add_forwarder', [
                'domain' => $domain,
                'email' => $address['email'] . '@' . $domain,
                'fwdopt' => 'fwd',
                'fwdemail' => $destination,
            ]);
        });
    }

    public function deleteForwarder(int $serviceId, string $address, string $forwarder): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->call(
            $ctx['server'],
            $ctx['username'],
            'Email',
            'delete_forwarder',
            ['address' => $address, 'forwarder' => $forwarder]
        ));
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listAutoresponders(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Email', 'list_auto_responders', ['domain' => (string) $ctx['domain']]);

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['autoresponders'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return ['success' => true, 'message' => $result['message'], 'data' => $rows];
        });
    }

    public function createAutoresponder(int $serviceId, string $localPart, string $subject, string $body, int $stop): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($localPart, $subject, $body, $stop) {
            $domain = trim((string) ($ctx['domain'] ?? ''));

            if ($domain === '' || $stop <= time()) {
                return ['success' => false, 'message' => 'Choose an autoresponder end date and time in the future.', 'data' => []];
            }

            $params = $this->emailAddressParams($localPart, $domain);
            $params['from'] = $domain;
            $params['interval'] = 24;
            $params['subject'] = $subject;
            $params['body'] = $body;
            $params['is_html'] = 0;
            $params['start'] = time();
            $params['stop'] = $stop;

            return $this->uapi->callPost($ctx['server'], $ctx['username'], 'Email', 'add_auto_responder', $params);
        });
    }

    public function deleteAutoresponder(int $serviceId, string $email): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($email) {
            $address = $this->emailAddressParams($email, $ctx['domain']);
            $domain = trim((string) ($address['domain'] ?? ''));
            $fullAddress = $address['email'] . ($domain !== '' ? '@' . $domain : '');

            return $this->uapi->call($ctx['server'], $ctx['username'], 'Email', 'delete_auto_responder', [
                'email' => $fullAddress,
            ]);
        });
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listCronJobs(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'Cron', 'listcron');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? $result['data'] : [];
            $rows = array_values(array_filter($rows, static fn ($row): bool => is_array($row) && trim((string) ($row['command'] ?? $row['command_htmlsafe'] ?? '')) !== ''));

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static fn (array $job): array => [
                    'line' => (int) ($job['count'] ?? $job['line'] ?? 0),
                    'minute' => (string) ($job['minute'] ?? ''),
                    'hour' => (string) ($job['hour'] ?? ''),
                    'day' => (string) ($job['day'] ?? ''),
                    'month' => (string) ($job['month'] ?? ''),
                    'weekday' => (string) ($job['weekday'] ?? ''),
                    'command' => (string) ($job['command'] ?? $job['command_htmlsafe'] ?? ''),
                ], $rows),
            ];
        });
    }

    public function createCronJob(int $serviceId, string $minute, string $hour, string $day, string $month, string $weekday, string $command): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callApi2Post(
            $ctx['server'],
            $ctx['username'],
            'Cron',
            'add_line',
            ['minute' => $minute, 'hour' => $hour, 'day' => $day, 'month' => $month, 'weekday' => $weekday, 'command' => $command]
        ));
    }

    public function deleteCronJob(int $serviceId, int $line): array
    {
        if ($line < 1) {
            return ['success' => false, 'message' => 'The cron job line is invalid.', 'data' => []];
        }

        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callApi2(
            $ctx['server'],
            $ctx['username'],
            'Cron',
            'remove_line',
            ['line' => $line]
        ));
    }

    /** @return array{success: bool, message: string, data: mixed} */
    public function listSshKeys(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'SSH', 'listkeys');

            if (!$result['success']) {
                if (self::apiFunctionMissing((string) $result['message'])) {
                    return [
                        'success' => false,
                        'message' => 'This cPanel server does not expose API 2 SSH::listkeys, so SSH keys cannot be listed in the client area. Ask the hosting provider to enable/support SSH key management, or use cPanel > Security > SSH Access.',
                        'data' => [],
                    ];
                }

                return $result;
            }

            $rows = is_array($result['data']) ? $result['data'] : [];
            $rows = array_values(array_filter($rows, 'is_array'));

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(static function (array $key): array {
                    $authStatus = strtolower(trim((string) ($key['authstatus'] ?? $key['status'] ?? $key['authorized'] ?? $key['auth'] ?? '')));

                    return [
                        'name' => (string) ($key['name'] ?? ''),
                        'authorized' => in_array($authStatus, ['1', 'true', 'yes', 'authorized'], true),
                    ];
                }, $rows),
            ];
        });
    }

    public function generateSshKey(int $serviceId, string $name, string $password, int $keySize): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($name, $password, $keySize) {
            $params = ['name' => $name, 'bits' => $keySize, 'type' => 'rsa'];

            if ($password !== '') {
                $params['pass'] = $password;
            }

            return $this->uapi->callApi2Post($ctx['server'], $ctx['username'], 'SSH', 'genkey', $params);
        });
    }

    public function deleteSshKey(int $serviceId, string $name): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callApi2(
            $ctx['server'],
            $ctx['username'],
            'SSH',
            'delkey',
            ['name' => $name]
        ));
    }

    public function authorizeSshKey(int $serviceId, string $name): array
    {
        return $this->withContext($serviceId, fn (array $ctx) => $this->uapi->callApi2(
            $ctx['server'],
            $ctx['username'],
            'SSH',
            'authkey',
            ['key' => $name, 'action' => 'authorize']
        ));
    }

    /** Read-only: lists installed SSL certificates on the account's domains. */
    public function listSslCertificates(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'SSL', 'list_certs');

            if (!$result['success']) {
                return $result;
            }

            $rows = is_array($result['data']) ? ($result['data']['certificates'] ?? $result['data']['installed_hosts'] ?? $result['data']['hosts'] ?? $result['data']) : [];
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => array_map(fn (array $certificate): array => [
                    'domain' => $this->sslDomains($certificate),
                    'issuer' => $this->sslIssuer($certificate),
                    'expires' => $this->sslExpiration($certificate),
                    'installed' => !array_key_exists('domain_is_configured', $certificate) || (string) $certificate['domain_is_configured'] === '1',
                ], $rows),
            ];
        });
    }

    /** Whether this is a provisioned account on a cPanel server. */
    public function isCpanelService(int $serviceId): bool
    {
        return $this->context($serviceId)[1] === null;
    }

    /** Installs an SSL certificate and matching private key with cPanel UAPI. */
    public function installSslCertificate(int $serviceId, string $domain, string $certificate, string $privateKey, string $caBundle = ''): array
    {
        return $this->withContext($serviceId, function (array $ctx) use ($domain, $certificate, $privateKey, $caBundle) {
            $domain = trim($domain);
            $certificate = trim($certificate);
            $privateKey = trim($privateKey);

            if ($domain === '' || $certificate === '' || $privateKey === '') {
                return ['success' => false, 'message' => 'Enter the domain, certificate, and matching private key.', 'data' => []];
            }

            $params = ['domain' => $domain, 'cert' => $certificate, 'key' => $privateKey];
            $caBundle = trim($caBundle);

            if ($caBundle !== '') {
                $params['cabundle'] = $caBundle;
            }

            // Certificate and private-key material must stay out of the URL and
            // access logs, so this operation deliberately uses the POST client.
            return $this->uapi->callPost($ctx['server'], $ctx['username'], 'SSL', 'install_ssl', $params);
        });
    }

    /** Read-only: disk/quota usage for the account. */
    public function diskUsage(int $serviceId): array
    {
        return $this->withContext($serviceId, function (array $ctx) {
            $result = $this->uapi->call($ctx['server'], $ctx['username'], 'Quota', 'get_quota_info');

            if (!$result['success']) {
                return $result;
            }

            $data = is_array($result['data']) ? $result['data'] : [];
            $used = $data['megabytes_used'] ?? null;
            $limit = $data['megabyte_limit'] ?? null;

            if (!is_numeric($used) || !is_numeric($limit)) {
                return ['success' => false, 'message' => 'cPanel returned quota data in an unexpected format.', 'data' => []];
            }

            return [
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'usedMb' => max(0.0, (float) $used),
                    'limitMb' => max(0.0, (float) $limit),
                ],
            ];
        });
    }

    /** @return array{success: bool, message: string, data: array<int, string>} */
    private function loadDnsZones(array $ctx): array
    {
        $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'ZoneEdit', 'fetchzones');

        if (!$result['success']) {
            return $result;
        }

        $data = is_array($result['data']) ? $result['data'] : [];
        $response = $data;

        if (self::isListArray($data)) {
            foreach ($data as $row) {
                if (is_array($row) && (array_key_exists('zones', $row) || array_key_exists('status', $row) || array_key_exists('statusmsg', $row))) {
                    $response = $row;
                    break;
                }
            }
        }

        $status = $response['status'] ?? null;

        if ($status !== null && (string) $status !== '1') {
            $message = trim((string) ($response['statusmsg'] ?? $result['message'] ?? ''));
            return ['success' => false, 'message' => $message !== '' ? $message : 'cPanel could not list this account\'s DNS zones.', 'data' => []];
        }

        $rawZones = $response['zones'] ?? null;

        if (!is_array($rawZones)) {
            return ['success' => false, 'message' => 'cPanel returned the DNS zones in an unexpected format.', 'data' => []];
        }

        $zones = [];
        $seen = [];

        foreach ($rawZones as $key => $row) {
            $name = '';

            if (is_string($key) && !ctype_digit($key)) {
                $name = $key;
            } elseif (is_string($row)) {
                $name = $row;
            } elseif (is_array($row)) {
                $name = (string) ($row['domain'] ?? $row['zone'] ?? $row['name'] ?? '');
            }

            $name = rtrim(trim($name), '.');
            $keyName = strtolower($name);

            if ($name === '' || isset($seen[$keyName])) {
                continue;
            }

            $seen[$keyName] = true;
            $zones[] = $name;
        }

        return [
            'success' => true,
            'message' => (string) ($response['statusmsg'] ?? $result['message'] ?? 'OK'),
            'data' => $zones,
        ];
    }

    /** @param array<int, string> $zones */
    private function selectDnsZone(array $ctx, array $zones, ?string $requestedZone): ?string
    {
        $requestedZone = trim((string) $requestedZone);

        if ($requestedZone !== '') {
            foreach ($zones as $zone) {
                if (strcasecmp(rtrim($requestedZone, '.'), rtrim($zone, '.')) === 0) {
                    return $zone;
                }
            }

            return null;
        }

        $serviceDomain = trim((string) ($ctx['domain'] ?? ''));

        foreach ($zones as $zone) {
            if ($serviceDomain !== '' && strcasecmp(rtrim($serviceDomain, '.'), rtrim($zone, '.')) === 0) {
                return $zone;
            }
        }

        return $zones[0] ?? null;
    }

    /** @return array{success: bool, message: string, data: array<int, array<string, mixed>>} */
    private function loadDnsZone(array $ctx, string $domain): array
    {
        $domain = trim($domain);
        $result = $this->uapi->callApi2($ctx['server'], $ctx['username'], 'ZoneEdit', 'fetchzone', ['domain' => $domain]);

        if (!$result['success']) {
            return $result;
        }

        $data = is_array($result['data']) ? $result['data'] : [];
        $zone = $data;

        // API 2 returns one envelope row containing `record`, `statusmsg`, and
        // the SOA serial. Some cPanel releases return the row directly.
        if (self::isListArray($data) && count($data) === 1 && is_array($data[0]) && (isset($data[0]['record']) || isset($data[0]['statusmsg']))) {
            $zone = $data[0];
        }

        $status = $zone['status'] ?? null;

        if ($status !== null && (string) $status !== '1') {
            $message = trim((string) ($zone['statusmsg'] ?? $result['message'] ?? ''));
            return ['success' => false, 'message' => $message !== '' ? $message : 'cPanel could not read this DNS zone.', 'data' => []];
        }

        $records = $zone['record'] ?? $zone['records'] ?? $zone['zone'] ?? $data;

        if (!is_array($records)) {
            $records = [];
        } elseif (!self::isListArray($records)) {
            $records = isset($records['record_type']) || isset($records['type']) ? [$records] : [];
        }

        return [
            'success' => true,
            'message' => (string) ($zone['statusmsg'] ?? $result['message'] ?? 'OK'),
            'data' => array_values(array_filter($records, 'is_array')),
        ];
    }

    /** @param mixed $record */
    private function normalizeDnsRecord(mixed $record): array
    {
        // Zone-file payloads are overwhelmingly arrays (listDnsRecords
        // filters), but this is a typed callback in an array_map over live
        // panel data: one cPanel build returning a scalar row used to be a
        // fatal TypeError for the whole tools page. Non-array rows degrade
        // to a skipped placeholder instead.
        if (!is_array($record)) {
            return ['line' => -1, 'name' => '', 'type' => '', 'ttl' => 0, 'value' => ''];
        }

        $rawValue = $record['address']
            ?? $record['cname']
            ?? $record['txtdata']
            ?? $record['ptrdname']
            ?? $record['exchange']
            ?? $record['nsdname']
            ?? $record['raw']
            ?? $record['record']
            ?? $record['data']
            ?? '';

        if (is_array($rawValue)) {
            $parts = [];

            foreach ($rawValue as $part) {
                if (is_scalar($part)) {
                    $parts[] = (string) $part;
                }
            }

            $value = implode(' ', $parts);
        } else {
            $value = is_scalar($rawValue) ? (string) $rawValue : '';
        }

        $line = $record['line_index'] ?? $record['line'] ?? $record['Line'] ?? -1;

        return [
            'line' => is_numeric($line) ? (int) $line : -1,
            'name' => (string) ($record['dname'] ?? $record['name'] ?? ''),
            'type' => strtoupper((string) ($record['record_type'] ?? $record['type'] ?? '')),
            'ttl' => (int) ($record['ttl'] ?? 0),
            'value' => $value,
        ];
    }

    private function normalizeDnsName(string $name, string $domain): ?string
    {
        $name = trim($name);
        $domain = trim($domain);

        if ($name === '' || $domain === '' || str_starts_with($name, '.') || str_ends_with($name, '..') || str_ends_with($domain, '..')) {
            return null;
        }

        // A terminal dot makes a DNS name absolute; remove just that one dot,
        // but never silently trim a leading or repeated edge dot into a valid
        // relative label.
        $absoluteName = str_ends_with($name, '.');

        if ($absoluteName) {
            $name = substr($name, 0, -1);
        }

        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }

        if ($name === '' || $domain === '' || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
            return null;
        }

        $domainLower = strtolower($domain);
        $nameLower = strtolower($name);
        $zoneSuffix = '.' . $domainLower;

        // An absolute name must identify this zone (or its apex); a bare
        // "www." is not the relative label "www" but an outside FQDN.
        if ($absoluteName && $nameLower !== $domainLower && !str_ends_with($nameLower, $zoneSuffix)) {
            return null;
        }

        // ZoneEdit API 2 expects the owner label relative to the zone (for
        // example, "www" in the example.test zone), not the fully-qualified
        // name returned by fetchzone. Keep the apex as the zone's own name.
        if ($nameLower === '@' || $nameLower === $domainLower) {
            return $domain;
        }

        if (str_ends_with($nameLower, $zoneSuffix)) {
            $name = substr($name, 0, -strlen($zoneSuffix));
        } elseif (str_contains($name, '.')) {
            // A dotted name not ending in this zone would otherwise be
            // interpreted as a relative label and silently land elsewhere.
            return null;
        }

        if ($name === ''
            || str_starts_with($name, '.')
            || str_ends_with($name, '.')
            || str_contains($name, '..')
            || preg_match('/\s/', $name) === 1
            || str_contains($name, '/')
            || str_contains($name, chr(92))
            || strlen($name) > 253) {
            return null;
        }

        return $name;
    }

    /**
     * Convert either a mailbox local part or a full address into the exact
     * local-part/domain pair expected by cPanel's Email UAPI functions.
     *
     * @return array{email: string, domain?: string}
     */
    private function emailAddressParams(string $email, ?string $defaultDomain): array
    {
        $email = trim($email);
        $domain = trim((string) ($defaultDomain ?? ''));
        $at = strrpos($email, '@');

        if ($at !== false) {
            $domain = trim(substr($email, $at + 1));
            $email = trim(substr($email, 0, $at));
        }

        $params = ['email' => $email];

        if ($domain !== '') {
            $params['domain'] = $domain;
        }

        return $params;
    }

    /** @param array<string, mixed> $certificate */
    private function sslDomains(array $certificate): string
    {
        $metadata = is_array($certificate['certificate'] ?? null) ? $certificate['certificate'] : [];
        $domains = $certificate['fqdns'] ?? $certificate['domains'] ?? $metadata['fqdns'] ?? $metadata['domains'] ?? [];

        if (is_string($domains)) {
            $domains = [$domains];
        }

        if (is_array($domains)) {
            $domains = array_values(array_filter(array_map(
                static fn ($domain): string => is_scalar($domain) ? trim((string) $domain) : '',
                $domains
            ), static fn (string $domain): bool => $domain !== ''));
        } else {
            $domains = [];
        }

        if ($domains === []) {
            foreach (['servername', 'host', 'domain'] as $key) {
                if (!empty($certificate[$key]) && is_scalar($certificate[$key])) {
                    $domains[] = trim((string) $certificate[$key]);
                    break;
                }
            }
        }

        return implode(', ', $domains);
    }

    /** @param array<string, mixed> $certificate */
    private function sslIssuer(array $certificate): string
    {
        $metadata = is_array($certificate['certificate'] ?? null) ? $certificate['certificate'] : [];
        $issuer = $metadata['issuer']
            ?? (isset($certificate['issuer.organizationName']) ? ['organizationName' => $certificate['issuer.organizationName']] : null)
            ?? $certificate['issuer']
            ?? $certificate['issuer_text']
            ?? '';

        if (is_scalar($issuer)) {
            return trim((string) $issuer);
        }

        if (!is_array($issuer)) {
            return '';
        }

        $parts = [];

        foreach (['organizationName', 'organization', 'O', 'commonName', 'CN', 'countryName', 'C'] as $key) {
            if (isset($issuer[$key]) && is_scalar($issuer[$key])) {
                $parts[] = trim((string) $issuer[$key]);
            }
        }

        if ($parts === []) {
            foreach ($issuer as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $parts[] = trim((string) $value);
                }
            }
        }

        return implode(', ', array_unique($parts));
    }

    /** @param array<string, mixed> $certificate */
    private function sslExpiration(array $certificate): string
    {
        $metadata = is_array($certificate['certificate'] ?? null) ? $certificate['certificate'] : [];
        $expires = $metadata['not_after'] ?? $metadata['expires'] ?? $certificate['not_after'] ?? $certificate['expires'] ?? '';

        if (!is_scalar($expires) || trim((string) $expires) === '') {
            return '';
        }

        $expires = trim((string) $expires);

        if (ctype_digit($expires)) {
            if (strlen($expires) === 12) {
                $date = \DateTimeImmutable::createFromFormat('!YmdHi', $expires);
                return $date !== false ? $date->format('Y-m-d') : $expires;
            }

            if (strlen($expires) === 14) {
                $date = \DateTimeImmutable::createFromFormat('!YmdHis', $expires);
                return $date !== false ? $date->format('Y-m-d') : $expires;
            }

            $timestamp = (int) $expires;

            if (strlen($expires) === 13) {
                $timestamp = (int) floor($timestamp / 1000);
            }

            if ($timestamp > 0 && $timestamp < 100000000000) {
                return (new \DateTimeImmutable('@' . $timestamp))->format('Y-m-d');
            }
        }

        try {
            return (new \DateTimeImmutable($expires))->format('Y-m-d');
        } catch (\Throwable) {
            return $expires;
        }
    }

    private static function apiFunctionMissing(string $message): bool
    {
        foreach (['function not found', 'could not find function', 'unknown function', 'no such function'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function isListArray(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param callable(array{server: array<string, mixed>, username: string, domain: ?string}): array $fn
     */
    private function withContext(int $serviceId, callable $fn): array
    {
        [$ctx, $error] = $this->context($serviceId);

        if ($error !== null) {
            return ['success' => false, 'message' => $error, 'data' => []];
        }

        return $fn($ctx);
    }

    /**
     * @return array{0: ?array{server: array<string, mixed>, username: string, domain: ?string}, 1: ?string}
     */
    private function context(int $serviceId): array
    {
        $service = $this->services->find($serviceId);

        if ($service === null) {
            return [null, 'Service not found.'];
        }

        if ($service['server_id'] === null) {
            return [null, 'Service has not been assigned to a cPanel server.'];
        }

        $username = trim((string) ($service['username'] ?? ''));

        if ($username === '') {
            return [null, 'This service is missing its cPanel username. An administrator must verify the account username and assigned server.'];
        }

        $server = $this->servers->find((int) $service['server_id']);

        if ($server === null) {
            return [null, 'Assigned server no longer exists.'];
        }

        if ((string) ($server['module_slug'] ?? '') !== 'cpanel') {
            return [null, 'This service is not hosted on a cPanel server.'];
        }

        return [[
            'server' => $server,
            'username' => $username,
            'domain' => $service['domain'] ?? null,
        ], null];
    }
}
