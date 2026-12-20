<?php

declare(strict_types=1);

namespace CodeVault\Hooks;

/**
 * The initial named hook-point catalog (blueprint §7 — frozen early so
 * later phases can build against it without churn). Grows over time, but
 * renaming an existing constant is a breaking change for every module/addon
 * that listens to it — treat these as a public API.
 */
final class HookPoints
{
    // --- Auth / security --------------------------------------------------
    public const PRE_LOGIN = 'PreLogin';
    public const CLIENT_LOGIN = 'ClientLogin';
    public const CLIENT_LOGIN_FAILED = 'ClientLoginFailed';
    public const CLIENT_LOGOUT = 'ClientLogout';
    public const ADMIN_LOGIN = 'AdminLogin';
    public const ADMIN_LOGIN_FAILED = 'AdminLoginFailed';
    public const BRUTEGUARD_IP_BLOCKED = 'BruteGuardIpBlocked';
    public const BRUTEGUARD_ACCOUNT_LOCKED = 'BruteGuardAccountLocked';
    public const BRUTEGUARD_IP_WHITELISTED = 'BruteGuardIpWhitelisted';

    // --- Clients -------------------------------------------------------
    public const CLIENT_ADD = 'ClientAdd';
    public const CLIENT_EDIT = 'ClientEdit';
    public const CLIENT_DELETE = 'ClientDelete';
    public const CLIENT_LOGIN_LOCKED = 'ClientLoginLocked';

    /**
     * A self-service registration just COMPLETED — the OTP was verified, the
     * client row exists, and the session is signed in. Fired from
     * ClientAuthController::finishRegistration() with ['clientId' => …]
     * (the client's phone, if they gave one, is on the row) so welcome-style
     * notifications — WhatsApp or otherwise — fire exactly once, after the
     * account genuinely exists and not on the pending pre-OTP state.
     */
    public const CLIENT_REGISTERED = 'ClientRegistered';

    // --- Orders / cart ---------------------------------------------------
    public const ORDER_PLACED = 'OrderPlaced';
    public const ORDER_ACCEPTED = 'OrderAccepted';
    public const ORDER_CANCELLED = 'OrderCancelled';
    public const ORDER_FRAUD_FLAGGED = 'OrderFraudFlagged';

    // --- Billing / invoicing --------------------------------------------
    public const INVOICE_CREATED = 'InvoiceCreated';
    public const INVOICE_CREATE_PRE_EMAIL = 'InvoiceCreatePreEmail';
    public const INVOICE_PAID = 'InvoicePaid';
    public const INVOICE_REFUNDED = 'InvoiceRefunded';
    public const INVOICE_PAYMENT_REVERSED = 'InvoicePaymentReversed';
    public const INVOICE_CANCELLED = 'InvoiceCancelled';

    /**
     * Fired with the ids of invoices that ACTUALLY moved to `cancelled` in
     * this request — one point for every cancellation path (single cancel,
     * bulk cancel, dead-service sweep, per-service cascade). Unlike
     * INVOICE_CANCELLED (declared, never fired — see InvoiceRepository), this
     * point has existed since birth, so switching it on can never wake up
     * third-party listeners that have never once run.
     */
    public const INVOICES_CANCELLED = 'InvoicesCancelled';
    public const CREDIT_APPLIED = 'CreditApplied';
    public const TRANSACTION_ADDED = 'TransactionAdded';
    public const INVOICE_OVERDUE = 'InvoiceOverdue';
    public const QUOTE_ACCEPTED = 'QuoteAccepted';
    public const QUOTE_DECLINED = 'QuoteDeclined';

    // --- Upgrade/downgrade -------------------------------------------------
    public const UPGRADE_REQUESTED = 'UpgradeRequested';
    public const UPGRADE_COMPLETED = 'UpgradeCompleted';

    // --- Provisioning / services -----------------------------------------
    public const BEFORE_MODULE_CREATE = 'BeforeModuleCreate';
    public const AFTER_MODULE_CREATE = 'AfterModuleCreate';
    public const AFTER_MODULE_SUSPEND = 'AfterModuleSuspend';
    public const AFTER_MODULE_UNSUSPEND = 'AfterModuleUnsuspend';
    public const AFTER_MODULE_TERMINATE = 'AfterModuleTerminate';
    public const AFTER_MODULE_CHANGE_DOMAIN = 'AfterModuleChangeDomain';
    public const AFTER_MODULE_CHANGE_USERNAME = 'AfterModuleChangeUsername';
    public const AFTER_MODULE_CHANGE_PACKAGE = 'AfterModuleChangePackage';
    public const SERVICE_STATUS_CHANGED = 'ServiceStatusChanged';

    // --- Domains ---------------------------------------------------------
    public const DOMAIN_REGISTERED = 'DomainRegistered';
    public const DOMAIN_TRANSFERRED = 'DomainTransferred';
    public const DOMAIN_RENEWED = 'DomainRenewed';
    public const DOMAIN_EXPIRED = 'DomainExpired';

    // --- Support -----------------------------------------------------------
    public const TICKET_OPEN = 'TicketOpen';
    public const TICKET_REPLY = 'TicketReply';
    public const TICKET_CLOSE = 'TicketClose';
    public const TICKET_ESCALATED = 'TicketEscalated';
    public const TICKET_MERGED = 'TicketMerged';
    public const TICKET_SPLIT = 'TicketSplit';

    // --- Cron / system -----------------------------------------------------
    public const DAILY_CRON_JOB = 'DailyCronJob';
    public const CRON_JOB_STARTED = 'CronJobStarted';
    public const CRON_JOB_FINISHED = 'CronJobFinished';

    // --- Affiliates / marketing -------------------------------------------
    public const AFFILIATE_SIGNUP = 'AffiliateSignup';
    public const AFFILIATE_COMMISSION_ACCRUED = 'AffiliateCommissionAccrued';

    // --- Reseller programme -----------------------------------------------
    /**
     * A reseller has asked for their withdrawable balance and the funds are now
     * set aside. Fired from ResellerPayoutService::request() AFTER the debit is
     * written, so anything listening can rely on the payout row and the ledger
     * entry both existing — and is therefore safe to link to either.
     *
     * Payouts are released by hand, so this is the trigger that tells somebody
     * there is a transfer to make. Fired once per successful request, never on a
     * refusal: a listener that fired on a rejected request would train its
     * recipients to ignore it.
     */
    public const RESELLER_PAYOUT_REQUESTED = 'ResellerPayoutRequested';

    /**
     * @return array<int, string> every registered constant name, for
     *   an admin "hook catalog" debug page
     */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }
}
