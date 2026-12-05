<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Modules\GatewayModule;
use CodeVault\Provisioning\HttpClient;

/**
 * BlockPayne cryptocurrency payment gateway (blockpayne.payhub.com.ng) —
 * per its published API docs (https://blockpayne.payhub.com.ng/api-docs):
 *
 *   POST {BASE}/invoices          — Bearer API key, JSON body, optional
 *                                    Idempotency-Key header → 201 with
 *                                    invoice_id + checkout_url.
 *   GET  {BASE}/invoices/{id}     — poll status/confirmations/tx_hash.
 *   GET  {BASE}/invoices?order_id=…&limit=… — reconcile by OUR order id.
 *   Webhook                       — JSON POST, headers X-BlockPayne-Event
 *                                    (invoice.detected|invoice.confirmed)
 *                                    and X-BlockPayne-Signature (lowercase
 *                                    hex HMAC-SHA256 of the exact raw body
 *                                    with the webhook secret).
 *
 * INLINE CHECKOUT (the client-facing flow this module drives): the server
 * creates the invoice with the secret API key, the invoice page's button
 * POSTs to /client/invoices/{id}/pay/blockpayne/init (initiateInline), and
 * the frontend loads https://blockpayne.payhub.com.ng/inline.js and opens
 * BlockPayne.setup({ invoice_id }) in a modal — the buyer pays BTC, BCH,
 * LTC, ETH, USDT-TRC20 or USDT-ERC20 without leaving the page. The popup's
 * own success callback is NEVER treated as proof: the browser is sent to
 * /pay/blockpayne/callback, which polls the invoice server-side, and
 * settlement additionally arrives via the signed webhook. Delivery of the
 * webhook is documented as best-effort (no retry queue), so every flow
 * ends in the same authenticated poll rather than trusting a notification.
 *
 * TWO CUSTODY RAILS (config: checkout_mode):
 *   direct     — non-custodial: BlockPayne derives a receive address from
 *                the merchant's own xpub; funds go straight to the
 *                merchant's wallet; 1.00% platform fee. This is the default.
 *   nowpayments— custodial processed rail (NOWPayments settles; BTC and
 *                USDT-TRC20 only, USD-priced, 0.50%), off by default and
 *                pilot-gated on BlockPayne's side.
 * Both rails use the same invoice endpoints; the rail only changes what is
 * sent (checkout_mode + a fixed coin instead of AUTO on the processed rail).
 */
final class BlockPayneGateway implements GatewayModule
{
    private const BASE_URL = 'https://blockpayne.payhub.com.ng/api/v1';

    public function __construct(
        private readonly HttpClient $http
    ) {
    }

    public function metadata(): array
    {
        return [
            'name' => 'BlockPayne Crypto',
            'description' => 'Cryptocurrency payments (BTC, BCH, LTC, ETH, USDT TRC-20/ERC-20) via BlockPayne inline checkout.',
            'version' => '1.0.0',
            'author' => 'CodeVault',
        ];
    }

    public function configOptions(): array
    {
        return [
            'api_key' => ['type' => 'password', 'label' => 'API Key (bp_live_…)', 'default' => ''],
            'webhook_secret' => ['type' => 'password', 'label' => 'Webhook Secret', 'default' => ''],
            'checkout_mode' => ['type' => 'select', 'label' => 'Checkout Rail', 'options' => ['direct' => 'Direct to wallet (non-custodial)', 'nowpayments' => 'Processed (custodial, pilot)'], 'default' => 'direct'],
            'nowpayments_coin' => ['type' => 'select', 'label' => 'Processed-rail coin (BTC / USDT-TRC20)', 'options' => ['BTC' => 'BTC', 'USDT-TRC20' => 'USDT (TRC-20)'], 'default' => 'BTC'],
            'gateway_currency' => ['type' => 'text', 'label' => 'Gateway Currency (USD, NGN, EUR, GBP)', 'default' => 'USD'],
        ];
    }

    public function isOffsite(): bool
    {
        return true;
    }

