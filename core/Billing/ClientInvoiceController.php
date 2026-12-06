<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Clients\ClientAuthGuard;
use CodeVault\Pdf\InvoicePdfBuilder;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Settings\SettingsRepository;
use CodeVault\View;

final class ClientInvoiceController
{
    public function __construct(
        private readonly ClientAuthGuard $guard,
        private readonly View $view,
        private readonly InvoiceRepository $invoices,
        private readonly TransactionRepository $transactions,
        private readonly PaymentGatewayRepository $gateways,
        private readonly ClientCreditRepository $credit,
        private readonly CreditService $creditService,
        private readonly CurrencyService $currency,
        private readonly InvoicePdfBuilder $pdf,
        private readonly SettingsRepository $settings,
        private readonly BillableItemRepository $billableItems
    ) {
    }

    public function index(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(6, min(60, (int) $request->query('per_page', 12)));
        $status = trim((string) $request->query('status', ''));
        $statusFilter = in_array($status, ['unpaid', 'paid', 'cancelled', 'refunded'], true) ? $status : null;

        $pagination = $this->paginateForClient((int) $client['id'], $statusFilter, $page, $perPage);
        $this->attachCurrencies($pagination['data']);

        return $this->page('billing.client-invoices-index', [
            'pagination' => $pagination,
            'invoices' => $pagination['data'],
            'statusFilter' => $statusFilter ?? '',
            'counts' => $this->clientStatusCounts((int) $client['id']),
            'currencyService' => $this->currency,
            // Used for invoices that never locked a currency, so they render
            // in this client's own currency rather than the system default.
            'clientCurrency' => $this->currency->resolveForClient($client),
            // Ad-hoc charges not yet rolled into an invoice — the client may
            // withdraw one here before it is billed.
            'billableItems' => $this->billableItems->pendingForClient((int) $client['id']),
            'billableCancelled' => $request->query('billable_cancelled') === '1',
            'billableError' => $request->query('billable_error') === '1',
        ]);
    }

    /**
     * Live data endpoint for the client's invoice list — powers 0-second tab
     * switching (every status tab's fragment is prefetched by app.js on page
     * load and swapped from memory on click) and the free search box, with no
     * page reload. Strictly scoped to the session client: the queries here
     * can never return another customer's invoice. The fragment is rendered
     * by the same partial the page itself uses, so swapped markup is
     * identical to a server-rendered page.
     */
    public function data(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return (new Response((string) json_encode(['success' => false, 'message' => 'Please sign in to view your invoices.']), 401))
                ->withHeader('Content-Type', 'application/json');
        }

