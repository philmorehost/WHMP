<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Activity\ActivityLogger;
use CodeVault\Notifications\NotificationDispatcher;

/**
 * Closes pending manual-crypto submissions whose invoice is gone.
 *
 * When an invoice (or the order/service behind it) is cancelled, a pending
 * USDT proof for it can never be applied — an admin would either approve a
 * payment on a cancelled invoice or reject a perfectly good proof. So the
 * cancellation sweeps those submissions itself:
 *
 * - the submission leaves the review queue as CANCELLED (not rejected —
 *   nothing was wrong with the client's proof);
 * - the same notification channels the "awaiting review" ping went out on
 *   (Slack / Discord / webhook endpoints + hook context) receive the
 *   cancellation, so the operator's notification stream closes the loop;
 * - each closure is recorded in the activity log (system actor).
 *
 * Fired from InvoiceRepository's INVOICES_CANCELLED hook point — one point
 * every cancellation path (single, bulk, dead-service sweep, per-service
 * cascade) announces through, so the invariant holds wherever the
 * cancellation came from.
 */
final class ManualCryptoAutoClose
{
    public function __construct(
        private readonly CryptoManualPaymentRepository $payments,
        private readonly NotificationDispatcher $notifications,
        private readonly ActivityLogger $activity
    ) {
    }

    /**
     * Close every pending submission attached to the given (cancelled)
     * invoices. Idempotent: only rows still `pending` are touched.
     *
     * @param array<int, int> $invoiceIds
     * @return int submissions closed
     */
    public function handle(array $invoiceIds): int
    {
        $pending = $this->payments->pendingForInvoices($invoiceIds);

        $closed = 0;

        foreach ($pending as $payment) {
            $paymentId = (int) $payment['id'];
            $invoiceId = (int) $payment['invoice_id'];
            $reason = "Invoice #{$invoiceId} was cancelled — this submission can no longer be applied and was closed automatically.";

            $this->payments->markCancelled($paymentId, $reason);

            $this->notifications->dispatch(
                'ManualCryptoCancelled',
                "Manual crypto payment #{$paymentId} cancelled — invoice #{$invoiceId} was cancelled; the submission was closed automatically.",
                ['paymentId' => $paymentId, 'invoiceId' => $invoiceId]
            );

            $this->activity->log(
                'system',
                null,
                'manual_crypto.auto_cancelled',
                'manual_crypto_payment',
                $paymentId,
                "Invoice #{$invoiceId} cancelled — pending manual crypto submission #{$paymentId} closed automatically."
            );

            $closed++;
        }

        return $closed;
    }
}