    /**
     * Creates the BlockPayne invoice for this charge. The reference is our
     * own cv-… string and doubles as the Idempotency-Key, so a retried
     * create (the docs warn against blind retries; a retry WITH THE SAME
     * key and payload recovers the same invoice instead of double-charging)
     * and a client re-clicking Pay reuse one invoice.
     *
     * @param array{config: array<string, mixed>, email: string, amount: float, reference: string, callbackUrl: string, currency?: string, metadata?: array<string, mixed>} $params
     * @return array{success: bool, redirectUrl?: string, transactionId?: string, message: string}
     */
    public function capture(array $params): array
    {
        $apiKey = (string) ($params['config']['api_key'] ?? '');

        if ($apiKey === '') {
            return ['success' => false, 'message' => 'BlockPayne is not configured — missing API key. Set the API Key (and Webhook Secret) under Admin → Payment Gateways → BlockPayne Crypto.'];
        }

        $invoiceId = (int) ($params['metadata']['invoice_id'] ?? 0);
        $fiatCurrency = strtoupper(trim((string) ($params['currency'] ?? ($params['config']['gateway_currency'] ?? 'USD')))) ?: 'USD';
        $checkoutMode = strtolower(trim((string) ($params['config']['checkout_mode'] ?? 'direct'))) ?: 'direct';
        $reference = (string) $params['reference'];

        // The buyer's browser lands on our callback (server-side verify) —
        // redirect_url is navigation, never proof, per the docs.
        $returnUrl = $params['callbackUrl'] . '?reference=' . urlencode($reference) . '&trxref=' . urlencode($reference);
        // BlockPayne posts its signed webhook here; the callback route is
        // where the browser comes back, the webhook route is where the
        // money news arrives.
        $webhookUrl = str_replace('/callback', '/webhook', $params['callbackUrl']);

        $payload = [
            // The docs' own examples alternate between `amount` and
            // `fiat_amount`; send both so either reading of the API accepts it.
            'amount' => round($params['amount'], 2),
            'fiat_amount' => round($params['amount'], 2),
            'fiat_currency' => $fiatCurrency,
            // AUTO lets the buyer switch coin inside the inline checkout
            // (every active wallet symbol) — the quote moves with it, the
            // fiat amount does not.
            'currency' => 'AUTO',
            'order_id' => $reference,
            'title' => "Invoice #{$invoiceId}",
            'buyer_email' => (string) $params['email'],
            'callback_url' => $webhookUrl,
            'redirect_url' => $returnUrl,
            'metadata' => array_merge([
                'invoice_id' => $invoiceId,
                'reference' => $reference,
            ], is_array($params['metadata'] ?? null) ? $params['metadata'] : []),
        ];

        if ($checkoutMode === 'nowpayments') {
            // Processed (custodial) rail: USD-priced, one fixed coin
            // (BTC or USDT-TRC20), explicitly idempotent.
            $payload['checkout_mode'] = 'nowpayments';
            $payload['currency'] = strtoupper(trim((string) ($params['config']['nowpayments_coin'] ?? 'BTC'))) ?: 'BTC';
            $payload['idempotency_key'] = $reference;
        }

        $response = $this->http->request(
            'POST',
            self::BASE_URL . '/invoices',
            $this->headers($apiKey) + ['Idempotency-Key' => $reference],
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );

        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        $status = (int) ($response['status'] ?? 0);
        $httpOk = $status >= 200 && $status < 300;
        $checkoutUrl = (string) ($decoded['checkout_url'] ?? '');

        if (!$httpOk || !is_array($decoded) || ($decoded['ok'] ?? false) !== true || $checkoutUrl === '') {
            error_log('BlockPayne invoice create failed: HTTP ' . $status . ' body=' . substr((string) ($response['body'] ?? ''), 0, 600));
            $message = is_array($decoded)
                ? (string) ($decoded['error'] ?? $decoded['message'] ?? 'BlockPayne did not return a checkout URL — check the API key, that a wallet is connected, and that fee credit is available.')
                : 'Could not reach the BlockPayne API. Please try again.';

            return ['success' => false, 'message' => $message];
        }

        return [
            'success' => true,
            'redirectUrl' => $checkoutUrl,
            'transactionId' => (string) ($decoded['invoice_id'] ?? $reference),
            'message' => 'Redirecting to BlockPayne.',
        ];
    }

    /**
     * Server-side verification: polls the authenticated invoice endpoint —
     * the docs' reconciliation instruction, because webhook delivery is
     * best-effort. ONLY `status: confirmed` fulfils: `detected` is an
     * unconfirmed mempool sighting, `expired`/`partially_paid`/`failed`/
     * `refunded` are explicitly not fulfilment outcomes, and a manual
     * review attestation arrives as `confirmed` with manual_review set
     * (the operator already checked it).
     *
     * $reference is either the BlockPayne invoice id (INV-…, from
     * transactionId/redirect) or our own cv-… order id (from the webhook
     * payload's order_id) — resolved in that order.
     *
     * @param array<string, mixed> $config
     * @return array{success: bool, status: string, reference: string, amount: float, metadata: array<string, mixed>}
     */
    public function verifyTransaction(string $reference, array $config): array
    {
        $apiKey = (string) ($config['api_key'] ?? '');

        if ($apiKey === '') {
            return ['success' => false, 'status' => 'error', 'reference' => $reference, 'amount' => 0.0, 'metadata' => []];
        }

        $invoice = $this->fetchInvoice($apiKey, $reference);

        if ($invoice === null) {
            return ['success' => false, 'status' => 'not_found', 'reference' => $reference, 'amount' => 0.0, 'metadata' => []];
        }

        $invoiceStatus = strtolower(trim((string) ($invoice['status'] ?? '')));
        $amount = (float) ($invoice['fiat_amount'] ?? $invoice['amount'] ?? 0);
        $echoedMetadata = is_array($invoice['metadata'] ?? null) ? $invoice['metadata'] : [];

        // The caller's invoiceIdFrom() casts metadata['invoice_id'] to int, so
        // the BlockPayne invoice id (INV-…) must NEVER occupy that key — it is
        // our numeric invoice id that has to sit there, recovered from the
        // metadata echoed at create, or from the cv-{slug}-{id}-{rand} order
        // id the echo can also be rebuilt from. The INV-… id rides along under
        // its own key for log/reconciliation reference only.
        $invoiceIdNum = (int) ($echoedMetadata['invoice_id'] ?? 0);
        if ($invoiceIdNum <= 0 && preg_match('/^cv-[a-z]+-(\d+)-/', (string) ($invoice['order_id'] ?? ''), $m) === 1) {
            $invoiceIdNum = (int) $m[1];
        }

        return [
            'success' => $invoiceStatus === 'confirmed',
            'status' => $invoiceStatus,
            'reference' => $reference,
            // The fiat figure in the currency the invoice was created with —
            // the same currency the charge was made in, which is what the
            // caller's toInvoiceCurrency() conversion expects.
            'amount' => $amount,
            'metadata' => array_merge($echoedMetadata, [
                'invoice_id' => $invoiceIdNum > 0 ? $invoiceIdNum : null,
                'gateway_invoice_id' => (string) ($invoice['invoice_id'] ?? $reference),
                // BlockPayne always quotes in the currency the invoice was
                // created with (fiat_currency), so the caller must not
                // re-convert through the configured gateway_currency.
                'charged_currency' => strtoupper(trim((string) ($invoice['fiat_currency'] ?? ''))) ?: null,
            ]),
        ];
    }

