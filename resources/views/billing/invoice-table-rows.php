<?php
/**
 * Admin invoices table body — the row loop shared by the full page render
 * (billing.invoices-index) and the live data endpoint (/admin/invoices/data),
 * so a swapped-in fragment is markup-identical to a server-rendered one.
 *
 * @var array{data: array<int, array<string, mixed>>, total: int, page: int, perPage: int} $results
 */
?>
<?php foreach ($results['data'] as $invoice): ?>
    <tr>
        <td>
            <?php if ($invoice['status'] === 'unpaid'): ?>
                <input type="checkbox" name="invoice_ids[]" value="<?= (int) $invoice['id'] ?>" data-invoice-checkbox data-select-all-item="[data-invoice-checkbox]" aria-label="Select invoice <?= (int) $invoice['id'] ?>" style="cursor:pointer;">
            <?php endif; ?>
        </td>
        <td>
            <a href="/admin/invoices/<?= (int) $invoice['id'] ?>"><strong>INV-<?= (int) $invoice['id'] ?></strong></a>
        </td>
        <td>
            <div style="display: flex; flex-direction: column; gap: 4px;">
                <strong><?= e($invoice['first_name'] . ' ' . $invoice['last_name']) ?></strong>
                <span style="font-size: .8rem; color: var(--cv-text-secondary);"><?= e($invoice['client_email']) ?></span>
            </div>
        </td>
        <td>
            <span style="font-family: 'Monaco', 'Courier New', monospace; font-weight: 700;">
                <?php // NULL currency_id means "stored in the base currency already" — rate 1.0, never re-converted (see CurrencyService::formatLocked). ?>
                <?= e($invoice['currency_symbol'] ?? '$') ?><?= number_format(round((float) $invoice['total'] * ($invoice['currency_id'] !== null ? (float) ($invoice['currency_rate'] ?: 1) : 1.0), 2), 2) ?>
            </span>
            <span style="font-size: .75rem; color: var(--cv-text-secondary); margin-left: 6px;">
                <?= e($invoice['currency_code'] ?? 'USD') ?>
            </span>
        </td>
        <td style="font-size: .9rem; color: var(--cv-text-secondary);"><?= e($invoice['due_date']) ?></td>
        <td>
            <?php if ($invoice['status'] === 'paid'): ?>
                <span class="admin-badge admin-badge--paid">Paid</span>
            <?php elseif ($invoice['status'] === 'unpaid'): ?>
                <span class="admin-badge admin-badge--unpaid">Unpaid</span>
            <?php else: ?>
                <span class="admin-badge admin-badge--other"><?= e($invoice['status']) ?></span>
            <?php endif; ?>
        </td>
        <td>
            <?php
            // How the invoice was settled: the gateway slugs of its COMPLETED
            // transactions, aggregated by the list query as paid_via
            // ('credit' = client wallet balance applied by CreditService).
            // Unpaid/cancelled invoices have none and show an em dash.
            $paidViaLabels = [
                'credit' => ['Wallet balance', '👛', '#b45309'],
                'crypto_manual' => ['Crypto (manual review)', '🪙', '#0f766e'],
                'manual' => ['Bank transfer', '🏦', '#475569'],
                'paystack' => ['Paystack', '💳', '#0f766e'],
                'flutterwave' => ['Flutterwave', '💳', '#7c3aed'],
                'payhub' => ['Payhub', '💳', '#1d4ed8'],
                'blockpayne' => ['BlockPayne', '₿', '#b45309'],
                'paypal' => ['PayPal', '🅿️', '#1d4ed8'],
            ];
            $paidViaSlugs = array_values(array_filter(array_map('trim', explode(',', (string) ($invoice['paid_via'] ?? '')))));
            ?>
            <?php if ($paidViaSlugs === []): ?>
                <span style="font-size:.8rem;color:var(--cv-text-secondary);">—</span>
            <?php else: ?>
                <div style="display:flex;flex-direction:column;gap:4px;align-items:flex-start;">
                    <?php foreach ($paidViaSlugs as $paidViaSlug): ?>
                        <?php [$paidViaLabel, $paidViaIcon, $paidViaColor] = $paidViaLabels[$paidViaSlug]
                            ?? [ucwords(str_replace(['_', '-'], ' ', $paidViaSlug)), '🔌', '#475569']; ?>
                        <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:999px;font-size:.72rem;font-weight:700;white-space:nowrap;background:var(--cv-bg-surface-sunken);border:1px solid var(--cv-border-default);color:<?= $paidViaColor ?>;">
                            <span aria-hidden="true"><?= $paidViaIcon ?></span><?= e($paidViaLabel) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </td>
        <td style="text-align: center;">
            <div style="display:flex;flex-direction:column;gap:4px;align-items:center;">
                <a href="/admin/invoices/<?= (int) $invoice['id'] ?>" class="admin-btn admin-btn--secondary" style="padding: 6px 12px; font-size: .75rem; margin: 0;">View</a>
                <?php if ($invoice['status'] === 'unpaid'): ?>
                    <?php // Mark paid straight from the list — no need to open the invoice. The hidden POST form (with the CSRF token) is injected by app.js (adminInjectedMarkPaidForms), mirroring the client listing's cancel buttons; rows are swapped live, so the forms are re-injected after every swap. ?>
                    <button type="submit" form="markpaid-form-<?= (int) $invoice['id'] ?>" class="admin-btn admin-btn--secondary"
                            style="padding: 6px 12px; font-size: .75rem; margin: 0; background: #15803d; color: #fff; border-color: #15803d;">✓ Mark paid</button>
                <?php endif; ?>
            </div>
        </td>
    </tr>
<?php endforeach; ?>
