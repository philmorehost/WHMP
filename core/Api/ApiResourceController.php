<?php

declare(strict_types=1);

namespace CodeVault\Api;

use CodeVault\Billing\InvoiceRepository;
use CodeVault\Billing\ServiceRepository;
use CodeVault\Billing\TransactionRepository;
use CodeVault\Clients\ClientRepository;
use CodeVault\Domains\DomainRepository;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Support\TicketRepository;
use CodeVault\Support\TicketService;

/**
 * The external REST API (blueprint §3 — WHMCS-parity "300+ actions" is
 * aspirational; this is the real, working core). Every route under
 * /api/* authenticates via ApiAuthenticator (Bearer key.secret) and
 * checks the requested scope before doing work. The CSRF exemption for
 * /api/* already exists in Kernel::requiresCsrfCheck() because Bearer
 * auth replaces the session credential.
 *
 * Response shape is the frozen ApiResponse envelope: {status, data} on
 * success, {status, message, code} on error.
 */
final class ApiResourceController
{
    public function __construct(
        private readonly ApiAuthenticator $auth,
        private readonly ClientRepository $clients,
        private readonly InvoiceRepository $invoices,
        private readonly ServiceRepository $services,
        private readonly DomainRepository $domains,
        private readonly TicketRepository $tickets,
        private readonly TransactionRepository $transactions,
        private readonly TicketService $ticketService,
        private readonly \CodeVault\Reseller\ResellerStoreRepository $stores,
        private readonly \CodeVault\Reseller\ResellerLedgerService $ledger
    ) {
    }

    /**
     * The reseller context behind a client-owned API credential: the client's
     * resellers row and its ledger account, or null when the key belongs to
     * staff / the client runs no store.
     *
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>} [store, account]
     */
    private function resellerContext(\CodeVault\Api\ApiCredential $credential): array
    {
        $clientId = $credential->clientId();

        if ($clientId === null || $clientId <= 0) {
            return [null, null];
        }

        $store = $this->stores->forClient($clientId);

        if ($store === null) {
            return [null, null];
        }

        return [$store, $this->ledger->accountFor((int) $store['id'])];
    }

    /**
     * Prefund gate: a reseller in Prefund Wallet Mode with a balance at or
     * below zero has used up their prepaid funds — wholesale consumption would
     * otherwise silently sink their account into arrears the platform cannot
     * see (their customers pay THEM). WRITE endpoints return 402 with an
     * actionable message; reads stay open so their own platform keeps working.
     *
     * @return \CodeVault\Api\ApiResponse|null the error response, or null to proceed
     */
    private function prefundGuard(\CodeVault\Api\ApiCredential $credential): ?Response
    {
        [, $account] = $this->resellerContext($credential);

        if ($account !== null && !empty($account['prefund_blocked'])) {
            return ApiResponse::error(
                'Your prefund wallet balance has run out. Add funds from your reseller account page or top up with us directly; API writes resume the moment the wallet is credited.',
                'PREFUND_EXHAUSTED',
                402,
                ['balance' => (float) ($account['balance_base'] ?? 0.0)]
            );
        }

        return null;
    }

    /**
     * GET /api/reseller/wallet — the calling reseller's prefund wallet.
     *
     * The one account endpoint a reseller key can read (reseller.read): their
     * own platform shows its own wallet balance and, critically, `blocked` —
     * the flag that says API writes will be refused until they top up. Portal
     * resellers get their mode + account figures too; nothing here exposes
     * anyone else's data.
     *
     * @return \CodeVault\Response
     */
    public function resellerWallet(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'reseller.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        [, $account] = $this->resellerContext($credential);

        if ($account === null) {
            return ApiResponse::error('This API key is not linked to a reseller account.', 'NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'billing_mode' => (string) ($account['billing_mode'] ?? 'portal'),
            'currency' => (string) ($account['currency_code'] ?? ''),
            'balance' => (float) ($account['balance'] ?? 0.0),
            'balance_base' => (float) ($account['balance_base'] ?? 0.0),
            'withdrawable' => (float) ($account['withdrawable'] ?? 0.0),
            'withdrawable_base' => (float) ($account['withdrawable_base'] ?? 0.0),
            'in_arrears' => (bool) ($account['in_arrears'] ?? false),
            'blocked' => (bool) ($account['prefund_blocked'] ?? false),
            'note' => !empty($account['prefund_blocked'])
                ? 'Writes are refused (HTTP 402 PREFUND_EXHAUSTED) until the wallet is topped up.'
                : (($account['billing_mode'] ?? '') === 'prefund'
                    ? 'Costs draw this balance down; add funds before it reaches zero.'
                    : 'Portal billing: retail receipts accrue here and payouts draw on them.'),
        ]);
    }

