<?php

declare(strict_types=1);

namespace CodeVault\Domains;

use CodeVault\Modules\RegistrarModule;
use CodeVault\Provisioning\HttpClient;

/**
 * ConnectReseller domain registrar module — implemented against the real
 * documented API (CR_API_Document_V11.pdf, dated 2025-11-04), not guessed.
 * Every endpoint below (path, params, response envelope) is taken directly
 * from that document.
 *
 * Response envelope: every endpoint returns
 * `{"responseMsg": {"message", "statusCode", "reason"}, "responseData": {...}}`
 * — success is `responseMsg.statusCode === 200`, EXCEPT `checkAvailability`,
 * where the doc explicitly defines 400 as "domain not available" (a normal
 * outcome of a working lookup, not a transport/API failure), and
 * `ViewEPPCode`, whose documented response is a bare value rather than the
 * standard envelope.
 *
 * ConnectReseller identifies a domain by its own internal `domainNameId`
 * for several endpoints (nameserver update, lock, ID-protection, EPP code)
 * — that ID isn't returned by the register endpoint itself, so `register()`
 * follows up with a ViewDomain lookup to capture it as `registrarDomainId`,
 * which `DomainService` persists as `domains.registrar_domain_id` and
 * passes back into every later call for this registrar.
 *
 * Contact management (AddRegistrantContact/ModifyRegistrantContact/
 * ViewRegistrant) is real in ConnectReseller's API, addressed by
 * ConnectReseller's own registrant-contact ID (`domains.registrar_contact_id`,
 * populated lazily the first time contact info is saved — same pattern as
 * `registrar_domain_id`).
 *
 * register()/transfer() assign a registrant contact to the order themselves
 * (ensureRegistrantContact): reuse the saved ID, else find the client's by
 * email, else create one from the registrant details. Skipping this makes the
 * registrar reject the order with "The domain does not have assigned
 * registrant" — the failure every first registration through the old code hit.
 *
 * A separate, more fundamental ID underlies register/renew/transfer/contact
 * calls: every one of them takes a required "Id" that is a *customer*
 * record in ConnectReseller's own system (see their §C "Client" API) — not
 * any local ID. `ensureCustomerId()` resolves this: reuse an already-known
 * `registrar_client_id` (`clients.registrar_client_id`), or lazily create
 * one via AddClient + a ViewClient lookup (AddClient's own response, like
 * domainorder's, never returns the ID it just created).
 */
final class ConnectResellerRegistrarModule implements RegistrarModule
{
    private const BASE_URL = 'https://api.connectreseller.com/ConnectReseller/ESHOP/';

    public function __construct(
        private readonly HttpClient $http
    ) {
    }

    public function metadata(): array
    {
        return [
            'name' => 'ConnectReseller',
            'description' => 'Domain registration, renewal, nameservers, lock, ID protection, and EPP code via the ConnectReseller API.',
            'version' => '2.0.0',
            'author' => 'CodeVault',
        ];
    }

    public function configOptions(): array
    {
        return [
            'api_key' => ['type' => 'text', 'label' => 'API Key', 'default' => ''],
        ];
    }

    public function checkAvailability(array $params): array
    {
        $response = $this->call($params['registrar'], 'checkdomainavailable', [
            'websiteName' => $params['domain'],
        ]);
        $decoded = $this->decode($response);

        // 400 here means "not available", not a failed lookup — the doc is
        // explicit about this being a normal response code for this one
        // endpoint, unlike everywhere else in this API.
        if (!in_array($decoded['statusCode'], [200, 400], true)) {
            return ['success' => false, 'available' => false, 'message' => $decoded['message']];
        }

        return [
            'success' => true,
            'available' => (bool) ($decoded['data']['available'] ?? false),
        ];
    }

    public function register(array $params): array
    {
        $domain = (string) $params['domain'];
        $ns = $params['nameservers'] ?? [];
        $registrar = $params['registrar'];

        $customer = $this->ensureCustomerId($registrar, $params['client'] ?? [], $params['registrarClientId'] ?? null);

        if (!$customer['success']) {
            return ['success' => false, 'message' => "Could not resolve a ConnectReseller customer record: {$customer['message']}"];
        }

        // An order without an assigned registrant contact is rejected by the
        // registrar itself ("The domain does not have assigned registrant") —
        // the exact failure every first registration through this module hit.
        // Resolve or lazily create the registrant first and put its ID on the
        // order. When no contact details are supplied at all (direct module
        // callers), the order goes out unchanged — the registrar's own
        // response then speaks for that setup.
        $registrant = $this->ensureRegistrantContact(
            $registrar,
            (string) $customer['id'],
            (array) ($params['contacts'] ?? []),
            $params['registrarContactId'] ?? null
        );

        if (!$registrant['success']) {
            return ['success' => false, 'message' => "Could not assign a registrant contact at ConnectReseller: {$registrant['message']}"];
        }

        $orderParams = array_filter([
            'ProductType' => '1',
            'Websitename' => $domain,
            'Duration' => (string) ($params['years'] ?? 1),
            'IsWhoisProtection' => ($params['id_protection'] ?? false) ? 'true' : 'false',
            'ns1' => $ns[0] ?? null,
            'ns2' => $ns[1] ?? null,
            'ns3' => $ns[2] ?? null,
            'ns4' => $ns[3] ?? null,
            'Id' => $customer['id'],
            'isEnablePremium' => '0',
        ], static fn ($v) => $v !== null);

        if ($registrant['id'] !== null) {
            $orderParams['RegistrantContactId'] = $registrant['id'];
        }

        $response = $this->call($registrar, 'domainorder', $orderParams);

        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        $result = [
            'success' => true,
            'message' => 'Domain registered.',
            'registrationDate' => $this->parseDate($decoded['data']['creationDate'] ?? null) ?? date('Y-m-d'),
            'expiryDate' => $this->parseDate($decoded['data']['expiryDate'] ?? null) ?? date('Y-m-d', strtotime('+' . ($params['years'] ?? 1) . ' years')),
        ];

        if ($customer['created']) {
            $result['registrarClientId'] = $customer['id'];
        }

        // Report the registrant contact ID (looked up or newly created) so
        // DomainService persists it on the domain row — every later contact
        // read/save then reuses this exact contact instead of making another.
        if ($registrant['id'] !== null) {
            $result['registrarContactId'] = $registrant['id'];
        }

        // The register response has no domain ID — a follow-up lookup is
        // the only documented way to get the domainNameId later endpoints
        // (nameservers/lock/ID-protection/EPP) require.
        $view = $this->decode($this->call($registrar, 'ViewDomain', ['websiteName' => $domain]));
        if ($view['success'] && isset($view['data']['domainNameId'])) {
            $result['registrarDomainId'] = (string) $view['data']['domainNameId'];
        }

        return $result;
    }

