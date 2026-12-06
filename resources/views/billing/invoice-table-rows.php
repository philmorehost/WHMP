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
        <td style="text-align: center;">
            <a href="/admin/invoices/<?= (int) $invoice['id'] ?>" class="admin-btn admin-btn--secondary" style="padding: 6px 12px; font-size: .75rem; margin: 0;">View</a>
        </td>
    </tr>
<?php endforeach; ?>
