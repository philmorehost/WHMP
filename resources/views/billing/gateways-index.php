<?php
/** @var array<int, array<string, mixed>> $gateways */
/** @var string $baseUrl */
$webhookUrl = static fn (string $slug): string => $baseUrl . '/pay/' . $slug . '/webhook';

// What each gateway IS, for the card header tile. Unknown slugs (an addon
// gateway) fall back to a neutral icon instead of disappearing.
$gwTypes = [
    'manual' => ['icon' => '🏦', 'kind' => 'Bank transfer'],
    'paystack' => ['icon' => '💳', 'kind' => 'Cards & bank transfer'],
    'flutterwave' => ['icon' => '💳', 'kind' => 'Cards & mobile money'],
    'payhub' => ['icon' => '💳', 'kind' => 'Cards'],
    'blockpayne' => ['icon' => '₿', 'kind' => 'Cryptocurrency — non-custodial & processed rails'],
    'paypal' => ['icon' => '🅿️', 'kind' => 'PayPal checkout'],
    'crypto_manual' => ['icon' => '🪙', 'kind' => 'USDT (TRC-20) — proof reviewed by you'],
];
$enabledGateways = array_values(array_filter($gateways, static fn (array $g): bool => (int) ($g['is_enabled'] ?? 0) === 1));
?>
<style>
.admin-gw-hero {
    background: linear-gradient(135deg, #1e293b 0%, #0f172a 45%, #0c0e1a 100%);
    padding: 48px 40px;
    margin-bottom: 32px;
    border-radius: 16px;
    position: relative;
    overflow: hidden;
}
.admin-gw-hero::after {
    content: '';
    position: absolute;
    inset: 0;
    background: radial-gradient(ellipse at 80% 50%, rgba(37,99,235,.08) 0%, transparent 70%);
    pointer-events: none;
}
.admin-gw-hero__content {
    position: relative;
    z-index: 1;
}
.admin-gw-hero__back {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #3b82f6;
    text-decoration: none;
    font-weight: 600;
    font-size: .9rem;
    margin-bottom: 12px;
    transition: all 0.2s;
}
.admin-gw-hero__back:hover {
    gap: 12px;
    color: #60a5fa;
}
.admin-gw-hero__title {
    font-family: 'Hanken Grotesk', sans-serif;
    font-size: 2rem;
    font-weight: 900;
    color: #fff;
    margin: 0;
}
.admin-gw-card {
    background: var(--cv-bg-surface);
    border: 1px solid var(--cv-border-default);
    border-radius: 12px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.06);
    margin-bottom: 20px;
    overflow: hidden;
}
.admin-gw-card__header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px 24px;
    border-bottom: 1px solid var(--cv-border-default);
    gap: 16px;
    flex-wrap: wrap;
}
.admin-gw-card__title {
    font-weight: 700;
    color: var(--cv-text-primary);
    margin: 0;
}
.admin-gw-card__actions {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.admin-gw-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 6px;
    font-size: .7rem;
    font-weight: 700;
    text-transform: uppercase;
}
.admin-gw-badge--enabled {
    background: linear-gradient(135deg, rgba(16,185,129,.2), rgba(5,150,105,.15));
    color: #10b981;
    border: 1px solid rgba(16,185,129,.3);
}
.admin-gw-badge--disabled {
    background: linear-gradient(135deg, rgba(107,114,128,.2), rgba(75,85,99,.15));
    color: #6b7280;
    border: 1px solid rgba(107,114,128,.3);
}
.admin-gw-badge--reseller {
    background: linear-gradient(135deg, rgba(139,92,246,.18), rgba(109,40,217,.14));
    color: #8b5cf6;
    border: 1px solid rgba(139,92,246,.3);
}
.admin-gw-dot {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    margin-right: 6px;
    vertical-align: middle;
}
.admin-gw-dot--on {
    background: #10b981;
    box-shadow: 0 0 0 3px rgba(16,185,129,.2);
}
.admin-gw-dot--off {
    background: #9ca3af;
    box-shadow: 0 0 0 3px rgba(156,163,175,.18);
}
.admin-gw-card--enabled {
    border-left: 3px solid #10b981;
}
.admin-gw-card--disabled {
    border-left: 3px solid var(--cv-border-default);
    opacity: .82;
}
.admin-gw-card--disabled .admin-gw-card__title {
    color: var(--cv-text-secondary);
}
.admin-gw-icon {
    width: 42px;
    height: 42px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.25rem;
    flex: none;
    background: linear-gradient(135deg, rgba(37,99,235,.12), rgba(37,99,235,.04));
    border: 1px solid rgba(37,99,235,.22);
}
.admin-gw-title-wrap {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.admin-gw-name {
    font-weight: 800;
    font-size: 1.02rem;
    color: var(--cv-text-primary);
    margin: 0;
    line-height: 1.2;
}
.admin-gw-kind {
    font-size: .72rem;
    color: var(--cv-text-secondary);
    margin: 2px 0 0;
}
.admin-gw-slug {
    font-family: 'Monaco', 'Courier New', monospace;
    font-size: .68rem;
    color: var(--cv-text-secondary);
    background: var(--cv-bg-surface-sunken);
    border: 1px solid var(--cv-border-default);
    border-radius: 4px;
    padding: 2px 6px;
    white-space: nowrap;
}
.admin-gw-btn--primary {
    background: linear-gradient(135deg, #10b981, #059669);
    color: #fff;
    border: none;
}
.admin-gw-btn--primary:hover {
    background: linear-gradient(135deg, #059669, #047857);
    border-color: transparent;
}
.admin-gw-hero__meta {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 14px;
    color: #cbd5e1;
    font-size: .85rem;
}
.admin-gw-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: rgba(255,255,255,.08);
    border: 1px solid rgba(255,255,255,.16);
    border-radius: 999px;
    padding: 4px 12px;
    font-size: .78rem;
    font-weight: 600;
    color: #e2e8f0;
}
.admin-gw-chip__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #10b981;
    box-shadow: 0 0 0 3px rgba(16,185,129,.25);
}
.admin-gw-btn {
    background: var(--cv-bg-surface-sunken);
    border: 1px solid var(--cv-border-default);
    border-radius: 6px;
    padding: 8px 16px;
    font-weight: 600;
    font-size: .85rem;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    transition: all 0.2s;
}
.admin-gw-btn:hover {
    background: var(--cv-bg-surface);
    border-color: var(--cv-color-brand-500);
}
.admin-gw-card__body {
    padding: 24px;
}
.admin-gw-field {
    margin-bottom: 16px;
}
.admin-gw-field label {
    display: block;
    font-size: .85rem;
    font-weight: 700;
    color: var(--cv-text-secondary);
    text-transform: uppercase;
    letter-spacing: .05em;
    margin-bottom: 6px;
}
.admin-gw-field input,
.admin-gw-field textarea {
    width: 100%;
    padding: 8px 12px;
    border: 1px solid var(--cv-border-default);
    border-radius: 6px;
    background: var(--cv-bg-surface);
    color: var(--cv-text-primary);
    font-size: .9rem;
    font-family: inherit;
    box-sizing: border-box;
}
.admin-gw-field input:focus,
.admin-gw-field textarea:focus {
    outline: none;
    border-color: var(--cv-color-brand-500);
    box-shadow: 0 0 0 3px rgba(37,99,235,0.1);
}
.admin-gw-field textarea {
    resize: vertical;
    min-height: 100px;
}
.admin-gw-btn-save {
    background: linear-gradient(135deg, #3b82f6, #2563eb);
    color: white;
    border: none;
    border-radius: 6px;
    padding: 8px 16px;
    font-weight: 700;
    font-size: .85rem;
    cursor: pointer;
    transition: all 0.2s;
}
.admin-gw-btn-save:hover {
    background: linear-gradient(135deg, #2563eb, #1d4ed8);
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(37,99,235,.3);
}
.admin-gw-hint {
    color: var(--cv-text-secondary);
    font-size: .8rem;
    margin-top: 12px;
    padding: 8px 12px;
    background: var(--cv-bg-surface-sunken);
    border-radius: 6px;
}
.admin-gw-code {
    background: var(--cv-bg-surface-sunken);
    padding: 4px 8px;
    border-radius: 4px;
    font-family: 'Monaco', 'Courier New', monospace;
    font-size: .8rem;
    word-break: break-all;
}
.admin-gw-copy-btn {
    background: var(--cv-bg-surface-sunken);
    border: 1px solid var(--cv-border-default);
    border-radius: 4px;
    padding: 4px 8px;
    font-size: .7rem;
    cursor: pointer;
    font-weight: 600;
    transition: all 0.2s;
}
.admin-gw-copy-btn:hover {
    background: var(--cv-bg-surface);
    border-color: var(--cv-color-brand-500);
}
@media (max-width: 768px) {
    .admin-gw-hero {
        padding: 32px 24px;
    }
    .admin-gw-hero__title {
        font-size: 1.5rem;
    }
    .admin-gw-card__header {
        flex-direction: column;
        align-items: flex-start;
    }
}
</style>

<!-- Hero Section -->
<div class="admin-gw-hero">
    <div class="admin-gw-hero__content">
        <a href="/admin" class="admin-gw-hero__back">
            <span>←</span>
            <span>Back to Dashboard</span>
        </a>
        <h1 class="admin-gw-hero__title">💳 Payment Gateways</h1>
        <div class="admin-gw-hero__meta">
            <span><?= count($enabledGateways) ?> of <?= count($gateways) ?> active</span>
            <?php foreach ($enabledGateways as $enabledGateway): ?>
                <span class="admin-gw-chip"><span class="admin-gw-chip__dot"></span><?= e($enabledGateway['name']) ?></span>
            <?php endforeach; ?>
            <?php if ($enabledGateways === []): ?>
                <span style="color:#f87171;font-weight:600;">⚠ No gateway is enabled — clients cannot pay until you switch one on below.</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php $bpSyncFlash = $blockpayneSyncFlash ?? null; ?>
<?php if (is_array($bpSyncFlash)): ?>
    <div class="cv-alert <?= ($bpSyncFlash['kind'] ?? '') === 'ok' ? 'cv-alert--success' : 'cv-field-error' ?>" style="margin-bottom:var(--cv-space-4);">
        <?= ($bpSyncFlash['kind'] ?? '') === 'ok' ? '✓ ' : '✕ ' ?><?= e((string) ($bpSyncFlash['message'] ?? '')) ?>
    </div>
<?php endif; ?>

<?php foreach ($gateways as $gateway): ?>
    <?php
    $config = json_decode((string) ($gateway['config'] ?? '{}'), true) ?: [];
    $gwType = $gwTypes[(string) $gateway['slug']] ?? ['icon' => '🔌', 'kind' => 'Payment gateway'];
    ?>
    <div class="admin-gw-card <?= (int) $gateway['is_enabled'] === 1 ? 'admin-gw-card--enabled' : 'admin-gw-card--disabled' ?>">
        <div class="admin-gw-card__header">
            <div class="admin-gw-title-wrap">
                <span class="admin-gw-icon"><?= $gwType['icon'] ?></span>
                <div>
                    <h3 class="admin-gw-name"><?= e($gateway['name']) ?></h3>
                    <p class="admin-gw-kind"><?= e($gwType['kind']) ?></p>
                </div>
                <span class="admin-gw-slug"><?= e($gateway['slug']) ?></span>
            </div>
            <div class="admin-gw-card__actions">
                <?php if ($gateway['is_enabled']): ?>
                    <span class="admin-gw-badge admin-gw-badge--enabled"><span class="admin-gw-dot admin-gw-dot--on"></span>Enabled</span>
                <?php else: ?>
                    <span class="admin-gw-badge admin-gw-badge--disabled"><span class="admin-gw-dot admin-gw-dot--off"></span>Disabled</span>
                <?php endif; ?>
                <?php $resellerEnabled = (int) ($gateway['reseller_enabled'] ?? 1) === 1; ?>
                <span class="admin-gw-badge <?= $resellerEnabled ? 'admin-gw-badge--reseller' : 'admin-gw-badge--disabled' ?>"
                      title="<?= $resellerEnabled ? 'Available to reseller customers' : 'Hidden from reseller customers — still available on the main site' ?>">
                    Resellers: <?= $resellerEnabled ? 'On' : 'Off' ?>
                </span>
                <form method="post" action="/admin/gateways/<?= e($gateway['slug']) ?>/toggle" style="margin:0;"><?= csrf_field() ?>
                    <button class="admin-gw-btn <?= $gateway['is_enabled'] ? '' : 'admin-gw-btn--primary' ?>" type="submit"><?= $gateway['is_enabled'] ? '🔌 Disable' : '✓ Enable' ?></button>
                </form>
                <form method="post" action="/admin/gateways/<?= e($gateway['slug']) ?>/toggle-reseller" style="margin:0;"><?= csrf_field() ?>
                    <button class="admin-gw-btn" type="submit"><?= $resellerEnabled ? '🏪 Disable for Resellers' : '🏪 Enable for Resellers' ?></button>
                </form>
            </div>
        </div>
        <div class="admin-gw-card__body">

        <?php if ($gateway['slug'] === 'manual'): ?>
            <form method="post" action="/admin/gateways/manual/config"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label>Bank Transfer Instructions (shown to clients on unpaid invoices)</label>
                    <textarea name="bank_details"><?= e((string) ($config['bank_details'] ?? '')) ?></textarea>
                </div>
                <button class="admin-gw-btn-save" type="submit">💾 Save Instructions</button>
            </form>
        <?php elseif ($gateway['slug'] === 'paystack'): ?>
            <form method="post" action="/admin/gateways/paystack/config"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label>Secret Key</label>
                    <input type="password" name="secret_key" placeholder="<?= !empty($config['secret_key']) ? '••••••••  (leave blank to keep)' : 'sk_...' ?>">
                </div>
                <div class="admin-gw-field">
                    <label>Public Key</label>
                    <input name="public_key" value="<?= e((string) ($config['public_key'] ?? '')) ?>" placeholder="pk_...">
                </div>
                <div class="admin-gw-field">
                    <label>Gateway Currency (e.g. NGN, USD, EUR)</label>
                    <input name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'NGN')) ?>" placeholder="NGN">
                </div>
                <button class="admin-gw-btn-save" type="submit">💾 Save Paystack Config</button>
            </form>
            <div class="admin-gw-hint">
                <strong>Webhook URL:</strong> <span class="admin-gw-code" id="webhook-paystack"><?= e($webhookUrl('paystack')) ?></span>
                <button type="button" class="admin-gw-copy-btn" data-copy-target="#webhook-paystack">📋 Copy</button>
                — Add this in your Paystack dashboard.
            </div>
        <?php elseif ($gateway['slug'] === 'flutterwave'): ?>
            <form method="post" action="/admin/gateways/flutterwave/config"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label>Secret Key</label>
                    <input type="password" name="secret_key" placeholder="<?= !empty($config['secret_key']) ? '••••••••  (leave blank to keep)' : 'FLWSECK_...' ?>">
                </div>
                <div class="admin-gw-field">
                    <label>Public Key</label>
                    <input name="public_key" value="<?= e((string) ($config['public_key'] ?? '')) ?>" placeholder="FLWPUBK_...">
                </div>
                <div class="admin-gw-field">
                    <label>Webhook Secret Hash</label>
                    <input type="password" name="secret_hash" placeholder="<?= !empty($config['secret_hash']) ? '••••••••  (leave blank to keep)' : 'set in Flutterwave dashboard' ?>">
                </div>
                <div class="admin-gw-field">
                    <label>Gateway Currency (e.g. NGN, USD, EUR)</label>
                    <input name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'NGN')) ?>" placeholder="NGN">
                </div>
                <button class="admin-gw-btn-save" type="submit">💾 Save Flutterwave Config</button>
            </form>
            <div class="admin-gw-hint">
                <strong>Webhook URL:</strong> <span class="admin-gw-code" id="webhook-flutterwave"><?= e($webhookUrl('flutterwave')) ?></span>
                <button type="button" class="admin-gw-copy-btn" data-copy-target="#webhook-flutterwave">📋 Copy</button>
                — Add in your Flutterwave dashboard with the same secret hash.
            </div>
        <?php elseif ($gateway['slug'] === 'payhub'): ?>
            <form method="post" action="/admin/gateways/payhub/config" style="margin-top:var(--cv-space-3);"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label style="">Secret Key</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" type="password" name="secret_key" placeholder="<?= !empty($config['secret_key']) ? '••••••••  (leave blank to keep)' : 'sk_live_...' ?>">
                </div>
                <div class="admin-gw-field">
                    <label style="">Public Key</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="public_key" value="<?= e((string) ($config['public_key'] ?? '')) ?>" placeholder="pk_live_...">
                </div>
                <div class="admin-gw-field">
                    <label style="">Webhook Secret Hash</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" type="password" name="secret_hash" placeholder="<?= !empty($config['secret_hash']) ? '••••••••  (leave blank to keep)' : 'Webhook signature key' ?>">
                </div>
                <div class="admin-gw-field">
                    <label style="">Gateway Currency (e.g. NGN, USD, EUR)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'NGN')) ?>" placeholder="NGN">
                </div>
                <button class="admin-gw-btn-save" type="submit">Save Payhub Config</button>
            </form>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);display:flex;align-items:center;gap:var(--cv-space-2);">
                Webhook URL: <code id="webhook-payhub"><?= e($webhookUrl('payhub')) ?></code>
                <button type="button" class="cv-btn cv-btn--secondary" style="padding:2px var(--cv-space-2);font-size:var(--cv-text-xs);" data-copy-target="#webhook-payhub">Copy</button>
                — add this in your Payhub dashboard.
            </p>
        <?php elseif ($gateway['slug'] === 'blockpayne'): ?>
            <form method="post" action="/admin/gateways/blockpayne/config" style="margin-top:var(--cv-space-3);"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label style="">API Key (bp_live_…)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" type="password" name="api_key" placeholder="<?= !empty($config['api_key']) ? '••••••••  (leave blank to keep)' : 'bp_live_…' ?>">
                </div>
                <div class="admin-gw-field">
                    <label style="">Webhook Secret</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" type="password" name="webhook_secret" placeholder="<?= !empty($config['webhook_secret']) ? '••••••••  (leave blank to keep)' : 'Webhook signing secret' ?>">
                </div>
                <div class="admin-gw-field">
                    <label style="">Checkout Rail</label>
                    <select style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="checkout_mode">
                        <option value="direct" <?= ($config['checkout_mode'] ?? 'direct') === 'direct' ? 'selected' : '' ?>>Direct to your wallet (non-custodial, 1.00%)</option>
                        <option value="nowpayments" <?= ($config['checkout_mode'] ?? '') === 'nowpayments' ? 'selected' : '' ?>>Processed — custodial, pilot (0.50%, BTC / USDT-TRC20 only)</option>
                    </select>
                </div>
                <div class="admin-gw-field">
                    <label style="">Preferred processed-rail coin (list auto-synced from BlockPayne — you get an error-free fallback if your preferred coin is dropped)</label>
                    <select style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="nowpayments_coin">
                        <?php
                        // The coin lists come from the LIVE BlockPayne API
                        // (GET /balance + GET /provider, cached ~10 min) —
                        // never a hardcoded set. When no sync exists yet
                        // (no API key, or first load before the first
                        // successful sync) the card falls back to the
                        // documented launch sets and says so.
                        $bpCoins = $blockpayneCoins ?? null;
                        $custodialCoins = is_array($bpCoins) && ($bpCoins['custodial'] ?? []) !== [] ? $bpCoins['custodial'] : ['BTC', 'USDT-TRC20'];
                        $directCoins = is_array($bpCoins) && ($bpCoins['direct'] ?? []) !== [] ? $bpCoins['direct'] : ['BTC', 'BCH', 'LTC', 'ETH', 'USDT-TRC20', 'USDT-ERC20'];
                        $preferredCoin = strtoupper((string) ($config['nowpayments_coin'] ?? 'BTC')) ?: 'BTC';
                        ?>
                        <?php foreach ($custodialCoins as $coin): ?>
                            <option value="<?= e($coin) ?>" <?= $preferredCoin === strtoupper($coin) ? 'selected' : '' ?>><?= e($coin === 'USDT-TRC20' ? 'USDT (TRC-20)' : $coin) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="admin-gw-field">
                    <label style="">Gateway Currency (USD, NGN, EUR, GBP)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'USD')) ?>" placeholder="USD">
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                    <button class="admin-gw-btn-save" type="submit">Save BlockPayne Config</button>
                </div>
            </form>
            <form method="post" action="/admin/gateways/blockpayne/sync" style="margin:10px 0 0;"><?= csrf_field() ?>
                <button class="admin-gw-btn" type="submit">⟳ Sync coin lists now</button>
                <span style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-left:8px;">Pulls both rails' live accepted coins from BlockPayne immediately and tells you exactly why a sync fails (bad key, blocked connection, no wallets connected).</span>
            </form>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);display:flex;align-items:center;gap:var(--cv-space-2);">
                Webhook URL: <code id="webhook-blockpayne"><?= e($webhookUrl('blockpayne')) ?></code>
                <button type="button" class="cv-btn cv-btn--secondary" style="padding:2px var(--cv-space-2);font-size:var(--cv-text-xs);" data-copy-target="#webhook-blockpayne">Copy</button>
                — add this in your BlockPayne dashboard (events invoice.confirmed).
            </p>
            <?php if (is_array($bpCoins) && ($bpCoins['fallback'] ?? false) !== true): ?>
                <div style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);border:1px solid var(--cv-border-default);border-radius:8px;padding:10px 12px;background:var(--cv-bg-surface-sunken);">
                    <strong>Active coins — auto-synced from BlockPayne</strong>
                    <?php if (($bpCoins['stale'] ?? false) === true): ?>
                        <span style="color:#b45309;">(partly from last good sync — refresh failed this time)</span>
                    <?php endif; ?>
                    <div style="margin-top:6px;">
                        <span style="color:var(--cv-text-primary);font-weight:600;">Direct (non-custodial):</span>
                        <?= e(implode(', ', $directCoins)) ?>
                        — buyers pick any of these in the checkout (kept current automatically).
                    </div>
                    <div style="margin-top:4px;">
                        <span style="color:var(--cv-text-primary);font-weight:600;">Processed (custodial):</span>
                        <?= e(implode(', ', $custodialCoins)) ?>
                        <?php if (($bpCoins['custodial_enabled'] ?? null) === false): ?>
                            <span style="color:#b45309;">— rail currently NOT enabled for your account (pilot)</span>
                        <?php elseif (($bpCoins['custodial_enabled'] ?? null) === true): ?>
                            — rail enabled for your account
                        <?php endif; ?>
                    </div>
                    <div style="margin-top:6px;color:var(--cv-text-secondary);">
                        Synced <?= !empty($bpCoins['fetched_at']) ? e(date('Y-m-d H:i', (int) $bpCoins['fetched_at'])) : '—' ?> · auto-refreshes about every 10 minutes.
                    </div>
                </div>
            <?php else: ?>
                <div style="color:#b45309;font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);">
                    Coin lists not synced yet — click “⟳ Sync coin lists now” (or reload this page) to pull the live accepted coins from BlockPayne. (Showing documented defaults until then.)
                </div>
                <?php $bpIssues = $blockpayneSyncIssues ?? null; ?>
                <?php if (is_array($bpIssues) && array_filter($bpIssues)): ?>
                    <?php $bpIssueLabels = ['currencies' => 'Accepted coins (currencies endpoint)', 'balance' => 'Balance (direct rail)', 'provider' => 'Provider (processed rail)']; ?>
                    <div style="color:#b91c1c;font-size:var(--cv-text-xs);margin-top:6px;">
                        <?php foreach ($bpIssues as $bpEndpoint => $bpIssue): ?>
                            <?php if ($bpIssue === null) { continue; } ?>
                            <div>• <?= e((string) ($bpIssueLabels[(string) $bpEndpoint] ?? ucfirst((string) $bpEndpoint))) ?>: <?= e((string) $bpIssue) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);">
                The “Processed (custodial)” rail is settled by BlockPayne's processed provider and is pilot-gated on their side —
                if it is not yet enabled for your account, invoice creation fails with a clear error; switch the rail back to
                “Direct to your wallet” to keep accepting crypto while the processed rail is off.
            </p>
        <?php elseif ($gateway['slug'] === 'paypal'): ?>
            <form method="post" action="/admin/gateways/paypal/config" style="margin-top:var(--cv-space-3);"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label style="">Client ID</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="client_id" value="<?= e((string) ($config['client_id'] ?? '')) ?>" placeholder="AeA1QIZX...">
                </div>
                <div class="admin-gw-field">
                    <label style="">Client Secret</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" type="password" name="client_secret" placeholder="<?= !empty($config['client_secret']) ? '••••••••  (leave blank to keep)' : 'EOFHW...' ?>">
                </div>
                <div class="admin-gw-field">
                    <label style="">Webhook ID (from your PayPal app's Webhooks page)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="webhook_id" value="<?= e((string) ($config['webhook_id'] ?? '')) ?>" placeholder="8PT597110X687430LKGECATA">
                </div>
                <div class="admin-gw-field">
                    <label style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="sandbox" value="1" <?= !empty($config['sandbox']) ? 'checked' : '' ?>>
                        Use PayPal Sandbox (testing)
                    </label>
                </div>
                <div class="admin-gw-field">
                    <label style="">Gateway Currency (e.g. USD, EUR, GBP)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'USD')) ?>" placeholder="USD">
                </div>
                <button class="admin-gw-btn-save" type="submit">Save PayPal Config</button>
            </form>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);display:flex;align-items:center;gap:var(--cv-space-2);">
                Webhook URL: <code id="webhook-paypal"><?= e($webhookUrl('paypal')) ?></code>
                <button type="button" class="cv-btn cv-btn--secondary" style="padding:2px var(--cv-space-2);font-size:var(--cv-text-xs);" data-copy-target="#webhook-paypal">Copy</button>
                — add this in your PayPal app's Webhooks page, subscribed to PAYMENT.CAPTURE.COMPLETED and CHECKOUT.ORDER.APPROVED.
            </p>
        <?php elseif ($gateway['slug'] === 'crypto_manual'): ?>
            <form method="post" action="/admin/gateways/crypto_manual/config" style="margin-top:var(--cv-space-3);"><?= csrf_field() ?>
                <div class="admin-gw-field">
                    <label style="">USDT (TRC-20) Wallet Address</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem; font-family:monospace;" name="wallet_address" value="<?= e((string) ($config['wallet_address'] ?? '')) ?>" placeholder="TXYourTRC20WalletAddress33chars">
                    <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:4px;">Clients send USDT on the TRON network here and upload proof; you approve under Billing → Crypto Payments. Double-check the network — a wrong address loses the funds.</p>
                </div>
                <div class="admin-gw-field">
                    <label style="">Payment Instructions Shown to Clients</label>
                    <textarea style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="instructions" rows="3" placeholder="e.g. Transfers confirm in 1–2 minutes; include the invoice number as memo."><?= e((string) ($config['instructions'] ?? '')) ?></textarea>
                </div>
                <div class="admin-gw-field">
                    <label style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="enable_for_clients" value="1" <?= (int) ($config['enable_for_clients'] ?? 1) === 1 ? 'checked' : '' ?>>
                        Available to platform clients
                    </label>
                    <label style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:600;cursor:pointer;margin-top:6px;">
                        <input type="checkbox" name="enable_for_resellers" value="1" <?= (int) ($config['enable_for_resellers'] ?? 1) === 1 ? 'checked' : '' ?>>
                        Available to resellers (paying their own invoices)
                    </label>
                    <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:4px;">Resellers' own storefront customers follow the "Reseller customers" toggle on this card and start disabled — they keep paying through your normal gateways.</p>
                </div>
                <div class="admin-gw-field">
                    <label style="">Quote Currency (USD = default for crypto)</label>
                    <input style="width:100%; padding:8px 12px; border:1px solid var(--cv-border-default); border-radius:6px; background:var(--cv-bg-surface); color:var(--cv-text-primary); font-size:.9rem;" name="gateway_currency" value="<?= e((string) ($config['gateway_currency'] ?? 'USD')) ?>" placeholder="USD">
                </div>
                <button class="admin-gw-btn-save" type="submit">Save Crypto Config</button>
            </form>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin-top:var(--cv-space-2);">
                No API or webhook — payments are approved by hand on <a href="/admin/crypto-payments">Crypto Payments</a>.
            </p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<!-- Gateway Execution Logs Card -->
<div class="admin-gw-card" style="margin-top: 32px;">
    <div class="admin-gw-card__header">
        <h3 class="admin-gw-card__title">📜 Live Payment Gateway Execution Logs</h3>
        <span style="font-size: .8rem; color: var(--cv-text-secondary);">Recorded automatically whenever a client clicks any payment button</span>
    </div>
    <div style="padding: 20px 24px;">
        <?php if (empty($gatewayLogs)): ?>
            <p style="color: var(--cv-text-secondary); margin: 0; font-size: .85rem;">No payment gateway execution logs recorded yet. Logs will automatically appear here when clients click any payment button on invoices.</p>
        <?php else: ?>
            <div style="background: #0f172a; color: #38bdf8; font-family: monospace; font-size: .8rem; padding: 16px; border-radius: 8px; max-height: 400px; overflow-y: auto; white-space: pre-wrap; line-height: 1.5;">
                <?php foreach ($gatewayLogs as $logEntry): ?>
                    <?= e($logEntry) . "\n" ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