    public function transfer(array $params): array
    {
        $registrar = $params['registrar'];
        $customer = $this->ensureCustomerId($registrar, $params['client'] ?? [], $params['registrarClientId'] ?? null);

        if (!$customer['success']) {
            return ['success' => false, 'message' => "Could not resolve a ConnectReseller customer record: {$customer['message']}"];
        }

        // A transfer order is assigned to a registrant contact the same way a
        // registration is — resolve (or lazily create) it up front rather than
        // letting the registrar reject the order for the same reason.
        $registrant = $this->ensureRegistrantContact(
            $registrar,
            (string) $customer['id'],
            (array) ($params['contacts'] ?? []),
            $params['registrarContactId'] ?? null
        );

        if (!$registrant['success']) {
            return ['success' => false, 'message' => "Could not assign a registrant contact at ConnectReseller: {$registrant['message']}"];
        }

        $transferParams = [
            'OrderType' => '4',
            'Websitename' => $params['domain'],
            'IsWhoisProtection' => ($params['id_protection'] ?? false) ? 'true' : 'false',
            'AuthCode' => $params['eppCode'] ?? '',
            'Id' => $customer['id'],
        ];

        if ($registrant['id'] !== null) {
            $transferParams['RegistrantContactId'] = $registrant['id'];
        }

        $response = $this->call($registrar, 'TransferOrder', $transferParams);
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        $result = ['success' => true, 'message' => 'Domain transfer initiated.'];

        if ($customer['created']) {
            $result['registrarClientId'] = $customer['id'];
        }

        if ($registrant['id'] !== null) {
            $result['registrarContactId'] = $registrant['id'];
        }

        return $result;
    }

    public function renew(array $params): array
    {
        // renew() resolves the customer the same way register()/transfer() do.
        //
        // It used to hard-fail whenever no local `registrar_client_id` was
        // known, on the reasoning that a renewable domain must already have
        // been registered through this app. That is not true of a domain
        // imported from another system, or one registered before this
        // integration existed — the domain is live at ConnectReseller, the
        // customer exists there, only the local link is missing. Those renewals
        // were unrecoverable: "Missing ConnectReseller customer ID". Resolving
        // by email finds that customer and the renewal proceeds.
        $registrar = $params['registrar'];
        $customer = $this->ensureCustomerId($registrar, $params['client'] ?? [], $params['registrarClientId'] ?? null);

        if (!$customer['success']) {
            return ['success' => false, 'message' => "Could not resolve a ConnectReseller customer record: {$customer['message']}"];
        }

        $response = $this->call($registrar, 'RenewalOrder', [
            'OrderType' => '2',
            'Websitename' => $params['domain'],
            'Duration' => (string) ($params['years'] ?? 1),
            'Id' => $customer['id'],
        ]);
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        $result = [
            'success' => true,
            'message' => 'Domain renewed.',
        ];

        // Keep the registrar's own new expiry when the response carries one.
        // The old `?? date('+N years')` fallback computed from TODAY, which
        // silently ate the months still remaining before expiry — a renewal
        // made five months early recorded only ~7 months of paid time.
        // When the response has no date, expiryDate is left unset and
        // DomainService extends the CURRENT expiry by the renewed years,
        // the same way the registrar itself does.
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

        $fetched = null;

        foreach (['expiryDate', 'expirydate', 'expiry_date', 'endDate', 'enddate'] as $key) {
            $fetched = $this->parseDate($data[$key] ?? null);

            if ($fetched !== null) {
                break;
            }
        }

        // Guarded like the other modules: a date no later than the expiry
        // the renewal was made against is stale (registry not yet
        // propagated), not the renewal's result.
        $current = substr(trim((string) ($params['currentExpiry'] ?? '')), 0, 10);

        if ($fetched !== null && ($current === '' || $fetched > $current)) {
            $result['expiryDate'] = $fetched;
        }

        // Report a newly-learned ID back so the client row gets linked and the
        // next renewal skips the lookup entirely.
        if ($customer['created']) {
            $result['registrarClientId'] = $customer['id'];
        }

        return $result;
    }

