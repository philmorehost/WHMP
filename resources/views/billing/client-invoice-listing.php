<?php
/**
 * Client invoice listing — the dynamic region of the My Invoices page
 * (status tabs, grid/list renderings, pagination, pay-selected footer),
 * shared by the full page render (billing.client-invoices-index) and the
 * live data endpoint (/client/invoices/data), so an app.js swap-in is
 * markup-identical to a server-rendered page.
 *
 * Must live INSIDE the mass-pay <form> (the checkboxes are its inputs);
 * cancel forms are appended OUTSIDE it by the page + app.js re-injection —
 * HTML forbids nested forms.
 *
 * @var array{data: array<int, array<string, mixed>>, total: int, page: int, perPage: int} $pagination
 * @var array<int, array<string, mixed>> $invoices
 * @var string $statusFilter
 * @var array{all: int, unpaid: int, paid: int, cancelled: int, refunded: int}|array{} $counts
 * @var \CodeVault\Billing\CurrencyService $currencyService
 * @var array<string, mixed> $clientCurrency
 */
$totalPages = max(1, (int) ceil(($pagination['total'] ?? count($invoices)) / ($pagination['perPage'] ?? 12)));
$currentPage = $pagination['page'] ?? 1;
$tabCounts = $counts ?? [];
?>
    <!-- Status Filter Bar — live: app.js prefetches every tab's fragment on load
         and swaps this region instantly on click (no page reload). -->
    <div class="invoices-status-bar" id="invoice-status-tabs">
        <a href="/client/invoices" data-invoice-tab data-tab-status="" class="invoices-status-link <?= $statusFilter === '' ? 'active' : '' ?>">All (<span data-tab-count="all"><?= (int) ($tabCounts['all'] ?? $pagination['total'] ?? count($invoices)) ?></span>)</a>
        <a href="/client/invoices?status=unpaid" data-invoice-tab data-tab-status="unpaid" class="invoices-status-link <?= $statusFilter === 'unpaid' ? 'active' : '' ?>">Unpaid (<span data-tab-count="unpaid"><?= (int) ($tabCounts['unpaid'] ?? 0) ?></span>)</a>
        <a href="/client/invoices?status=paid" data-invoice-tab data-tab-status="paid" class="invoices-status-link <?= $statusFilter === 'paid' ? 'active' : '' ?>">Paid (<span data-tab-count="paid"><?= (int) ($tabCounts['paid'] ?? 0) ?></span>)</a>
        <a href="/client/invoices?status=cancelled" data-invoice-tab data-tab-status="cancelled" class="invoices-status-link <?= $statusFilter === 'cancelled' ? 'active' : '' ?>">Cancelled (<span data-tab-count="cancelled"><?= (int) ($tabCounts['cancelled'] ?? 0) ?></span>)</a>
        <a href="/client/invoices?status=refunded" data-invoice-tab data-tab-status="refunded" class="invoices-status-link <?= $statusFilter === 'refunded' ? 'active' : '' ?>">Refunded (<span data-tab-count="refunded"><?= (int) ($tabCounts['refunded'] ?? 0) ?></span>)</a>
    </div>

    <!-- Invoices Grid / List or Empty State -->
    <?php if ($invoices === []): ?>
        <div class="empty-state-invoices">
            <div class="empty-state-invoices__icon">📋</div>
            <h2 class="empty-state-invoices__title">No Invoices Found</h2>
            <p class="empty-state-invoices__text">
                <?= $statusFilter !== '' ? 'No invoices match this status filter.' : 'You do not have any invoices yet.' ?>
            </p>
        </div>
    <?php else: ?>
        <!-- Grid Container -->
        <div id="invoices-container-grid">
            <div class="invoices-grid" id="invoices-list">
                <?php foreach ($invoices as $invoice): ?>
                    <div class="invoice-card" style="cursor:pointer;<?= $invoice['status'] === 'unpaid' ? 'border-left: 4px solid #ef4444;' : ($invoice['status'] === 'cancelled' ? 'border-left: 4px solid #6b7280;' : 'border-left: 4px solid #10b981;') ?>" data-open-url="/client/invoices/<?= (int) $invoice['id'] ?>">
                        <div class="invoice-card__header">
                            <h3 class="invoice-card__number">INV-<?= (int) $invoice['id'] ?></h3>
                            <div class="invoice-card__status">
                                <?php if ($invoice['status'] === 'paid'): ?>
                                    <span class="cv-badge" style="background: linear-gradient(135deg, #10b981, #059669); color: white; padding: 6px 12px; border-radius: 8px; font-size: .75rem; font-weight: 700; text-transform: uppercase;">Paid</span>
                                <?php elseif ($invoice['status'] === 'cancelled'): ?>
                                    <span class="cv-badge" style="background: linear-gradient(135deg, #6b7280, #4b5563); color: white; padding: 6px 12px; border-radius: 8px; font-size: .75rem; font-weight: 700; text-transform: uppercase;">Cancelled</span>
                                <?php else: ?>
                                    <span class="cv-badge" style="background: linear-gradient(135deg, #ef4444, #dc2626); color: white; padding: 6px 12px; border-radius: 8px; font-size: .75rem; font-weight: 700; text-transform: uppercase;">Unpaid</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="invoice-card__body">
                            <div class="invoice-card__amount">
                                <span class="invoice-card__amount-label">Amount Due</span>
                                <span class="invoice-card__amount-value"><?= e($currencyService->formatDocument((float) $invoice['total'], $invoice['currency_id'] !== null ? (int) $invoice['currency_id'] : null, (float) ($invoice['currency_rate'] ?? 1.0), $clientCurrency)) ?></span>
                            </div>

                            <div class="invoice-card__info-row">
                                <span class="invoice-card__info-label">Due Date</span>
                                <span class="invoice-card__info-value"><?= e($invoice['due_date']) ?></span>
                            </div>
                        </div>

                        <div class="invoice-card__footer">
                            <a href="/client/invoices/<?= (int) $invoice['id'] ?>" class="invoice-card__action">View Details</a>
                            <?php if ($invoice['status'] === 'unpaid' && empty($invoice['parent_invoice_id'])): ?>
                                <button type="submit" form="cancel-form-<?= (int) $invoice['id'] ?>" class="invoice-card__action" style="background: #dc2626; flex: 0 0 auto;">Cancel</button>
                                <label class="invoice-card__checkbox">
                                    <input type="checkbox" name="invoice_ids[]" value="<?= (int) $invoice['id'] ?>" class="inv-chk" style="cursor: pointer; width: 18px; height: 18px;">
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Table / List Container -->
        <div id="invoices-container-list" style="display: none; margin-bottom: 32px; background: var(--cv-bg-surface); border: 1px solid var(--cv-border-default); border-radius: 12px; overflow: hidden;">
            <div style="overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem; text-align: left;">
                    <thead>
                        <tr style="background: var(--cv-bg-surface-sunken); border-bottom: 1px solid var(--cv-border-default); color: var(--cv-text-secondary); font-weight: 700; font-size: 0.8rem; text-transform: uppercase;">
                            <th style="padding: 14px 16px; width: 40px; text-align: center;"></th>
                            <th style="padding: 14px 16px;">Invoice #</th>
                            <th style="padding: 14px 16px;">Status</th>
                            <th style="padding: 14px 16px;">Due Date</th>
                            <th style="padding: 14px 16px; text-align: right;">Amount Due</th>
                            <th style="padding: 14px 16px; text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="invoices-table-body">
                        <?php foreach ($invoices as $invoice): ?>
                            <tr style="border-bottom: 1px solid var(--cv-border-default); cursor:pointer;" data-open-url="/client/invoices/<?= (int) $invoice['id'] ?>">
                                <td style="padding: 14px 16px; text-align: center;">
                                    <?php if ($invoice['status'] === 'unpaid' && empty($invoice['parent_invoice_id'])): ?>
                                        <input type="checkbox" name="invoice_ids[]" value="<?= (int) $invoice['id'] ?>" class="inv-chk" style="cursor: pointer; width: 16px; height: 16px;">
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 14px 16px; font-weight: 700; font-family: monospace;">
                                    <a href="/client/invoices/<?= (int) $invoice['id'] ?>" style="color: var(--cv-color-brand-500); text-decoration: none;">INV-<?= (int) $invoice['id'] ?></a>
                                </td>
                                <td style="padding: 14px 16px;">
                                    <?php if ($invoice['status'] === 'paid'): ?>
                                        <span style="color: #10b981; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; background: rgba(16,185,129,0.1); padding: 4px 8px; border-radius: 4px;">Paid</span>
                                    <?php elseif ($invoice['status'] === 'cancelled'): ?>
                                        <span style="color: #6b7280; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; background: rgba(107,114,128,0.1); padding: 4px 8px; border-radius: 4px;">Cancelled</span>
                                    <?php elseif (!empty($invoice['parent_invoice_id'])): ?>
                                        <span title="This invoice is part of a consolidated payment" style="color: #2563eb; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; background: rgba(37,99,235,0.1); padding: 4px 8px; border-radius: 4px;">Included in INV-<?= (int) $invoice['parent_invoice_id'] ?></span>
                                    <?php else: ?>
                                        <span style="color: #ef4444; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; background: rgba(239,68,68,0.1); padding: 4px 8px; border-radius: 4px;">Unpaid</span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding: 14px 16px; color: var(--cv-text-secondary);"><?= e($invoice['due_date']) ?></td>
                                <td style="padding: 14px 16px; text-align: right; font-weight: 700; font-family: monospace;">
                                    <?= e($currencyService->formatDocument((float) $invoice['total'], $invoice['currency_id'] !== null ? (int) $invoice['currency_id'] : null, (float) ($invoice['currency_rate'] ?? 1.0), $clientCurrency)) ?>
                                </td>
                                <td style="padding: 14px 16px; text-align: right;">
                                    <div style="display: flex; gap: 6px; justify-content: flex-end; align-items: center;">
                                        <a href="/client/invoices/<?= (int) $invoice['id'] ?>" class="cv-btn cv-btn--secondary" style="padding: 4px 10px; font-size: 0.75rem; text-decoration: none;">View</a>
                                        <?php if ($invoice['status'] === 'unpaid'): ?>
                                            <button type="submit" form="cancel-form-<?= (int) $invoice['id'] ?>" class="cv-btn" style="background: #dc2626; color: #fff; border: none; padding: 4px 10px; font-size: 0.75rem; border-radius: 4px; cursor: pointer;">Cancel</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 100% Responsive Pagination Controls -->
        <?php if ($totalPages > 1): ?>
            <?php
            $queryBase = '/client/invoices?' . ($statusFilter !== '' ? 'status=' . urlencode($statusFilter) . '&' : '');
            ?>
            <div class="invoices-pagination">
                <div class="invoices-pagination__info">
                    Page <strong><?= $currentPage ?></strong> of <strong><?= $totalPages ?></strong> (Total <strong><?= number_format((int) ($pagination['total'] ?? 0)) ?></strong> invoices)
                </div>
                <div class="invoices-pagination__controls">
                    <!-- First Page -->
                    <a class="invoices-pagination__btn <?= $currentPage <= 1 ? 'disabled' : '' ?>" href="<?= $queryBase ?>page=1">« First</a>

                    <!-- Previous Page -->
                    <a class="invoices-pagination__btn <?= $currentPage <= 1 ? 'disabled' : '' ?>" href="<?= $queryBase ?>page=<?= max(1, $currentPage - 1) ?>">← Prev</a>

                    <!-- Numbered Pages -->
                    <?php
                    $startP = max(1, $currentPage - 2);
                    $endP = min($totalPages, $currentPage + 2);
                    for ($p = $startP; $p <= $endP; $p++):
                    ?>
                        <a class="invoices-pagination__btn <?= $p === $currentPage ? 'active' : '' ?>" href="<?= $queryBase ?>page=<?= $p ?>"><?= $p ?></a>
                    <?php endfor; ?>

                    <!-- Next Page -->
                    <a class="invoices-pagination__btn <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" href="<?= $queryBase ?>page=<?= min($totalPages, $currentPage + 1) ?>">Next →</a>

                    <!-- Last Page -->
                    <a class="invoices-pagination__btn <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" href="<?= $queryBase ?>page=<?= $totalPages ?>">Last »</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Pay Selected Invoices Footer -->
        <?php $unpaidCount = count(array_filter($invoices, fn ($inv) => $inv['status'] === 'unpaid')); ?>
        <?php if ($unpaidCount > 0): ?>
            <div class="invoices-footer">
                <label class="invoices-footer__checkbox">
                    <?php // select-all + per-row checkboxes are wired by app.js (delegated) so they
                          // survive live list swaps — the old inline onclick was dead under CSP. ?>
                    <input type="checkbox" id="select-all-invoices" aria-label="Select all unpaid invoices on this page" style="cursor: pointer; width: 18px; height: 18px;">
                </label>
                <span class="invoices-footer__text" id="selected-count">0 unpaid invoices selected</span>
                <button class="invoices-footer__btn" type="submit" id="pay-btn" disabled>Pay Selected Invoices →</button>
            </div>
        <?php endif; ?>
    <?php endif; ?>
