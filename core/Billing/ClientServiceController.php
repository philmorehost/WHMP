<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Clients\ClientAuthGuard;
use CodeVault\Catalog\ProductAddonRepository;
use CodeVault\Catalog\ProductPricingRepository;
use CodeVault\Catalog\ProductRepository;
use CodeVault\Database;
use CodeVault\Modules\AddonModuleRepository;
use CodeVault\Provisioning\ProvisioningService;
use CodeVault\Provisioning\WhiteLabel;
use CodeVault\Provisioning\ServerRepository;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Support\DepartmentRepository;
use CodeVault\Support\TicketService;
use CodeVault\View;
use CodeVault\Activity\ActivityLogger;

/**
 * My Services (blueprint §4.1): status, usage, SSO-to-panel, cancel.
 *
 * Every management action on this page goes through ProvisioningService to
 * the server module that actually owns the machine. That is worth stating
 * because it did not used to: `power()`, `vnc()`, `backup()` and
 * `restore()` previously wrote an activity-log row and redirected with a
 * hardcoded success string — no API call, no failure path, and messages
 * naming specifics that were never fetched ("Connection port: 5901 (SSL
 * Encrypted)"). A client could power off a server that was already gone and
 * be told it worked. Anything that cannot be performed against the real API
 * now either reports the vendor's own error or is routed to a support
 * ticket; nothing on this page reports success it did not observe. Actions
 * the vendor API cannot perform at all (unimplemented module features, or
 * services that cannot be resolved at the provider) open a support ticket
 * so the client's request is picked up by staff instead of dropped.
 */
final class ClientServiceController
{
    private const KIND_SHARED = 'shared';
    private const KIND_VPS = 'vps';
    private const KIND_DEDICATED = 'dedicated';

    public function __construct(
        private readonly ClientAuthGuard $guard,
        private readonly View $view,
        private readonly ServiceRepository $services,
        private readonly ProvisioningService $provisioning,
        private readonly ServerRepository $servers,
        private readonly CurrencyService $currency,
        private readonly CancellationRequestRepository $cancellations,
        private readonly CancellationRequestService $cancellationService,
        private readonly InvoiceRepository $invoices,
        private readonly ActivityLogger $activity,
        private readonly TicketService $tickets,
        private readonly DepartmentRepository $departments,
        private readonly AddonModuleRepository $addons,
        private readonly Database $db,
        private readonly ProductRepository $products,
        private readonly ProductPricingRepository $pricing,
        private readonly ProrationService $proration,
        private readonly ProductAddonRepository $addonConfig,
        private readonly ServiceAddonService $addonService
    ) {
    }

    private const DOMAIN_CHANGER_SLUG = 'domain-changer';

    /** RFC-1035-ish hostname check — good enough to reject garbage before it ever reaches WHM. */
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/';

    public function index(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $services = $this->services->forClient((int) $client['id']);

        // A standalone domain registration rides on the hidden "Domain
        // Registration" carrier service (see DomainService::carrierProductId()),
        // so it would otherwise appear here as a fake "service" whose only real
        // management surface is the domain manager. Domains have their own page
        // (/client/domains) — keep them out of the services list entirely.
        $carrierProductId = (int) ($this->db->selectOne(
            "SELECT id FROM products WHERE name = 'Domain Registration' AND status = 'hidden' LIMIT 1"
        )['id'] ?? 0);

        if ($carrierProductId > 0) {
            $services = array_values(array_filter(
                $services,
                static fn (array $svc): bool => (int) $svc['product_id'] !== $carrierProductId
            ));
        }

        // Child add-ons (services.parent_id set) are managed under their
        // parent service's Add-ons page — don't list them as standalone
        // "My Services" entries.
        $services = array_values(array_filter(
            $services,
            static fn (array $svc): bool => (int) ($svc['parent_id'] ?? 0) === 0
        ));

        return $this->page('billing.client-services-index', [
            'services' => $services,
        ]);
    }

    public function show(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $service = $this->services->find((int) $params['id']);

        if ($service === null || (int) $service['client_id'] !== (int) $client['id']) {
            return Response::html('404 Not Found', 404);
        }

        return $this->renderService(
            $service,
            $client,
            // Actions redirect back here carrying their outcome. show() used
            // to read $params['message'] — route params, which never carry a
            // query string — so every redirect message was silently dropped.
            $request->query('msg') !== null ? (string) $request->query('msg') : null,
            $request->query('err') !== null ? (string) $request->query('err') : null
        );
    }

    /**
     * Upgrade/downgrade form (blueprint §4.4 "Upgrade/Downgrade engine").
     *
     * Only active services can be changed, and the candidate list is
     * deliberately scoped to the service's own product group — a shared
     * hosting client sees other shared plans, not VPS boxes. Candidates are
     * only those with a price for the service's current billing cycle
     * (ProrationService::upgrade() reads exactly that price row).
     *
     * @return array<int, array<string, mixed>> candidate products with their cycle price
     */
    private function upgradeCandidates(array $service): array
    {
        $current = $this->products->find((int) $service['product_id']);
        $groupId = $current !== null ? (int) ($current['product_group_id'] ?? 0) : 0;

        if ($groupId <= 0) {
            return [];
        }

        $candidates = [];
        foreach ($this->products->forGroup($groupId, includeHidden: false) as $product) {
            if ((int) $product['id'] === (int) $service['product_id']) {
                continue;
            }

            $price = $this->pricing->find((int) $product['id'], (string) $service['billing_cycle']);

            if ($price !== null) {
                $product['cycle_price'] = (float) $price['price'];
                $candidates[] = $product;
            }
        }

        return $candidates;
    }