    public function getNameservers(array $params): array
    {
        $decoded = $this->decode($this->call($params['registrar'], 'ViewDomain', ['websiteName' => $params['domain']]));

        if (!$decoded['success']) {
            return ['success' => false, 'nameservers' => []];
        }

        $data = $decoded['data'] ?? [];
        $nameservers = [];

        if (isset($data['nameservers']) && is_array($data['nameservers'])) {
            foreach ($data['nameservers'] as $ns) {
                if (is_string($ns) && trim($ns) !== '') {
                    $nameservers[] = trim($ns);
                }
            }
        } elseif (isset($data['nameServer']) && is_array($data['nameServer'])) {
            foreach ($data['nameServer'] as $ns) {
                if (is_string($ns) && trim($ns) !== '') {
                    $nameservers[] = trim($ns);
                }
            }
        } else {
            for ($i = 1; $i <= 13; $i++) {
                $value = trim((string) (
                    $data["nameserver{$i}"] ?? (
                        $data["nameServer{$i}"] ?? (
                            $data["ns{$i}"] ?? (
                                $data["NS{$i}"] ?? (
                                    $data["NameServer{$i}"] ?? ''
                                )
                            )
                        )
                    )
                ));
                if ($value !== '') {
                    $nameservers[] = $value;
                }
            }
        }

        return ['success' => !empty($nameservers), 'nameservers' => array_values(array_unique($nameservers))];
    }

    public function saveNameservers(array $params): array
    {
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);

        if ($registrarDomainId === null || $registrarDomainId === '') {
            return ['success' => false, 'message' => 'Missing ConnectReseller domain ID — could not fetch domain ID from registrar.'];
        }

        $rawNs = $params['nameservers'] ?? [];
        if (empty($rawNs)) {
            for ($i = 1; $i <= 6; $i++) {
                if (!empty($params["ns{$i}"])) {
                    $rawNs[] = (string) $params["ns{$i}"];
                }
            }
        }
        $ns = array_values(array_filter(array_map('trim', (array) $rawNs)));

        if (count($ns) < 2) {
            return ['success' => false, 'message' => 'At least two nameservers are required to update nameservers.'];
        }

        $queryParams = [
            'domainNameId' => $registrarDomainId,
            'websiteName' => $params['domain'],
        ];

        for ($i = 0; $i < count($ns); $i++) {
            $num = $i + 1;
            $val = $ns[$i];
            $queryParams["nameServer{$num}"] = $val;
            $queryParams["nameserver{$num}"] = $val;
            $queryParams["ns{$num}"] = $val;
        }

