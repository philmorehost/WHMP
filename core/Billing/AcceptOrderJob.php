<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Activity\ActivityLogger;
use CodeVault\Auth\AdminRepository;
use CodeVault\Catalog\ProductRepository;
use CodeVault\Clients\ClientRepository;
use CodeVault\Config;
use CodeVault\Domains\DomainPricingRepository;
use CodeVault\Domains\DomainRepository;
use CodeVault\Domains\DomainService;
use CodeVault\Hooks\HookDispatcher;
use CodeVault\Hooks\HookPoints;
use CodeVault\Mail\EmailDispatcher;
use CodeVault\Provisioning\ProvisioningService;
use CodeVault\Provisioning\ServiceDetailsNotifier;
use CodeVault\Queue\Job;
use CodeVault\Support\App;
use Throwable;

/**
 * The deferred half of order acceptance (blueprint §4.3 + §3 "Queue/worker").
 *
 * OrderController::accept() marks the order active and pushes this job so the
 * HTTP request returns immediately instead of blocking on whatever the
 * registrars / provisioning modules do — live API calls that used to make
 * "Accept Order" take minutes and sometimes crash the request. The worker
 * process then runs the same work acceptance used to do inline, in exactly
 * the same order.
 *
 * Plain-data payload (order id + who accepted it, for activity log rows and
 * the completion email) — resolved from the container at handle() time so it
 * survives serialization to a different worker process.
 *
 * Completion/failure is self-reported to every admin by email, so a
 * backgrounded accept doesn't silently vanish: on success a summary carrying
 * the exact per-service/domain failure reasons, or the thrown exception
 * message if the job crashes before finishing. (Worker itself only logs to
 * STDERR, which nobody reads on a supervised box.)
 */
