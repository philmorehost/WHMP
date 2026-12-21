<?php

declare(strict_types=1);

use CodeVault\Database;

// Prefund Wallet Mode for resellers who sell through their OWN platform via
// the API instead of the white-label storefront. Their customers pay THEM,
// so the platform cannot see the money — instead the reseller prefunds the
// same running account the cost invoices debit, and API-driven selling is
// gated on that balance.
//
// Two schema changes, both guarded through INFORMATION_SCHEMA (MariaDB-only
// "IF NOT EXISTS" avoided, see 0120/0221) so the on-boot migrator can re-apply:
//
// 1. resellers.billing_mode — 'portal' (default: the white-label flow, retail
//    receipts accrue and payouts draw on them) or 'prefund' (API reseller:
//    deposits land on the ledger, costs draw them down, balance <= 0 blocks).
//
// 2. reseller_ledger.kind — two new entries. 'prefund_deposit' (+) is money
//    the reseller paid up front; it counts toward the BALANCE (cost invoices
//    draw it down) but never toward WITHDRAWABLE — prepaid inventory, not
//    earnings, so it can never be pulled out through the payout system.
//    'prefund_reversal' (-) takes a deposit back when its prefund invoice is
//    refunded. Both must be in the ENUM because MySQL rejects unknown kinds.

return [
    'up' => [
        static function (Database $db): void {
            $mode = $db->selectOne(
                'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['resellers', 'billing_mode']
            );

            if ($mode === null) {
                $db->statement("ALTER TABLE resellers ADD COLUMN billing_mode ENUM('portal','prefund') NOT NULL DEFAULT 'portal' AFTER status");
            }

            // ENUM extension is a MODIFY of the whole list: the existing kinds
            // must be repeated verbatim, in order, or MySQL rewrites them wrong.
            $db->statement("ALTER TABLE reseller_ledger MODIFY kind ENUM('store_receipt','cost_invoice','payout','adjustment','receipt_reversal','cost_reversal','upline_margin','upline_margin_reversal','prefund_deposit','prefund_reversal') NOT NULL");
        },
    ],
];
