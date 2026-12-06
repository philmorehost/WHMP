<?php
/** @var array<string, mixed> $invoice */
/** @var array<int, array<string, mixed>> $items */
/** @var array<int, array<string, mixed>> $transactions */
/** @var array<int, array<string, mixed>> $gateways */
/** @var float $creditBalance */
/** @var array<string, mixed> $currency */
/** @var string|null $paymentStatus */
/** @var string $companyName */
/** @var string $companyEmail */
/** @var string $companyDept */
// The invoice's locked rate converts its stored amounts for display only. A
// NULL currency_id means the invoice is denominated in the base currency and
// is therefore stored as-is — both lockColumns() and denominateFor() write 1.0
// for that case, so any other value is corrupt data, not a conversion. Must
// match CurrencyService::formatLocked() and the figure PaymentCallbackController
// charges, or this page and the gateway disagree about what is owed.
$invoiceRate = $invoice['currency_id'] !== null && (float) $invoice['currency_rate'] > 0
    ? (float) $invoice['currency_rate']
    : 1.0;
$money = static fn (float $amount): string => $currency['symbol'] . number_format(round($amount * $invoiceRate, 2), 2);

// creditBalance is stored directly in the client's primary/operating currency units
// (or base units depending on entry method). Showing raw $creditBalance formatted with the
// currency symbol matches the Dashboard WALLET widget (N5,600.00).
$moneyCredit = static fn (float $amount): string => ($clientCurrency['symbol'] ?? $currency['symbol'] ?? '₦') . number_format(round($amount, 2), 2);
$paymentStatus ??= null;
$companyName ??= 'Your Company';
$companyEmail ??= '';
$companyDept ??= 'Payments Dept.';
?>
<div style="max-width:54rem; margin:0 auto; padding:0 var(--cv-space-4);">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:var(--cv-space-4); flex-wrap:wrap; gap:var(--cv-space-2);">
        <p><a href="/client/invoices" style="text-decoration:none; font-weight:600; color:var(--cv-color-brand-500);">&larr; Back to Invoices</a></p>
        <div style="display:flex; gap:var(--cv-space-2); align-items:center;">
            <span style="font-size:var(--cv-text-sm); color:var(--cv-text-secondary);">Wallet Balance: <strong><?= $moneyCredit($creditBalance) ?></strong></span>
            <a href="/client/wallet/add-funds" class="cv-btn cv-btn--secondary" style="padding:4px 10px; font-size:var(--cv-text-xs); text-decoration:none; display:inline-block;">+ Add Funds</a>
            <a class="cv-btn cv-btn--secondary" href="/client/invoices/<?= (int) $invoice['id'] ?>/pdf" target="_blank" style="padding:4px 10px; font-size:var(--cv-text-xs); text-decoration:none; display:inline-block;">🖨️ Print / PDF</a>
        </div>
    </div>

    <?php if ($paymentStatus === 'renewal'): ?>
        <div style="background: rgba(59, 130, 246, 0.08); border: 1px solid rgba(59, 130, 246, 0.25); color: #1e40af; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 0.9rem; font-weight: 600;">
            ↻ Your renewal invoice is ready.
            <span style="display:block; font-weight:500; margin-top:4px; color:#1d4ed8;">
                Paying online takes effect immediately — your service or domain renews as soon as the payment clears.
                Paying by bank transfer does not: send the payment, then contact <?= e($companyDept) ?> so an admin can mark this invoice paid, and the renewal takes effect at that point.
            </span>
        </div>
    <?php elseif ($paymentStatus === 'success'): ?>
        <div style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.2); color: #065f46; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 0.9rem; font-weight: 600;">
            ✓ Payment received — thank you.
        </div>
    <?php elseif ($paymentStatus === 'failed'): ?>
        <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-weight: 600; font-size: 0.9rem;">
            ⚠️ Payment Notice: <?= e($_GET['msg'] ?? 'Payment was not completed. You can try again below.') ?>
        </div>
    <?php elseif ($paymentStatus === 'error'): ?>
        <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-weight: 600; font-size: 0.9rem;">
            ⚠️ Payment Gateway Error: <?= e($_GET['msg'] ?? "Couldn't start the payment — please check gateway settings or try again.") ?>
        </div>
    <?php endif; ?>

    <!-- Main Invoice Document -->
    <div class="cv-card" style="padding:var(--cv-space-6); border-radius:12px; background:#fff; color:#1f2937; box-shadow:0 4px 6px -1px rgba(0,0,0,0.05); border:1px solid var(--cv-border-default);">
        <!-- Invoice Header -->
        <div style="display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px solid #f3f4f6; padding-bottom:var(--cv-space-4); margin-bottom:var(--cv-space-5); flex-wrap:wrap; gap:var(--cv-space-4);">
            <div>
                <h1 style="margin:0; font-family:'Hanken Grotesk',sans-serif; font-size:1.75rem; font-weight:800; color:#111827;"><?= e($companyName) ?></h1>
                <p style="margin:4px 0 0 0; color:#6b7280; font-size:var(--cv-text-sm);">Proforma Invoice #<?= (int) $invoice['id'] ?></p>
            </div>
            <div style="text-align:right;">
                <?php if ($invoice['status'] === 'paid'): ?>
                    <span style="font-size:1.5rem; font-weight:900; color:#10b981; text-transform:uppercase; letter-spacing:0.05em; display:block;">PAID</span>
                <?php elseif ($invoice['status'] === 'cancelled'): ?>
                    <span style="font-size:1.5rem; font-weight:900; color:#6b7280; text-transform:uppercase; letter-spacing:0.05em; display:block;">CANCELLED</span>
                <?php else: ?>
                    <span style="font-size:1.5rem; font-weight:900; color:#ef4444; text-transform:uppercase; letter-spacing:0.05em; display:block;">UNPAID</span>
                    <?php // data-confirm, not onsubmit="return confirm(...)": app.js confirms via a delegated listener, and CSP blocks inline handlers. ?>
                    <form method="post" action="/client/invoices/<?= (int) $invoice['id'] ?>/cancel" style="margin-top:6px;" data-confirm="Cancel this unpaid invoice? This cannot be undone.">
                        <?= csrf_field() ?>
                        <button type="submit" class="cv-btn" style="background:#dc2626; color:#fff; font-size:var(--cv-text-xs); padding:3px 8px; border-radius:4px; border:none; cursor:pointer;">Cancel Invoice</button>
                    </form>
                <?php endif; ?>
                <p style="margin:4px 0 0 0; color:#6b7280; font-size:var(--cv-text-sm);">Due Date: <?= e($invoice['due_date']) ?></p>
            </div>
        </div>

        <!-- Billing Info -->
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:var(--cv-space-4); margin-bottom:var(--cv-space-6); font-size:var(--cv-text-sm);">
            <div>
                <strong style="color:#4b5563; text-transform:uppercase; font-size:var(--cv-text-xs); display:block; margin-bottom:6px;">Invoiced To</strong>
                <span style="font-weight:700; color:#111827; display:block; margin-bottom:2px;"><?= e(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')) ?></span>
                <span style="color:#4b5563; display:block;"><?= e((string) ($client['company_name'] ?? '')) ?></span>
                <span style="color:#6b7280; display:block; font-size:var(--cv-text-xs); margin-top:4px;"><?= e($client['email']) ?></span>
            </div>
            <div>
                <strong style="color:#4b5563; text-transform:uppercase; font-size:var(--cv-text-xs); display:block; margin-bottom:6px;">Pay To</strong>
                <span style="font-weight:700; color:#111827; display:block; margin-bottom:2px;"><?= e($companyName) ?></span>
                <?php if ($companyDept !== ''): ?>
                <span style="color:#4b5563; display:block;"><?= e($companyDept) ?></span>
                <?php endif; ?>
                <?php if ($companyEmail !== ''): ?>
                <span style="color:#6b7280; display:block; font-size:var(--cv-text-xs); margin-top:4px;"><?= e($companyEmail) ?></span>
                <?php endif; ?>
            </div>
            <div>
                <strong style="color:#4b5563; text-transform:uppercase; font-size:var(--cv-text-xs); display:block; margin-bottom:6px;">Invoice Details</strong>
                <span style="color:#4b5563; display:block;">Invoice Date: <?= e(substr((string)$invoice['created_at'], 0, 10)) ?></span>
                <span style="color:#4b5563; display:block;">Payment Method: <?= e(ucfirst((string)($invoice['payment_method'] ?? 'None'))) ?></span>
            </div>
        </div>

        <!-- Apply Credit Panel -->
        <?php if ($invoice['status'] === 'unpaid' && $creditBalance > 0): ?>
            <div style="background: rgba(16, 185, 129, 0.05); border: 1px solid rgba(16, 185, 129, 0.15); padding: var(--cv-space-4); border-radius: 8px; margin-bottom: var(--cv-space-6);">
                <strong style="color:#065f46; font-size:var(--cv-text-sm); display:block; margin-bottom:4px;">Apply Credit</strong>
                <p style="color:#047857; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Your credit balance is <strong><?= $moneyCredit($creditBalance) ?></strong>. This can be applied to the invoice using the form below. Enter the amount to apply:</p>
                <form method="post" action="/client/invoices/<?= (int) $invoice['id'] ?>/apply-credit" style="display:flex; gap:var(--cv-space-2); max-width:300px; margin:0;">
                    <?= csrf_field() ?>
                    <input class="cv-input" type="number" step="0.01" max="<?= $creditBalance ?>" name="amount" value="<?= number_format($creditBalance, 2, '.', '') ?>" style="flex:1; padding:6px 12px; font-size:var(--cv-text-xs); border:1px solid #10b981;" required>
                    <button class="cv-btn" type="submit" style="background:#10b981; color:#fff; border:none; padding:6px 12px; font-size:var(--cv-text-xs); font-weight:700;">Apply Credit</button>
                </form>
            </div>
        <?php endif; ?>

        <!-- Invoice Items Table -->
        <h3 style="font-family:'Hanken Grotesk',sans-serif; font-size:var(--cv-text-md); margin-top:0; border-bottom:1px solid #e5e7eb; padding-bottom:8px; color:#111827;">Invoice Items</h3>
        <table style="width:100%; border-collapse:collapse; text-align:left; font-size:var(--cv-text-sm); margin-bottom:var(--cv-space-6);">
            <thead>
                <tr style="border-bottom:2px solid #e5e7eb; color:#4b5563; font-weight:700;">
                    <th style="padding:8px 0;">Description</th>
                    <th style="padding:8px 0; text-align:right;">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <tr style="border-bottom:1px solid #f3f4f6;">
                        <td style="padding:10px 0; color:#1f2937;"><?= e($item['description']) ?></td>
                        <td style="padding:10px 0; text-align:right; font-weight:600; color:#111827;"><?= $money((float) $item['amount']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td style="padding:8px 0; text-align:right; color:#4b5563; font-weight:600;">Sub Total</td>
                    <td style="padding:8px 0; text-align:right; font-weight:700; color:#111827;"><?= $money((float) $invoice['subtotal']) ?></td>
                </tr>
                <?php if ((float)$invoice['discount_amount'] > 0): ?>
                    <tr>
                        <td style="padding:8px 0; text-align:right; color:#10b981; font-weight:600;">Promo Discount</td>
                        <td style="padding:8px 0; text-align:right; font-weight:700; color:#10b981;">-<?= $money((float) $invoice['discount_amount']) ?></td>
                    </tr>
                <?php endif; ?>
                <?php if ((float)$invoice['tax_amount'] > 0): ?>
                    <tr>
                        <td style="padding:8px 0; text-align:right; color:#4b5563; font-weight:600;">Tax</td>
                        <td style="padding:8px 0; text-align:right; font-weight:700; color:#111827;"><?= $money((float) $invoice['tax_amount']) ?></td>
                    </tr>
                <?php endif; ?>
                <tr style="border-top:2px solid #e5e7eb;">
                    <td style="padding:12px 0; text-align:right; font-size:var(--cv-text-md); font-weight:800; color:#111827;">Total Due</td>
                    <td style="padding:12px 0; text-align:right; font-size:var(--cv-text-md); font-weight:800; color:var(--cv-color-brand-500);"><?= $money((float) $invoice['total']) ?></td>
                </tr>
            </tfoot>
        </table>

        <!-- Payment Methods & Gateways -->
        <?php if (!empty($invoice['parent_invoice_id'])): ?>
            <!-- This invoice was absorbed into a consolidation, so it is NOT separately
                 payable and must not offer a gateway. Leaving the buttons here was the
                 other half of the double-billing: the consolidation already asks for
                 this invoice's total, and paying it here would ask for it again. -->
            <div style="margin-top:var(--cv-space-6); padding:12px 16px; border-radius:8px; background:rgba(37,99,235,0.08); color:#1e40af; font-size:var(--cv-text-sm); line-height:1.5;">
                This invoice is part of a consolidated payment.
                <a href="/client/invoices/<?= (int) $invoice['parent_invoice_id'] ?>" style="color:#1d4ed8; font-weight:700;">Pay INV-<?= (int) $invoice['parent_invoice_id'] ?></a>
                instead — settling that invoice settles this one too.
            </div>
        <?php elseif ($invoice['status'] === 'unpaid'): ?>
            <h3 style="font-family:'Hanken Grotesk',sans-serif; font-size:var(--cv-text-md); margin-top:var(--cv-space-6); border-bottom:1px solid #e5e7eb; padding-bottom:8px; color:#111827;">Choose Payment Method</h3>
            <?php
            // Online gateways first, in one even row; bank transfer / manual payment
            // gets its own full-width card underneath. Its long bank details used to
            // share the row and stretch every online card to the same height.
            $onlineGateways = array_values(array_filter($gateways, static fn (array $g): bool => $g['slug'] !== 'manual'));
            $manualGateways = array_values(array_filter($gateways, static fn (array $g): bool => $g['slug'] === 'manual'));
            ?>
            <style>
                .inv-pay { margin-top: var(--cv-space-4); display: flex; flex-direction: column; gap: var(--cv-space-4); }
                .inv-pay__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(190px, 100%), 1fr)); gap: var(--cv-space-4); }
                .inv-pay__card,
                .inv-pay__manual { border: 1px solid #e5e7eb; border-radius: 8px; padding: var(--cv-space-4); background: #f9fafb; min-width: 0; }
                .inv-pay__card { display: flex; flex-direction: column; justify-content: space-between; gap: var(--cv-space-3); }
                .inv-pay__manual-head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: var(--cv-space-3); }
                .inv-pay__manual-head strong { color: #111827; font-size: var(--cv-text-sm); }
                .inv-pay__tag { font-size: 0.7rem; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; color: #92400e; background: #fef3c7; border-radius: 999px; padding: 2px 8px; }
                .inv-pay__manual-body { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--cv-space-4); }
                .inv-pay__bank { margin: 0; padding: var(--cv-space-3) var(--cv-space-4); background: #fff; border: 1px dashed #d1d5db; border-radius: 6px; color: #374151; font-size: var(--cv-text-xs); line-height: 1.55; white-space: pre-line; overflow-wrap: anywhere; }
                .inv-pay__steps { margin: 0; color: #4b5563; font-size: var(--cv-text-xs); line-height: 1.55; }
                .inv-pay__steps p { margin: 0 0 6px; }
                .inv-pay__steps p:last-child { margin-bottom: 0; }
                @media (min-width: 720px) {
                    .inv-pay__manual-body { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); align-items: start; }
                }
            </style>
            <div class="inv-pay">
                <?php if ($onlineGateways !== []): ?>
                    <div class="inv-pay__grid">
                        <?php foreach ($onlineGateways as $gateway): ?>
                            <div class="inv-pay__card">
                                <div>
                                    <strong style="color:#111827; display:block; margin-bottom:4px;"><?= e($gateway['name']) ?></strong>
                                    <?php
                                    $config = json_decode((string) ($gateway['config'] ?? '{}'), true) ?: [];
                                    if ($gateway['slug'] === 'crypto_manual') {
                                        // Configured = a wallet address exists; the API-key
                                        // test below is meaningless for the manual crypto flow.
                                        $hasKeys = trim((string) ($config['wallet_address'] ?? '')) !== '';
                                    } else {
                                        $hasKeys = !empty($config['secret_key']) || !empty($config['api_key']) || !empty($config['client_id']);
                                    }
                                    ?>
                                    <?php if ($gateway['slug'] === 'crypto_manual'): ?>
                                        <p style="color:#6b7280; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Send USDT (TRC-20), upload your payment proof, and an admin approves it.</p>
                                    <?php elseif ($gateway['slug'] === 'blockpayne'): ?>
                                        <?php
                                        // The accepted coins are AUTO-SYNCED from BlockPayne (both rails,
                                        // cached ~10 min) — the card always reflects what BlockPayne
                                        // accepts right now, never a hardcoded list.
                                        $bpCoins = $blockpayneCoins ?? null;
                                        $bpMode = strtolower(trim((string) ($config['checkout_mode'] ?? 'direct'))) ?: 'direct';
                                        if ($bpMode === 'nowpayments'): ?>
                                            <p style="color:#6b7280; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Pay with crypto — <strong><?= e(is_array($bpCoins) ? (string) ($bpCoins['preferred_now'] ?? strtoupper((string) ($config['nowpayments_coin'] ?? 'BTC'))) : strtoupper((string) ($config['nowpayments_coin'] ?? 'BTC'))) ?></strong> — the amount is charged in that coin.</p>
                                        <?php elseif (is_array($bpCoins) && ($bpCoins['fallback'] ?? false) !== true && ($bpCoins['direct'] ?? []) !== []): ?>
                                            <p style="color:#6b7280; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Pay with crypto — <strong><?= e(implode(', ', $bpCoins['direct'])) ?></strong> — pick your coin in the checkout. The coin list updates automatically.</p>
                                        <?php else: ?>
                                            <p style="color:#6b7280; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Pay with crypto — choose your coin (BTC, LTC, ETH, USDT and more) in the secure checkout.</p>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <p style="color:#6b7280; font-size:var(--cv-text-xs); margin:0 0 var(--cv-space-3) 0;">Secure instant online payment processing.</p>
                                    <?php endif; ?>
                                    <?php if (!$hasKeys): ?>
                                        <div style="font-size:0.75rem; color:#b91c1c; background:rgba(239,68,68,0.1); border:1px solid rgba(239,68,68,0.25); padding:4px 8px; border-radius:4px; margin-bottom:8px;">
                                            ⚠️ API Keys Unconfigured in Admin
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                // PayHub MUST use the inline iframe popup — the redirect flow does NOT
                                // support a callback_url. PayHub's checkout.php always redirects to
                                // its own verify.php (never back to WHMP) regardless of what we POST.
                                // The inline.js SDK embeds checkout.php in an iframe and uses
                                // postMessage to deliver the result back to this page, which then
                                // sends the browser to /pay/payhub/callback for server-side verify.
                                // The app.js bridge script assigns window.PayhubPop = PayhubPop after
                                // inline.js loads, fixing the 'const' scoping issue that caused
                                // the previous "took too long to load" timeouts.
                                //
                                // BlockPayne uses the same on-page-popup pattern: its inline.js opens
                                // a modal keyed by the SERVER-created invoice id (no publishable key
                                // exists to configure), the crypto coin choice happens inside the
                                // modal, and onSuccess hands the browser to the server-side
                                // /pay/blockpayne/callback which polls the authenticated invoice
                                // endpoint before anything is recorded.
                                $useInline = ($gateway['slug'] === 'payhub' && $hasKeys && !empty($config['public_key']))
                                    || ($gateway['slug'] === 'blockpayne' && $hasKeys);
                                ?>
                                <?php if ($useInline): ?>
                                    <button class="cv-btn" type="button"
                                            data-<?= $gateway['slug'] === 'payhub' ? 'payhub' : 'blockpayne' ?>-pay
                                            data-invoice-id="<?= (int) $invoice['id'] ?>"
                                            data-gateway-slug="<?= e($gateway['slug']) ?>"
                                            data-gateway-name="<?= e($gateway['name']) ?>"
                                            data-token="<?= e(csrf_token()) ?>"
                                            style="width:100%; border-radius:6px; padding:8px; font-size:var(--cv-text-xs); font-weight:700; background:var(--cv-color-brand-500); color:#fff;">Pay with <?= e($gateway['name']) ?></button>
                                <?php else: ?>
                                    <form method="post" action="/client/invoices/<?= (int) $invoice['id'] ?>/pay/<?= e($gateway['slug']) ?>" style="margin:0;">
                                        <?= csrf_field() ?>
                                        <button class="cv-btn" type="submit" style="width:100%; border-radius:6px; padding:8px; font-size:var(--cv-text-xs); font-weight:700; background:var(--cv-color-brand-500); color:#fff;">Pay with <?= e($gateway['name']) ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php foreach ($manualGateways as $gateway): ?>
                    <?php $config = json_decode((string) ($gateway['config'] ?? '{}'), true) ?: []; ?>
                    <div class="inv-pay__manual">
                        <div class="inv-pay__manual-head">
                            <strong>🏦 <?= e($gateway['name']) ?></strong>
                            <span class="inv-pay__tag">Confirmed manually</span>
                        </div>
                        <div class="inv-pay__manual-body">
                            <p class="inv-pay__bank"><?= e($config['bank_details'] ?? 'Contact us for bank transfer details, then we will confirm your payment.') ?></p>
                            <div class="inv-pay__steps">
                                <p>Use <strong>Invoice #<?= (int) $invoice['id'] ?></strong> as your payment reference.</p>
                                <p>After transferring, contact <strong><?= e($companyDept) ?></strong> with your payment reference so an admin can mark this invoice paid. A renewal only takes effect once that confirmation is recorded.</p>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Transactions Ledger -->
        <?php if ($transactions !== []): ?>
            <h3 style="font-family:'Hanken Grotesk',sans-serif; font-size:var(--cv-text-md); margin-top:var(--cv-space-6); border-bottom:1px solid #e5e7eb; padding-bottom:8px; color:#111827;">Related Transactions</h3>
            <table style="width:100%; border-collapse:collapse; text-align:left; font-size:var(--cv-text-xs);">
                <thead>
                    <tr style="border-bottom:1px solid #e5e7eb; color:#6b7280;">
                        <th style="padding:6px 0;">Transaction Date</th>
                        <th style="padding:6px 0;">Gateway</th>
                        <th style="padding:6px 0; text-align:right;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($transactions as $tx): ?>
                        <tr style="border-bottom:1px solid #f3f4f6;">
                            <td style="padding:8px 0; color:#4b5563;"><?= e($tx['created_at']) ?></td>
                            <td style="padding:8px 0; color:#4b5563;"><?= e(ucfirst((string)$tx['gateway_slug'])) ?></td>
                            <td style="padding:8px 0; text-align:right; font-weight:600; color:#111827;"><?= $money((float) $tx['amount']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
