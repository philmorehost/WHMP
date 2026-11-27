<?php

declare(strict_types=1);

namespace CodeVault\Domains;

use CodeVault\Modules\RegistrarModule;
use CodeVault\Provisioning\HttpClient;

/**
 * Upperlink domain reseller module, built directly from the API spec
 * provided (endpoint, action list, and the exact HMAC auth algorithm).
 *
 * LIVE FINDING (registration flow): the addon rejects a registration with
 * "The domain does not have an assigned registrant" unless the request's
 * `contacts` array is ROLE-KEYED — contacts[registrant][firstname] etc. —
 * which is the documented contract of the WHMCS "Domains Reseller" addon
 * Upperlink runs (same shape published by HostAfrica, RouteAfrica and
 * Hostraha, who run the same addon). The flat contact list the original
 * spec implied was read as no contacts at all; register()/transfer() now
 * send the full role-keyed structure.
 *
 * CONFIDENCE NOTE — response shapes: the spec fully documents every REQUEST
 * (endpoint path, HTTP method, param names) and the auth scheme, so those
 * are implemented exactly as specified. It originally did NOT document the
 * RESPONSE shape anywhere. Live evidence since: the addon family's
 * documented contract is JSON — {"result":"success|error","msg|message":...}
 * (Upperlink runs the WHMCS "Domains Reseller" addon, same docs published by
 * HostAfrica, WhoGoHost/GO54, Hostraha, Rad Web Hosting, Genious) — and real
 * installs can wrap that JSON in PHP notices/BOM/HTML pollution, which used
 * to fail json_decode and record every successful renewal as "Unexpected
 * response (HTTP 200)". decode() below now salvages polluted JSON, and
 * renew() fetches the new expiry from the registrar after a confirmed
 * renewal instead of trusting the local computation.
 */
final class UpperlinkRegistrarModule implements RegistrarModule
{
    private const BASE_URL = 'https://client.upperlink.ng/clients/modules/addons/DomainsReseller/api/index.php';

    public function __construct(
        private readonly HttpClient $http
    ) {
    }

    public function metadata(): array
    {
        return [
            'name' => 'Upperlink',
            'description' => 'Domain registration/transfer/renewal via the Upperlink reseller API.',
            'version' => '1.1.0',
            'author' => 'CodeVault',
        ];
    }

    public function configOptions(): array
    {
        return [
            'email' => ['type' => 'text', 'label' => 'Reseller Client Email (WHMCS-registered)', 'default' => ''],
            'api_key' => ['type' => 'text', 'label' => 'API Key', 'default' => ''],
        ];
    }

    public function register(array $params): array
    {
        // Upperlink runs the WHMCS "Domains Reseller" addon. Its register
        // action only sees the registrant inside a ROLE-KEYED contacts array
        // (contacts[registrant][firstname], contacts[registrant][phonenumber],
        // ...) — the flat field list this module used to send was read as "no
        // contacts at all", and the API answered every registration with
        // "The domain does not have an assigned registrant". Same contract is
        // documented verbatim by other hosts running this addon (HostAfrica,
        // RouteAfrica, Hostraha).
        $response = $this->post($params['registrar'], '/order/domains/register', [
            'domain' => $params['domain'],
            'regperiod' => (string) ($params['years'] ?? 1),
            'nameservers' => $this->nameserverPayload($params['nameservers'] ?? []),
            'contacts' => $this->roleContacts((array) ($params['contacts'] ?? [])),
            'addons' => [
                'dnsmanagement' => 0,
                'emailforwarding' => 0,
                'idprotection' => ($params['id_protection'] ?? false) ? 1 : 0,
            ],
        ]);

        return $this->toResult($response, 'Domain registered.');
    }

    public function transfer(array $params): array
    {
        // A transfer order is assigned a registrant the same way a
        // registration is — same role-keyed contacts, same field names.
        $response = $this->post($params['registrar'], '/order/domains/transfer', [
            'domain' => $params['domain'],
            'eppcode' => $params['eppCode'] ?? '',
            'regperiod' => (string) ($params['years'] ?? 1),
            'nameservers' => $this->nameserverPayload($params['nameservers'] ?? []),
            'contacts' => $this->roleContacts((array) ($params['contacts'] ?? [])),
        ]);

        return $this->toResult($response, 'Domain transfer initiated.');
    }

