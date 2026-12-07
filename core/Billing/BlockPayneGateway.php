<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Modules\GatewayModule;
use CodeVault\Provisioning\HttpClient;
use DateTimeImmutable;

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

    /**
     * How long the synced coin lists stay fresh. BlockPayne wallets come and
     * go (maintenance, new listings) but not by the minute — ten minutes
     * keeps the admin card and the custodial-rail coin choice in step with
     * the dashboard without hammering /balance on every page view.
     */
    private const COINS_TTL_SECONDS = 600;

    /**
     * Documented launch coin sets, used ONLY when both endpoints are
     * unreachable AND no previous sync has ever been cached — never shown as
     * if it were live data (the cache records which of the two it is).
     */
    private const FALLBACK_DIRECT_COINS = ['BTC', 'BCH', 'LTC', 'ETH', 'USDT-TRC20', 'USDT-ERC20'];
    private const FALLBACK_CUSTODIAL_COINS = ['BTC', 'USDT-TRC20'];

    /**
     * Why the last sync attempt's endpoints failed to produce a usable coin
     * list — an HTTP status, the API's own error text, or a transport
     * (cURL/DNS/TLS) message. Null means that endpoint answered with a
     * usable list. Surfaced on the gateway card and by the "Sync now"
     * action so a failing sync is never a mystery.
     *
     * @var array{currencies: ?string, balance: ?string, provider: ?string}
     */
    private static array $lastSyncErrors = ['currencies' => null, 'balance' => null, 'provider' => null];

    /** @return array{currencies: ?string, balance: ?string, provider: ?string} */
    public static function lastSyncErrors(): array
    {
        return self::$lastSyncErrors;
    }

    /**
     * The currencies[] array of GET /currencies as a coin-symbol list.
     *
     * @param bool $custodialOnly true → only entries flagged
     *   custodial_supported (the processed rail's eligible coins);
     *   false → every entry still is_active (the direct rail's coins).
     * @param array<string, mixed> $decoded
     * @return array<int, string>
     */
    private static function coinsFromCurrenciesArray(array $decoded, bool $custodialOnly): array
    {
        $list = $decoded['currencies'] ?? null;

        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $symbol = '';
            foreach (['symbol', 'coin', 'code', 'currency', 'name', 'id'] as $key) {
                if (isset($entry[$key]) && is_string($entry[$key]) && $entry[$key] !== '') {
                    $symbol = $entry[$key];
                    break;
                }
            }

            if ($symbol === '') {
                continue;
            }

            if ($custodialOnly) {
                $supported = $entry['custodial_supported'] ?? null;
                if ($supported === true || $supported === 1 || $supported === '1') {
                    $out[] = $symbol;
                }
                continue;
            }

            // is_active absent (legacy row) counts as active; an explicit
            // false is the coin being switched off.
            if (($entry['is_active'] ?? true) === false) {
                continue;
            }

            $out[] = $symbol;
        }

        return self::cleanSymbols($out);
    }

    /** Per-process memo so a request that touches the lists twice (card render
     * + a capture) reads the cache file once. */
    private static ?array $coinsMemo = null;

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
            // The processed-rail coin is AUTO-SYNCED from BlockPayne's live
            // coin list (GET /provider) — the admin card renders whatever
            // BlockPayne currently accepts. This select only fixes the
            // PREFERRED coin; if BlockPayne has since dropped it, the
            // capture falls back to the first active processed coin, and
            // these two documented entries are the last-resort default when
            // even the sync cache is empty.
            'nowpayments_coin' => ['type' => 'select', 'label' => 'Preferred processed-rail coin (auto-synced; used when BlockPayne lists it as active)', 'options' => ['BTC' => 'BTC', 'USDT-TRC20' => 'USDT (TRC-20)'], 'default' => 'BTC'],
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
            // Processed (custodial) rail: USD-priced, one fixed coin,
            // explicitly idempotent. The coin is NOT hardcoded: it comes from
            // the auto-synced processed-rail coin list (GET /provider, cached)
            // — the admin's preferred coin is used while BlockPayne still
            // lists it as active, otherwise the first active processed coin
            // is sent so a dropped listing can never break checkout.
            $payload['checkout_mode'] = 'nowpayments';
            $payload['currency'] = $this->resolveProcessedCoin($params['config']);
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
     * The active cryptocurrency accepted on BlockPayne, BOTH rails, synced
     * live from the API — nothing in WHMP hardcodes the coin list:
     *
     *   direct    → GET /balance  → `active_wallets`  (the merchant's own
     *                non-custodial receive wallets currently online; the
     *                buyer pays any of these and the inline checkout offers
     *                exactly this set at payment time via currency AUTO).
     *   custodial → GET /provider → the processed rail's supported coins
     *                (BTC / USDT-TRC20 while piloted) and whether the rail
     *                is enabled for this account at all.
     *
     * The result is cached (storage/cache, TTL ~10 min) so neither the admin
     * gateways page nor invoice creation hits the API every time, and a
     * failed refresh keeps serving the last good lists marked `stale`.
     * `fetched_at`/`stale`/`fallback` let the admin card say honestly what
     * it is showing.
     *
     * @param array<string, mixed> $config
     * @return array{direct: array<int, string>, custodial: array<int, string>, custodial_enabled: ?bool, fetched_at: int, stale: bool, fallback: bool}
     */
    public function activeCoins(array $config, bool $forceRefresh = false): array
    {
        if (self::$coinsMemo !== null && !$forceRefresh) {
            return self::$coinsMemo;
        }

        $cacheFile = $this->coinsCacheFile();
        $cached = $this->readCoinsCache($cacheFile);

        if (!$forceRefresh && $cached !== null && (time() - (int) ($cached['fetched_at'] ?? 0)) < self::COINS_TTL_SECONDS) {
            self::$coinsMemo = $cached;

            return $cached;
        }

        $apiKey = (string) ($config['api_key'] ?? '');

        if ($apiKey === '') {
            // No key configured yet: nothing to sync — surface the documented
            // defaults clearly marked as fallback, never as live data.
            $fallback = $this->fallbackCoins();

            return $fallback;
        }

        $direct = [];
        $custodial = [];
        $custodialEnabled = null;
        $custodialAuthoritative = false;
        self::$lastSyncErrors = ['currencies' => null, 'balance' => null, 'provider' => null];

        // ── Call 1: GET /currencies — THE canonical accepted-coins endpoint ──
        // Documented 2026-12 (aliases /coins, /accepted-currencies): returns
        // the merchant's ACTIVE coins (accepted_coins — the direct rail's
        // connected wallets) plus a currencies[] array carrying per-coin
        // is_active and custodial_supported (the processed rail's eligible
        // coins). One call, both rails, no hardcoding.
        try {
            $curRes = $this->http->request('GET', self::BASE_URL . '/currencies', $this->headers($apiKey));
            $curStatus = (int) ($curRes['status'] ?? 0);
            $curBody = (string) ($curRes['body'] ?? '');
            $cur = json_decode($curBody, true);

            if (is_array($cur)) {
                $direct = self::normalizeCoinList($cur['accepted_coins'] ?? null);
                if ($direct === []) {
                    // No accepted_coins shortcut — derive the direct rail from
                    // the currencies[] entries themselves (is_active off → skip).
                    $direct = self::coinsFromCurrenciesArray($cur, false);
                }
                if ($direct === []) {
                    // Last resort: the same tolerant walk used everywhere — a
                    // legacy/wrapped payload must not read as "no wallets".
                    $direct = self::normalizeCoinList(self::firstCoinListIn($cur));
                }
                $custodial = self::coinsFromCurrenciesArray($cur, true);
                // A non-empty currencies[] array makes the custodial result
                // AUTHORITATIVE: entries exist, none flagged custodial_supported
                // → the processed rail genuinely has no eligible coins here.
                $curList = $cur['currencies'] ?? null;
                $custodialAuthoritative = is_array($curList) && $curList !== [] && array_is_list($curList);
            }

            self::$lastSyncErrors['currencies'] = ($direct === [] && $custodial === [])
                ? self::describeMiss('accepted coins', $curStatus, is_array($cur) ? $cur : null, $curBody)
                : null;
            if (self::$lastSyncErrors['currencies'] !== null) {
                $this->logSyncMiss('currencies', $curStatus, $curBody, (string) self::$lastSyncErrors['currencies']);
            }
        } catch (\Throwable $e) {
            self::$lastSyncErrors['currencies'] = 'Connection failed: ' . mb_substr($e->getMessage(), 0, 200);
        }

        // ── Call 2: GET /provider — processed-rail availability ─────────────
        // Still the authority for whether the processed rail is ENABLED for
        // this account (pilot allowlist), and the legacy fallback source for
        // the custodial coin list when /currencies carried no
        // custodial_supported data.
        try {
            $providerRes = $this->http->request('GET', self::BASE_URL . '/provider', $this->headers($apiKey));
            $providerStatus = (int) ($providerRes['status'] ?? 0);
            $providerBody = (string) ($providerRes['body'] ?? '');
            $provider = json_decode($providerBody, true);
            $custodialEnabled = self::providerEnabled($provider);

            if ($custodial === [] && is_array($provider)) {
                $custodial = self::normalizeCoinList(self::firstCoinListIn($provider));
            }

            // An empty provider payload is only a MISS when it was the last
            // hope for custodial coins; when /currencies already resolved
            // them (or the whole sync), a stub provider for a non-pilot
            // account is normal, not an error.
            self::$lastSyncErrors['provider'] = ($custodial === [] && $direct === [])
                ? self::describeMiss('processed', $providerStatus, is_array($provider) ? $provider : null, $providerBody)
                : null;
            if (self::$lastSyncErrors['provider'] !== null) {
                $this->logSyncMiss('provider', $providerStatus, $providerBody, (string) self::$lastSyncErrors['provider']);
            }
        } catch (\Throwable $e) {
            if ($custodial === [] && $direct === []) {
                self::$lastSyncErrors['provider'] = 'Connection failed: ' . mb_substr($e->getMessage(), 0, 200);
            }
            // Otherwise the enabled flag is simply unavailable (null) — the
            // card omits the enabled/disabled note instead of crying wolf.
        }

        // ── Call 3 (only when /currencies missed the direct rail): GET /balance
        // Legacy direct source for older deployments; reached only when the
        // canonical endpoint produced nothing for the direct rail.
        if ($direct === []) {
            try {
                $balanceRes = $this->http->request('GET', self::BASE_URL . '/balance', $this->headers($apiKey));
                $balanceStatus = (int) ($balanceRes['status'] ?? 0);
                $balanceBody = (string) ($balanceRes['body'] ?? '');
                $balance = json_decode($balanceBody, true);
                // The documented key first (top level), then the same tolerant
                // walk — the payload may be wrapped ("data": …) and shape
                // changes must not read as "no wallets".
                $direct = self::normalizeCoinList($balance['active_wallets'] ?? null);
                if ($direct === []) {
                    $direct = self::normalizeCoinList(self::firstCoinListIn($balance));
                }
                self::$lastSyncErrors['balance'] = $direct === []
                    ? self::describeMiss('direct', $balanceStatus, is_array($balance) ? $balance : null, $balanceBody)
                    : null;
                if (self::$lastSyncErrors['balance'] !== null) {
                    $this->logSyncMiss('balance', $balanceStatus, $balanceBody, (string) self::$lastSyncErrors['balance']);
                }
            } catch (\Throwable $e) {
                self::$lastSyncErrors['balance'] = 'Connection failed: ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        if ($direct === [] && $custodial === [] && $cached !== null) {
            // Refresh failed but we have a previous good sync — serve it
            // stale and honest rather than blanking the coin lists.
            $stale = $cached;
            $stale['stale'] = true;
            self::$coinsMemo = $stale;

            return $stale;
        }

        if ($direct === [] && $custodial === [] && $cached === null) {
            // Nothing synced and nothing cached — documented defaults,
            // clearly marked as fallback (not live data). Covers both an
            // exception (transport failure) and an HTTP error whose body
            // simply isn't a coin payload.
            return $this->fallbackCoins();
        }

        $partiallyStale = false;

        // Partial success: one endpoint answering must never blank the other
        // rail — keep the last synced list for the failing rail (or the
        // documented default when there is none) and mark the mix stale so
        // the admin card says so. EXCEPTION: when /currencies itself carried
        // currencies[] entries and NONE is custodial_supported, the empty
        // processed-rail list is the account's REAL answer (the pilot is off
        // / no custodial-eligible coins) — substituting fallback coins there
        // would invent coins the merchant never enabled.
        if ($direct === []) {
            $direct = $cached['direct'] ?? self::FALLBACK_DIRECT_COINS;
            $partiallyStale = true;
        }

        if ($custodial === [] && $custodialAuthoritative === false) {
            $custodial = $cached['custodial'] ?? self::FALLBACK_CUSTODIAL_COINS;
            $partiallyStale = true;
        }

        $fresh = [
            'direct' => $direct,
            'custodial' => $custodial,
            'custodial_enabled' => $custodialEnabled,
            'fetched_at' => time(),
            'stale' => $partiallyStale,
            'fallback' => false,
        ];

        $this->writeCoinsCache($cacheFile, $fresh);
        self::$coinsMemo = $fresh;

        return $fresh;
    }

    /**
     * Which processed-rail (custodial) coin applies right now: the admin's
     * preferred coin while BlockPayne still lists it active, otherwise the
     * first active processed coin, otherwise the preferred value as
     * configured (the API will reject with its own message if the rail is
     * entirely unavailable — which surfaces verbatim to admins). Public
     * because the invoice page's card shows the buyer the same coin the
     * capture will actually pin.
     *
     * @param array<string, mixed> $config
     */
    public function resolveProcessedCoin(array $config): string
    {
        $preferred = strtoupper(trim((string) ($config['nowpayments_coin'] ?? 'BTC'))) ?: 'BTC';

        try {
            $coins = $this->activeCoins($config);
        } catch (\Throwable) {
            return $preferred;
        }

        $custodial = $coins['custodial'] ?? [];

        if ($custodial === []) {
            return $preferred;
        }

        if (in_array($preferred, $custodial, true)) {
            return $preferred;
        }

        // Auto-sync in action: BlockPayne no longer lists the preferred
        // coin on the processed rail — pay with the first coin it DOES
        // accept (the create response's own error otherwise would tell the
        // buyer about a coin we chose out of a hardcoded list, which is
        // exactly what this replaces).
        return (string) $custodial[0];
    }

    /**
     * storage/cache file backing the sync (same pattern as the cron state
     * and the PHP-error tail: dirname(__DIR__, 2) is the project root).
     */
    private function coinsCacheFile(): string
    {
        return dirname(__DIR__, 2) . '/storage/cache/blockpayne-coins.json';
    }

    /**
     * Drops the per-process coin memo so the next activeCoins() call re-reads
     * the cache file (and re-fetches when it expired). Long-lived workers and
     * the test suite use this; a normal request never needs to.
     */
    public static function resetCoinsCache(): void
    {
        self::$coinsMemo = null;
        self::$lastSyncErrors = ['currencies' => null, 'balance' => null, 'provider' => null];
    }

    /**
     * One human line describing why an endpoint did not yield a coin list:
     * the HTTP status plus, when the API explained itself ({"error": …}),
     * its words — an invalid key, an unapproved account, no wallets
     * connected. A 200 without a usable payload says so explicitly.
     *
     * @param array<string, mixed>|null $decoded
     */
    private static function describeMiss(string $endpoint, int $status, ?array $decoded, string $raw): string
    {
        $apiError = '';
        if (is_array($decoded)) {
            foreach (['error', 'message'] as $key) {
                $value = $decoded[$key] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $apiError = trim($value);
                    break;
                }
            }
        }

        if ($apiError === '' && $status !== 200) {
            $stripped = trim(strip_tags($raw));
            if ($stripped !== '' && !str_starts_with(ltrim($stripped), '{')) {
                $apiError = mb_substr($stripped, 0, 120);
            }
        }

        $suffix = $apiError !== '' ? ' — ' . mb_substr($apiError, 0, 160) : '';

        if ($status === 0) {
            return 'no response (connection failed)';
        }

        if ($status >= 400) {
            return "HTTP {$status}{$suffix}";
        }

        // HTTP 200 with no usable coin list. Distinguish the two cases that
        // look identical to a blank fallback: the coin list EXISTS but is
        // EMPTY (account not set up — actionable), or the payload shape is
        // unknown (needs a look at the raw response, which logSyncMiss
        // writes to the gateway execution log shown on this page).
        if (is_array($decoded)) {
            $listKeys = ['accepted_coins', 'active_wallets', 'supported_coins', 'active_coins', 'coins', 'currencies', 'supported_currencies', 'wallets'];
            foreach ([$decoded, ...array_values(array_filter($decoded, 'is_array'))] as $level) {
                foreach ($listKeys as $key) {
                    if (isset($level[$key]) && is_array($level[$key]) && $level[$key] === []) {
                        return "BlockPayne answered (HTTP 200) but the \"{$key}\" list is EMPTY — no coins are active on your account for the {$endpoint} rail. Connect/enable your wallets (direct rail) or supported coins (processed rail) in the BlockPayne dashboard, then click \"Sync coin lists now\".";
                    }
                }
            }

            $topKeys = implode(', ', array_slice(array_map('strval', array_keys($decoded)), 0, 8));
            $keyNote = $topKeys !== '' ? " (response keys: {$topKeys})" : '';

            return "BlockPayne answered (HTTP 200) but no coin list was found in the response{$keyNote}{$suffix} — the raw response was written to the gateway execution log below so the payload shape can be checked.";
        }

        return "HTTP {$status} but no usable coin list for the {$endpoint} rail{$suffix}";
    }

    /**
     * When a rail answers but yields no coin list, write the raw response
     * (trimmed) into the same gateway execution log the gateways page shows —
     * so an unexpected payload shape is diagnosable from the admin panel
     * without server shell access. Best-effort and size-capped like every
     * other writer of that file; a logging failure must never break a sync.
     */
    private function logSyncMiss(string $endpoint, int $status, string $rawBody, string $reason): void
    {
        try {
            $logDir = dirname(__DIR__, 2) . '/storage/logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0775, true);
            }

            $logFile = $logDir . '/payment_gateways.log';
            $size = @filesize($logFile);
            if ($size !== false && $size > 512 * 1024 && ($handle = @fopen($logFile, 'r')) !== false) {
                @fseek($handle, -384 * 1024, SEEK_END);
                $tail = (string) stream_get_contents($handle);
                fclose($handle);
                $newline = strpos($tail, "\n");
                @file_put_contents($logFile, $newline !== false ? substr($tail, $newline + 1) : '');
            }

            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $body = mb_substr(trim($rawBody), 0, 600);
            $line = "[GATEWAY_LOG] [{$now}] Gateway: blockpayne | Invoice: — | Client: — | Status: SYNC | Message: {$endpoint} rail yielded no coins ({$reason}) — response: {$body}\n";

            @file_put_contents($logFile, $line, FILE_APPEND);
        } catch (\Throwable) {
            // Diagnostics only — never break the sync or the page.
        }
    }

    /** @return array{direct: array<int, string>, custodial: array<int, string>, custodial_enabled: ?bool, fetched_at: int, stale: bool, fallback: bool}|null */
    private function readCoinsCache(string $cacheFile): ?array
    {
        if (!is_file($cacheFile)) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents($cacheFile), true);

        if (!is_array($decoded) || !isset($decoded['fetched_at'])) {
            return null;
        }

        return [
            'direct' => array_values(array_map('strval', is_array($decoded['direct'] ?? null) ? $decoded['direct'] : [])),
            'custodial' => array_values(array_map('strval', is_array($decoded['custodial'] ?? null) ? $decoded['custodial'] : [])),
            'custodial_enabled' => isset($decoded['custodial_enabled']) && is_bool($decoded['custodial_enabled']) ? $decoded['custodial_enabled'] : null,
            'fetched_at' => (int) $decoded['fetched_at'],
            'stale' => false,
            'fallback' => false,
        ];
    }

    /** @param array{direct: array<int, string>, custodial: array<int, string>, custodial_enabled: ?bool, fetched_at: int, stale: bool, fallback: bool} $coins */
    private function writeCoinsCache(string $cacheFile, array $coins): void
    {
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, (string) json_encode($coins));
    }

    /** @return array{direct: array<int, string>, custodial: array<int, string>, custodial_enabled: ?bool, fetched_at: int, stale: bool, fallback: bool} */
    private function fallbackCoins(): array
    {
        self::$coinsMemo = null;

        return [
            'direct' => self::FALLBACK_DIRECT_COINS,
            'custodial' => self::FALLBACK_CUSTODIAL_COINS,
            'custodial_enabled' => null,
            'fetched_at' => 0,
            'stale' => false,
            'fallback' => true,
        ];
    }

    /**
     * Normalises whatever shape `active_wallets` / the provider payload's
     * coin list arrives in into a plain uppercase symbol list:
     *   ["BTC","LTC"]                        → as-is (uppercased)
     *   [{"currency":"BTC",…}, …]            → ["BTC", …]
     *   {"BTC":{…},"LTC":{…}}                → ["BTC","LTC"]
     *   nested {"wallets":[…]}               → walked one level deep
     * Duplicates and empties dropped; order preserved (the API's order is
     * the merchant's dashboard order).
     *
     * @return array<int, string>
     */
    private static function normalizeCoinList(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        if (is_array($raw) && $raw !== [] && array_is_list($raw) === false) {
            // Map shape: keys are the coins.
            $keys = array_keys($raw);
            if (self::looksLikeSymbols($keys)) {
                return self::cleanSymbols($keys);
            }
        }

        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $out[] = $entry;
                continue;
            }
            if (is_array($entry)) {
                foreach (['currency', 'coin', 'symbol', 'code', 'name', 'id'] as $key) {
                    if (isset($entry[$key]) && is_string($entry[$key]) && $entry[$key] !== '') {
                        $out[] = $entry[$key];
                        break;
                    }
                }
            }
        }

        return self::cleanSymbols($out);
    }

    /**
     * Finds the first coin-shaped list inside the provider payload, checking
     * the likely keys at the top level and one level deep, then any list of
     * strings that looks like coin symbols.
     *
     * @return mixed the raw list (or null when nothing looks like one)
     */
    private static function firstCoinListIn(mixed $payload): mixed
    {
        if (!is_array($payload)) {
            return null;
        }

        $keys = ['supported_coins', 'active_coins', 'coins', 'currencies', 'supported_currencies', 'wallets', 'active_wallets'];
        foreach ([$payload, ...array_values(array_filter($payload, 'is_array'))] as $level) {
            foreach ($keys as $key) {
                if (isset($level[$key]) && is_array($level[$key]) && $level[$key] !== []) {
                    return $level[$key];
                }
            }
        }

        foreach ($payload as $value) {
            if (is_array($value) && $value !== [] && array_is_list($value) && self::looksLikeSymbols($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Whether the processed rail is enabled for this account, from the
     * provider payload (enabled/active/is_enabled/approved, top level or one
     * level deep). Null = the payload doesn't say.
     */
    private static function providerEnabled(mixed $payload): ?bool
    {
        if (!is_array($payload)) {
            return null;
        }

        $keys = ['enabled', 'active', 'is_enabled', 'approved', 'available'];
        foreach ([$payload, ...array_values(array_filter($payload, 'is_array'))] as $level) {
            foreach ($keys as $key) {
                if (isset($level[$key]) && is_bool($level[$key])) {
                    return $level[$key];
                }
            }
        }

        return null;
    }

    /** @param array<int, string> $symbols */
    private static function looksLikeSymbols(array $symbols): bool
    {
        if ($symbols === []) {
            return false;
        }

        foreach ($symbols as $symbol) {
            if (!is_string($symbol) || !preg_match('/^[A-Z0-9][A-Z0-9-]{1,15}$/i', $symbol)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, string> $symbols
     * @return array<int, string>
     */
    private static function cleanSymbols(array $symbols): array
    {
        $cleaned = [];
        foreach ($symbols as $symbol) {
            $symbol = strtoupper(trim((string) $symbol));
            if ($symbol !== '' && !in_array($symbol, $cleaned, true)) {
                $cleaned[] = $symbol;
            }
        }

        return $cleaned;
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