    /** GET /api/clients — list clients (paginated). */
    public function clients(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'clients.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $search = trim((string) $request->query('search', ''));

        $pagination = $this->clients->paginate($search, $page, $perPage);
        $pagination['data'] = ApiSanitizer::clientRows($pagination['data'] ?? []);

        return ApiResponse::success($pagination);
    }

    /** GET /api/clients/{id} — one client. */
    public function client(Request $request, array $params): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'clients.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $client = $this->clients->find((int) $params['id']);

        if ($client === null) {
            return ApiResponse::error('Client not found.', 'NOT_FOUND', 404);
        }

        return ApiResponse::success(['client' => ApiSanitizer::client($client)]);
    }

    /** GET /api/invoices — list invoices (paginated, optional status filter). */
    public function invoices(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'invoices.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $status = trim((string) $request->query('status', ''));
        $status = in_array($status, ['unpaid', 'paid', 'cancelled', 'refunded'], true) ? $status : null;

        return ApiResponse::success($this->invoices->paginate($status, $page, $perPage));
    }

    /** GET /api/invoices/{id} — one invoice with line items + transactions. */
    public function invoice(Request $request, array $params): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'invoices.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $invoice = $this->invoices->find((int) $params['id']);

        if ($invoice === null) {
            return ApiResponse::error('Invoice not found.', 'NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'invoice' => $invoice,
            'items' => $this->invoices->items((int) $invoice['id']),
            'transactions' => $this->transactions->forInvoice((int) $invoice['id']),
        ]);
    }

    /** GET /api/services — list services (paginated, optional status). */
    public function services(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'services.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $status = trim((string) $request->query('status', ''));
        $status = $status !== '' ? $status : null;

        $pagination = $this->services->paginate($status, $page, $perPage);
        $pagination['data'] = ApiSanitizer::serviceRows($pagination['data'] ?? []);

        return ApiResponse::success($pagination);
    }

    /** GET /api/domains — list domains (paginated). */
    public function domains(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'domains.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $db = \CodeVault\Support\App::container()->make(\CodeVault\Database::class);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $offset = ($page - 1) * $perPage;

        $total = (int) ($db->selectOne('SELECT COUNT(*) AS c FROM domains')['c'] ?? 0);
        $rows = $db->select('SELECT * FROM domains ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset);

        return ApiResponse::success(['data' => $rows, 'total' => $total, 'page' => $page, 'perPage' => $perPage]);
    }

    /** GET /api/tickets — list tickets (paginated). */
    public function tickets(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'tickets.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));

        return ApiResponse::success($this->tickets->paginate([], $page, $perPage));
    }

    /** POST /api/tickets/{id}/reply — add a reply to a ticket (write scope). */
    public function replyToTicket(Request $request, array $params): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'tickets.write');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        if ($blocked = $this->prefundGuard($credential)) {
            return $blocked;
        }

        $ticket = $this->tickets->find((int) $params['id']);

        if ($ticket === null) {
            return ApiResponse::error('Ticket not found.', 'NOT_FOUND', 404);
        }

        $message = trim((string) $request->input('message', ''));

        if ($message === '') {
            return ApiResponse::error('Message is required.', 'VALIDATION_ERROR', 422);
        }

        $replyId = $this->ticketService->reply(
            (int) $ticket['id'],
            'admin',
            null, // API acts on behalf of staff, not a specific admin account
            'API',
            $message
        );

        return ApiResponse::success(['reply_id' => $replyId], 201);
    }

    /** POST /api/invoices — create an invoice from line items (write scope). */
    public function createInvoice(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'invoices.write');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        if ($blocked = $this->prefundGuard($credential)) {
            return $blocked;
        }

        $clientId = (int) $request->input('client_id', 0);
        $items = $request->input('items');

        if ($clientId <= 0 || !is_array($items) || $items === []) {
            return ApiResponse::error('client_id and items[] are required.', 'VALIDATION_ERROR', 422);
        }

        if ($this->clients->find($clientId) === null) {
            return ApiResponse::error('Client not found.', 'NOT_FOUND', 404);
        }

        $cleanItems = [];
        foreach ($items as $item) {
            $description = trim((string) ($item['description'] ?? ''));
            $amount = (float) ($item['amount'] ?? 0);

            if ($description !== '' && $amount > 0) {
                $cleanItems[] = ['description' => $description, 'amount' => $amount];
            }
        }

        if ($cleanItems === []) {
            return ApiResponse::error('At least one valid item is required.', 'VALIDATION_ERROR', 422);
        }

        $currency = \CodeVault\Support\App::container()->make(\CodeVault\Billing\CurrencyService::class);
        $client = $this->clients->find($clientId);
        $lock = $currency->denominateFor($client);

        $invoiceId = $this->invoices->createFromItems($clientId, $cleanItems, $lock['currency_id'], $lock['currency_rate']);

        return ApiResponse::success(['invoice_id' => $invoiceId], 201);
    }

    /**
     * GET /api/reseller/pricing — the reseller catalogue, at list and reseller prices.
     *
     * This is the only endpoint a reseller key can reach (see
     * ResellerCredentialService::SCOPES — every other scope in the catalog reads
     * install-wide data). It answers one question: "what does a product or TLD
     * cost me, after my reseller discount?"
     *
     * Two things the response deliberately makes explicit, because getting
     * either wrong is how a reseller quotes a wildly wrong number:
     *
     * - `currency` names the currency the figures are IN. Catalogue prices are
     *   the amounts an admin typed into the pricing fields, which are in the
     *   designated pricing currency — not necessarily USD, and not the calling
     *   client's currency. A bare number invites it to be read as dollars.
     * - Every price is an object: `list`, `discount_percent`, `reseller`. The
     *   discount is shown per line, so a reseller (or a test) can verify the
     *   arithmetic instead of trusting a single figure.
     */
    public function resellerPricing(Request $request): Response
    {
        try {
            $credential = $this->auth->authenticate($request);
            $this->auth->authorize($credential, 'reseller.read');
        } catch (ApiAuthException $e) {
            return ApiResponse::error($e->getMessage(), 'UNAUTHORIZED', 401);
        }

        $container = \CodeVault\Support\App::container();
        $pricing = $container->make(\CodeVault\Reseller\ResellerPricing::class);
        $settings = $container->make(\CodeVault\Reseller\ResellerSettings::class);
        $currency = $container->make(\CodeVault\Billing\CurrencyRepository::class)->pricing();

        // A sub-reseller (a customer of another reseller's store) buys at that
        // store's retail prices, so that is the price list their key returns —
        // never our discounted catalogue, which would undercut the upline.
        $upline = null;

        try {
            $owner = $container->make(\CodeVault\Database::class)->selectOne(
                'SELECT c.id, c.reseller_id FROM api_credentials ac JOIN clients c ON c.id = ac.client_id WHERE ac.id = ? LIMIT 1',
                [$credential->id]
            );
            $uplineId = (int) ($owner['reseller_id'] ?? 0);

            if ($uplineId > 0) {
                $found = $container->make(\CodeVault\Reseller\ResellerStoreRepository::class)->find($uplineId);
                $upline = $found !== null && (int) $found['client_id'] !== (int) $owner['id'] ? $found : null;
            }
        } catch (\Throwable) {
            $upline = null;
        }

        if ($upline !== null) {
            $retail = $container->make(\CodeVault\Reseller\ResellerRetailPricing::class);

            return ApiResponse::success([
                'discounts' => ['service' => 0.0, 'domain' => 0.0],
                'priced_by' => 'upline',
                'currency' => [
                    'code' => (string) $currency['code'],
                    'symbol' => (string) $currency['symbol'],
                    'note' => 'All figures are your provider\'s prices in this currency.',
                ],
                'services' => $retail->wholesaleServices($upline),
                'domains' => $retail->wholesaleDomains($upline),
            ]);
        }

        return ApiResponse::success([
            'discounts' => $settings->all(),
            'currency' => [
                'code' => (string) $currency['code'],
                'symbol' => (string) $currency['symbol'],
                'note' => 'All figures are catalogue prices in this currency.',
            ],
            'services' => $pricing->serviceCatalogue(),
            'domains' => $pricing->domainCatalogue(),
        ]);
    }
}