    public function upgradeForm(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'Only an active service can be upgraded or downgraded.');
        }

        $candidates = $this->upgradeCandidates($service);

        if ($candidates === []) {
            return $this->back((int) $service['id'], null, 'There are no other plans available to upgrade to at this time.');
        }

        $content = $this->view->render('billing.client-service-upgrade', [
            'service' => $service,
            'candidates' => $candidates,
            'modes' => ProrationMode::labels(),
            'currency' => $this->currency->resolveForClient($client),
            'formattedAmount' => ($this->currency->resolveForClient($client)['symbol'] ?? '$') . number_format((float) ($service['amount'] ?? 0), 2),
        ]);

        return Response::html($this->view->render('layouts.client', [
            'title' => 'Upgrade / Downgrade — ' . $service['product_name'],
            'content' => $content,
        ]));
    }

    public function upgrade(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'Only an active service can be upgraded or downgraded.');
        }

        $newProductId = (int) $request->input('product_id', 0);
        $mode = (string) $request->input('proration_mode', ProrationMode::NONE);

        if (!array_key_exists($mode, ProrationMode::labels())) {
            return $this->back((int) $service['id'], null, 'Invalid proration option.');
        }

        $product = $this->products->find($newProductId);
        $priceRow = $product !== null ? $this->pricing->find($newProductId, (string) $service['billing_cycle']) : null;

        // Guard against a client submitting an arbitrary product_id — the
        // target must be in the same group as the current plan, with a price
        // for the current cycle, and not the current plan itself.
        $candidate = $this->products->find((int) $service['product_id']);
        $groupId = $candidate !== null ? (int) ($candidate['product_group_id'] ?? 0) : 0;
        $isValidTarget = $product !== null
            && (int) $product['id'] !== (int) $service['product_id']
            && (int) ($product['product_group_id'] ?? 0) === $groupId
            && $priceRow !== null;

        if (!$isValidTarget) {
            return $this->back((int) $service['id'], null, 'That plan is not available to switch to.');
        }

        $result = $this->proration->upgrade($id = (int) $service['id'], $newProductId, $product['name'], (float) $priceRow['price'], $mode);

        $this->activity->log(
            'client',
            (int) $client['id'],
            'service.upgraded',
            'service',
            $id,
            "Client upgraded service #{$id} to \"{$product['name']}\" ({$mode}): charge \${$result['chargeAmount']}, credit \${$result['creditAmount']}",
            $request->ip()
        );

        $message = "Service switched to \"{$product['name']}\".";
        if ((float) $result['chargeAmount'] > 0) {
            $invoiceId = (int) ($result['invoiceId'] ?? 0);
            $message .= ' A charge of ' . ($this->currency->resolveForClient($client)['symbol'] ?? '$')
                . number_format((float) $result['chargeAmount'], 2)
                . ($invoiceId > 0 ? " has been added to invoice #{$invoiceId}." : ' will be added to your next invoice.');
        }
        if ((float) $result['creditAmount'] > 0) {
            $message .= ' A credit of ' . ($this->currency->resolveForClient($client)['symbol'] ?? '$')
                . number_format((float) $result['creditAmount'], 2) . ' was added to your account.';
        }

        return $this->back($id, $message);
    }

    /**
     * Add-on management page for a service: lists the add-ons currently
     * attached (child services) and the add-ons available to order for this
     * service's product + billing cycle.
     */
    public function addons(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'Only an active service can manage add-ons.');
        }

        $currency = $this->currency->resolveForClient($client);
        $current = $this->services->addonsFor((int) $service['id']);
        $available = $this->addonConfig->availableFor((int) $service['product_id'], (string) $service['billing_cycle']);

        // Don't offer an add-on the client already owns on this service.
        $ownedProductIds = array_map(static fn (array $a) => (int) $a['product_id'], $current);
        $available = array_values(array_filter(
            $available,
            static fn (array $a): bool => !in_array((int) $a['product_id'], $ownedProductIds, true)
        ));

        return $this->page('billing.client-service-addons', [
            'service' => $service,
            'current' => $current,
            'available' => $available,
            'currency' => $currency,
            'formattedAmount' => ($currency['symbol'] ?? '$') . number_format((float) ($service['amount'] ?? 0), 2),
            'money' => fn (float $baseAmount): string => $this->currency->format($baseAmount, $currency),
            'error' => $request->query('error'),
        ]);
    }

    public function orderAddon(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'Only an active service can order add-ons.');
        }

        $addonProductId = (int) $request->input('addon_product_id', 0);
        $available = $this->addonConfig->availableFor((int) $service['product_id'], (string) $service['billing_cycle']);

        $match = null;
        foreach ($available as $candidate) {
            if ((int) $candidate['product_id'] === $addonProductId) {
                $match = $candidate;
                break;
            }
        }

        if ($match === null) {
            return Response::redirect("/client/services/{$service['id']}/addons?error=" . urlencode('That add-on is not available for this service.'));
        }

        // Re-check ownership inside the action too — a stale page with a
        // double-submit or a reloaded form shouldn't attach the add-on twice.
        $owned = $this->services->addonsFor((int) $service['id']);
        foreach ($owned as $a) {
            if ((int) $a['product_id'] === $addonProductId && !in_array($a['status'], ['cancelled', 'terminated'], true)) {
                return Response::redirect("/client/services/{$service['id']}/addons?error=" . urlencode('You already have this add-on on this service.'));
            }
        }

        $result = $this->addonService->orderAddon(
            (int) $service['id'],
            $addonProductId,
            (string) $match['addon_name'],
            (float) $match['price'],
            (float) ($match['setup_fee'] ?? 0.0),
            (string) $service['billing_cycle']
        );

        if (!$result['success']) {
            return Response::redirect("/client/services/{$service['id']}/addons?error=" . urlencode($result['error'] ?? 'Could not add that add-on.'));
        }

        $this->activity->log(
            'client',
            (int) $client['id'],
            'service.addon_ordered',
            'service',
            (int) $service['id'],
            "Client ordered add-on \"{$match['addon_name']}\" on service #{$service['id']} — invoice #{$result['invoiceId']}",
            $request->ip()
        );

        return Response::redirect("/client/services/{$service['id']}/addons?msg=" . urlencode('Add-on added. An invoice for the first period has been raised.'));
    }

    /**
     * Immediately cancels an add-on child service (the parent is untouched).
     * Add-ons are billable-only attachments, so a client can drop one without
     * an end-of-period request — there's nothing remote to deprovision.
     */
    public function removeAddon(Request $request, array $params): Response
    {
        [$addon, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $parentId = (int) ($addon['parent_id'] ?? 0);

        if ($parentId <= 0) {
            return Response::html('404 Not Found', 404);
        }

        $parent = $this->services->find($parentId);

        if ($parent === null || (int) $parent['client_id'] !== (int) $client['id']) {
            return Response::html('404 Not Found', 404);
        }

        if (!in_array($addon['status'], ['active', 'suspended'], true)) {
            return Response::redirect("/client/services/{$parentId}/addons?error=" . urlencode('This add-on is not active.'));
        }

        $this->services->cancel((int) $addon['id']);
        $this->invoices->cancelUnpaidForService((int) $addon['id']);

        $this->activity->log(
            'client',
            (int) $client['id'],
            'service.addon_removed',
            'service',
            (int) $addon['id'],
            "Client removed add-on \"{$addon['product_name']}\" from service #{$parentId}",
            $request->ip()
        );

        return Response::redirect("/client/services/{$parentId}/addons?msg=" . urlencode('Add-on removed.'));
    }

    public function sso(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $result = $this->provisioning->singleSignOn((int) $service['id']);

        if (!$result['success']) {
            return $this->back((int) $service['id'], null, $result['message']);
        }

        // A VPS module hands back a vnc:// URI rather than an https panel
        // URL — a browser redirect would dead-end, so surface it as text the
        // client can paste into a VNC viewer.
        if (str_starts_with((string) $result['url'], 'vnc://')) {
            return $this->back((int) $service['id'], 'VNC console ready — connect with a VNC client to ' . $result['url']);
        }

        return Response::redirect($result['url']);
    }

    public function cancelForm(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($this->cancellations->findPendingForService((int) $service['id']) !== null) {
            return Response::redirect("/client/services/{$service['id']}");
        }

        return $this->page('billing.client-service-cancel', [
            'service' => $service,
            'currency' => $this->currency->resolveForClient($client),
        ]);
    }

    public function cancel(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($this->cancellations->findPendingForService((int) $service['id']) !== null) {
            return Response::redirect('/client/services');
        }

        $type = (string) $request->input('type', 'end_of_period');
        $reason = trim((string) $request->input('reason', ''));

        if ($type === 'immediate') {
            // Cancels the unpaid invoices, marks the service cancelled (and
            // terminates the cPanel/CyberPanel account on the server when the
            // module supports it), and emails the admin a full report. VPS /
            // dedicated services are just marked cancelled — no API automation.
            $this->cancellationService->clientRequestsCancellation((int) $service['id'], (int) $client['id'], 'immediate', $reason);

            $this->activity->log(
                'client',
                (int) $client['id'],
                'service.cancelled_immediate',
                'service',
                (int) $service['id'],
                "Client cancelled service #{$service['id']} immediately. Reason: {$reason}",
                $request->ip()
            );
        } else {
            // End of period: record a due-date request at the end of the
            // billing period and cancel the renewal invoices. The admin
            // approves it; the cron terminates the service at the date.
            $this->cancellationService->clientRequestsCancellation((int) $service['id'], (int) $client['id'], 'end_of_period', $reason);

            $this->activity->log(
                'client',
                (int) $client['id'],
                'service.cancellation_requested',
                'service',
                (int) $service['id'],
                "Client requested end of period cancellation for service #{$service['id']}. Reason: {$reason}",
                $request->ip()
            );
        }

        return Response::redirect('/client/services');
    }

    /**
     * Start / stop / restart against the real hypervisor. The module returns
     * a queued-action acknowledgement, not a completed one, and the message
     * says so rather than claiming the machine has finished changing state.
     *
     * If the API cannot act (module lacks the feature, or the VPS cannot be
     * resolved at the provider), the request is routed into a support ticket
     * instead of being dropped with an error — see performOrTicket().
     */
    public function power(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $action = strtolower(trim((string) $request->input('action', 'restart')));

        if (!in_array($action, ['start', 'stop', 'restart'], true)) {
            return $this->back((int) $service['id'], null, 'Unrecognised power action.');
        }

        // Nocix (the dedicated-server API) can restart a server but not start or stop it.
        if ($action !== 'restart' && $this->kindOf($service) === self::KIND_DEDICATED) {
            return $this->back((int) $service['id'], null, 'Dedicated servers can only be restarted from here.');
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            "server.power_{$action}",
            "Client requested to {$action} service #{$service['id']} ({$service['product_name']})",
            fn () => $this->provisioning->power((int) $service['id'], $action),
            fn (array $result) => "Power {$action} could not be performed via the VPS API ({$result['message']}). Please run it manually."
        );
    }

    /**
     * The VNC console. The module first allows the CLIENT's own IP (InterServer only
     * accepts console connections from one allowed address), then reads the host and
     * port. It never invents a port. Falls back to a support ticket when the console
     * cannot be set up through the API.
     */
    public function vnc(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'vps.vnc_requested',
            "Client requested the VNC console for service #{$service['id']} ({$service['product_name']})",
            fn () => $this->provisioning->console((int) $service['id'], (string) $request->ip()),
            fn (array $result) => "VNC console details could not be retrieved from the VPS API ({$result['message']}). Please provide the connection details manually.",
            fn (array $result) => (string) $result['message']
        );
    }

    /**
     * Queues a real on-demand snapshot; falls back to a support ticket when
     * the API cannot queue it.
     */
    public function backup(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'vps.backup_requested',
            "Client requested an on-demand backup of service #{$service['id']} ({$service['product_name']})",
            fn () => $this->provisioning->createBackup((int) $service['id']),
            fn (array $result) => "An on-demand backup could not be queued via the VPS API ({$result['message']}). Please create the snapshot manually."
        );
    }

    /**
     * Restore from one of the VPS's own backups. This overwrites the disk, so the
     * client must tick the confirmation, and only a backup this VPS actually lists
     * is accepted. InterServer re-checks its account password on restore. When that
     * is saved on the server record the restore runs straight away; otherwise, or if
     * the API refuses, it becomes a support ticket naming the backup.
     */
    public function restore(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $id = (int) $service['id'];
        $backupRef = trim((string) $request->input('backup', ''));

        if ($backupRef === '') {
            return $this->back($id, null, 'Choose which snapshot to restore from.');
        }

        if (!$request->input('confirm')) {
            return $this->back($id, null, 'Tick the box to confirm the restore: it overwrites everything on the server.');
        }

        $listed = $this->provisioning->listBackups($id);

        if ($listed['success'] && !in_array($backupRef, array_column($listed['backups'] ?? [], 'ref'), true)) {
            return $this->back($id, null, 'That snapshot is not available for this server any more. Reload the page and choose again.');
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'vps.restore_requested',
            "Restore request for service #{$id} ({$service['product_name']})",
            fn () => $this->provisioning->restore($id, $backupRef),
            fn (array $result) => "The client asked to restore service #{$id} ({$service['product_name']}) from snapshot {$backupRef}, "
                . "but it could not be run through the VPS API ({$result['message']}).\n\n"
                . 'Hostname: ' . ($service['domain'] ?: $service['hostname'] ?: 'not set') . "\n"
                . 'This overwrites the VPS disk. Please run the restore manually.'
        );
    }

    /**
     * OS reinstall. It wipes the disk with no rollback, so the client must type
     * REINSTALL. They also choose the new root password: InterServer emails a
     * generated one to the ACCOUNT holder (us), never to the client, so without
     * their own password the client would be locked out of the fresh machine. On
     * success the new password is also saved on the service record. Without a saved account password, or if the API refuses, the
     * request becomes a support ticket (the password is not copied into it).
     */
    public function reinstall(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $id = (int) $service['id'];
        $template = trim((string) $request->input('template', ''));
        $rootPassword = (string) $request->input('root_password', '');

        if ($template === '') {
            return $this->back($id, null, 'Choose an operating system to reinstall.');
        }

        if (strtoupper(trim((string) $request->input('confirm', ''))) !== 'REINSTALL') {
            return $this->back($id, null, 'Type REINSTALL to confirm: reinstalling erases everything on the server.');
        }

        if ($this->kindOf($service) === self::KIND_DEDICATED) {
            return $this->reloadDedicated($request, $service, $client, $template);
        }

        if ($passwordProblem = self::rootPasswordProblem($rootPassword)) {
            return $this->back($id, null, $passwordProblem);
        }

        $templates = $this->provisioning->osTemplates($id);

        if ($templates['success'] && !in_array($template, array_column($templates['templates'] ?? [], 'file'), true)) {
            return $this->back($id, null, 'That operating system is not available for this server. Reload the page and choose again.');
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'vps.reinstall_requested',
            "OS reinstall request for service #{$id} ({$service['product_name']})",
            function () use ($id, $template, $rootPassword): array {
                $result = $this->provisioning->reinstall($id, $template, '', $rootPassword);

                if ($result['success']) {
                    $this->services->updateDetails($id, ['password' => $rootPassword]);
                }

                return $result;
            },
            fn (array $result) => "The client asked to reinstall service #{$id} ({$service['product_name']}) with {$template}, "
                . "but it could not be run through the VPS API ({$result['message']}).\n\n"
                . 'Hostname: ' . ($service['domain'] ?: $service['hostname'] ?: 'not set') . "\n"
                . 'This destroys all data on the server. Confirm with the client, then reinstall manually and send them the new root password.',
            fn (array $result) => 'OS reinstall started (' . $template . '). It takes a few minutes. Log in as root with the new password you just chose.'
        );
    }

    /**
     * OS reload on a dedicated server (Nocix). Nocix takes no root password: it sets
     * the login itself and keeps it in its portal, which the client reveals with
     * "Show login details" once the reload has completed. A reload already in
     * progress is not started twice.
     *
     * @param array<string, mixed> $service
     * @param array<string, mixed> $client
     */
    private function reloadDedicated(Request $request, array $service, array $client, string $template): Response
    {
        $id = (int) $service['id'];
        $templates = $this->provisioning->osTemplates($id);

        if ($templates['success'] && !in_array($template, array_column($templates['templates'] ?? [], 'file'), true)) {
            return $this->back($id, null, 'That operating system is not available for this server. Reload the page and choose again.');
        }

        $status = $this->provisioning->reloadStatus($id);

        if ($status['success'] && strcasecmp((string) ($status['status'] ?? ''), 'Pending') === 0) {
            return $this->back($id, null, 'An OS reload is already in progress on this server. Wait for it to finish.');
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'server.reload_requested',
            "OS reload request for service #{$id} ({$service['product_name']})",
            fn () => $this->provisioning->reinstall($id, $template),
            fn (array $result) => "The client asked to reload the OS of dedicated server #{$id} ({$service['product_name']}) with {$template}, "
                . "but it could not be run through the server provider's API ({$result['message']}).\n\n"
                . 'Primary IP: ' . ((string) ($service['dedicated_ip'] ?? '') ?: 'not set') . "\n"
                . 'This erases the server. Confirm with the client, reload it in the provider\'s portal, then send them the new login.',
            fn (array $result) => "OS reload started ({$template}). It can take a while to finish. "
                . 'When the status below says Completed, use Show login details to get the new login.'
        );
    }

    /**
     * Reveal the server login Nocix stores, after an OS reload has completed (the
     * reload sets a new one, and Nocix emails it to the account holder, not to the
     * client). Shown once on this response, sent with no-store, and never logged.
     */
    public function serverCredentials(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $id = (int) $service['id'];

        if ($this->kindOf($service) !== self::KIND_DEDICATED || ($service['status'] ?? '') !== 'active') {
            return $this->back($id, null, 'Login details are only available for an active dedicated server.');
        }

        $status = $this->provisioning->reloadStatus($id);

        if (!$status['success'] || strcasecmp((string) ($status['status'] ?? ''), 'Completed') !== 0) {
            return $this->back($id, null, 'The new login can be shown once an OS reload has completed.');
        }

        $credentials = $this->provisioning->serverCredentials($id);

        $this->activity->log(
            'client',
            (int) $client['id'],
            'server.credentials_viewed',
            'service',
            $id,
            sprintf('Client viewed the server login for service #%d: %s', $id, $credentials['success'] ? 'shown' : 'unavailable (' . $credentials['message'] . ')'),
            $request->ip()
        );

        if (!$credentials['success']) {
            return $this->back($id, null, 'The login could not be read right now (' . $credentials['message'] . '). Please open a support ticket.');
        }

        return $this->renderService($service, $client, null, null, [
            'username' => (string) ($credentials['username'] ?? ''),
            'password' => (string) ($credentials['password'] ?? ''),
        ])
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('Pragma', 'no-cache');
    }

    /** Why a chosen root password is not acceptable, or null when it is. */
    public static function rootPasswordProblem(string $password): ?string
    {
        if (strlen($password) < 10) {
            return 'Choose a new root password of at least 10 characters.';
        }

        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            return 'The new root password needs both letters and numbers.';
        }

        if (strlen($password) > 64 || preg_match('/[\s\'"\\\\]/', $password) === 1) {
            return 'The new root password must be at most 64 characters, without spaces, quotes or backslashes.';
        }

        return null;
    }

    /**
     * Reverse DNS. A VPS goes straight to the API, keyed by the specific IP
     * being changed. Dedicated hardware has no rDNS endpoint in Nocix's
     * published API at all, so for those the form opens a support ticket —
     * a real request an operator fulfils, rather than a button that appears
     * to work and quietly does nothing.
     */
    public function rdns(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        $rdns = trim((string) $request->input('rdns', ''));
        $ip = trim((string) $request->input('ip', ''));

        if ($rdns === '') {
            return $this->back((int) $service['id'], null, 'Enter the hostname the IP should resolve to.');
        }

        if ($this->kindOf($service) === self::KIND_DEDICATED) {
            return $this->openRequestTicket(
                $request,
                $service,
                $client,
                'server.rdns_requested',
                "Reverse DNS (PTR) request for service #{$service['id']} ({$service['product_name']})",
                "The client has requested a reverse DNS change on service #{$service['id']} ({$service['product_name']}).\n\n"
                    . 'IP address: ' . ($ip !== '' ? $ip : 'not specified') . "\n"
                    . "Requested PTR hostname: {$rdns}\n\n"
                    . "This server's provider has no reverse DNS API endpoint, so our team sets PTR records for it manually — we'll confirm on this ticket once the record is updated.",
                'Reverse DNS request submitted. Our team will update the PTR record and reply on your ticket.'
            );
        }

        if ($ip === '') {
            return $this->back((int) $service['id'], null, 'Choose which IP address to set reverse DNS for.');
        }

        return $this->performOrTicket(
            $request,
            $service,
            $client,
            'server.rdns_updated',
            "Client requested reverse DNS (PTR) for IP {$ip} → {$rdns} on service #{$service['id']} ({$service['product_name']})",
            fn () => $this->provisioning->setReverseDns((int) $service['id'], $rdns, $ip),
            fn (array $result) => "The PTR for {$ip} could not be set via the VPS API ({$result['message']}). Please update the record manually."
        );
    }

    /**
     * Domain Name Changer addon: renames the primary domain on a shared
     * cPanel service via the real WHM API (modifyacct), no ticket needed.
     * Gated on the addon being active — deactivating it hides the button
     * (see renderService()) and this still refuses the POST directly, since
     * a stale bookmarked form should not bypass the toggle.
     */
    public function changeDomain(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if (!$this->addons->isActive(self::DOMAIN_CHANGER_SLUG)) {
            return $this->back((int) $service['id'], null, 'The domain changer is not currently available.');
        }

        if ($this->kindOf($service) !== self::KIND_SHARED || !$this->isOnCpanelServer($service)) {
            return $this->back((int) $service['id'], null, 'Changing the primary domain is only available for shared cPanel hosting.');
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'This service must be active to change its domain.');
        }

        $newDomain = strtolower(trim((string) $request->input('new_domain', '')));

        if ($newDomain === '') {
            return $this->back((int) $service['id'], null, 'Enter the domain to switch this hosting account to.');
        }

        if (preg_match(self::DOMAIN_PATTERN, $newDomain) !== 1) {
            return $this->back((int) $service['id'], null, "\"{$newDomain}\" doesn't look like a valid domain name.");
        }

        if ($newDomain === strtolower((string) ($service['domain'] ?? ''))) {
            return $this->back((int) $service['id'], null, 'That is already this service\'s domain.');
        }

        $oldDomain = (string) ($service['domain'] ?? 'not set');
        $result = $this->provisioning->changeDomain((int) $service['id'], $newDomain);

        $this->activity->log(
            'client',
            (int) $client['id'],
            'service.domain_changed',
            'service',
            (int) $service['id'],
            sprintf(
                'Client changed the primary domain on service #%d from "%s" to "%s" — %s: %s',
                (int) $service['id'],
                $oldDomain,
                $newDomain,
                $result['success'] ? 'succeeded' : 'failed',
                $result['message']
            ),
            $request->ip()
        );

        if (!$result['success']) {
            return $this->back((int) $service['id'], null, $result['message']);
        }

        return $this->back((int) $service['id'], "Primary domain changed to {$newDomain}.");
    }

    /**
     * Changes the cPanel password for a shared-hosting service.
     *
     * The live WHM passwd call can be slow, so the request never blocks on
     * it: this validates the submission, hands the work to a
     * ChangeServicePasswordJob on the queue, and returns immediately. The
     * worker emails the client the exact outcome (success, or the precise
     * failure reason) when it finishes.
     */
    public function changePassword(Request $request, array $params): Response
    {
        [$service, $client, $denied] = $this->ownedService($params);

        if ($denied !== null) {
            return $denied;
        }

        if ($service['status'] !== 'active') {
            return $this->back((int) $service['id'], null, 'This service must be active to change its password.');
        }

        if (!$this->isOnCpanelServer($service)) {
            return $this->back((int) $service['id'], null, 'Password changes are only available for cPanel hosting accounts.');
        }

        $newPassword = (string) $request->input('new_password', '');
        $confirm = (string) $request->input('confirm_password', '');

        if (strlen($newPassword) < 8) {
            return $this->back((int) $service['id'], null, 'The new password must be at least 8 characters long.');
        }

        if ($newPassword !== $confirm) {
            return $this->back((int) $service['id'], null, 'The password confirmation does not match.');
        }

        $this->activity->log(
            'client',
            (int) $client['id'],
            'service.password_change_queued',
            'service',
            (int) $service['id'],
            "Client queued a password change for service #{$service['id']} ({$service['product_name']})",
            $request->ip()
        );

        \CodeVault\Support\App::container()
            ->make(\CodeVault\Queue\QueueInterface::class)
            ->push(new ChangeServicePasswordJob((int) $service['id'], $newPassword));

        return $this->back(
            (int) $service['id'],
            'Password change is running in the background — you\'ll receive an email with the outcome.'
        );
    }

    /**
     * Opens a support ticket for an action the vendor API cannot perform
     * unattended, logs it, and returns the client to the service page.
     *
     * @param array<string, mixed> $service
     * @param array<string, mixed> $client
     */
    /**
     * Config-gap failures (a credential the ADMIN must save, e.g. the
     * InterServer account password) carry an `adminFix` marker from the
     * module. Those tickets get a subject tag so triage sees "this is a
     * setup problem I can fix in one minute", not "another manual job".
     * Pure static so the scenario can verify the tagging without a
     * controller + database.
     *
     * @param array<string, mixed> $result
     */
    public static function ticketSubjectWithAdminFix(string $subject, array $result): string
    {
        return !empty($result['adminFix']) ? '[Setup needed] ' . $subject : $subject;
    }

    private function openRequestTicket(
        Request $request,
        array $service,
        array $client,
        string $activityAction,
        string $subject,
        string $body,
        string $confirmation
    ): Response {
        $departments = $this->departments->all();

        if ($departments === []) {
            return $this->back((int) $service['id'], null, 'No support department is configured — please contact us directly.');
        }

        // The body below becomes the CLIENT's own ticket opening post — the
        // client reads every word, and module/API failure messages routinely
        // name the upstream provider. Reseller stores are white-labelled, so
        // scrub provider names here regardless of which action built $body.
        $body = WhiteLabel::text($body);

        $ticketId = $this->tickets->open(
            (int) $client['id'],
            (string) $client['email'],
            (int) $departments[0]['id'],
            $subject,
            trim((string) $client['first_name'] . ' ' . (string) $client['last_name']),
            $body,
            // These tickets are raised *by* an action on this service, so the
            // link is certain — it costs nothing to carry it onto the ticket
            // and it saves staff identifying the service from the body text.
            (int) $service['id']
        );

        $this->activity->log(
            'client',
            (int) $client['id'],
            $activityAction,
            'service',
            (int) $service['id'],
            "Opened ticket #{$ticketId} for service #{$service['id']}: {$subject}",
            $request->ip()
        );

        return $this->back((int) $service['id'], $confirmation . " (Ticket #{$ticketId})");
    }

    /**
     * Runs a provisioning action against the vendor API and, when the API
     * cannot perform it (module lacks the feature or the service cannot be
     * resolved at the provider), funnels the request into a support ticket
     * instead of dropping it with an error. The client's intent is never
     * lost — either the action happens, or a staff member takes it over.
     *
     * @param array<string, mixed> $service
     * @param array<string, mixed> $client
     * @param callable(): array{success: bool, message: string, ...} $perform
     * @param callable(array<string, mixed>): string $failureMessage
     * @param callable(array<string, mixed>): string|null $successMessage
     */
    private function performOrTicket(
        Request $request,
        array $service,
        array $client,
        string $activityAction,
        string $subject,
        callable $perform,
        callable $failureMessage,
        ?callable $successMessage = null
    ): Response {
        $result = $perform();

        $this->activity->log(
            'client',
            (int) $client['id'],
            $activityAction,
            'service',
            (int) $service['id'],
            sprintf(
                'Client action on service #%d — %s: %s',
                (int) $service['id'],
                $result['success'] ? 'accepted' : 'rejected',
                $result['message']
            ),
            $request->ip()
        );

        if ($result['success']) {
            return $this->back(
                (int) $service['id'],
                $successMessage !== null ? $successMessage($result) : WhiteLabel::text((string) $result['message'])
            );
        }

        // The provider answered and explained why it will not do this (the VPS is not
        // running, backups are disabled for its type, the snapshot limit is reached).
        // Staff cannot make that succeed either, so the client is told why instead of
        // a ticket being opened. The provider is not named: reseller stores are
        // white-labelled.
        if (!empty($result['refused']) && trim((string) ($result['providerMessage'] ?? '')) !== '') {
            return $this->back(
                (int) $service['id'],
                null,
                'The server could not do this right now: ' . WhiteLabel::text(trim((string) $result['providerMessage']))
            );
        }

        return $this->openRequestTicket(
            $request,
            $service,
            $client,
            $activityAction . '_ticket',
            self::ticketSubjectWithAdminFix($subject, $result),
            $failureMessage($result),
            'Your request has been opened as a support ticket — we\'ll take it from here.'
        );
    }

    /**
     * Which management surface this service gets. Keyed off the assigned
     * server's module first — that is a fact about what actually runs the
     * service — and only falls back to product-name matching when a service
     * has no server attached. The name-only heuristic this replaced would
     * classify a shared plan called "Cloud Hosting" as a VPS and show it
     * power controls it has no way to honour.
     *
     * @param array<string, mixed> $service
     */
    private function kindOf(array $service): string
    {
        $slug = strtolower((string) $this->moduleSlugFor($service));

        if ($slug !== '') {
            if (str_contains($slug, 'dedicated') || str_contains($slug, 'nocix')) {
                return self::KIND_DEDICATED;
            }

            if (str_contains($slug, 'vps')) {
                return self::KIND_VPS;
            }

            if (str_contains($slug, 'cpanel') || str_contains($slug, 'panel')) {
                return self::KIND_SHARED;
            }
        }

        $name = strtolower((string) ($service['product_name'] ?? ''));

        if (str_contains($name, 'dedicated') || str_starts_with($name, 'ds-') || str_starts_with($name, 'ids-')) {
            return self::KIND_DEDICATED;
        }

        if (str_contains($name, 'vps') || str_contains($name, 'virtual server')) {
            return self::KIND_VPS;
        }

        return self::KIND_SHARED;
    }

    /** @param array<string, mixed> $service */
    private function moduleSlugFor(array $service): ?string
    {
        if (($service['server_id'] ?? null) === null) {
            return null;
        }

        $server = $this->servers->find((int) $service['server_id']);

        return $server === null ? null : (string) ($server['module_slug'] ?? '');
    }

    /**
     * Assembles the page. Remote reads are attempted only for an active
     * service on a module that supports them, and a failure degrades to "not
     * reported" in the view rather than a fabricated default.
     *
     * @param array<string, mixed> $service
     * @param array<string, mixed> $client
     */
    private function renderService(array $service, array $client, ?string $message, ?string $error, ?array $serverLogin = null): Response
    {
        $id = (int) $service['id'];
        $kind = $this->kindOf($service);
        $isActive = $service['status'] === 'active';
        $currency = $this->currency->resolveForClient($client);

        $usage = $isActive ? $this->provisioning->usage($id) : null;
        $remote = [];
        $reverseDns = [];
        $backups = [];
        $osTemplates = [];

        // Whether the VPS answers through the provider API at all. When it does not
        // (not linked to a machine yet, or the API is down), the page says so, so the
        // buttons below are not mistaken for live controls.
        $vpsControl = null;

        if ($isActive && $kind === self::KIND_VPS) {
            $info = $this->provisioning->remoteInfo($id);
            $remote = $info['success'] ? ($info['info'] ?? []) : [];
            $vpsControl = ['live' => (bool) $info['success']];

            $ptr = $this->provisioning->reverseDnsEntries($id);
            $reverseDns = $ptr['success'] ? ($ptr['ips'] ?? []) : [];

            $backupList = $this->provisioning->listBackups($id);
            $backups = $backupList['success'] ? ($backupList['backups'] ?? []) : [];

            $templates = $this->provisioning->osTemplates($id);
            $osTemplates = $templates['success'] ? ($templates['templates'] ?? []) : [];
        }

        // Dedicated (Nocix): restart and OS reload. "Live" means WHMP knows which
        // Nocix service this is (linked, numeric username, or matched by IP).
        $dedicatedControl = null;

        if ($isActive && $kind === self::KIND_DEDICATED) {
            $link = $this->provisioning->remoteLink($id);
            $live = is_array($link) && ($link['ref'] ?? null) !== null;
            $templates = $live ? $this->provisioning->osTemplates($id) : ['success' => false];
            $osTemplates = $templates['success'] ? ($templates['templates'] ?? []) : [];
            $reload = $live ? $this->provisioning->reloadStatus($id) : ['success' => false];

            $dedicatedControl = [
                'live' => $live,
                'reloadStatus' => $reload['success'] ? ($reload['status'] ?? null) : null,
            ];
        }

        return $this->page('billing.client-service-show', [
            'service' => $service,
            'kind' => $kind,
            'usage' => $usage,
            'remote' => $remote,
            'reverseDns' => $reverseDns,
            'backups' => $backups,
            'osTemplates' => $osTemplates,
            'vpsControl' => $vpsControl,
            'dedicatedControl' => $dedicatedControl,
            'serverLogin' => $serverLogin,
            'cpanelToolsAvailable' => $this->isOnCpanelServer($service),
            'domainChangerAvailable' => $this->isOnCpanelServer($service) && $this->addons->isActive(self::DOMAIN_CHANGER_SLUG),
            'usernameChanger' => $this->usernameChangerFor($id, $client),
            'currency' => $currency,
            // services.amount is written once at checkout via
            // CheckoutService::buildOrder(), which locks currency through
            // denominateFor() — the figure is already in the client's own
            // currency, not base currency, and has no per-row exchange rate
            // (services carries no currency_id/currency_rate columns at all).
            // Passing it through format()/rateFor() here re-multiplies an
            // already-denominated amount by today's live rate: the same
            // service that reads correctly on its own invoice as ₦41,397.17
            // rendered here as ₦62,095,750.00. Show it raw, matching every
            // other services.amount display in the app (admin service list,
            // admin service page, client detail page) — see the identical
            // note on the client dashboard's services widget.
            'formattedAmount' => ($currency['symbol'] ?? '$') . number_format((float) ($service['amount'] ?? 0), 2),
            'pendingCancellation' => $this->cancellations->findPendingForService($id),
            'addonCount' => count($this->services->addonsFor($id)),
            'message' => $message,
            'error' => $error,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null, 2: Response|null}
     */
    /**
     * The cPanel Username Changer banner/modal data, or null when it must not
     * show (add-on off, not a cPanel service, policy says no). Resolved from the
     * container rather than injected so this controller's constructor — built
     * by hand in tests — is unchanged, and any failure only hides the banner.
     *
     * @param array<string, mixed> $client
     * @return array<string, mixed>|null
     */
    private function usernameChangerFor(int $serviceId, array $client): ?array
    {
        try {
            return \CodeVault\Support\App::container()
                ->make(\CodeVault\UsernameChanger\ClientUsernameController::class)
                ->bannerFor($serviceId, $client);
        } catch (\Throwable) {
            return null;
        }
    }

    private function ownedService(array $params): array
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return [null, null, Response::redirect('/client/login')];
        }

        $service = $this->services->find((int) $params['id']);

        if ($service === null || (int) $service['client_id'] !== (int) $client['id']) {
            return [null, null, Response::html('404 Not Found', 404)];
        }

        return [$service, $client, null];
    }

    private function back(int $serviceId, ?string $message = null, ?string $error = null): Response
    {
        // Toasts are read by the client; module messages interpolated into
        // them ("Nocix has no stored login…") must come out white-labelled.
        $message = $message !== null ? WhiteLabel::text($message) : null;
        $error = $error !== null ? WhiteLabel::text($error) : null;

        $query = $message !== null
            ? '?msg=' . urlencode($message)
            : ($error !== null ? '?err=' . urlencode($error) : '');

        return Response::redirect("/client/services/{$serviceId}{$query}");
    }

    /** @param array<string, mixed> $service */
    private function isOnCpanelServer(array $service): bool
    {
        return (string) $this->moduleSlugFor($service) === 'cpanel';
    }

    private function page(string $template, array $data): Response
    {
        $content = $this->view->render($template, $data);

        return Response::html($this->view->render('layouts.client', [
            'title' => 'My Services',
            'content' => $content,
        ]));
    }
}
