<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Auth\AuthGuard;
use CodeVault\Config;
use CodeVault\Database;
use CodeVault\Modules\GatewayModule;
use CodeVault\Modules\ModuleManager;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Staff\PermissionRegistry;
use CodeVault\View;
use DateTimeImmutable;

final class GatewayController
{
    public function __construct(
        private readonly AuthGuard $guard,
        private readonly View $view,
        private readonly PaymentGatewayRepository $gateways,
        private readonly Database $db,
        private readonly ModuleManager $modules,
        private readonly Config $config
    ) {
    }

    public function index(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        // dirname(__DIR__, 2) goes up: core/Billing → core → project root
        $logFile = dirname(__DIR__, 2) . '/storage/logs/payment_gateways.log';
        $logs = [];
        if (is_file($logFile)) {
            $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $logs = array_reverse(array_slice($lines, -100));
        }

        // A manual sync's outcome ("⟳ Sync coin lists now" on the card) and
        // why the automatic best-effort sync failed — shown instead of leaving
        // the admin guessing between documented defaults and live data.
        $bpSyncKind = $request->query('bp_sync', '') === 'ok' ? 'ok' : ($request->query('bp_sync') !== null ? 'fail' : null);
        $bpCoins = $this->blockpayneCoins($this->gateways->findBySlug('blockpayne'));
        $bpIssues = null;
        if ($bpCoins !== null && (($bpCoins['fallback'] ?? false) || ($bpCoins['stale'] ?? false))) {
            // The render just attempted a live sync and produced fallback or
            // a stale mix — surface exactly what BlockPayne (or the network)
            // said, per endpoint.
            $bpIssues = BlockPayneGateway::lastSyncErrors();
        }

        return $this->render('billing.gateways-index', [
            'gateways' => $this->gateways->all(),
            'baseUrl' => rtrim((string) $this->config->env('APP_URL', ''), '/'),
            'gatewayLogs' => $logs,
            // BlockPayne's coin lists are synced live (both rails) so the
            // card's processed-coin select and the active-coins line reflect
            // what BlockPayne actually accepts right now — nothing is
            // hardcoded. Best-effort: a sync failure renders the card with
            // the documented defaults and a clear "not synced" note.
            'blockpayneCoins' => $bpCoins,
            'blockpayneSyncIssues' => $bpIssues,
            'blockpayneSyncFlash' => $bpSyncKind !== null ? ['kind' => $bpSyncKind, 'message' => (string) $request->query('bp_msg', '')] : null,
        ]);
    }

    /**
     * Live BlockPayne coin lists for the admin card. Only syncs when an API
     * key is configured; any failure resolves to null (the card then shows
     * its documented-fallback state) — the gateways page must never 500
     * because a third-party API blinked.
     *
     * @return array{direct: array<int, string>, custodial: array<int, string>, custodial_enabled: ?bool, fetched_at: int, stale: bool, fallback: bool}|null
     */
    private function blockpayneCoins(?array $gatewayRow): ?array
    {
        $config = $gatewayRow !== null ? (json_decode((string) ($gatewayRow['config'] ?? '{}'), true) ?: []) : [];

        if (trim((string) ($config['api_key'] ?? '')) === '') {
            return null;
        }

        try {
            $module = $this->modules->get(GatewayModule::class, 'blockpayne');

            return $module instanceof BlockPayneGateway ? $module->activeCoins($config) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * "⟳ Sync coin lists now" on the BlockPayne card: forces a fresh sync of
     * both rails and reports the outcome in a banner — on failure, the
     * EXACT reason per endpoint (HTTP status, the API's own error text, or
     * the transport error), so a misconfigured key, a blocked connection or
     * an empty wallet list is a fact on screen rather than a hardcoded
     * looking fallback.
     */
    public function sync(Request $request, array $params): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        if ((string) ($params['slug'] ?? '') !== 'blockpayne') {
            return Response::redirect('/admin/gateways');
        }

        $gateway = $this->gateways->findBySlug('blockpayne');
        $config = $gateway !== null ? (json_decode((string) ($gateway['config'] ?? '{}'), true) ?: []) : [];

        if (trim((string) ($config['api_key'] ?? '')) === '') {
            return Response::redirect('/admin/gateways?bp_sync=fail&bp_msg=' . urlencode('Save your BlockPayne API key first, then sync.'));
        }

        try {
            $module = $this->modules->get(GatewayModule::class, 'blockpayne');
            $coins = $module instanceof BlockPayneGateway ? $module->activeCoins($config, true) : null;
        } catch (\Throwable) {
            $coins = null;
        }

        if ($coins !== null && !($coins['fallback'] ?? false) && !($coins['stale'] ?? false)) {
            $railNote = ($coins['custodial_enabled'] ?? null) === false ? ' (processed rail NOT enabled for your account)' : '';
            $msg = 'Live coins synced — direct: ' . implode(', ', $coins['direct'])
                . ' · processed: ' . implode(', ', $coins['custodial']) . $railNote;

            return Response::redirect('/admin/gateways?bp_sync=ok&bp_msg=' . urlencode($msg));
        }

        $parts = [];
        $syncLabels = ['currencies' => 'Accepted coins (currencies endpoint)', 'balance' => 'Balance (direct rail)', 'provider' => 'Provider (processed rail)'];
        foreach (BlockPayneGateway::lastSyncErrors() as $endpoint => $error) {
            if ($error !== null) {
                $parts[] = ($syncLabels[(string) $endpoint] ?? ucfirst((string) $endpoint)) . ': ' . $error;
            }
        }

        $msg = $parts !== []
            ? implode(' · ', $parts)
            : 'Sync failed — BlockPayne returned no usable coin lists. Check your API key and that your account has wallets connected.';

        return Response::redirect('/admin/gateways?bp_sync=fail&bp_msg=' . urlencode($msg));
    }

    public function toggle(Request $request, array $params): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $gateway = $this->gateways->findBySlug((string) $params['slug']);

        if ($gateway !== null) {
            $this->gateways->setEnabled($gateway['slug'], !$gateway['is_enabled']);
        }

        return Response::redirect('/admin/gateways');
    }