    public function renew(array $params): array
    {
        $response = $this->post($params['registrar'], '/order/domains/renew', [
            'domain' => $params['domain'],
            'regperiod' => (string) ($params['years'] ?? 1),
        ]);

        $result = $this->toResult($response, 'Domain renewed.');

        if (!$result['success']) {
            return $result;
        }

        // The renewal has now happened at the registrar, so the new expiry
        // date is whatever THE REGISTRAR says it is — fetched, not computed.
        // DomainService::renew() prefers expiryDate over its own local
        // current-expiry + years fallback, so this is what moves the local
        // date the client renews against. Best-effort: when the read fails
        // (or reports the pre-renewal date because the registry has not
        // propagated yet) no expiryDate is returned and the local fallback
        // extends the CURRENT expiry by the renewed years — never a date
        // earlier than the domain already had, which would leave a renewed
        // domain stuck on its old invoice cycle.
        $fetched = $this->fetchedExpiry($params);
        $current = substr(trim((string) ($params['currentExpiry'] ?? '')), 0, 10);

        if ($fetched !== null && ($current === '' || $fetched > $current)) {
            $result['expiryDate'] = $fetched;
        }

        return $result;
    }

    /**
     * The domain's expiry as the registrar currently records it — the same
     * discovery chain sync() uses, because no single info endpoint is
     * confirmed across Upperlink installs. Null when no read yields a date.
     *
     * @param array<string, mixed> $params
     */
    private function fetchedExpiry(array $params): ?string
    {
        $domainEnc = $this->enc($params['domain']);

        foreach ([
            ['POST', "/domains/{$domainEnc}/sync", ['domain' => $params['domain']]],
            ['GET', "/domains/{$domainEnc}", null],
            ['POST', '/domains/info', ['domain' => $params['domain']]],
        ] as [$method, $path, $body]) {
            $response = $body === null
                ? $this->get($params['registrar'], $path)
                : $this->post($params['registrar'], $path, $body);
            $expiry = $this->expiryFromPayload($this->decode($response)['data'] ?? []);

            if ($expiry !== null) {
                return $expiry;
            }
        }

        return null;
    }

