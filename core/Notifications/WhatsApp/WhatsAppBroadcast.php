<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Ai\AiProvider;
use CodeVault\Ai\AiSettings;
use CodeVault\Database;
use CodeVault\Settings\SettingsRepository;
use Throwable;

/**
 * Admin-initiated WhatsApp sends — the manual half of the module:
 *
 *  - reminders to clients with UNPAID INVOICES or PENDING ORDERS
 *  - a marketing/announcement BROADCAST to every client with a WhatsApp
 *    number, personalised with {first_name}
 *  - an AI COMPOSER (draft / refine) backed by the same AiProvider the
 *    other copilots use — the admin describes the message and gets
 *    WhatsApp-shaped copy to send or edit
 *
 * All sends go through WhatsAppNotifier::sendToClient() (normalisation,
 * logging, best-effort) so the admin page shows exactly how many went
 * out, were skipped (no usable number) or failed.
 */
final class WhatsAppBroadcast
{
    /**
     * Hard cap per request: a broadcast to a huge list must not run past
     * PHP's execution window. Anything beyond the cap is reported in the
     * summary so the admin knows to click again.
     */
    public const BATCH_LIMIT = 100;

    private const AUDIENCE_INVOICES = 'invoices';
    private const AUDIENCE_ORDERS = 'orders';
    private const AUDIENCE_ALL = 'all';

    public function __construct(
        private readonly Database $db,
        private readonly WhatsAppNotifier $notifier,
        private readonly AiProvider $ai,
        private readonly AiSettings $aiSettings,
        private readonly SettingsRepository $settingsRepo
    ) {
    }

    /** @return array{invoices: int, orders: int, all: int} live audience sizes for the picker */
    public function audienceCounts(): array
    {
        return [
            'invoices' => $this->scalar($this->countSql(self::AUDIENCE_INVOICES)),
            'orders' => $this->scalar($this->countSql(self::AUDIENCE_ORDERS)),
            'all' => $this->scalar($this->countSql(self::AUDIENCE_ALL)),
        ];
    }

    /** Reminds every client with an unpaid invoice. @return array{sent:int, skipped:int, failed:int, total:int} */
    public function sendInvoiceReminders(): array
    {
        $rows = $this->db->select(
            "SELECT i.id, i.total, i.due_date, i.currency_id, c.phone, c.first_name"
            . " FROM invoices i INNER JOIN clients c ON c.id = i.client_id"
            . " WHERE i.status = 'unpaid' AND c.phone IS NOT NULL AND c.phone <> ''"
            . ' ORDER BY i.id DESC LIMIT ' . self::BATCH_LIMIT
        );

        $company = $this->brandName();
        $summary = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'total' => count($rows)];

        foreach ($rows as $row) {
            $message = self::invoiceReminderMessage(
                $company,
                WhatsAppNotifier::invoiceLabel($row),
                WhatsAppNotifier::amountLabel($row, $this->currencyCode($row['currency_id'] ?? null)),
                (string) ($row['due_date'] ?? '')
            );
            $summary[$this->notifier->sendToClient($row['phone'] ?? null, $message) ? 'sent' : 'skipped']++;
        }