    /**
     * Flips a gateway's availability for RESELLER customers only.
     *
     * Disabling here hides the gateway from clients of reseller storefronts
     * (their invoice pages and payment panels) and rejects their payment
     * attempts; the platform's own site keeps offering it. Independent of
     * the global enable toggle above — a gateway that is globally disabled
     * is hidden everywhere regardless of this flag.
     */
    public function toggleReseller(Request $request, array $params): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $gateway = $this->gateways->findBySlug((string) $params['slug']);

        if ($gateway !== null) {
            $this->gateways->setResellerEnabled($gateway['slug'], (int) ($gateway['reseller_enabled'] ?? 1) !== 1);
        }

        return Response::redirect('/admin/gateways');
    }

    /**
     * Generic across every gateway module (blueprint §10 — Manual was the
     * only gateway when this only handled 'bank_details'; R12 added
     * Paystack/Flutterwave, each with their own config fields, so this
     * now reads the target module's own configOptions() rather than
     * hardcoding one gateway's field name).
     */
    public function updateConfig(Request $request, array $params): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $slug = (string) $params['slug'];
        $module = $this->modules->get(GatewayModule::class, $slug);

        if (!$module instanceof GatewayModule) {
            return Response::redirect('/admin/gateways');
        }

        $gatewayRow = $this->gateways->findBySlug($slug);
        $existingConfig = $gatewayRow !== null ? (json_decode((string) ($gatewayRow['config'] ?? '{}'), true) ?: []) : [];
        $config = [];

        foreach ($module->configOptions() as $key => $option) {
            $submitted = trim((string) $request->input($key, ''));

            // A blank password-type field on re-save means "leave it as
            // is" — an admin re-opening this form shouldn't have to
            // re-paste a secret key just to change an unrelated field.
            $config[$key] = ($submitted === '' && ($option['type'] ?? '') === 'password')
                ? ($existingConfig[$key] ?? '')
                : $submitted;
        }

        $config['gateway_currency'] = strtoupper(trim((string) $request->input('gateway_currency', 'NGN'))) ?: 'NGN';

        $this->db->update(
            'UPDATE payment_gateways SET config = ?, updated_at = ? WHERE slug = ?',
            [json_encode($config), (new DateTimeImmutable())->format('Y-m-d H:i:s'), $slug]
        );

        // A freshly saved BlockPayne key (or rail change) must sync NOW, not
        // ten minutes from now when the old cache expires.
        if ($slug === 'blockpayne') {
            BlockPayneGateway::resetCoinsCache();
        }

        return Response::redirect('/admin/gateways');
    }

    private function requirePermission(): ?Response
    {
        if (!$this->guard->check()) {
            return Response::redirect('/login');
        }

        if (!$this->guard->can(PermissionRegistry::GATEWAYS_MANAGE)) {
            return Response::html('403 Forbidden — missing gateways.manage permission', 403);
        }

        return null;
    }

    private function render(string $template, array $data): Response
    {
        $content = $this->view->render($template, $data);

        return Response::html($this->view->render('layouts.admin', [
            'title' => 'CodeVault Admin — Payment Gateways',
            'content' => $content,
        ]));
    }
}