    /**
     * Reads the expiry out of one decoded payload, across the field spellings
     * registrar APIs use (camelCase, lowercase, snake_case) and both unix
     * second/millisecond timestamps and date strings.
     *
     * @param array<string, mixed> $data
     */
    private function expiryFromPayload(array $data): ?string
    {
        foreach (['expiryDate', 'expirydate', 'expiry_date', 'expires', 'validuntil', 'valid_till'] as $key) {
            $value = $data[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            if (is_numeric($value)) {
                $seconds = (int) $value > 10_000_000_000 ? (int) $value / 1000 : (int) $value;

                return date('Y-m-d', $seconds);
            }

            $timestamp = strtotime((string) $value);

            if ($timestamp !== false) {
                return date('Y-m-d', $timestamp);
            }
        }

        return null;
    }

    public function getNameservers(array $params): array
    {
        $domainEnc = $this->enc($params['domain']);
        
        // 1. Try GET /domains/{domain}/nameservers
        $response = $this->get($params['registrar'], "/domains/{$domainEnc}/nameservers");
        $decoded = $this->decode($response);
        $nameservers = $this->extractUpperlinkNameservers($decoded);

        // 2. Try GET /domains/{domain}
        if (empty($nameservers)) {
            $response = $this->get($params['registrar'], "/domains/{$domainEnc}");
            $decoded = $this->decode($response);
            $nameservers = $this->extractUpperlinkNameservers($decoded);
        }

        // 3. Try POST /domains/{domain}/sync
        if (empty($nameservers)) {
            $response = $this->post($params['registrar'], "/domains/{$domainEnc}/sync", ['domain' => $params['domain']]);
            $decoded = $this->decode($response);
            $nameservers = $this->extractUpperlinkNameservers($decoded);
        }

        // 4. Try POST /domains/info
        if (empty($nameservers)) {
            $response = $this->post($params['registrar'], "/domains/info", ['domain' => $params['domain']]);
            $decoded = $this->decode($response);
            $nameservers = $this->extractUpperlinkNameservers($decoded);
        }

        return ['success' => !empty($nameservers), 'nameservers' => $nameservers];
    }

    private function extractUpperlinkNameservers(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $searchArrays = [$raw];
        if (isset($raw['data']) && is_array($raw['data'])) {
            $searchArrays[] = $raw['data'];
        }
        if (isset($raw['response']) && is_array($raw['response'])) {
            $searchArrays[] = $raw['response'];
        }
        if (isset($raw['result']) && is_array($raw['result'])) {
            $searchArrays[] = $raw['result'];
        }

        foreach ($searchArrays as $data) {
            $nameservers = [];
            if (isset($data['nameservers']) && is_array($data['nameservers'])) {
                foreach ($data['nameservers'] as $ns) {
                    if (is_string($ns) && trim($ns) !== '') {
                        $nameservers[] = trim($ns);
                    }
                }
            } elseif (isset($data['ns']) && is_array($data['ns'])) {
                foreach ($data['ns'] as $ns) {
                    if (is_string($ns) && trim($ns) !== '') {
                        $nameservers[] = trim($ns);
                    }
                }
            } else {
                for ($i = 1; $i <= 6; $i++) {
                    $val = trim((string) ($data["ns{$i}"] ?? ($data["nameserver{$i}"] ?? ($data["NS{$i}"] ?? ''))));
                    if ($val !== '') {
                        $nameservers[] = $val;
                    }
                }

                if (empty($nameservers)) {
                    $isList = true;
                    foreach ($data as $k => $v) {
                        if (!is_int($k) || !is_string($v) || !str_contains((string) $v, '.')) {
                            $isList = false;
                            break;
                        }
                    }
                    if ($isList && !empty($data)) {
                        foreach ($data as $v) {
                            $nameservers[] = trim((string) $v);
                        }
                    }
                }
            }

            if (!empty($nameservers)) {
                return array_values(array_unique($nameservers));
            }
        }

        return [];
    }

    public function saveNameservers(array $params): array
    {
        $rawNs = $params['nameservers'] ?? [];
        if (empty($rawNs)) {
            for ($i = 1; $i <= 6; $i++) {
                if (!empty($params["ns{$i}"])) {
                    $rawNs[] = (string) $params["ns{$i}"];
                }
            }
        }
        $ns = array_values(array_filter(array_map('trim', (array) $rawNs)));

        $queryParams = ['domain' => $params['domain']];
        for ($i = 0; $i < count($ns); $i++) {
            $num = $i + 1;
            $val = $ns[$i];
            $queryParams["ns{$num}"] = $val;
            $queryParams["nameserver{$num}"] = $val;
        }

        $response = $this->post($params['registrar'], "/domains/{$this->enc($params['domain'])}/nameservers", $queryParams);

        $decoded = $this->decode($response);
        if (!$decoded['success']) {
            $check = $this->getNameservers($params);
            if ($check['success'] && !empty($check['nameservers'])) {
                return ['success' => true, 'message' => 'Nameservers updated.', 'nameservers' => $check['nameservers']];
            }
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => 'Nameservers updated.', 'nameservers' => $ns];
    }

    public function registerChildNs(array $params): array
    {
        $domainEnc = $this->enc($params['domain']);
        $response = $this->post($params['registrar'], "/domains/{$domainEnc}/childns", [
            'domain' => $params['domain'],
            'hostname' => $params['hostname'],
            'ip' => $params['ip'],
        ]);

        return $this->toResult($response, 'Private nameserver registered.');
    }

    public function deleteChildNs(array $params): array
    {
        $domainEnc = $this->enc($params['domain']);
        $response = $this->post($params['registrar'], "/domains/{$domainEnc}/childns/delete", [
            'domain' => $params['domain'],
            'hostname' => $params['hostname'],
        ]);

        return $this->toResult($response, 'Private nameserver deleted.');
    }

    public function getContactInfo(array $params): array
    {
        $response = $this->get($params['registrar'], "/domains/{$this->enc($params['domain'])}/contact");
        $decoded = $this->decode($response);

        return ['success' => $decoded['success'], 'contacts' => $decoded['data'] ?? []];
    }

    public function saveContactInfo(array $params): array
    {
        $response = $this->post($params['registrar'], "/domains/{$this->enc($params['domain'])}/contact", [
            'domain' => $params['domain'],
            'contactdetails' => $params['contacts'] ?? [],
        ]);

        return $this->toResult($response, 'Contact info updated.');
    }

    public function getRegistrarLock(array $params): array
    {
        $response = $this->get($params['registrar'], "/domains/{$this->enc($params['domain'])}/lock");
        $decoded = $this->decode($response);

        return ['success' => $decoded['success'], 'locked' => (bool) ($decoded['data']['lockstatus'] ?? false)];
    }

    public function setRegistrarLock(array $params): array
    {
        $lock = (bool) ($params['lock'] ?? true);
        $lockVal = $lock ? '1' : '0';
        $lockStr = $lock ? 'true' : 'false';

        $response = $this->post($params['registrar'], "/domains/{$this->enc($params['domain'])}/lock", [
            'domain' => $params['domain'],
            'lockstatus' => $lockVal,
            'lockStatus' => $lockVal,
            'status' => $lockVal,
            'isDomainLocked' => $lockStr,
            'isdomainlocked' => $lockStr,
        ]);

        $decoded = $this->decode($response);
        if (!$decoded['success']) {
            $check = $this->getRegistrarLock($params);
            if ($check['success'] && $check['locked'] === $lock) {
                return ['success' => true, 'message' => $lock ? 'Domain locked.' : 'Domain unlocked.'];
            }
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => $lock ? 'Domain locked.' : 'Domain unlocked.'];
    }

    public function getEppCode(array $params): array
    {
        $response = $this->get($params['registrar'], "/domains/{$this->enc($params['domain'])}/eppcode");
        $decoded = $this->decode($response);

        $code = $this->extractEppCode($response['body'] ?? '', $decoded);

        if ($code !== null && $code !== '') {
            return ['success' => true, 'eppCode' => $code, 'message' => 'EPP code retrieved.'];
        }

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => false, 'message' => 'Could not extract EPP code from Upperlink response.'];
    }