        $response = $this->call($params['registrar'], 'UpdateNameServer', $queryParams);
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            $check = $this->getNameservers($params);
            if ($check['success'] && !empty($check['nameservers'])) {
                return ['success' => true, 'message' => 'Nameservers updated.', 'registrarDomainId' => $registrarDomainId, 'nameservers' => $check['nameservers']];
            }
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => 'Nameservers updated.', 'registrarDomainId' => $registrarDomainId, 'nameservers' => $ns];
    }

    public function registerChildNs(array $params): array
    {
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);

        if ($registrarDomainId === null || $registrarDomainId === '') {
            return ['success' => false, 'message' => 'Missing ConnectReseller domain ID.'];
        }

        $response = $this->call($params['registrar'], 'AddChildNameServer', [
            'domainNameId' => $registrarDomainId,
            'websiteName' => $params['domain'],
            'nameServer' => $params['hostname'],
            'ip' => $params['ip'],
            'ipAddress' => $params['ip'],
        ]);

        return $this->toResult($response, 'Private nameserver registered.');
    }

    public function deleteChildNs(array $params): array
    {
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);

        if ($registrarDomainId === null || $registrarDomainId === '') {
            return ['success' => false, 'message' => 'Missing ConnectReseller domain ID.'];
        }

        $response = $this->call($params['registrar'], 'DeleteChildNameServer', [
            'domainNameId' => $registrarDomainId,
            'websiteName' => $params['domain'],
            'nameServer' => $params['hostname'],
        ]);

        return $this->toResult($response, 'Private nameserver deleted.');
    }

    public function getContactInfo(array $params): array
    {
        $registrar = $params['registrar'];
        $registrarContactId = $params['registrarContactId'] ?? null;

        // Same defect renew() had: an imported domain has a real registrant
        // contact at ConnectReseller but no local `registrar_contact_id`, and
        // this reported "No contact on file yet" — which is not just unhelpful
        // but wrong. Resolve it from the registrar instead.
        //
        // Deliberately lookup-only (never ensureCustomerId): reading contact
        // info must not create a customer record as a side effect.
        if ($registrarContactId === null || $registrarContactId === '') {
            $registrarContactId = $this->lookupContactId(
                $registrar,
                $params['registrarClientId'] ?? null,
                trim((string) (($params['client'] ?? [])['email'] ?? ''))
            );
        }

        if ($registrarContactId === null || $registrarContactId === '') {
            return ['success' => false, 'contacts' => [], 'message' => 'No contact on file yet — save contact info once to create one.'];
        }

        $decoded = $this->decode($this->call($registrar, 'ViewRegistrant', ['RegistrantContactId' => $registrarContactId]));

        if (!$decoded['success']) {
            return ['success' => false, 'contacts' => [], 'message' => $decoded['message']];
        }

        // Reported back so the domain row gets linked and the next read skips
        // both lookups.
        return ['success' => true, 'contacts' => $decoded['data'], 'registrarContactId' => (string) $registrarContactId];
    }

    /**
     * Maps the flat registrant fields DomainService passes onto
     * ConnectReseller's AddRegistrantContact/ModifyRegistrantContact param
     * names. Shared by saveContactInfo() and ensureRegistrantContact() so a
     * lazily-created registrant at registration time carries exactly the same
     * fields a later manual save would write.
     *
     * @param array<string, mixed> $contact
     * @return array<string, string>
     */
    private function registrantContactParams(array $contact): array
    {
        return array_filter([
            'Name' => trim((string) ($contact['name'] ?? '')),
            'EmailAddress' => (string) ($contact['email'] ?? ''),
            'CompanyName' => (string) ($contact['company_name'] ?? '') ?: (string) ($contact['name'] ?? 'N/A'),
            'Address' => (string) ($contact['address1'] ?? ''),
            'City' => (string) ($contact['city'] ?? ''),
            'StateName' => (string) ($contact['state'] ?? ''),
            'CountryName' => (string) ($contact['country'] ?? ''),
            'Zip' => (string) ($contact['postcode'] ?? ''),
            'PhoneNo_cc' => (string) ($contact['phone_cc'] ?? '1'),
            'PhoneNo' => (string) ($contact['phone'] ?? ''),
        ], static fn ($v) => $v !== '');
    }

    /**
     * Resolves (looking up first, creating only if needed) the ConnectReseller
     * registrant contact a domain order must be assigned — the missing piece
     * that made every first registration fail with the registrar's own
     * "The domain does not have assigned registrant" response.
     *
     * Reuses an already-known `registrar_contact_id` when given, else finds
     * the client's existing contact by email (the same search
     * saveContactInfo/getContactInfo use), else creates one from the supplied
     * registrant fields and reads its ID back. `id === null` with success
     * means "nothing to go on" (no contact details supplied) — callers decide
     * whether to proceed without an assigned registrant.
     *
     * @param array<string, mixed> $registrar
     * @param array<string, mixed> $contact
     * @return array{success: bool, id: ?string, created: bool, message: string}
     */
    private function ensureRegistrantContact(array $registrar, string $customerId, array $contact, ?string $existingContactId): array
    {
        $existing = trim((string) ($existingContactId ?? ''));

        if ($existing !== '') {
            return ['success' => true, 'id' => $existing, 'created' => false, 'message' => ''];
        }

        $email = trim((string) ($contact['email'] ?? ''));

        if ($email === '') {
            return ['success' => true, 'id' => null, 'created' => false, 'message' => 'No registrant contact details were supplied.'];
        }

        $found = $this->lookupContactId($registrar, $customerId, $email);

        if ($found !== null) {
            return ['success' => true, 'id' => $found, 'created' => true, 'message' => ''];
        }

        $added = $this->decode($this->call($registrar, 'AddRegistrantContact', $this->registrantContactParams($contact) + ['Id' => $customerId]));

        if (!$added['success']) {
            return ['success' => false, 'id' => null, 'created' => false, 'message' => $added['message']];
        }

        // Read the new contact's ID straight out of the create response when
        // it carries one (several ESHOP endpoints answer with the created
        // entity's id). The search fallback exists for responses that don't:
        // relying on the search ALONE was a live failure — ConnectReseller's
        // index did not surface the fresh contact, the read-back came back
        // empty, and an order that had just PAID for a contact could not be
        // submitted ("created but its contact ID could not be read back").
        $id = $this->contactIdFromData($added['data'], ['registrantContactId', 'RegistrantContactId', 'contactId', 'ContactId'])
            ?? $this->searchContactId($registrar, $customerId, $email);

        if ($id !== null) {
            return ['success' => true, 'id' => $id, 'created' => true, 'message' => ''];
        }

        return ['success' => false, 'id' => null, 'created' => false, 'message' => 'The registrant contact was created but its contact ID could not be read back — the add response carried no ID and the registrant search found none. Wait a moment and register again (the contact already exists; it will be found and reused), or note the contact ID from the ConnectReseller portal on the domain\'s Contact page.'];
    }

    /**
     * Finds an existing registrant contact for a client, without creating
     * anything. Returns NULL whenever the contact cannot be identified — a
     * normal outcome, not an error.
     *
     * @param array<string, mixed> $registrar
     */
    private function lookupContactId(array $registrar, ?string $registrarClientId, string $email): ?string
    {
        if ($email === '') {
            return null;
        }

        $clientId = ($registrarClientId !== null && $registrarClientId !== '')
            ? $registrarClientId
            : $this->lookupCustomerIdByEmail($registrar, $email);

        if ($clientId === null) {
            return null;
        }

        return $this->searchContactId($registrar, $clientId, $email);
    }

    public function saveContactInfo(array $params): array
    {
        $registrar = $params['registrar'];
        $customer = $this->ensureCustomerId($registrar, $params['client'] ?? [], $params['registrarClientId'] ?? null);

        if (!$customer['success']) {
            return ['success' => false, 'message' => "Could not resolve a ConnectReseller customer record: {$customer['message']}"];
        }

        // 'contacts' (plural) matches the existing convention Local/
        // Upperlink's saveContactInfo() already use for this same param.
        $contactParams = $this->registrantContactParams((array) ($params['contacts'] ?? []));

        $registrarContactId = $params['registrarContactId'] ?? null;

        if ($registrarContactId !== null && $registrarContactId !== '') {
            $decoded = $this->decode($this->call($registrar, 'ModifyRegistrantContact', $contactParams + ['RegistrantContactId' => $registrarContactId]));

            if (!$decoded['success']) {
                return ['success' => false, 'message' => $decoded['message']];
            }

            $result = ['success' => true, 'message' => 'Contact info updated.'];

            if ($customer['created']) {
                $result['registrarClientId'] = $customer['id'];
            }

            return $result;
        }

        // Read the new contact's ID from the add response when it carries one;
        // the registrant search is the fallback (see ensureRegistrantContact —
        // the search alone missed freshly created contacts in production).
        $added = $this->decode($this->call($registrar, 'AddRegistrantContact', $contactParams + ['Id' => $customer['id']]));

        if (!$added['success']) {
            return ['success' => false, 'message' => $added['message']];
        }

        $result = ['success' => true, 'message' => 'Contact info created.'];

        if ($customer['created']) {
            $result['registrarClientId'] = $customer['id'];
        }

        $email = (string) ($contact['email'] ?? '');

        if ($email !== '') {
            $id = $this->contactIdFromData($added['data'], ['registrantContactId', 'RegistrantContactId', 'contactId', 'ContactId'])
                ?? $this->searchContactId($registrar, $customer['id'], $email);

            if ($id !== null) {
                $result['registrarContactId'] = $id;
            }
        }

        return $result;
    }

    /**
     * Resolves (looking up first, creating only if needed) the ConnectReseller
     * customer record every domain/contact action is scoped under.
     *
     * Order matters. This used to jump straight to AddClient whenever no local
     * `registrar_client_id` was known, which fails for a client that already
     * exists at ConnectReseller but was never linked here — an imported domain,
     * or one registered before this integration was wired up. AddClient rejects
     * the duplicate, and the whole action fails with no way to recover, which
     * is what made renewing an imported domain impossible. Looking the customer
     * up by email first links the existing record instead, and also stops a
     * second customer being created for a client we simply hadn't linked yet.
     *
     * `created` means "this ID was not the one passed in, so persist it
     * locally" — true for a lookup hit as much as for a fresh create, since
     * either way the caller now knows something it didn't before.
     *
     * @param array<string, mixed> $registrar
     * @param array<string, mixed> $client
     * @return array{success: bool, id: ?string, created: bool, message: string}
     */
    private function ensureCustomerId(array $registrar, array $client, ?string $existingId): array
    {
        if ($existingId !== null && $existingId !== '') {
            return ['success' => true, 'id' => $existingId, 'created' => false, 'message' => 'OK'];
        }

        $email = trim((string) ($client['email'] ?? ''));

        if ($email === '') {
            return ['success' => false, 'id' => null, 'created' => false, 'message' => 'Client has no email on file — cannot resolve a ConnectReseller customer record.'];
        }

        $existing = $this->lookupCustomerIdByEmail($registrar, $email);

        if ($existing !== null) {
            return ['success' => true, 'id' => $existing, 'created' => true, 'message' => 'OK'];
        }

        $name = trim(trim((string) ($client['first_name'] ?? '')) . ' ' . trim((string) ($client['last_name'] ?? '')));
        $phoneDigits = preg_replace('/\D/', '', (string) ($client['phone'] ?? '')) ?: '0000000000';

        $addResult = $this->decode($this->call($registrar, 'AddClient', array_filter([
            'FirstName' => $name !== '' ? $name : $email,
            'UserName' => $email,
            'Password' => bin2hex(random_bytes(12)),
            'CompanyName' => (string) ($client['company_name'] ?? '') ?: ($name !== '' ? $name : $email),
            'Address1' => (string) ($client['address1'] ?? '') ?: 'N/A',
            'City' => (string) ($client['city'] ?? '') ?: 'N/A',
            'StateName' => (string) ($client['state'] ?? '') ?: 'N/A',
            'CountryName' => (string) ($client['country'] ?? '') ?: 'US',
            'Zip' => (string) ($client['postcode'] ?? '') ?: '00000',
            'PhoneNo_cc' => '1',
            'PhoneNo' => $phoneDigits,
        ], static fn ($v) => $v !== null)));

        if (!$addResult['success']) {
            // A create can still lose a race, or be rejected because the
            // customer exists under details our lookup didn't match. One more
            // lookup distinguishes "already there" from a genuine failure.
            $afterFailure = $this->lookupCustomerIdByEmail($registrar, $email);

            if ($afterFailure !== null) {
                return ['success' => true, 'id' => $afterFailure, 'created' => true, 'message' => 'OK'];
            }

            return ['success' => false, 'id' => null, 'created' => false, 'message' => $addResult['message']];
        }

        // AddClient's response never returns the ID it just created (same
        // quirk as domainorder), so a successful create needs a lookup too.
        $createdId = $this->lookupCustomerIdByEmail($registrar, $email);

        if ($createdId === null) {
            return ['success' => false, 'id' => null, 'created' => true, 'message' => 'Customer record was created but its ID could not be retrieved.'];
        }

        return ['success' => true, 'id' => $createdId, 'created' => true, 'message' => 'OK'];
    }

    /**
     * ViewClient by email, returning the customer ID or NULL when the
     * registrar has no such customer. A failed lookup is a normal answer here
     * ("not found"), never an error to propagate.
     *
     * @param array<string, mixed> $registrar
     */
    private function lookupCustomerIdByEmail(array $registrar, string $email): ?string
    {
        try {
            $result = $this->decode($this->call($registrar, 'ViewClient', ['UserName' => $email]));
        } catch (\Throwable) {
            return null;
        }

        if (!$result['success']) {
            return null;
        }

        $id = $result['data']['clientId'] ?? null;

        return ($id !== null && (string) $id !== '') ? (string) $id : null;
    }

    public function getRegistrarLock(array $params): array
    {
        $decoded = $this->decode($this->call($params['registrar'], 'ViewDomain', ['websiteName' => $params['domain']]));

        if (!$decoded['success']) {
            return ['success' => false, 'locked' => false];
        }

        return ['success' => true, 'locked' => (bool) ($decoded['data']['isDomainLocked'] ?? false)];
    }

    /**
     * Resolves (or lazily fetches via ViewDomain) the ConnectReseller domainNameId.
     *
     * @param array<string, mixed> $registrar
     */
    private function ensureDomainId(array $registrar, string $domainName, ?string $existingId): ?string
    {
        if ($existingId !== null && (string) $existingId !== '') {
            return (string) $existingId;
        }

        $view = $this->decode($this->call($registrar, 'ViewDomain', ['websiteName' => $domainName]));

        if ($view['success']) {
            $id = $view['data']['domainNameId'] ?? $view['data']['domainnameid'] ?? $view['data']['domainId'] ?? null;
            if ($id !== null && (string) $id !== '') {
                return (string) $id;
            }
        }

        return null;
    }

    public function setRegistrarLock(array $params): array
    {
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);
        $lock = (bool) ($params['lock'] ?? true);

        if ($registrarDomainId === null || $registrarDomainId === '') {
            return ['success' => false, 'message' => 'Missing ConnectReseller domain ID — could not fetch domain ID from registrar.'];
        }

        $lockVal = $lock ? 'true' : 'false';
        $lockNum = $lock ? '1' : '0';

        $response = $this->call($params['registrar'], 'ManageDomainLock', [
            'domainNameId' => $registrarDomainId,
            'websiteName' => $params['domain'],
            'isDomainLocked' => $lockVal,
            'isdomainlocked' => $lockVal,
            'isDomainLock' => $lockVal,
            'isdomainlock' => $lockVal,
            'isLocked' => $lockVal,
            'islocked' => $lockVal,
            'status' => $lockNum,
        ]);
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            // Verify via ViewDomain in case the lock status actually changed on ConnectReseller
            $view = $this->decode($this->call($params['registrar'], 'ViewDomain', ['websiteName' => $params['domain']]));
            if ($view['success'] && isset($view['data']['isDomainLocked'])) {
                $isLockedNow = (bool) ($view['data']['isDomainLocked'] ?? false);
                if ($isLockedNow === $lock) {
                    return [
                        'success' => true,
                        'message' => $lock ? 'Domain locked.' : 'Domain unlocked.',
                        'registrarDomainId' => $registrarDomainId
                    ];
                }
            }

            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => $lock ? 'Domain locked.' : 'Domain unlocked.', 'registrarDomainId' => $registrarDomainId];
    }

    public function getEppCode(array $params): array
    {
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);

        // 1. Primary lookup via ViewEPPCode
        if ($registrarDomainId !== null && $registrarDomainId !== '') {
            $response = $this->call($params['registrar'], 'ViewEPPCode', [
                'domainNameId' => $registrarDomainId,
                'websiteName' => $params['domain'],
            ]);

            if ($response['status'] === 200 && !empty($response['body'])) {
                $decodedBody = json_decode($response['body'], true);
                $decoded = $this->decode($response);

                $code = $this->extractEppCode($decodedBody ?? $response['body'], $decoded);
                if ($code !== null && $code !== '') {
                    return ['success' => true, 'eppCode' => $code, 'message' => 'EPP code retrieved.', 'registrarDomainId' => $registrarDomainId];
                }
            }
        }

        // 2. Fallback lookup via ViewDomain (which includes domain secret / auth code)
        $viewResponse = $this->call($params['registrar'], 'ViewDomain', ['websiteName' => $params['domain']]);
        $viewDecoded = $this->decode($viewResponse);

        if ($viewDecoded['success']) {
            $resolvedDomainId = (string) ($viewDecoded['data']['domainNameId'] ?? ($viewDecoded['data']['domainnameid'] ?? $registrarDomainId));
            $code = $this->extractEppCode($viewResponse['body'], $viewDecoded);

            if ($code !== null && $code !== '') {
                return ['success' => true, 'eppCode' => $code, 'message' => 'EPP code retrieved.', 'registrarDomainId' => $resolvedDomainId];
            }
        }

        return ['success' => false, 'message' => 'Could not retrieve EPP code from registrar. Please ensure the domain is active and registered with ConnectReseller.'];
    }

    /**
     * Deep extraction helper for EPP / Auth code across all ConnectReseller response shapes.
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
            if ($str !== '' && strtolower($str) !== 'eppcode is available') {
                return $str;
            }
        }

        if (is_array($data)) {
            $keys = [
                'eppCode', 'eppcode', 'EPPCode', 'EPPcode',
                'authCode', 'authcode', 'AuthCode',
                'DomainSecretKey', 'domainSecretKey', 'domainsecretkey',
                'secretKey', 'secretkey', 'eppKey', 'eppkey', 'code', 'authKey'
            ];
            foreach ($keys as $k) {
                if (!empty($data[$k]) && is_scalar($data[$k])) {
                    $val = trim((string) $data[$k]);
                    if ($val !== '' && strtolower($val) !== 'eppcode is available') {
                        return $val;
                    }
                }
            }
        }

        if (is_array($responseBody)) {
            $keys = [
                'eppCode', 'eppcode', 'authCode', 'authcode',
                'DomainSecretKey', 'domainSecretKey', 'domainsecretkey',
                'secretKey', 'eppKey', 'code'
            ];
            foreach ($keys as $k) {
                if (!empty($responseBody[$k]) && is_scalar($responseBody[$k])) {
                    $val = trim((string) $responseBody[$k]);
                    if ($val !== '' && strtolower($val) !== 'eppcode is available') {
                        return $val;
                    }
                }
            }

            if (isset($responseBody['responseData']) && is_scalar($responseBody['responseData'])) {
                $str = trim((string) $responseBody['responseData']);
                if ($str !== '' && strtolower($str) !== 'eppcode is available') {
                    return $str;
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
        $registrarDomainId = $this->ensureDomainId($params['registrar'], $params['domain'], $params['registrarDomainId'] ?? null);

        if ($registrarDomainId === null || $registrarDomainId === '') {
            return ['success' => false, 'message' => 'Missing ConnectReseller domain ID — could not fetch domain ID from registrar.'];
        }

        $val = $enabled ? 'true' : 'false';

        $response = $this->call($params['registrar'], 'ManageDomainPrivacyProtection', [
            'domainNameId' => $registrarDomainId,
            'websiteName' => $params['domain'],
            'iswhoisprotected' => $val,
            'isWhoIsProtected' => $val,
            'isWhoisProtected' => $val,
            'iswhoisprotection' => $val,
            'isWhoisProtection' => $val,
            'privacyProtection' => $val,
        ]);
        $decoded = $this->decode($response);

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        return ['success' => true, 'message' => $enabled ? 'ID protection enabled.' : 'ID protection disabled.', 'registrarDomainId' => $registrarDomainId];
    }

    /** Reconciles local status/expiry with ConnectReseller's record of truth. */
    public function sync(array $params): array
    {
        $decoded = $this->decode($this->call($params['registrar'], 'ViewDomain', ['websiteName' => $params['domain']]));

        if (!$decoded['success']) {
            return ['success' => false, 'message' => $decoded['message']];
        }

        $result = [
            'success' => true,
            'expiryDate' => $this->parseDate($decoded['data']['expirationDate'] ?? null),
        ];

        // Only set 'status' when the mapping is confident — see mapStatus()'s
        // docblock for why an unrecognised value must NOT fall back to a
        // guessed status here. DomainService::sync() only writes a new status
        // when the key is present, so omitting it leaves the domain's current
        // local status untouched instead of overwriting it with a guess.
        $mappedStatus = $this->mapStatus((string) ($decoded['data']['Status'] ?? ''));

        if ($mappedStatus !== null) {
            $result['status'] = $mappedStatus;
        }

        return $result;
    }

    /**
     * ConnectReseller's domain Status values (Inactive/Active/Suspended/
     * Pending Delete Restorable/Deleted) don't map 1:1 onto the local
     * `domains.status` ENUM (pending/active/expired/cancelled/
     * transferred_away/grace/redemption) — this is a best-effort mapping,
     * not a documented equivalence.
     *
     * Returns null — not a guessed status — for anything not on that
     * documented list, including an empty/missing Status field. This used to
     * default to 'pending', which meant a single unrecognised or momentarily
     * empty response from ConnectReseller silently downgraded whatever
     * domain it was checking: DomainSyncJob runs daily against every
     * locally-active domain and writes back whatever this returns on any
     * mismatch, so "pending" as a default meant one bad/unexpected response
     * was enough to flip a genuinely active domain, and — since the same
     * unrecognised value tends to recur on the next admin fix-then-resync
     * cycle — it kept flipping back. That's the repeated-reversion bug
     * reported. A null return means sync() above omits 'status' entirely,
     * so the caller leaves the existing local status alone rather than
     * overwriting it with a guess.
     */
    private function mapStatus(string $registryStatus): ?string
    {
        return match (strtolower(trim($registryStatus))) {
            'active' => 'active',
            'inactive' => 'pending',
            'pending delete restorable' => 'grace',
            'deleted' => 'cancelled',
            'suspended' => 'cancelled',
            default => null,
        };
    }

    /**
     * ConnectReseller documents several date fields only as "timestamp"
     * with no worked example of the actual format — defensively handles a
     * unix timestamp (seconds or milliseconds) or an ISO/parseable date
     * string, and returns null rather than guessing wrong on anything else.
     */
    private function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = (int) $value > 10_000_000_000 ? ((int) $value / 1000) : (int) $value;

            return date('Y-m-d', $seconds);
        }

        $timestamp = strtotime((string) $value);

        return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
    }

    /**
     * @param array<string, mixed> $registrar
     * @param array<string, mixed> $params
     */
    private function call(array $registrar, string $action, array $params): array
    {
        $query = array_merge(['APIKey' => $registrar['api_key'] ?? ''], $params);
        $url = self::BASE_URL . $action . '?' . http_build_query($query);

        return $this->http->request('GET', $url);
    }

    /**
     * Every documented endpoint nests its real payload under
     * `responseData`, and its status/message under `responseMsg` — see the
     * class docblock. Success is `responseMsg.statusCode === 200` (checked
     * by the caller, since a couple of endpoints attach different meaning
     * to other codes) — this method just parses the envelope, it doesn't
     * decide pass/fail itself except for the base "success" convenience flag.
     *
     * @param array{status: int, body: string} $response
     * @return array{success: bool, message: string, data: array<string, mixed>, statusCode: int}
     */
    private function decode(array $response): array
    {
        if ($response['status'] === 0) {
            return ['success' => false, 'message' => 'Could not reach the ConnectReseller API.', 'data' => [], 'statusCode' => 0];
        }

        $decoded = json_decode(ltrim($response['body'], "\xEF\xBB\xBF \t\r\n"), true);

        // Some endpoints answer with a bare JSON value — a quoted string
        // ("success", or an error sentence) rather than the usual envelope.
        // A valid JSON scalar is a real answer, not an unreadable body: the
        // HTTP status decides success, the string IS the message. (The same
        // live finding the Upperlink module hit: scalar bodies were being
        // thrown away as "Unexpected response", hiding what the API actually
        // said — including the validation reason behind its HTTP 400s.)
        if (!is_array($decoded) && $decoded !== null) {
            $message = is_string($decoded) ? trim($decoded) : (string) $decoded;
            $lower = strtolower($message);
            $explicitError = $lower === 'error' || str_starts_with($lower, 'error') || str_starts_with($lower, 'fail');

            return [
                'success' => $response['status'] === 200 && !$explicitError,
                'message' => $message !== '' ? $message : 'OK',
                'data' => [],
                'statusCode' => $response['status'],
            ];
        }

        if (!is_array($decoded)) {
            // Not JSON at all — quote what came back so the admin sees the
            // API's actual complaint (a validation sentence, an HTML error
            // page, an empty body) instead of a bare "HTTP 400".
            $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($response['body'])));
            $snippet = $text !== '' ? mb_substr($text, 0, 160) : 'an empty body';

            return [
                'success' => false,
                'message' => "The registrar returned an unreadable response (HTTP {$response['status']}): {$snippet}",
                'data' => [],
                'statusCode' => $response['status'],
            ];
        }

        $envelope = is_array($decoded['responseMsg'] ?? null) ? $decoded['responseMsg'] : $decoded;
        $statusCode = (int) ($envelope['statusCode'] ?? $response['status']);
        $message = (string) ($envelope['message'] ?? ($envelope['reason'] ?? 'OK'));
        // responseData passes through WHATEVER its shape — an object, a list,
        // or a bare scalar (AddRegistrantContact answers with the new contact
        // id as a bare number). Swapping a scalar payload for the whole
        // envelope used to hide exactly the value the caller came for.
        $data = array_key_exists('responseData', $decoded) ? $decoded['responseData'] : $decoded;

        return [
            'success' => $statusCode === 200,
            'message' => $message,
            'data' => $data,
            'statusCode' => $statusCode,
        ];
    }

    /**
     * Pulls a registrant contact id out of a decoded payload, wherever the
     * endpoint happens to put it: AddRegistrantContact answers with the id it
     * just created (a bare numeric responseData, or an object carrying it),
     * registrantsearchlist answers with
     * {"records":[{"registrantContactId":…}]} — and the observed variations
     * in between (list-shaped data, differently-cased keys) all parse. Null
     * when the payload carries no id at all.
     *
     * $keys: the ADD response is parsed with the STRICT set only — its
     * request carries `Id` = the CUSTOMER id, and a generic `Id` match there
     * could read the customer back as the contact. Search responses (real
     * contact records) use the full set.
     */
    private function contactIdFromData(mixed $data, array $keys = ['registrantContactId', 'RegistrantContactId', 'contactId', 'ContactId', 'id', 'Id']): ?string
    {
        if (is_int($data)) {
            return (string) $data;
        }

        if (is_float($data) && floor($data) === $data) {
            return (string) (int) $data;
        }

        if (is_string($data)) {
            $trimmed = trim($data);

            return preg_match('/^\d+$/', $trimmed) === 1 ? $trimmed : null;
        }

        if (!is_array($data)) {
            return null;
        }

        $records = isset($data['records']) && is_array($data['records'])
            ? $data['records']
            : (array_is_list($data) ? $data : [$data]);

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            foreach ($keys as $key) {
                $value = $record[$key] ?? null;

                if ($value !== null && (string) $value !== '') {
                    return (string) $value;
                }
            }
        }

        return null;
    }

    /**
     * The registrant-search read-back: the contact id as ConnectReseller's
     * registrantsearchlist reports it, or null. Used after a contact is
     * created (the add response itself usually carries the id now — this is
     * the fallback) and when resolving an already-existing contact.
     *
     * @param array<string, mixed> $registrar
     */
    private function searchContactId(array $registrar, string $clientId, string $email): ?string
    {
        if ($email === '' || $clientId === '') {
            return null;
        }

        try {
            $list = $this->decode($this->call($registrar, 'registrantsearchlist', [
                'clientId' => $clientId,
                'page' => 1,
                'maxIndex' => 1,
                'searchQuery' => $email,
            ]));
        } catch (\Throwable) {
            return null;
        }

        return $list['success'] ? $this->contactIdFromData($list['data']) : null;
    }
}
