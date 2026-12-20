<?php

declare(strict_types=1);

namespace CodeVault\Billing;

use CodeVault\Database;
use DateTimeImmutable;

/**
 * Append-only credit ledger (blueprint §4.4 "account credit"). Balance is
 * always SUM(amount) — never a stored column — so it can't drift.
 */
final class ClientCreditRepository
{
    public function __construct(
        private readonly Database $db
    ) {
    }

    public function balance(int $clientId): float
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(SUM(amount), 0) AS balance FROM client_credit_ledger WHERE client_id = ?',
            [$clientId]
        );

        return (float) ($row['balance'] ?? 0);
    }

    public function add(int $clientId, float $amount, string $reason, ?int $invoiceId = null, ?int $adminId = null, ?int $creditNoteId = null): int
    {
        return (int) $this->db->insert(
            'INSERT INTO client_credit_ledger (client_id, amount, reason, invoice_id, credit_note_id, admin_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$clientId, $amount, $reason, $invoiceId, $creditNoteId, $adminId, (new DateTimeImmutable())->format('Y-m-d H:i:s')]
        );
    }

    /**
     * Takes a wallet top-up BACK by writing one negative ledger row — the
     * ledger is append-only, never rewritten, so balances stay auditable.
     * Only the credit that payment settlement itself added for THIS invoice
     * is matched ("Wallet deposit: Invoice #N" — the exact string
     * PaymentService::creditWalletIfDeposit writes), so a genuine
     * refund-to-wallet credit on the same invoice can never be swept up by
     * mistake. Returns the amount removed; 0.0 when the payment added none.
     */
    public function removeForInvoice(int $invoiceId, int $clientId, string $reason, ?int $adminId = null): float
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(SUM(amount), 0) AS total FROM client_credit_ledger WHERE invoice_id = ? AND amount > 0 AND reason = ?',
            [$invoiceId, "Wallet deposit: Invoice #{$invoiceId}"]
        );
        $total = round((float) ($row['total'] ?? 0), 2);

        if ($total <= 0) {
            return 0.0;
        }

        $this->db->insert(
            'INSERT INTO client_credit_ledger (client_id, amount, reason, invoice_id, credit_note_id, admin_id, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?)',
            [$clientId, -$total, $reason, $invoiceId, $adminId, (new DateTimeImmutable())->format('Y-m-d H:i:s')]
        );

        return $total;
    }

    /** @return array<int, array<string, mixed>> */
    public function forClient(int $clientId): array
    {
        return $this->db->select('SELECT * FROM client_credit_ledger WHERE client_id = ? ORDER BY id DESC', [$clientId]);
    }
}