    /**
     * Deep extraction helper for EPP / Auth code across Upperlink response shapes.
     *
     * @param mixed $responseBody
     * @param array<string, mixed> $decoded
     */
    private function extractEppCode(mixed $responseBody, array $decoded): ?string
    {
        if (!is_array($responseBody)) {
            $raw = trim((string) $responseBody, "\"\r\n ");
            if ($raw !== '' && !str_starts_with($raw, '{') && !str_starts_with($raw, '<')) {
                return $raw;
            }
        }

        $data = $decoded['data'] ?? [];

        if (is_string($data) || is_numeric($data)) {
            $str = trim((string) $data);
            if ($str !== '') {
                return $str;
            }
        }

        if (is_array($data)) {
            $keys = [
                'eppcode', 'eppCode', 'epp', 'EPPCode',
                'authCode', 'authcode', 'AuthCode',
                'DomainSecretKey', 'domainSecretKey', 'secretKey', 'code'
            ];
            foreach ($keys as $k) {
                if (!empty($data[$k]) && is_scalar($data[$k])) {
                    return trim((string) $data[$k]);
                }
            }
        }

        return null;
    }

    public function enableIdProtection(array $params): array
    {
        return $this->toggleIdProtection($params, true);
    }

    public function disableIdProtection(array $params): array
    {
        return $this->toggleIdProtection($params, false);
    }

    private function toggleIdProtection(array $params, bool $enabled): array
    {
        $statusVal = $enabled ? 1 : 0;
        $statusStr = $enabled ? 'true' : 'false';

        $response = $this->post($params['registrar'], "/domains/{$this->enc($params['domain'])}/protectid", [
            'domain' => $params['domain'],
            'status' => $statusVal,
            'idprotection' => $statusVal,
            'idProtection' => $statusVal,
            'iswhoisprotected' => $statusStr,
        ]);

        return $this->toResult($response, $enabled ? 'ID protection enabled.' : 'ID protection disabled.');
    }