    /**
     * GET /invoices/{id}; a reference that turns out to be OUR order id
     * (a cv-… webhook reference) falls back to the documented
     * ?order_id= reconciliation list. Tolerant of both list shapes.
     *
     * @return array<string, mixed>|null
     */
    private function fetchInvoice(string $apiKey, string $reference): ?array
    {
        $direct = json_decode(
            (string) ($this->http->request('GET', self::BASE_URL . '/invoices/' . rawurlencode($reference), $this->headers($apiKey))['body'] ?? ''),
            true
        );

        if (is_array($direct) && ($direct['ok'] ?? false) === true && is_array($direct['invoice'] ?? null)) {
            return $direct['invoice'];
        }

        $listed = json_decode(
            (string) ($this->http->request('GET', self::BASE_URL . '/invoices?' . http_build_query(['order_id' => $reference, 'limit' => 25]), $this->headers($apiKey))['body'] ?? ''),
            true
        );

        if (!is_array($listed) || ($listed['ok'] ?? false) !== true) {
            return null;
        }

        $rows = $listed['invoices'] ?? $listed['data'] ?? $listed['items'] ?? [];

        if (!is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Prefer the row created for THIS order id; the list is already
            // filtered server-side, so the first row is the answer.
            $rowOrderId = (string) ($row['order_id'] ?? '');

            if ($rowOrderId === $reference || $rowOrderId === '') {
                return $row;
            }
        }

        return null;
    }

    public function refund(array $params): array
    {
        return ['success' => false, 'message' => 'Refunds are not supported by the BlockPayne cryptocurrency module.'];
    }

    public function void(array $params): array
    {
        return ['success' => false, 'message' => 'Voiding is not supported — please refund manually.'];
    }

    public function tokenize(array $params): array
    {
        return ['success' => false, 'message' => 'Tokenization is not supported by the BlockPayne module.'];
    }

    public function chargeToken(array $params): array
    {
        return ['success' => false, 'message' => 'Tokenization is not supported by the BlockPayne module.'];
    }

    /**
     * The signed webhook payload. The caller (webhook()) has already
     * verified X-BlockPayne-Signature; mapping here only normalises the
     * shape. `invoice.detected` events carry status "detected" —
     * verifyTransaction() will not fulfil on it, exactly as the docs
     * require ("detected is NOT paid").
     *
     * @param array<string, mixed> $rawPayload
     * @param array<string, string> $headers
     * @return array{valid: bool, event: string, data: array<string, mixed>}
     */
    public function handleCallback(array $rawPayload, array $headers): array
    {
        // The payload echoes our metadata; its invoice_id is the poll key.
        $reference = (string) ($rawPayload['invoice_id'] ?? $rawPayload['order_id'] ?? '');

        return [
            'valid' => true,
            'event' => (string) ($rawPayload['event'] ?? 'unknown'),
            'data' => [
                'reference' => $reference,
                'tx_ref' => (string) ($rawPayload['order_id'] ?? $reference),
                'status' => (string) ($rawPayload['status'] ?? ''),
            ],
        ];
    }

    /**
     * X-BlockPayne-Signature: hex HMAC-SHA256 of the exact raw JSON body
     * with the merchant's webhook secret. The docs compare lowercased —
     * the header is normalised before hash_equals.
     */
    public static function verifySignature(string $rawBody, string $signatureHeader, string $webhookSecret): bool
    {
        if ($webhookSecret === '' || $signatureHeader === '' || $rawBody === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $webhookSecret);

        return hash_equals($expected, strtolower(trim($signatureHeader)));
    }

    /** @return array<string, string> */
    private function headers(string $apiKey): array
    {
        return [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }
}
