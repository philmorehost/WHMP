<?php

declare(strict_types=1);

namespace CodeVault\Domains;

use CodeVault\Cron\CronJob;

/**
 * Periodic status/expiry reconciliation against each domain's registrar
 * (blueprint §4.4 "expiry+status sync") — catches expirations, registrar-side
 * renewals, and drift between CodeVault's cached state and the real record.
 */
final class DomainSyncJob implements CronJob
{
    public function __construct(
        private readonly DomainRepository $domains,
        private readonly DomainService $domainService
    ) {
    }

    public function name(): string
    {
        return 'domain-sync';
    }

    public function frequencyMinutes(): int
    {
        return 1440;
    }

    public function handle(): void
    {
        // Reconcile every state a live domain can sit in, not just 'active'.
        // This used to walk only active domains — which permanently excluded
        // WHMCS-imported rows (they land in other statuses) and meant a domain
        // that expired or entered grace/redemption was never checked again:
        // if the registrar-side state moved on (renewed at the provider,
        // restored from redemption), this app stayed stale forever. 'pending'
        // is included deliberately: it is the state imports and not-yet-verified
        // registrations live in, and sync() only writes back CONFIDENT results
        // (a failed registrar lookup writes nothing), so a pending domain that
        // is live at its registrar gets promoted to active and one that isn't
        // is left untouched. Cancelled/transferred_away have nothing left to
        // reconcile at the registrar.
        foreach (['active', 'pending', 'expired', 'grace', 'redemption'] as $status) {
            foreach ($this->domains->all($status) as $domain) {
                $this->domainService->sync((int) $domain['id']);
            }
        }
    }
}