        $status = trim((string) $request->query('status', ''));
        $statusFilter = in_array($status, ['unpaid', 'paid', 'cancelled', 'refunded'], true) ? $status : null;
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) > 100) {
            $q = mb_substr($q, 0, 100);
        }
        $page = max(1, (int) $request->query('page', 1));

        $pagination = $this->paginateForClient((int) $client['id'], $statusFilter, $page, 12, $q);
        $this->attachCurrencies($pagination['data']);

        $html = $this->view->render('billing.client-invoice-listing', [
            'pagination' => $pagination,
            'invoices' => $pagination['data'],
            'statusFilter' => $statusFilter ?? '',
            'counts' => $this->clientStatusCounts((int) $client['id']),
            'currencyService' => $this->currency,
            'clientCurrency' => $this->currency->resolveForClient($client),
        ]);

        return Response::json([
            'success' => true,
            'html' => $html,
            'counts' => $this->clientStatusCounts((int) $client['id']),
            'total' => $pagination['total'],
            'page' => $pagination['page'],
            'perPage' => $pagination['perPage'],
        ]);
    }

    /** Currency rows resolved in place — shared by the page render and the live endpoint. */
    private function attachCurrencies(array &$invoices): void
    {
        foreach ($invoices as &$invoice) {
            $invoice['currency'] = $this->currency->resolveLocked($invoice['currency_id'] !== null ? (int) $invoice['currency_id'] : null);
        }
        unset($invoice);
    }

    /**
     * Tab counts for the signed-in client's own invoices: All / Unpaid / Paid
     * / Cancelled / Refunded — one grouped query, scoped to client_id.
     *
     * @return array{all: int, unpaid: int, paid: int, cancelled: int, refunded: int}
     */
    private function clientStatusCounts(int $clientId): array
    {
        $db = \CodeVault\Support\App::container()->make(\CodeVault\Database::class);
        $rows = $db->select('SELECT status, COUNT(*) AS c FROM invoices WHERE client_id = ? GROUP BY status', [$clientId]);

        $counts = ['all' => 0, 'unpaid' => 0, 'paid' => 0, 'cancelled' => 0, 'refunded' => 0];
        foreach ($rows as $row) {
            $key = (string) $row['status'];
            if (array_key_exists($key, $counts)) {
                $counts[$key] = (int) $row['c'];
            }
            $counts['all'] += (int) $row['c'];
        }

        return $counts;
    }

    private function paginateForClient(int $clientId, ?string $status, int $page, int $perPage, string $q = ''): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = 'WHERE client_id = ?';
        $bindings = [$clientId];

        if ($status !== null) {
            $where .= ' AND status = ?';
            $bindings[] = $status;
        }

        // Free search over the client's OWN invoices — any word or number
        // ("3545", "INV-3545", "#3545", an amount, a status word) matches
        // across the invoice id, the total and the status. Same rule as the
        // admin live search, minus the other clients' columns.
        if ($q !== '') {
            $q = trim($q);
            $like = '%' . $q . '%';
            $numericId = null;
            if (preg_match('/^(?:inv[\s.-]*|#)(\d+)$/i', $q, $m) === 1) {
                $numericId = $m[1];
            } elseif (ctype_digit($q)) {
                $numericId = $q;
            }

            $where .= ' AND (CAST(id AS CHAR) LIKE ? OR CAST(total AS CHAR) LIKE ? OR status LIKE ?' . ($numericId !== null ? ' OR id = ?' : '') . ')';
            for ($i = 0; $i < 3; $i++) {
                $bindings[] = $like;
            }
            if ($numericId !== null) {
                $bindings[] = (int) $numericId;
            }
        }

        $db = \CodeVault\Support\App::container()->make(\CodeVault\Database::class);
        $totalRow = $db->selectOne("SELECT COUNT(*) AS c FROM invoices {$where}", $bindings);
        $total = (int) ($totalRow['c'] ?? 0);

        $data = $db->select(
            "SELECT * FROM invoices {$where} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}",
            $bindings
        );

        return ['data' => $data, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /**
     * A client withdrawing their own pending ad-hoc charge before it is
     * invoiced. Scoped to the session client — an id belonging to anyone else
     * is a 404, exactly like the other client invoice actions.
     */
    public function cancelBillable(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $id = (int) $params['id'];
        $item = $this->billableItems->find($id);

        if ($item === null || (int) $item['client_id'] !== (int) $client['id']) {
            return Response::html('404 Not Found', 404);
        }

        // cancel() only transitions a still-'pending' row, so a charge that has
        // already been invoiced (or was already cancelled) can't be withdrawn —
        // it stays on the invoice it was billed on.
        $cancelled = $this->billableItems->cancel($id, 'client', 'Cancelled by client');

        return Response::redirect('/client/invoices?' . ($cancelled ? 'billable_cancelled=1' : 'billable_error=1'));
    }

    public function show(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $invoice = $this->invoices->find((int) $params['id']);

        if ($invoice === null || (int) $invoice['client_id'] !== (int) $client['id']) {
            return Response::html('404 Not Found', 404);
        }

        $currencyId = $invoice['currency_id'] !== null ? (int) $invoice['currency_id'] : null;

        // BlockPayne card: the accepted-coin lists are synced live from the
        // API (both rails, cached ~10 min and shared with the admin card) so
        // the client sees exactly what BlockPayne accepts right now — never
        // a hardcoded coin list. Best-effort by design: any failure renders
        // the card with its generic copy, never blocks the invoice page.
        $blockpayneCoins = null;
        foreach ($this->gateways->allEnabledForClient($client) as $enabledGateway) {
            if (($enabledGateway['slug'] ?? '') !== 'blockpayne') {
                continue;
            }

            $gatewayConfig = json_decode((string) ($enabledGateway['config'] ?? '{}'), true) ?: [];
            if (trim((string) ($gatewayConfig['api_key'] ?? '')) === '') {
                break;
            }

            try {
                $blockpayne = \CodeVault\Support\App::container()->make(BlockPayneGateway::class);
                if ($blockpayne instanceof BlockPayneGateway) {
                    $blockpayneCoins = $blockpayne->activeCoins($gatewayConfig);
                    // The coin the processed rail will ACTUALLY pin on this
                    // capture (preferred coin if still active, else the first
                    // active processed coin) — the card shows the buyer the
                    // same coin the charge will use.
                    if (is_array($blockpayneCoins)) {
                        $blockpayneCoins['preferred_now'] = $blockpayne->resolveProcessedCoin($gatewayConfig);
                    }
                }
            } catch (\Throwable) {
                $blockpayneCoins = null;
            }
            break;
        }

        return $this->page('billing.client-invoice-show', [
            'invoice' => $invoice,
            'client' => $client,
            'items' => $this->invoices->items((int) $invoice['id']),
            'transactions' => $this->transactions->forInvoice((int) $invoice['id']),
            // Reseller customers only see gateways the admin left enabled for resellers;
            // the platform's own clients see every enabled gateway.
            'gateways' => $this->gateways->allEnabledForClient($client),
            // Auto-synced BlockPayne coin lists (null when BlockPayne is not
            // on the page, unconfigured, or the API is unreachable).
            'blockpayneCoins' => $blockpayneCoins,
            'creditBalance' => $this->credit->balance((int) $client['id']),
            // An invoice that locked a currency displays in it. One that never
            // locked (imported, or created before locking existed) is shown in
            // the client's own currency — resolveLocked() would fall back to
            // the system default and print "$" against a naira amount.
            // currency_rate is 1.0 on those rows, so nothing is converted.
            'currency' => $currencyId !== null
                ? $this->currency->resolveLocked($currencyId)
                : $this->currency->resolveForClient($client),
            // The client's own currency (not the invoice's locked currency) is needed
            // to display the wallet balance correctly — the two differ when the invoice
            // was created in a non-default currency but the client's preference is NGN.
            'clientCurrency' => $this->currency->resolveForClient($client),
            'paymentStatus' => $request->query('payment'),
            'companyName' => (string) ($this->settings->get('company.name') ?? 'Your Company'),
            'companyEmail' => (string) ($this->settings->get('company.email') ?? 'billing@example.com'),
            'companyDept' => (string) ($this->settings->get('company.billing_dept') ?? 'Payments Dept.'),
        ]);
    }

    public function downloadPdf(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $invoice = $this->invoices->find((int) $params['id']);

        if ($invoice === null || (int) $invoice['client_id'] !== (int) $client['id']) {
            return Response::html('404 Not Found', 404);
        }

        $bytes = $this->pdf->build($invoice, $this->invoices->items((int) $invoice['id']), $client);

        return (new Response($bytes, 200))
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', "inline; filename=\"invoice-INV-{$invoice['id']}.pdf\"")
            ->withHeader('Content-Length', (string) strlen($bytes));
    }

    public function applyCredit(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $amountInput = $request->input('amount');
        $amount = $amountInput !== null && $amountInput !== '' ? (float) $amountInput : null;

        $this->creditService->applyToInvoice((int) $client['id'], (int) $params['id'], $amount);

        return Response::redirect("/client/invoices/{$params['id']}");
    }

    public function cancel(Request $request, array $params): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $invoice = $this->invoices->find((int) $params['id']);

        if ($invoice !== null && (int) $invoice['client_id'] === (int) $client['id'] && $invoice['status'] === 'unpaid') {
            $this->invoices->markCancelled((int) $invoice['id']);
        }

        return Response::redirect("/client/invoices/" . (int) $params['id']);
    }

    public function addFundsForm(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $balance = $this->credit->balance((int) $client['id']);
        $currency = $this->currency->resolveForClient($client);
        $limits = $this->depositLimits($currency);

        return $this->page('billing.client-add-funds', [
            'creditBalance' => $balance,
            'currency' => $currency,
            // Resolved here rather than read off $currency in the template, so
            // the view cannot pick up a base currency whose row still carries a
            // rate above 1 and render the wallet balance multiplied by it.
            'currencyRate' => $this->currency->rateFor($currency),
            'minDeposit' => $limits['min'],
            'maxDeposit' => $limits['max'],
            'error' => $request->query('error'),
        ]);
    }

    /**
     * The configured deposit bounds expressed in the currency the client is
     * actually typing into the form.
     *
     * The settings are stored in the base currency, like every other stored
     * amount (see CurrencyService), but the figure a client enters is in their
     * own currency — so the bounds have to be converted before they can be
     * compared against it or shown next to the input. A maximum of 0 means
     * "no upper limit".
     *
     * @param array<string, mixed> $currency
     * @return array{min: float, max: float}
     */
    private function depositLimits(array $currency): array
    {
        // rateFor(), not the raw column: the base currency converts at 1.0
        // however its own row happens to read.
        $rate = $this->currency->rateFor($currency);

        $min = (float) $this->settings->get('billing.min_deposit', '10.00');
        $max = (float) $this->settings->get('billing.max_deposit', '10000.00');

        return [
            'min' => round($min * $rate, 2),
            'max' => $max > 0 ? round($max * $rate, 2) : 0.0,
        ];
    }

    public function addFundsSubmit(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $amount = (float) $request->input('amount', 0);
        $currency = $this->currency->resolveForClient($client);
        $limits = $this->depositLimits($currency);
        $symbol = (string) ($currency['symbol'] ?? '');

        // Compared in the client's own currency, because that is the unit the
        // figure was typed in — the configured bounds have already been
        // converted from base for exactly this reason.
        if ($amount < $limits['min'] || ($limits['max'] > 0 && $amount > $limits['max'])) {
            $message = $limits['max'] > 0
                ? sprintf('Amount must be between %s%s and %s%s.', $symbol, number_format($limits['min'], 2), $symbol, number_format($limits['max'], 2))
                : sprintf('Amount must be at least %s%s.', $symbol, number_format($limits['min'], 2));

            return Response::redirect('/client/wallet/add-funds?error=' . urlencode($message));
        }

        $db = \CodeVault\Support\App::container()->make(\CodeVault\Database::class);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $today = substr($now, 0, 10);

        // $amount is what the client typed while looking at bounds already
        // converted into their own currency (see depositLimits()) — it is a
        // figure denominated in that currency, not a base-currency amount
        // that needs converting. denominateFor() records which currency it's
        // in and locks rate at 1.0, the same shape AdminInvoiceController's
        // manual-invoice screen uses for exactly the same reason (see its own
        // comment): lockColumns() here would divide the typed figure down by
        // the live rate, and a second view that re-multiplies by that same
        // locked rate to display it would round-trip lossily back toward the
        // original number instead of showing it exactly, while any view that
        // (correctly, per the base-currency convention) does NOT re-multiply
        // would show the divided-down figure — the ₦10.00 / ₦14,900.00
        // mismatch this replaces.
        $currencyLock = $this->currency->denominateFor($client);
        $depositAmount = round($amount, 2);

        $invoiceId = (int) $db->insert(
            'INSERT INTO invoices (client_id, order_id, status, subtotal, tax_amount, discount_amount, total, currency_id, currency_rate, due_date, created_at, updated_at) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $client['id'],
                'unpaid',
                $depositAmount,
                0.00,
                0.00,
                $depositAmount,
                $currencyLock['currency_id'],
                $currencyLock['currency_rate'],
                $today,
                $now,
                $now
            ]
        );

        $db->insert(
            'INSERT INTO invoice_items (invoice_id, description, amount) VALUES (?, ?, ?)',
            [$invoiceId, "Deposit / Add Funds to Wallet", $depositAmount]
        );

        return Response::redirect("/client/invoices/{$invoiceId}");
    }

    public function massPay(Request $request): Response
    {
        $client = $this->guard->currentClient();

        if ($client === null) {
            return Response::redirect('/client/login');
        }

        $invoiceIds = $request->input('invoice_ids');
        if (!is_array($invoiceIds) || $invoiceIds === []) {
            return Response::redirect('/client/invoices');
        }

        $db = \CodeVault\Support\App::container()->make(\CodeVault\Database::class);
        $clientInvoices = $this->invoices->forClient((int) $client['id']);

        $unpaidSelected = [];
        $totalSubtotal = 0.0;
        $totalTax = 0.0;
        $totalDiscount = 0.0;
        $grandTotal = 0.0;

        foreach ($clientInvoices as $inv) {
            // Only invoices that still stand on their own. An invoice already absorbed
            // into another consolidation is represented by THAT invoice, so absorbing
            // it again would ask the customer to pay it twice — and its checkbox being
            // on screen at all is a bug in the view, defended against here because the
            // form is client-supplied.
            $alreadyAbsorbed = ($inv['parent_invoice_id'] ?? null) !== null;

            if ($inv['status'] === 'unpaid' && !$alreadyAbsorbed && in_array((string) $inv['id'], array_map('strval', $invoiceIds), true)) {
                $unpaidSelected[] = $inv;
                $totalSubtotal += (float) $inv['subtotal'];
                $totalTax += (float) $inv['tax_amount'];
                $totalDiscount += (float) ($inv['discount_amount'] ?? 0.0);
                $grandTotal += (float) $inv['total'];
            }
        }

        if ($unpaidSelected === []) {
            return Response::redirect('/client/invoices');
        }

        // If only 1 invoice was selected, redirect straight to it
        if (count($unpaidSelected) === 1) {
            return Response::redirect("/client/invoices/" . (int) $unpaidSelected[0]['id']);
        }

        // Create consolidated Mass Payment invoice
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $today = substr($now, 0, 10);
        // Denominate, do NOT lock a conversion rate.
        //
        // The line amounts copied below are each source invoice's own stored
        // total, and every invoice this app raises is *denominated* in the
        // client's currency (RecurringBillingService, BillableItemInvoicingJob,
        // ServiceAddonService, ProrationService and the add-funds screen all go
        // through denominateFor() — see CurrencyService::denominateColumns()).
        // So the figures are already expressed in the client's currency and
        // must be recorded the same way, at rate 1.0.
        //
        // lockColumns() instead stamps the client currency's *live FX rate*
        // onto the row, and every reader multiplies by that column
        // (client-invoice-show.php, PaymentCallbackController::initiate()): on a
        // client whose currency trades at 1520, a ₦28,339.00 invoice displayed
        // and charged as ₦43,075,280.00. That is the "merged invoice shows the
        // wrong amount for each line" report.
        $currencyLock = $this->currency->denominateFor($client);

        $massInvoiceId = (int) $db->insert(
            'INSERT INTO invoices (client_id, order_id, status, subtotal, tax_amount, discount_amount, total, currency_id, currency_rate, due_date, created_at, updated_at) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $client['id'],
                'unpaid',
                $totalSubtotal,
                $totalTax,
                $totalDiscount,
                $grandTotal,
                $currencyLock['currency_id'],
                $currencyLock['currency_rate'],
                $today,
                $now,
                $now
            ]
        );

        foreach ($unpaidSelected as $inv) {
            $db->insert(
                'INSERT INTO invoice_items (invoice_id, description, amount) VALUES (?, ?, ?)',
                [$massInvoiceId, "Mass Payment — Invoice #INV-{$inv['id']}", (float) $inv['total']]
            );
        }

        // Record WHICH invoices this consolidation absorbed, which is the half that was
        // missing: the lines carried the AMOUNTS but nothing carried the identity, so
        // paying the consolidation settled nothing — every source stayed unpaid, the
        // customer kept being shown and chased for money already collected, and this
        // picker offered the same invoices again.
        //
        // Written after the consolidation exists, because the link points at it.
        $this->invoices->linkToParent($massInvoiceId, array_map(
            static fn (array $inv): int => (int) $inv['id'],
            $unpaidSelected
        ));

        return Response::redirect("/client/invoices/{$massInvoiceId}");
    }

    private function page(string $template, array $data): Response
    {
        $content = $this->view->render($template, $data);

        return Response::html($this->view->render('layouts.client', [
            'title' => 'My Invoices',
            'content' => $content,
        ]));
    }
}
