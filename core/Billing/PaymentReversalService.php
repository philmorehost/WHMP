<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Hooks\HookDispatcher;
use CodeVault\Hooks\HookPoints;

/**
 * Undoes an admin "Mark Paid" mistake: the invoice goes back to Unpaid and
 * the payment record(s) the marking created are marked `reversed`.
 *
 * This deliberately mirrors RefundService's shape but is a DIFFERENT action:
 * a refund gives real money back through the wallet or a gateway; a reversal
 * admits no money ever moved — the marking was simply wrong. Gateway-collected
 * payments are therefore out of its reach on purpose (they are undone with the
 * refund flow), which is also what makes it safe to offer on ANY invoice that
 * was ever marked paid, however old: it targets the persisted `manual`
 * transaction rows the marking wrote, not some last-action memory, so old
 * invoices — the WHMCS-imported ones, the ones marked from the list view's
 * bulk action — reverse exactly like yesterday's.
 *
 * What is undone: invoice status/paid_at, the manual payment record(s), a
 * wallet deposit credit the settlement added (negative ledger row, never a
 * rewrite), and the consolidation cascade (children absorbed when it was
 * marked paid go back to their own unpaid debts — the same releaseChildren()
 * mirror of settleChildren() that cancellation uses).
 *
 * What is NOT undone, and why: the INVOICE_PAID side effects that already ran
 * (provisioning, domain renewals, suspension lifts) changed the world outside
 * the ledger and must not be blindly reversed by a bookkeeping fix. The
 * ledger-side claw-backs that exist for refunds (reseller receipt/cost,
 * username-changer margins) DO run — the hook is fired with method 'reversed'
 * so the account unwinds the same way a refund unwinds it. Everything is
 * recorded in the activity log, and the notification bus announces the
 * reversal to subscribed admins.
 */
final class PaymentReversalService
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly TransactionRepository $transactions,
        private readonly ClientCreditRepository $credit,
        private readonly HookDispatcher $hooks
    ) {
    }

    /**
     * @return array{success: bool, message: string, reversed: float, transactions: int}
     */
    public function reverseAdminMarking(int $invoiceId, ?int $adminId): array
    {
        $invoice = $this->invoices->find($invoiceId);

        if ($invoice === null) {
            return ['success' => false, 'message' => 'Invoice not found.', 'reversed' => 0.0, 'transactions' => 0];
        }

        if ((string) $invoice['status'] !== 'paid') {
            return ['success' => false, 'message' => sprintf(
                'Only a paid invoice has a recorded payment to reverse — this one is "%s". A real payment that must go back to the client is undone with the refund flow instead.',
                (string) $invoice['status']
            ), 'reversed' => 0.0, 'transactions' => 0];
        }

        $manuals = $this->transactions->completedManualForInvoice($invoiceId);

        if ($manuals === []) {
            return ['success' => false, 'message' => 'No manually-recorded payment to reverse — the payments on this invoice were collected by a payment gateway. Those are undone with the refund flow (the Refund button on the transaction).', 'reversed' => 0.0, 'transactions' => 0];
        }

        $total = round(array_sum(array_map(static fn (array $tx): float => (float) $tx['amount'], $manuals)), 2);

        // Capture BEFORE the status changes: this timestamp is what identifies
        // the consolidation children this settlement stamped (settleChildren
        // writes the PARENT's paid_at onto them), so releaseChildren can
        // revert exactly those rows and nothing else.
        $paidAt = (string) ($invoice['paid_at'] ?? '');

        foreach ($manuals as $tx) {
            $this->transactions->markReversed((int) $tx['id']);
        }

        // A consolidation invoice absorbed its children when it was marked
        // paid; un-settling it puts those children back in their own debts —
        // the exact mirror of what markPaid's cascade did, guarded on the
        // stamped paid_at so only this settlement's rows are touched.
        $released = 0;

        try {
            $released = $this->invoices->releaseChildren($invoiceId, $paidAt !== '' ? $paidAt : null);
        } catch (\Throwable) {
            // Ancient installs without invoices.parent_invoice_id: the ledger
            // reversal below must still land rather than the button erroring.
        }

        $this->invoices->unmarkPaid($invoiceId);

        // A settled "Add Funds" invoice topped the wallet up when it was marked
        // paid; the reversal writes the matching negative entry so the balance
        // is as it was before the mistake.
        $creditRemoved = 0.0;

        try {
            $creditRemoved = $this->credit->removeForInvoice(
                $invoiceId,
                (int) $invoice['client_id'],
                sprintf('Reversal: wallet deposit credit for invoice #%d (payment reversed)', $invoiceId),
                $adminId
            );
        } catch (\Throwable) {
            // Best effort, like the top-up itself: the invoice is already back
            // to unpaid and the transaction already reversed.
        }

        // Ledger-side claw-backs that exist for refunds (reseller store
        // receipt/cost, username-changer margins) run identically — the
        // marking wrongly credited them, so they unwind the same way.
        $this->hooks->fire(HookPoints::INVOICE_REFUNDED, [
            'invoiceId' => $invoiceId,
            'amount' => $total,
            'method' => 'reversed',
        ]);

        // Admin notification bus (alerts for payment status changes).
        $this->hooks->fire(HookPoints::INVOICE_PAYMENT_REVERSED, [
            'invoiceId' => $invoiceId,
            'amount' => $total,
            'adminId' => $adminId,
            'childrenReleased' => $released,
        ]);

        $message = sprintf('Reversed the recorded payment (%s) on invoice #%d — it is Unpaid again.', number_format($total, 2), $invoiceId);

        if ($released > 0) {
            $message .= " {$released} consolidated invoice" . ($released === 1 ? '' : 's') . ' went back to unpaid too.';
        }

        if ($creditRemoved > 0) {
            $message .= ' The wallet credit the payment had added was taken back.';
        }

        return ['success' => true, 'message' => $message, 'reversed' => $total, 'transactions' => count($manuals)];
    }

    /**
     * Whether the invoice page may offer the Reverse button: the invoice is
     * paid AND at least one of its completed payments was recorded by hand
     * (the Mark Paid pipeline's fingerprint). Pure and static so the view can
     * call it and the scenario can exercise every branch directly.
     *
     * @param array<string, mixed> $invoice
     * @param array<int, array<string, mixed>> $transactions
     */
    public static function buttonApplies(array $invoice, array $transactions): bool
    {
        if ((string) ($invoice['status'] ?? '') !== 'paid' || !empty($invoice['is_cancelled'])) {
            return false;
        }

        foreach ($transactions as $tx) {
            if ((string) ($tx['gateway_slug'] ?? '') === 'manual' && (string) ($tx['status'] ?? '') === 'completed') {
                return true;
            }
        }

        return false;
    }
}