    public function checkAvailability(array $params): array
    {
        $domain = $params['domain'];
        $parts = explode('.', $domain, 2);
        $sld = $parts[0] ?? $domain;
        $tld = isset($parts[1]) ? '.' . $parts[1] : '';

        $response = $this->post($params['registrar'], '/domains/lookup', [
            'searchTerm' => $domain,
            'sld' => $sld,
            'tld' => $tld,
            'domain' => $domain,
        ]);

        $decoded = $this->decode($response);

        // Parse Upperlink response variations (available, is_available, status == 'available')
        $data = $decoded['data'];
        $isAvailable = false;

        if (isset($data['available'])) {
            $isAvailable = (bool) $data['available'];
        } elseif (isset($data['is_available'])) {
            $isAvailable = (bool) $data['is_available'];
        } elseif (isset($data['status'])) {
            $isAvailable = strtolower((string) $data['status']) === 'available';
        } elseif (isset($decoded['available'])) {
            $isAvailable = (bool) $decoded['available'];
        } elseif (isset($decoded['status']) && strtolower((string) $decoded['status']) === 'available') {
            $isAvailable = true;
        }

        // Socket WHOIS check fallback if registrar API lookup fails or returns unexpected format
        if (!$decoded['success'] && function_exists('fsockopen')) {
            $whoisCheck = $this->socketWhoisCheck($domain);
            if ($whoisCheck !== null) {
                return $whoisCheck;
            }
        }

        return [
            'success' => $decoded['success'],
            'available' => $isAvailable,
            'expiryDate' => $data['expiryDate'] ?? ($decoded['expiryDate'] ?? null),
            'status' => $decoded['message'] !== '' ? $decoded['message'] : ($decoded['success'] ? 'checked' : 'error'),
        ];
    }

    private function socketWhoisCheck(string $domain): ?array
    {
        $domainLower = strtolower($domain);

        // Check if domain is a .ng extension (.ng, .com.ng, .org.ng, .net.ng, .gov.ng, .edu.ng, .name.ng, .mobi.ng, .sch.ng, .i.ng)
        if (preg_match('/\.ng$/i', $domainLower)) {
            $url = 'https://whois.nic.net.ng/domain/' . urlencode($domainLower);
            $response = $this->http->request('GET', $url, []);
            
            // WHMCS dist.whois.json rule for .ng: HTTP 404 or "404" in body means available
            $isAvailable = $response['status'] === 404 || str_contains($response['body'], '404') || str_contains(strtolower($response['body']), 'not found');
            
            return [
                'success' => true,
                'available' => $isAvailable,
                'expiryDate' => null,
                'status' => $isAvailable ? 'Available' : 'Registered',
            ];
        }

        $parts = explode('.', $domainLower);
        $tld = '.' . end($parts);

        $whoisServers = [
            '.com' => 'whois.verisign-grs.com',
            '.net' => 'whois.verisign-grs.com',
            '.org' => 'whois.pir.org',
            '.info' => 'whois.afilias.net',
            '.biz' => 'whois.biz',
            '.co' => 'whois.nic.co',
            '.io' => 'whois.nic.io',
            '.me' => 'whois.nic.me',
            '.us' => 'whois.nic.us',
            '.uk' => 'whois.nic.uk',
            '.co.uk' => 'whois.nic.uk',
        ];

        $server = $whoisServers[$tld] ?? null;
        if ($server === null) {
            return null;
        }

        $fp = @fsockopen($server, 43, $errno, $errstr, 5);
        if (!$fp) {
            return null;
        }

        fputs($fp, $domain . "\r\n");
        $out = '';
        while (!feof($fp)) {
            $out .= fgets($fp, 128);
        }
        fclose($fp);

        $outLower = strtolower($out);
        $notFoundStrings = [
            'no match',
            'not found',
            'no entries found',
            'domain not found',
            'no data found',
            'nothing found',
        ];

        $available = false;
        foreach ($notFoundStrings as $pattern) {
            if (str_contains($outLower, $pattern)) {
                $available = true;
                break;
            }
        }

        return [
            'success' => true,
            'available' => $available,
            'expiryDate' => null,
            'status' => $available ? 'Available' : 'Registered',
        ];
    }

    public function sync(array $params): array
    {
        $domainEnc = $this->enc($params['domain']);
        $response = $this->post($params['registrar'], "/domains/{$domainEnc}/sync", [
            'domain' => $params['domain'],
        ]);

        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            $response = $this->get($params['registrar'], "/domains/{$domainEnc}");
            $decoded = $this->decode($response);
        }

