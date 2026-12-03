<?php

declare(strict_types=1);

namespace CodeVault\Tests\Unit;

use CodeVault\Activity\ActivityLogger;
use CodeVault\Clients\ClientRepository;
use CodeVault\Database\Migrator;
use CodeVault\Domains\DomainRepository;
use CodeVault\Domains\DomainService;
use CodeVault\Domains\LocalRegistrarModule;
use CodeVault\Domains\RegistrarRepository;
use CodeVault\Hooks\HookDispatcher;
use CodeVault\Hooks\HookPoints;
use CodeVault\Modules\ModuleManager;
use CodeVault\Modules\RegistrarModule;
use CodeVault\Tests\Fixtures\FakeRegistrarModule;
use CodeVault\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class DomainServiceTest extends DatabaseTestCase
{
    private DomainRepository $domains;
    private RegistrarRepository $registrars;
    private DomainService $service;
    private string $localStorageDir;
    private int $clientId;

    protected function setUp(): void
    {
        parent::setUp();
        (new Migrator($this->db, dirname(__DIR__, 2) . '/database/migrations'))->run();

        $this->domains = new DomainRepository($this->db);
        $this->registrars = new RegistrarRepository($this->db);

        $this->localStorageDir = sys_get_temp_dir() . '/codevault-domain-orchestration-' . uniqid();
        $localModule = new LocalRegistrarModule($this->localStorageDir);

        $hooks = new HookDispatcher();
        $modules = new ModuleManager($hooks);
        $modules->register(RegistrarModule::class, 'local', $localModule);

        $clients = new ClientRepository($this->db);
        $this->service = new DomainService($this->domains, $this->registrars, $modules, $hooks, $clients, $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        $this->clientId = $clients->create([
            'email' => 'domainowner@example.test',
            'password' => 'secret123',
            'first_name' => 'Domain',
            'last_name' => 'Owner',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->localStorageDir . '/*.json') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->localStorageDir);
        parent::tearDown();
    }

    private function createPendingDomain(string $name = 'orchestrated.test'): int
    {
        return $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => $name,
            'registrar_slug' => 'local',
            'status' => 'pending',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 12.99,
        ]);
    }

    public function test_register_activates_the_domain_on_success(): void
    {
        $domainId = $this->createPendingDomain();

        $result = $this->service->register($domainId, 1);

        $this->assertTrue($result['success']);
        $domain = $this->domains->find($domainId);
        $this->assertSame('active', $domain['status']);
        $this->assertNotNull($domain['expiry_date']);
        $this->assertNull($domain['provisioning_error']);
    }

    public function test_register_records_an_error_for_an_unknown_registrar(): void
    {
        $domainId = $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => 'unknownregistrar.test',
            'registrar_slug' => 'does-not-exist',
            'status' => 'pending',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 10.00,
        ]);

        $result = $this->service->register($domainId);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Unknown registrar', $result['message']);
        $this->assertSame('pending', $this->domains->find($domainId)['status']);
    }

    public function test_renew_advances_expiry_and_next_due_date(): void
    {
        $domainId = $this->createPendingDomain('renewme.test');
        $this->service->register($domainId, 1);
        $beforeExpiry = $this->domains->find($domainId)['expiry_date'];

        $result = $this->service->renew($domainId, 1);

        $this->assertTrue($result['success']);
        $domain = $this->domains->find($domainId);
        $this->assertGreaterThan($beforeExpiry, $domain['expiry_date']);
        $this->assertSame($domain['expiry_date'], $domain['next_due_date']);
    }

    /**
     * Regression: registering a private nameserver / DNS record used to throw
     * "Return value must be of type int, string returned" under
     * declare(strict_types=1). Database::insert() returns the id as a string,
     * but DomainRepository::addChildNameserver()/addDnsRecord() declared `: int`
     * without casting — so the client-facing "add private nameserver" and DNS
     * pages 500'd. The repo now casts, and the ids must surface as ints.
     */
    public function test_add_child_nameserver_and_dns_record_return_int_ids(): void
    {
        $domainId = $this->createPendingDomain('glue.test');
        $this->service->register($domainId, 1);

        $ns = $this->service->addChildNameserver($domainId, 'ns1.glue.test', '192.0.2.10');
        $this->assertTrue($ns['success']);
        $this->assertIsInt($ns['id'], 'addChildNameserver must return an int id (was a TypeError)');

        $dns = $this->service->addDnsRecord($domainId, 'A', 'www', '192.0.2.10');
        $this->assertTrue($dns['success']);
        $this->assertIsInt($dns['id'], 'addDnsRecord must return an int id (was a TypeError)');

        // Both rows actually persisted.
        $this->assertCount(1, $this->domains->getChildNameservers($domainId));
        $this->assertCount(1, $this->domains->getDnsRecords($domainId));
    }

    /**
     * The grace/redemption check reads domain_pricing directly. It crashed in
     * production — "Call to a member function selectOne() on null" — because
     * DomainService had no Database dependency, taking down the whole
     * mark-invoice-paid request via the DOMAIN_RENEWED hook.
     */
    public function test_renew_consults_tld_pricing_for_a_domain_with_a_matching_pricing_row(): void
    {
        $domainId = $this->createPendingDomain('renewpriced.com');
        $this->service->register($domainId, 1);

        $result = $this->service->renew($domainId, 1);

        $this->assertTrue($result['success'], $result['message'] ?? '');
    }

    public function test_renew_is_refused_once_grace_and_redemption_periods_have_both_elapsed(): void
    {
        $domainId = $this->createPendingDomain('longexpired.com');
        $this->service->register($domainId, 1);

        // .com seeds grace 30 + redemption 30; put expiry well past both.
        $this->db->update(
            'UPDATE domains SET expiry_date = ? WHERE id = ?',
            [(new DateTimeImmutable('-200 days'))->format('Y-m-d'), $domainId]
        );

        $result = $this->service->renew($domainId, 1);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Redemption Period', $result['message']);
    }

    public function test_renew_is_still_allowed_inside_the_grace_period(): void
    {
        $domainId = $this->createPendingDomain('justexpired.com');
        $this->service->register($domainId, 1);

        $this->db->update(
            'UPDATE domains SET expiry_date = ? WHERE id = ?',
            [(new DateTimeImmutable('-10 days'))->format('Y-m-d'), $domainId]
        );

        $result = $this->service->renew($domainId, 1);

        $this->assertTrue($result['success'], $result['message'] ?? '');
    }

    public function test_set_lock_updates_local_state_only_on_module_success(): void
    {
        $domainId = $this->createPendingDomain('lockme.test');
        $this->service->register($domainId, 1);

        $result = $this->service->setLock($domainId, false);

        $this->assertTrue($result['success']);
        $this->assertSame(0, (int) $this->domains->find($domainId)['registrar_lock_enabled']);
    }

    public function test_set_id_protection_updates_local_state(): void
    {
        $domainId = $this->createPendingDomain('protectme.test');
        $this->service->register($domainId, 1);

        $this->service->setIdProtection($domainId, true);

        $this->assertSame(1, (int) $this->domains->find($domainId)['id_protection_enabled']);
    }

    public function test_register_caches_nameservers_from_the_registrar(): void
    {
        // The nameservers chosen at checkout (or the admin defaults) live on
        // the domain row — register() hands them to the module, which
        // returns them, and getNameservers() caches that on the domain.
        $domainId = $this->createPendingDomain('nscache.test');
        $this->db->update(
            'UPDATE domains SET nameservers = ? WHERE id = ?',
            [json_encode(['ns1.pmhserver.name.ng', 'ns2.pmhserver.name.ng']), $domainId]
        );

        $this->service->register($domainId, 1);

        $cached = json_decode($this->domains->find($domainId)['nameservers'], true);
        $this->assertSame(['ns1.pmhserver.name.ng', 'ns2.pmhserver.name.ng'], $cached);
    }

    public function test_get_nameservers_refreshes_the_cached_copy(): void
    {
        $domainId = $this->createPendingDomain('nsrefresh.test');
        $this->service->register($domainId, 1);
        $this->service->saveNameservers($domainId, ['ns1.stale.test', 'ns2.stale.test']);

        $result = $this->service->getNameservers($domainId);

        $this->assertTrue($result['success']);
        $cached = json_decode($this->domains->find($domainId)['nameservers'], true);
        $this->assertSame($result['nameservers'], $cached);
    }

    public function test_save_nameservers_updates_the_cached_copy(): void
    {
        $domainId = $this->createPendingDomain('nsupdate.test');
        $this->service->register($domainId, 1);

        $result = $this->service->saveNameservers($domainId, ['ns1.custom.test', 'ns2.custom.test']);

        $this->assertTrue($result['success']);
        $cached = json_decode($this->domains->find($domainId)['nameservers'], true);
        $this->assertSame(['ns1.custom.test', 'ns2.custom.test'], $cached);
    }

    public function test_sync_reconciles_status_and_expiry(): void
    {
        $domainId = $this->createPendingDomain('syncme.test');
        $this->service->register($domainId, 1);

        $result = $this->service->sync($domainId);

        $this->assertTrue($result['success']);
        $this->assertSame('active', $result['status']);
    }

    public function test_actions_on_a_domain_with_no_registrar_module_fail_gracefully(): void
    {
        $domainId = $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => 'nomodule.test',
            'registrar_slug' => 'ghost-registrar',
            'status' => 'active',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 10.00,
        ]);

        $this->assertFalse($this->service->setLock($domainId, true)['success']);
        $this->assertFalse($this->service->getEppCode($domainId)['success']);
    }

    public function test_register_passes_the_stored_nameservers_to_the_registrar(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok']);
        $domainId = $this->createPendingDomainForFakeRegistrar('nsflow.test');

        // The nameservers the buyer chose (or the admin's defaults, applied
        // at checkout) are persisted on the domain row — register() must
        // hand them to the registrar instead of letting it use its own
        // default (the local dev module used to write ".invalid" placeholders).
        $this->db->update(
            'UPDATE domains SET nameservers = ? WHERE id = ?',
            [json_encode(['ns1.pmhserver.name.ng', 'ns2.pmhserver.name.ng']), $domainId]
        );

        $service->register($domainId, 1);

        $registerParams = $fake->lastCall('register');
        $this->assertSame(['ns1.pmhserver.name.ng', 'ns2.pmhserver.name.ng'], $registerParams['nameservers']);
    }

    public function test_register_passes_an_empty_nameserver_list_when_none_are_stored(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok']);
        $domainId = $this->createPendingDomainForFakeRegistrar('nons.test');

        $service->register($domainId, 1);

        $registerParams = $fake->lastCall('register');
        $this->assertSame([], $registerParams['nameservers']);
    }

    public function test_register_fires_domain_registered_hook(): void
    {
        $fired = [];
        $hooks = new HookDispatcher();
        $hooks->register(HookPoints::DOMAIN_REGISTERED, function (array $p) use (&$fired) {
            $fired[] = $p;
        });
        $modules = new ModuleManager($hooks);
        $modules->register(RegistrarModule::class, 'local', new LocalRegistrarModule($this->localStorageDir));
        $service = new DomainService($this->domains, $this->registrars, $modules, $hooks, new ClientRepository($this->db), $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        $domainId = $this->createPendingDomain('hooktest.test');
        $service->register($domainId, 1);

        $this->assertCount(1, $fired);
    }

    /** @return array{0: DomainService, 1: FakeRegistrarModule} */
    private function withFakeRegistrar(): array
    {
        $hooks = new HookDispatcher();
        $modules = new ModuleManager($hooks);
        $fake = new FakeRegistrarModule();
        $modules->register(RegistrarModule::class, 'fake', $fake);
        $clients = new ClientRepository($this->db);
        $service = new DomainService($this->domains, $this->registrars, $modules, $hooks, $clients, $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        return [$service, $fake];
    }

    private function createPendingDomainForFakeRegistrar(string $name): int
    {
        return $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => $name,
            'registrar_slug' => 'fake',
            'status' => 'pending',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 12.99,
        ]);
    }

    public function test_register_passes_the_client_profile_and_persists_a_newly_created_registrar_client_id(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok', 'registrarClientId' => '777']);
        $domainId = $this->createPendingDomainForFakeRegistrar('fakeclient.test');

        $service->register($domainId, 1);

        $registerParams = $fake->lastCall('register');
        $this->assertSame('domainowner@example.test', $registerParams['client']['email']);
        $this->assertNull($registerParams['registrarClientId']);

        $client = (new ClientRepository($this->db))->find($this->clientId);
        $this->assertSame('777', $client['registrar_client_id']);
    }

    public function test_renew_passes_the_clients_already_known_registrar_client_id(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok', 'registrarClientId' => '777']);
        $domainId = $this->createPendingDomainForFakeRegistrar('fakerenew.test');
        $service->register($domainId, 1);

        $fake->respond('renew', ['success' => true, 'message' => 'ok', 'expiryDate' => '2030-01-01']);
        $service->renew($domainId, 1);

        $renewParams = $fake->lastCall('renew');
        $this->assertSame('777', $renewParams['registrarClientId']);
    }

    /**
     * Modules need the expiry the renewal is made against: ResellerClub's
     * renew API requires it as the exp-date guard, and registrar-fetched
     * dates are only accepted when they advance past it (a registry that
     * has not propagated yet must never move the local date backwards —
     * or leave a paid renewal stuck on the old cycle).
     */
    public function test_renew_passes_the_current_expiry_to_the_registrar(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('currentexpiry.test');
        $this->domains->advanceRenewal($domainId, '2026-11-06', '2026-11-06');

        $fake->respond('renew', ['success' => true, 'message' => 'ok']);
        $service->renew($domainId, 1);

        $this->assertSame('2026-11-06', $fake->lastCall('renew')['currentExpiry']);
    }

    /**
     * A module returning no date must not leave the paid renewal stuck on
     * the old expiry, and must not compute from "today" either (that eats
     * the months still remaining before expiry). The service extends the
     * CURRENT expiry by the renewed years — exactly what the registrar did.
     */
    public function test_renew_without_a_module_date_extends_the_current_expiry(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('fallback.test');
        $this->domains->advanceRenewal($domainId, '2026-03-01', '2026-03-01');

        $fake->respond('renew', ['success' => true, 'message' => 'ok']);
        $service->renew($domainId, 1);

        $domain = $this->domains->find($domainId);
        $this->assertSame('2027-03-01', $domain['expiry_date']);
        $this->assertSame($domain['expiry_date'], $domain['next_due_date']);
    }

    public function test_get_contact_info_passes_the_stored_registrar_contact_id(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('fakecontact.test');
        $this->domains->updateContactId($domainId, '321');
        $fake->respond('getContactInfo', ['success' => true, 'contacts' => ['Name' => 'Jane Doe']]);

        $result = $service->getContactInfo($domainId);

        $this->assertTrue($result['success']);
        $this->assertSame('Jane Doe', $result['contacts']['Name']);
        $this->assertSame('321', $fake->lastCall('getContactInfo')['registrarContactId']);
    }

    public function test_save_contact_info_persists_a_newly_created_contact_id_and_client_id(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('fakesavecontact.test');
        $fake->respond('saveContactInfo', [
            'success' => true,
            'message' => 'Contact info created.',
            'registrarClientId' => '777',
            'registrarContactId' => '321',
        ]);

        $result = $service->saveContactInfo($domainId, ['name' => 'Jane Doe', 'email' => 'jane@example.test']);

        $this->assertTrue($result['success']);

        $saveParams = $fake->lastCall('saveContactInfo');
        $this->assertSame('Jane Doe', $saveParams['contacts']['name']);

        $domain = $this->domains->find($domainId);
        $this->assertSame('321', $domain['registrar_contact_id']);

        $client = (new ClientRepository($this->db))->find($this->clientId);
        $this->assertSame('777', $client['registrar_client_id']);
    }

    public function test_get_contact_info_falls_back_to_client_data_when_the_registrar_cannot_find_the_domain(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('notinaccount.test');
        // Reproduction of Upperlink's real error for a manually-registered
        // domain that never made it into the reseller account.
        $fake->respond('getContactInfo', ['success' => false, 'message' => 'Provided domain has not been found in reseller account']);

        $result = $service->getContactInfo($domainId);

        $this->assertTrue($result['success'], 'contact view must stay usable when the registrar rejects the lookup');
        $this->assertSame('local', $result['source']);
        $this->assertStringContainsString('reseller account', $result['notice']);
        $this->assertSame('Domain Owner', $result['contacts']['name'], 'falls back to the owning client as the registrant');
        $this->assertSame('domainowner@example.test', $result['contacts']['email']);
    }

    public function test_save_contact_info_keeps_the_edit_locally_when_the_registrar_rejects_the_push(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $domainId = $this->createPendingDomainForFakeRegistrar('rejectedpush.test');
        $fake->respond('saveContactInfo', ['success' => false, 'message' => 'Provided domain has not been found in reseller account']);

        $result = $service->saveContactInfo($domainId, ['name' => 'Jane Doe', 'email' => 'jane@example.test']);

        $this->assertFalse($result['success'], 'a registrar rejection must still be reported as a failure');
        $this->assertStringContainsString('not been found in reseller account', $result['message']);
        $this->assertStringContainsString('saved locally', $result['message']);

        // The admin's edit must never be lost even though the registrar said no.
        $domain = $this->domains->find($domainId);
        $stored = json_decode((string) $domain['contact_data'], true);
        $this->assertSame('Jane Doe', $stored['name']);
        $this->assertSame('jane@example.test', $stored['email']);
    }

    public function test_save_contact_info_with_a_saved_client_contact_links_it_and_uses_its_details(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('saveContactInfo', ['success' => true, 'message' => 'ok']);
        $domainId = $this->createPendingDomainForFakeRegistrar('savedcontact.test');

        $contacts = new \CodeVault\Clients\ClientContactRepository($this->db);
        $ccId = $contacts->create($this->clientId, 'Jane Doe', 'jane@example.test', [], [
            'company_name' => 'Jane Co',
            'address1' => '1 Main St',
            'city' => 'Lagos',
            'state' => 'Lagos',
            'postcode' => '100001',
            'country' => 'NG',
            'phone' => '+2341',
        ]);

        $result = $service->saveContactInfo($domainId, [], $ccId);

        $this->assertTrue($result['success']);

        $domain = $this->domains->find($domainId);
        $this->assertSame($ccId, (int) $domain['contact_id'], 'the domain must link to the saved contact');
        $stored = json_decode((string) $domain['contact_data'], true);
        $this->assertSame('Jane Doe', $stored['name']);
        $this->assertSame('Jane Co', $stored['company_name']);
        $this->assertSame('NG', $stored['country']);
        $this->assertSame('+2341', $stored['phone']);

        // The registrar receives the saved contact's details as the WHOIS.
        $saveParams = $fake->lastCall('saveContactInfo');
        $this->assertSame('Jane Doe', $saveParams['contacts']['name']);
        $this->assertSame('Jane Co', $saveParams['contacts']['company_name']);
    }

    public function test_save_contact_info_rejects_a_contact_id_from_another_client(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('saveContactInfo', ['success' => true, 'message' => 'ok']);
        $domainId = $this->createPendingDomainForFakeRegistrar('othercontact.test');

        $otherClient = (new ClientRepository($this->db))->create([
            'email' => 'other@example.test',
            'password' => 'x',
            'first_name' => 'Other',
            'last_name' => 'Guy',
        ]);
        $contacts = new \CodeVault\Clients\ClientContactRepository($this->db);
        $ccId = $contacts->create($otherClient, 'Other Person', 'other.person@example.test');

        $result = $service->saveContactInfo($domainId, ['name' => 'Custom Name', 'email' => 'custom@example.test'], $ccId);

        $this->assertTrue($result['success']);
        $domain = $this->domains->find($domainId);
        $this->assertNull($domain['contact_id'], 'a contact belonging to another client must not be linked');
        $stored = json_decode((string) $domain['contact_data'], true);
        $this->assertSame('Custom Name', $stored['name'], 'falls back to the passed custom contact');
    }

    public function test_register_passes_the_registrant_contact_to_the_registrar(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok', 'expiryDate' => '2030-01-01']);
        $domainId = $this->createPendingDomainForFakeRegistrar('contactonreg.test');

        $service->register($domainId, 1);

        $registerParams = $fake->lastCall('register');
        $contacts = $registerParams['contacts'] ?? [];
        $this->assertSame('Domain Owner', $contacts['name'], 'falls back to the owning client as the registrant');
        $this->assertSame('Domain', $contacts['first_name']);
        $this->assertSame('Owner', $contacts['last_name']);
        $this->assertSame('domainowner@example.test', $contacts['email']);
    }

    public function test_register_passes_the_saved_registrar_contact_id_and_persists_a_newly_learned_one(): void
    {
        [$service, $fake] = $this->withFakeRegistrar();
        $fake->respond('register', ['success' => true, 'message' => 'ok', 'registrarContactId' => '4242']);
        $domainId = $this->createPendingDomainForFakeRegistrar('fakecontact.test');

        $service->register($domainId, 1);

        // First registration: no contact id known yet, and the module's
        // answer is persisted onto the domain row (same treatment as the
        // registrar's customer id).
        $this->assertNull($fake->lastCall('register')['registrarContactId']);
        $this->assertSame('4242', $this->domains->find($domainId)['registrar_contact_id']);

        // A later registration passes the saved id back so the module reuses
        // that exact contact instead of creating a duplicate.
        $service->register($domainId, 1);
        $this->assertSame('4242', $fake->lastCall('register')['registrarContactId']);
    }

    public function test_registrant_for_domain_reports_the_effective_registrant_and_its_missing_fields(): void
    {
        $domainId = $this->createPendingDomain('regcheck.test');

        // The setUp client has only names + email — the profile fields a
        // registrar needs are empty and must be reported as missing.
        $result = $this->service->registrantForDomain($domainId);
        $this->assertSame('Domain Owner', $result['contact']['name']);
        $this->assertSame('domainowner@example.test', $result['contact']['email']);
        $this->assertContains('address', $result['missing']);
        $this->assertContains('city', $result['missing']);
        $this->assertContains('ZIP/postal code', $result['missing']);
        $this->assertContains('country', $result['missing']);
        $this->assertContains('phone number', $result['missing']);

        // A saved per-domain contact wins over the client profile and leaves
        // nothing missing.
        $this->domains->updateContactData($domainId, [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'address1' => '1 Analytical Way',
            'city' => 'London',
            'postcode' => 'W1',
            'country' => 'GB',
            'phone' => '+442012345678',
        ]);

        $result = $this->service->registrantForDomain($domainId);
        $this->assertSame('Ada Lovelace', $result['contact']['name']);
        $this->assertSame([], $result['missing']);
    }


    /**
     * The shared preflight behind the automated registration paths (order
     * acceptance, checkout autosetup, paid-invoice hook): a complete
     * registrant passes, an incomplete one returns the exact message the
     * admin Register button shows — so a missing profile field can never
     * reach the registrar and die on its opaque validation error.
     */
    public function test_registrant_incomplete_reports_the_missing_fields_for_an_automated_registration(): void
    {
        $domainId = $this->createPendingDomain('preflight.test');

        // The default fixture client has no postal details.
        $reason = $this->service->registrantIncomplete($domainId);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('missing', $reason);
        $this->assertStringContainsString('country', $reason);

        $this->db->update(
            'UPDATE clients SET address1 = ?, city = ?, postcode = ?, country = ?, phone = ? WHERE id = ?',
            ['1 Registration Way', 'Lagos', '100001', 'NG', '08012345678', $this->clientId]
        );

        $this->assertNull($this->service->registrantIncomplete($domainId), 'a complete profile passes the preflight');
    }

    /**
     * WHMCS-imported domains store the source system's registrar MODULE name
     * (provider-branded in the Domains-Reseller ecosystem). Before the
     * family resolver, every sync/renew on such rows failed with
     * "Unknown registrar module" — the reported "can't sync registrar,
     * can't renew domain" for imported domains.
     */
    public function test_a_domain_imported_under_a_branded_whmcs_module_name_syncs_and_renews(): void
    {
        $this->registrars->setConfig('upperlink', ['email' => 'reseller@example.test', 'api_key' => 'secret-key']);
        $module = new FakeRegistrarModule();
        $module->respond('sync', ['success' => true, 'expiryDate' => '2027-06-30', 'status' => 'active', 'nameservers' => ['ns1.host.ng', 'ns2.host.ng']]);
        $module->respond('renew', ['success' => true, 'expiryDate' => '2027-06-30']);

        $hooks = new HookDispatcher();
        $modules = new ModuleManager($hooks);
        $modules->register(RegistrarModule::class, 'upperlink', $module);
        $service = new DomainService($this->domains, $this->registrars, $modules, $hooks, new ClientRepository($this->db), $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        $domainId = $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => 'imported-under-branded-name.test',
            'registrar_slug' => 'DomainsReseller',
            'status' => 'pending',
            'expiry_date' => (new DateTimeImmutable('+6 months'))->format('Y-m-d'),
            'next_due_date' => (new DateTimeImmutable('+6 months'))->format('Y-m-d'),
            'amount' => 12.99,
        ]);
        $storedExpiry = $this->domains->find($domainId)['expiry_date'];

        $sync = $service->sync($domainId);
        $this->assertTrue($sync['success'], 'the branded module name resolves to the upperlink family');
        $domain = $this->domains->find($domainId);
        $this->assertSame('2027-06-30', $domain['expiry_date'], 'the registrar expiry is persisted');
        $this->assertSame('active', $domain['status'], 'the imported row is reconciled to the registrar status');
        // The registrar CONFIG came from the 'upperlink' registrar row even
        // though the domain stores 'DomainsReseller'.
        $this->assertSame(['email' => 'reseller@example.test', 'api_key' => 'secret-key'], $module->lastCall('sync')['registrar'] ?? null);

        $renew = $service->renew($domainId, 1);
        $this->assertTrue($renew['success'], 'renew works for the imported domain too');
        $this->assertSame('2027-06-30', $this->domains->find($domainId)['expiry_date']);
        $this->assertSame($storedExpiry, $module->lastCall('renew')['currentExpiry'] ?? null, 'the renewal is guarded by the stored current expiry');
    }

    public function test_an_unrecognised_imported_registrar_name_fails_with_repoint_guidance(): void
    {
        $module = new FakeRegistrarModule();
        $hooks = new HookDispatcher();
        $modules = new ModuleManager($hooks);
        $modules->register(RegistrarModule::class, 'upperlink', $module);
        $service = new DomainService($this->domains, $this->registrars, $modules, $hooks, new ClientRepository($this->db), $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        $domainId = $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => 'imported-unknown-brand.test',
            'registrar_slug' => 'SuperhostDomains',
            'status' => 'pending',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 12.99,
        ]);

        $result = $service->sync($domainId);

        $this->assertFalse($result['success'], 'an unrecognised registrar still fails closed');
        $this->assertStringContainsString('Unknown registrar module', $result['message']);
        $this->assertStringContainsString('re-point this domain', $result['message'], 'the failure says exactly how to fix it');
        $this->assertSame([], $module->calls, 'no registrar call goes out under an unresolvable name');
    }

    public function test_a_recognised_registrar_without_credentials_is_refused_before_any_api_call(): void
    {
        // Migration 0105 seeds the resellerclub row unconfigured — the exact
        // state after a WHMCS import whose rows point at 'resellerclub'.
        $module = new FakeRegistrarModule();
        $hooks = new HookDispatcher();
        $modules = new ModuleManager($hooks);
        $modules->register(RegistrarModule::class, 'resellerclub', $module);
        $service = new DomainService($this->domains, $this->registrars, $modules, $hooks, new ClientRepository($this->db), $this->db, new ActivityLogger($this->db), new \CodeVault\Clients\ClientContactRepository($this->db));

        $domainId = $this->domains->create([
            'client_id' => $this->clientId,
            'domain_name' => 'imported-unconfigured.test',
            'registrar_slug' => 'resellerclub',
            'status' => 'active',
            'next_due_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'amount' => 12.99,
        ]);

        $result = $service->sync($domainId);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no API credentials configured', $result['message']);
        $this->assertStringContainsString('Domain Registrars', $result['message']);
        $this->assertSame([], $module->calls, 'the call would have gone out with blank auth — refuse it instead');
    }
}