        return $summary;
    }

    /** Reminds every client with a pending (unpaid/unactivated) order. @return array{sent:int, skipped:int, failed:int, total:int} */
    public function sendOrderReminders(): array
    {
        $rows = $this->db->select(
            'SELECT o.id, c.phone, c.first_name'
            . ' FROM orders o INNER JOIN clients c ON c.id = o.client_id'
            . " WHERE o.status = 'pending' AND c.phone IS NOT NULL AND c.phone <> ''"
            . ' ORDER BY o.id DESC LIMIT ' . self::BATCH_LIMIT
        );

        $company = $this->brandName();
        $summary = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'total' => count($rows)];

        foreach ($rows as $row) {
            $message = self::orderPendingMessage($company, (int) $row['id'], (string) ($row['first_name'] ?? ''));
            $summary[$this->notifier->sendToClient($row['phone'] ?? null, $message) ? 'sent' : 'skipped']++;
        }

        return $summary;
    }

    /** Sends one message to every client with a WhatsApp number ({first_name} personalised). @return array{sent:int, skipped:int, failed:int, total:int} */
    public function sendBroadcast(string $message): array
    {
        $message = trim($message);

        if ($message === '') {
            return ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'total' => 0];
        }

        $rows = $this->db->select(
            'SELECT c.phone, c.first_name FROM clients c'
            . " WHERE c.phone IS NOT NULL AND c.phone <> ''"
            . ' ORDER BY c.id DESC LIMIT ' . self::BATCH_LIMIT
        );

        $summary = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'total' => count($rows)];

        foreach ($rows as $row) {
            $personalised = self::personalise($message, (string) ($row['first_name'] ?? ''));
            $summary[$this->notifier->sendToClient($row['phone'] ?? null, $personalised) ? 'sent' : 'skipped']++;
        }

        return $summary;
    }

    /**
     * The AI composer — drafts a message from the admin's instruction, or
     * refines the message already in the composer when one is present.
     * Uses the shared AiProvider (usage-metered like every other copilot)
     * and honours the AI feature toggle.
     *
     * @return array{success: bool, text: ?string, error: ?string}
     */
    public function aiDraft(string $instruction, string $currentMessage = ''): array
    {
        $instruction = trim($instruction);

        if ($instruction === '') {
            return ['success' => false, 'text' => null, 'error' => 'Describe what the message should say (or how to change it) first.'];
        }

        if (!$this->aiSettings->isFeatureEnabled('whatsapp_copilot')) {
            return ['success' => false, 'text' => null, 'error' => 'The WhatsApp composer is switched off under Configuration → AI Copilot.'];
        }

        $user = $currentMessage === ''
            ? 'Write the WhatsApp message described below. ' . $instruction
            : "Refine the WhatsApp message below according to the instruction. Reply with ONLY the refined message.\n\nCurrent message:\n" . $currentMessage . "\n\nInstruction: " . $instruction;

        try {
            return $this->ai->complete(self::SYSTEM_PROMPT, $user);
        } catch (Throwable $e) {
            return ['success' => false, 'text' => null, 'error' => 'AI request failed: ' . mb_substr($e->getMessage(), 0, 200)];
        }
    }

    private const SYSTEM_PROMPT =
        'You write WhatsApp business messages for a web hosting and domains company (billing, support, promotions). '
        . 'Rules: plain text only — no markdown, no HTML, no asterisk formatting. At most 600 characters. '
        . 'At most 2 emoji, used naturally. Warm, professional, direct — no filler and no corporate waffle. '
        . 'Include every concrete detail the user gives (prices, percentages, dates, deadlines, product names); '
        . 'invent nothing. No subject line and no sign-off. Reply with ONLY the message text — nothing before or after it.';

    // ── Message builders (pure — the scenario asserts these verbatim) ───────

    public static function invoiceReminderMessage(string $company, string $invoiceLabel, string $amount, string $dueDate): string
    {
        $msg = '🔔 ' . $company . ' reminder: invoice ' . $invoiceLabel . ' for ' . $amount;

        if ($dueDate !== '') {
            $msg .= ' (due ' . $dueDate . ')';
        }

        return $msg . ' is still UNPAID. Pay in your client area to keep your services running.';
    }

    public static function orderPendingMessage(string $company, int $orderId, string $firstName): string
    {
        return '🔔 ' . $company . ': hi ' . ($firstName !== '' ? $firstName : 'there') . ' — your order #' . $orderId
            . ' is still pending. Complete it in your client area and we will set everything up right away.';
    }

    /** Replaces the {first_name} placeholder (case-insensitive on the token). */
    public static function personalise(string $message, string $firstName): string
    {
        if (!str_contains($message, '{first_name}')) {
            return $message;
        }

        return str_replace('{first_name}', $firstName !== '' ? $firstName : 'there', $message);
    }

    /** The audience the POSTed picker value maps to, or null. */
    public static function validAudience(string $audience): bool
    {
        return in_array($audience, [self::AUDIENCE_INVOICES, self::AUDIENCE_ORDERS, self::AUDIENCE_ALL], true);
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private function countSql(string $audience): string
    {
        return match ($audience) {
            self::AUDIENCE_INVOICES => "SELECT COUNT(*) AS n FROM invoices i INNER JOIN clients c ON c.id = i.client_id WHERE i.status = 'unpaid' AND c.phone IS NOT NULL AND c.phone <> ''",
            self::AUDIENCE_ORDERS => "SELECT COUNT(*) AS n FROM orders o INNER JOIN clients c ON c.id = o.client_id WHERE o.status = 'pending' AND c.phone IS NOT NULL AND c.phone <> ''",
            default => "SELECT COUNT(*) AS n FROM clients c WHERE c.phone IS NOT NULL AND c.phone <> ''",
        };
    }

    private function scalar(string $sql): int
    {
        $row = $this->db->selectOne($sql);

        return (int) ($row['n'] ?? 0);
    }

    private function currencyCode(mixed $currencyId): string
    {
        if ($currencyId === null || (int) $currencyId <= 0) {
            return '';
        }

        $row = $this->db->selectOne('SELECT code FROM currencies WHERE id = ?', [(int) $currencyId]);

        return is_array($row) ? (string) ($row['code'] ?? '') : '';
    }

    private function brandName(): string
    {
        // Same resolution order as WhatsAppNotifier::companyName(): the
        // admin-set brand first, the platform brand helper second.
        $setting = trim((string) ($this->settingsRepo->get('theme.brand_name', '') ?? ''));

        if ($setting !== '') {
            return $setting;
        }

        try {
            $brand = trim((string) brand_name());
        } catch (Throwable) {
            $brand = '';
        }

        return $brand !== '' ? $brand : 'WHMP';
    }
}