        $data = $decoded['data'] ?? [];
        $statusRaw = (string) ($data['status'] ?? ($data['domainstatus'] ?? ($data['status_name'] ?? '')));
        $mappedStatus = $this->mapStatus($statusRaw);

        $expiryDate = null;
        if (!empty($data['expiryDate'])) {
            $expiryDate = date('Y-m-d', strtotime((string) $data['expiryDate']));
        } elseif (!empty($data['expirydate'])) {
            $expiryDate = date('Y-m-d', strtotime((string) $data['expirydate']));
        } elseif (!empty($data['expiry_date'])) {
            $expiryDate = date('Y-m-d', strtotime((string) $data['expiry_date']));
        }

        $nameservers = [];
        if (isset($data['nameservers']) && is_array($data['nameservers'])) {
            $nameservers = array_values(array_filter(array_map('trim', $data['nameservers'])));
        } else {
            for ($i = 1; $i <= 6; $i++) {
                $val = trim((string) ($data["ns{$i}"] ?? ($data["nameserver{$i}"] ?? '')));
                if ($val !== '') {
                    $nameservers[] = $val;
                }
            }
        }

        if (empty($nameservers)) {
            $nsCheck = $this->getNameservers($params);
            if ($nsCheck['success'] && !empty($nsCheck['nameservers'])) {
                $nameservers = $nsCheck['nameservers'];
            }
        }

        $result = [
            'success' => $decoded['success'] || !empty($nameservers),
            'expiryDate' => $expiryDate,
            'nameservers' => $nameservers,
        ];

        if ($mappedStatus !== null) {
            $result['status'] = $mappedStatus;
        }