final class AcceptOrderJob implements Job
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $adminId,
        public readonly string $adminIp
    ) {
    }

    public function queue(): string
    {
        return 'default';
    }

    public function handle(): void
    {
        $c = App::container();

        /** @var ServiceRepository $services */
        $services = $c->make(ServiceRepository::class);
        /** @var ProvisioningService $provisioning */
        $provisioning = $c->make(ProvisioningService::class);
        /** @var ServiceDetailsNotifier $serviceDetails */
        $serviceDetails = $c->make(ServiceDetailsNotifier::class);
        /** @var ActivityLogger $activity */
        $activity = $c->make(ActivityLogger::class);
        /** @var HookDispatcher $hooks */
        $hooks = $c->make(HookDispatcher::class);
        /** @var DomainRepository $domainRepo */
        $domainRepo = $c->make(DomainRepository::class);
        /** @var DomainService $domainService */
        $domainService = $c->make(DomainService::class);
        /** @var DomainPricingRepository $domainPricing */
        $domainPricing = $c->make(DomainPricingRepository::class);
        /** @var ClientRepository $clients */
        $clients = $c->make(ClientRepository::class);

        /** @var array<int, string> $failures */
        $failures = [];
        /** @var array<int, string> $successes */
        $successes = [];

        try {
            foreach ($services->forOrder($this->orderId) as $service) {
                // Only provision services still awaiting it — accept can be
                // called again (retry, double submit) without re-running
                // create() against an already-active or cancelled service.
                if ($service['status'] !== 'pending') {
                    continue;
                }

                // A service put back to 'pending' by an order reactivation
                // that already has a username on file has been provisioned
                // once already (assignServer() writes both only after
                // create() succeeds). Running create() again would make a
                // second hosting account for the same service — activate the
                // existing one instead.
                if (trim((string) ($service['username'] ?? '')) !== '') {
                    $services->activate((int) $service['id']);
                    $activity->log(
                        'admin',
                        $this->adminId,
                        'service.already_provisioned',
                        'service',
                        (int) $service['id'],
                        "Order accepted; service #{$service['id']} already exists on the server as \"{$service['username']}\" and was not created again.",
                        $this->adminIp
                    );

                    continue;
                }

                // A service put back to 'pending' by an order reactivation
                // that already has a username on file has been provisioned
                // once already (assignServer() writes both only after
                // create() succeeds). Running create() again would make a
                // second hosting account for the same service — activate the
                // existing one instead.
                if (trim((string) ($service['username'] ?? '')) !== '') {
                    $services->activate((int) $service['id']);
                    $activity->log(
                        'admin',
                        $this->adminId,
                        'service.already_provisioned',
                        'service',
                        (int) $service['id'],
                        "Order accepted; service #{$service['id']} already exists on the server as \"{$service['username']}\" and was not created again.",
                        $this->adminIp
                    );

                    continue;
                }

                // Respect the product's own setup mode. "off" means the admin
                // provisions this product by hand — the service simply stays
                // pending until the admin sets it live from the service page.
                if ($this->isManualSetup($service)) {
                    $activity->log(
                        'admin',
                        $this->adminId,
                        'service.manual_setup_required',
                        'service',
                        (int) $service['id'],
                        "Order accepted; service #{$service['id']} is set to manual setup and was not sent to a provisioning module.",
                        $this->adminIp
                    );

                    continue;
                }

                try {
                    $result = $provisioning->provision((int) $service['id']);

                    if (!$result['success']) {
                        $failures[] = "Service #{$service['id']} ({$service['product_name']}): {$result['message']}";
                        $activity->log('admin', $this->adminId, 'service.provisioning_failed', 'service', (int) $service['id'], "Provisioning failed: {$result['message']}", $this->adminIp);
                    }
                } catch (Throwable $e) {
                    // A module throwing (HTTP layer, malformed response, …)
                    // must never abort the rest of the order — the other
                    // services AND every domain still need to be provisioned,
                    // otherwise "accept" silently skips the remaining invoice
                    // items. Record it as a failure and carry on.
                    $failures[] = "Service #{$service['id']} ({$service['product_name']}): {$e->getMessage()}";
                    $activity->log('admin', $this->adminId, 'service.provisioning_failed', 'service', (int) $service['id'], "Provisioning threw an exception: {$e->getMessage()}", $this->adminIp);
                }

                // Tell the client how to get in. Read after provisioning, not
                // before — a module that just created the account will have
                // written the username/password we are about to send. Silent
                // when there is nothing to send yet; never fatal.
                try {
                    $notified = $serviceDetails->sendForService((int) $service['id']);

                    if ($notified['sent']) {
                        $activity->log('admin', $this->adminId, 'service.details_emailed', 'service', (int) $service['id'], $notified['reason'], $this->adminIp);
                    }
                } catch (Throwable $e) {
                    $activity->log('admin', $this->adminId, 'service.details_email_failed', 'service', (int) $service['id'], 'Could not email service details: ' . $e->getMessage(), $this->adminIp);
                }
            }

            foreach ($domainRepo->forOrder($this->orderId) as $domain) {
                if ($domain['status'] !== 'pending') {
                    continue;
                }

                // Same rule as services: a domain re-pended by an order
                // reactivation that already carries a registrar id is
                // registered — sending it to the registrar again would be a
                // duplicate registration.
                if (trim((string) ($domain['registrar_domain_id'] ?? '')) !== '') {
                    $domainRepo->setStatus((int) $domain['id'], 'active');
                    $activity->log(
                        'admin',
                        $this->adminId,
                        'domain.already_registered',
                        'domain',
                        (int) $domain['id'],
                        "Order accepted; domain #{$domain['id']} ({$domain['domain_name']}) is already registered with the registrar and was not registered again.",
                        $this->adminIp
                    );

                    continue;
                }

                // Same rule as services: a TLD set to manual registration is
                // not sent to a registrar on acceptance.
                $tldPricing = $domainPricing->findByTld((string) $domain['tld']);

                if (($tldPricing['autosetup_registration'] ?? 'payment') === 'off') {
                    $activity->log(
                        'admin',
                        $this->adminId,
                        'domain.manual_setup_required',
                        'domain',
                        (int) $domain['id'],
                        "Order accepted; domain #{$domain['id']} is set to manual registration and was not sent to a registrar.",
                        $this->adminIp
                    );

                    continue;
                }

                // A registrant the registrars would reject anyway (missing
                // country, address…) must not be SENT: the API dies mid-order
                // with an opaque error and leaves half-created side records
                // behind. Block here with the same message the admin Register
                // button shows, so filling the profile is the obvious fix.
                $incomplete = $domainService->registrantIncomplete((int) $domain['id']);

                if ($incomplete !== null) {
                    $domainRepo->recordProvisioningError((int) $domain['id'], $incomplete);
                    $failures[] = "Domain {$domain['domain_name']}: {$incomplete}";
                    $activity->log('admin', $this->adminId, 'domain.registration_blocked', 'domain', (int) $domain['id'], "Domain registration blocked: {$incomplete}", $this->adminIp);

                    continue;
                }

                try {
                    $result = $domainService->register((int) $domain['id']);

                    if (!$result['success']) {
                        $failures[] = "Domain {$domain['domain_name']}: {$result['message']}";
                        $activity->log('admin', $this->adminId, 'domain.registration_failed', 'domain', (int) $domain['id'], "Domain registration failed: {$result['message']}", $this->adminIp);
                        // Every admin is told the EXACT registrar/API reason so
                        // they can diagnose without opening the domain page.
                        $this->notifyDomainRegistrationFailed($domain, (string) $result['message'], $this->orderId);

                        continue;
                    }

                    // Success: tell the client (with their next renewal date)
                    // and confirm to every admin. Re-read the domain because
                    // register() just stamped registration_date/expiry_date
                    // (= next renewal date) onto it.
                    $fresh = $domainRepo->find((int) $domain['id']) ?? $domain;
                    $renewalDate = (string) ($fresh['expiry_date'] ?? '');
                    $successes[] = "Domain {$fresh['domain_name']}: registered" . ($renewalDate !== '' ? ", renews on {$renewalDate}" : '');
                    $activity->log('admin', $this->adminId, 'domain.registered', 'domain', (int) $domain['id'], "Registered domain \"{$fresh['domain_name']}\"", $this->adminIp);
                    $this->notifyClientDomainRegistered($fresh, $clients, $this->orderId);
                    $this->notifyAdmins('admin_domain_registered', [
                        'domain_name' => (string) $fresh['domain_name'],
                        'registrar' => (string) ($fresh['registrar_slug'] ?? ''),
                        'order_id' => (string) $this->orderId,
                        'registration_date' => (string) ($fresh['registration_date'] ?? ''),
                        'renewal_date' => $renewalDate,
                        'domain_url' => rtrim((string) $c->make(Config::class)->env('APP_URL', 'http://localhost'), '/') . '/admin/domains/' . (int) $fresh['id'],
                        'company_name' => brand_name(),
                    ]);
                } catch (Throwable $e) {
                    // Same hardening as the service loop: a registrar module
                    // throwing must not stop the remaining domains (or leave
                    // the rest of the order's items unprovisioned).
                    $failures[] = "Domain {$domain['domain_name']}: {$e->getMessage()}";
                    $activity->log('admin', $this->adminId, 'domain.registration_failed', 'domain', (int) $domain['id'], "Domain registration threw an exception: {$e->getMessage()}", $this->adminIp);
                    $this->notifyDomainRegistrationFailed($domain, $e->getMessage(), $this->orderId);
                }
            }

            $hooks->fire(HookPoints::ORDER_ACCEPTED, ['orderId' => $this->orderId]);
            $activity->log('admin', $this->adminId, 'order.accepted', 'order', $this->orderId, "Accepted order #{$this->orderId}", $this->adminIp);

            $this->notifyAdmins('order_acceptance_completed', [
                'order_id' => (string) $this->orderId,
                'summary' => $this->summaryHtml($failures, $successes),
                'order_url' => rtrim((string) $c->make(Config::class)->env('APP_URL', 'http://localhost'), '/') . "/admin/orders/{$this->orderId}",
                'company_name' => brand_name(),
            ]);
        } catch (Throwable $e) {
            $this->notifyAdmins('order_acceptance_failed', [
                'order_id' => (string) $this->orderId,
                'error' => $e->getMessage(),
                'company_name' => brand_name(),
            ]);

            // Let the worker surface it on STDERR too.
            throw $e;
        }
    }

    /**
     * Whether this service's product is provisioned by hand rather than
     * through a module — products whose autosetup is "off". Mirrors
     * OrderController::isManualSetup().
     *
     * @param array<string, mixed> $service
     */
    private function isManualSetup(array $service): bool
    {
        $product = App::container()
            ->make(ProductRepository::class)
            ->find((int) $service['product_id']);

        return ($product['autosetup'] ?? 'payment') === 'off';
    }

    /**
     * @param array<int, string> $failures
     * @param array<int, string> $successes
     */
    private function summaryHtml(array $failures, array $successes = []): string
    {
        $html = '';

        // Successful domain registrations are listed so the admin sees each
        // domain's status (with its renewal date) in the same email.
        if ($successes !== []) {
            $html .= '<p><strong>Successfully registered:</strong></p><ul>';
            foreach ($successes as $success) {
                $html .= '<li>' . htmlspecialchars($success, ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $html .= '</ul>';
        }

        if ($failures === []) {
            return $html . '<p>All services and domains were provisioned successfully.</p>';
        }

        $lines = '';
        foreach ($failures as $failure) {
            $lines .= '<li>' . htmlspecialchars($failure, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        return $html . '<p>Some items could not be provisioned — the exact reasons are below. Retry them from the relevant service/domain pages:</p><ul>' . $lines . '</ul>';
    }

    /**
     * Tell the client their domain is live and when it renews. Best-effort:
     * a mail failure must never fail the job that just registered the domain.
     *
     * @param array<string, mixed> $domain
     */
    private function notifyClientDomainRegistered(array $domain, ClientRepository $clients, int $orderId): void
    {
        try {
            $c = App::container();
            /** @var EmailDispatcher $mail */
            $mail = $c->make(EmailDispatcher::class);
            /** @var Config $config */
            $config = $c->make(Config::class);

            $client = $clients->find((int) $domain['client_id']);
            $clientEmail = (string) ($client['email'] ?? '');

            if ($clientEmail === '') {
                return;
            }

            $appUrl = rtrim((string) $config->env('APP_URL', 'http://localhost'), '/');

            $mail->sendTemplate('domain_registered', $clientEmail, [
                'first_name' => (string) ($client['first_name'] ?? ''),
                'domain_name' => (string) $domain['domain_name'],
                // This template goes to the CLIENT, and to a client this
                // platform IS the registrar — the raw registrar slug (an
                // upstream API provider brand, or a WHMCS-imported module
                // name like "DomainsReseller") must not appear in the
                // "registered with {{registrar}}" sentence. The admin
                // templates keep the real slug for diagnosis.
                'registrar' => brand_name(),
                'registration_date' => (string) ($domain['registration_date'] ?? ''),
                'renewal_date' => (string) ($domain['expiry_date'] ?? ''),
                'client_domains_url' => $appUrl . '/client/domains',
                'company_name' => brand_name(),
            ], (int) ($client['id'] ?? $domain['client_id']));
        } catch (Throwable) {
            // Never let a notification failure undo the registration.
        }
    }

    /**
     * Tell every admin a domain registration failed, with the EXACT
     * registrar/API reason and a link to retry. Best-effort.
     *
     * @param array<string, mixed> $domain
     */
    private function notifyDomainRegistrationFailed(array $domain, string $error, int $orderId): void
    {
        $c = App::container();
        /** @var Config $config */
        $config = $c->make(Config::class);

        $this->notifyAdmins('admin_domain_registration_failed', [
            'domain_name' => (string) $domain['domain_name'],
            'registrar' => (string) ($domain['registrar_slug'] ?? ''),
            'order_id' => (string) $orderId,
            'error' => $error,
            'domain_url' => rtrim((string) $config->env('APP_URL', 'http://localhost'), '/') . '/admin/domains/' . (int) $domain['id'],
            'company_name' => brand_name(),
        ]);
    }

    /** @param array<string, string> $variables */
    private function notifyAdmins(string $templateKey, array $variables): void
    {
        try {
            $c = App::container();
            /** @var EmailDispatcher $mail */
            $mail = $c->make(EmailDispatcher::class);
            /** @var AdminRepository $adminRepo */
            $adminRepo = $c->make(AdminRepository::class);

            foreach ($adminRepo->all() as $admin) {
                if (!empty($admin['email'])) {
                    $mail->sendTemplate($templateKey, (string) $admin['email'], $variables);
                }
            }
        } catch (Throwable) {
            // A failed notification must never crash the worker over an email
            // — the job's actual work is already done by this point.
        }
    }
}