        return $result;
    }

    /**
     * Upperlink's response shape is unverified (see class docblock) — there
     * is no confirmed list of status strings it actually returns, unlike
     * ConnectReseller's documented Active/Inactive/Suspended/Pending Delete
     * Restorable/Deleted. This previously called an undefined method
     * (mapStatus() was referenced in sync() but never implemented), which
     * threw a fatal Error the moment any Upperlink domain had a non-empty
     * status — caught by CronScheduler's per-job Throwable handler, so it
     * didn't crash other jobs, but it did abort DomainSyncJob entirely as
     * soon as it reached that domain, silently skipping every other domain
     * (any registrar) still queued behind it in that day's sync run.
     *
     * Recognises only the handful of words common across registrar APIs,
     * case-insensitively; anything else — including empty/missing — returns
     * null rather than guessing, so sync() above omits 'status' and the
     * caller leaves the domain's existing local status untouched instead of
     * overwriting it with an unconfident mapping.
     */
    private function mapStatus(string $registryStatus): ?string
    {
        return match (strtolower(trim($registryStatus))) {
            'active', 'ok', 'success' => 'active',
            'inactive', 'pending' => 'pending',
            'suspended' => 'cancelled',
            'cancelled', 'canceled', 'deleted' => 'cancelled',
            'expired' => 'expired',
            'transferredaway', 'transferred_away', 'transferred away' => 'transferred_away',
            default => null,
        };
    }

    /** @param array<string, mixed> $registrar */
    private function get(array $registrar, string $path): array
    {
        return $this->http->request('GET', self::BASE_URL . $path, $this->authHeaders($registrar));
    }

    /**
     * @param array<string, mixed> $registrar
     * @param array<string, mixed> $params
     */
    private function post(array $registrar, string $path, array $params): array
    {
        $headers = $this->authHeaders($registrar);
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';

        return $this->http->request('POST', self::BASE_URL . $path, $headers, http_build_query($params));
    }

    /** @param array<string, mixed> $registrar */
    private function authHeaders(array $registrar): array
    {
        $email = (string) ($registrar['email'] ?? '');
        $apiKey = (string) ($registrar['api_key'] ?? '');
        $hourKey = gmdate('y-m-d H');

        return [
            'username' => $email,
            'token' => base64_encode(hash_hmac('sha256', $apiKey, "{$email}:{$hourKey}")),
        ];
    }

    /**
     * The one registrant contact, in the WHMCS "Domains Reseller" addon's
     * documented field set: firstname/lastname/fullname/companyname/email/
     * address1/address2/city/state/postcode/country/phonenumber. DomainService
     * expands what it passes here so every key exists, but empty profile
     * fields still arrive as '' — the addon's server-side validators name any
     * field they reject, which now surfaces verbatim on the domain page
     * instead of the blanket "no assigned registrant".
     *
     * `state` falls back to the city: the addon's validators commonly require
     * a non-empty state, and Nigerian registrants often only record a city
     * (e.g. Aba) — leaving state empty would fail a required-text check.
     *
     * @param array<string, mixed> $contact
     * @return array<string, string>
     */
    private function registrantPayload(array $contact): array
    {
        $fullName = trim((string) ($contact['name'] ?? ''));
        $first = trim((string) ($contact['first_name'] ?? ''));
        $last = trim((string) ($contact['last_name'] ?? ''));

        if ($fullName === '') {
            $fullName = trim($first . ' ' . $last);
        }

        if ($fullName !== '' && ($first === '' || $last === '')) {
            $parts = preg_split('/\s+/', $fullName, 2) ?: [];
            $first = $parts[0] ?? '';
            $last = $parts[1] ?? $last;
        }

        $city = trim((string) ($contact['city'] ?? ''));

        return [
            'firstname' => $first,
            'lastname' => $last,
            'fullname' => $fullName,
            'companyname' => trim((string) ($contact['company_name'] ?? '')),
            'email' => trim((string) ($contact['email'] ?? '')),
            'address1' => trim((string) ($contact['address1'] ?? '')),
            'address2' => trim((string) ($contact['address2'] ?? '')),
            'city' => $city,
            'state' => trim((string) ($contact['state'] ?? '')) !== '' ? trim((string) $contact['state']) : $city,
            'postcode' => trim((string) ($contact['postcode'] ?? '')),
            'country' => strtoupper(trim((string) ($contact['country'] ?? ''))),
            'phonenumber' => trim((string) ($contact['phone'] ?? '')),
        ];
    }

    /**
     * contacts payload in the addon's role-keyed shape. The registrant's own
     * details fill all four roles — the addon can default admin/tech/billing
     * from the reseller's WHMCS client, but explicit is deterministic and
     * matches what the other registrar modules here do.
     *
     * @param array<string, mixed> $contact
     * @return array<string, array<string, string>>
     */
    private function roleContacts(array $contact): array
    {
        $registrant = $this->registrantPayload($contact);

        return [
            'registrant' => $registrant,
            'admin' => $registrant,
            'tech' => $registrant,
            'billing' => $registrant,
        ];
    }

    /** @param array<int, string> $nameservers */
    private function nameserverPayload(array $nameservers): array
    {
        $keys = ['ns1', 'ns2', 'ns3', 'ns4', 'ns5'];
        $payload = [];

        foreach ($keys as $i => $key) {
            if (isset($nameservers[$i])) {
                $payload[$key] = $nameservers[$i];
            }
        }

        return $payload;
    }

    private function enc(string $domain): string
    {
        return rawurlencode($domain);
    }

    /** @param array{status: int, body: string} $response */
    private function toResult(array $response, string $successMessage): array
    {
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => $successMessage];
    }

    /**
     * Normalizes a response, tolerating every body shape a real WHMCS
     * "Domains Reseller" install produces. The addon's documented contract
     * is JSON — `{"result":"success|error","msg|message":...}` — but the
     * LIVE renewal failure this module shipped with proved the JSON does
     * not always arrive clean: WHMCS hosts routinely emit PHP
     * notices/warnings, debug footers or a UTF-8 BOM around the addon's
     * output, and a byte of pollution before the `{` makes json_decode
     * fail on the WHOLE body. That turned every successful renewal into
     * "Unexpected response (HTTP 200)" — the domain WAS renewed at
     * Upperlink while this app recorded an error and never moved the
     * local expiry date. So:
     *
     *  1. decode the body as-is;
     *  2. on failure, salvage the widest {...} span out of the polluted
     *     body (BOM, notices, HTML wrappers, JSONP callbacks);
     *  3. only a body with no JSON object in it at all is an error — and
     *     its message now quotes a snippet of what actually came back,
     *     because "Unexpected response (HTTP 200)" told an admin nothing
     *     they could act on.
     *
     * Success/failure semantics are unchanged: HTTP 200 plus no explicit
     * error/failure indicator in the decoded object.
     *
     * @param array{status: int, body: string} $response
     * @return array{success: bool, message: string, data: array<string, mixed>}
     */
    private function decode(array $response): array
    {
        if ($response['status'] === 0) {
            return ['success' => false, 'message' => 'Could not reach the Upperlink API.', 'data' => []];
        }

        $decoded = $this->tryDecodeJson($response['body']);

        if ($decoded === null) {
            return ['success' => false, 'message' => $this->unreadableResponseMessage($response), 'data' => []];
        }

        // A bare JSON string (the addon's observed `"success"`) carries no
        // fields to inspect: success is the HTTP status, the string IS the
        // message — unless it names a failure.
        if (!is_array($decoded)) {
            $message = is_string($decoded) ? trim($decoded) : '';
            // The scalar itself may name the failure ("error: …", "failed",
            // "fail") — a bare success scalar is "success"/"ok", so anything
            // starting with an error word is one.
            $lower = strtolower($message);
            $explicitError = $lower === 'error' || str_starts_with($lower, 'error')
                || str_starts_with($lower, 'fail') || str_starts_with($lower, 'failed');
            $success = $response['status'] === 200 && !$explicitError;
            $fallback = $success ? 'OK' : "Upperlink API error (HTTP {$response['status']}).";

            return ['success' => $success, 'message' => $message !== '' ? $message : $fallback, 'data' => []];
        }

        $status = strtolower((string) ($decoded['status'] ?? ($decoded['result'] ?? '')));
        // Some REST APIs signal failure via an explicit boolean `success`
        // field alongside a plain HTTP 200, rather than (or in addition to)
        // an `error`/`status: error` convention — checked separately since
        // otherwise a real `{"success": false, ...}` response would be
        // silently misread as a success (found via a hardening test, not
        // documented behavior — no live example response exists to confirm
        // Upperlink actually uses this shape).
        $explicitError = isset($decoded['error'])
            || $status === 'error' || $status === 'fail' || $status === 'failed'
            || ($decoded['success'] ?? true) === false;
        $success = $response['status'] === 200 && !$explicitError;

        $fallbackMessage = $success ? 'OK' : "Upperlink API error (HTTP {$response['status']}).";
        // The addon's documented message key is `msg` (WHMCS convention);
        // some installs answer with `message` instead.
        $message = (string) ($decoded['message'] ?? ($decoded['msg'] ?? ($decoded['error'] ?? $fallbackMessage)));

        return [
            'success' => $success,
            'message' => $message,
            'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded,
        ];
    }

    /**
     * Full-body decode first; on failure, the widest {...} span (a polluting
     * prefix — BOM, PHP notice, HTML doctype — or suffix — debug footer,
     * JSONP callback — around the addon's JSON).
     *
     * @return array<string, mixed>|null null when the body holds no JSON object at all
     */
    private function tryDecodeJson(string $body): mixed
    {
        $decoded = json_decode(ltrim($body, "\xEF\xBB\xBF \t\r\n"), true);

        if (is_array($decoded)) {
            return $decoded;
        }

        // LIVE FINDING (registration flow): the addon does not always answer
        // with an object — several actions answer with a bare JSON string,
        // literally `"success"`. json_decode of that is the STRING 'success',
        // which is valid JSON and a perfectly good answer; treating the body
        // as unreadable recorded every such successful registration as an
        // error. Scalars are returned for the caller to interpret.
        if ($decoded !== null || ltrim($body, "\xEF\xBB\xBF \t\r\n") === 'null') {
            return $decoded;
        }

        $start = strpos($body, '{');
        $end = strrpos($body, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($body, $start, $end - $start + 1), true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * The old failure message here was "Unexpected response (HTTP 200)." —
     * true, and useless: no way to tell a success the parser choked on from
     * a login page or a crash. Now the message quotes what actually came
     * back (tags stripped, whitespace collapsed, capped) so the admin can
     * see and report the real body.
     *
     * @param array{status: int, body: string} $response
     */
    private function unreadableResponseMessage(array $response): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($response['body'])));
        $snippet = $text !== '' ? mb_substr($text, 0, 160) : 'an empty body';

        return "The registrar returned an unreadable response (HTTP {$response['status']}): {$snippet}";
    }
}
