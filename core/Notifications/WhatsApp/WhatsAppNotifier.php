<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Database;
use CodeVault\Hooks\HookPoints;
use CodeVault\Settings\SettingsRepository;
use Throwable;

/**
 * Turns fired hook points (invoices, payments, service status, domains,
 * tickets, registrations) into WhatsApp messages for CLIENTS (their saved
 * mobile number) and ADMINS (the configured alert numbers) — respecting the
 * master toggle, the per-event toggles, and the two audience toggles.
 *
 * Best-effort by design, exactly like NotificationDispatcher: a Twilio
 * outage must never break invoice creation or a ticket reply, so every
 * failure is logged (storage/logs/whatsapp.log) and swallowed.
 */
final class WhatsAppNotifier
{
    private const LOG_FILE = '/../../../storage/logs/whatsapp.log';

    public function __construct(
        private readonly TwilioWhatsAppSettings $settings,
        private readonly TwilioWhatsAppSender $sender,
        private readonly Database $db,
        private readonly SettingsRepository $settingsRepository
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function handleHook(string $hookPoint, array $payload): void
    {
        if (!$this->settings->enabled() || !$this->settings->eventEnabled($hookPoint)) {
            return;
        }

        switch ($hookPoint) {
            case HookPoints::INVOICE_CREATED:
                $this->onInvoice($payload['invoiceId'] ?? null, created: true);
                break;

            case HookPoints::INVOICE_PAID:
                $this->onInvoice($payload['invoiceId'] ?? null, created: false);
                break;

            case HookPoints::SERVICE_STATUS_CHANGED:
                $this->onServiceStatus($payload['serviceId'] ?? null, (string) ($payload['status'] ?? ''));
                break;

            case HookPoints::DOMAIN_RENEWED:
                $this->onDomainRenewed($payload['domainId'] ?? null);
                break;

            case HookPoints::TICKET_OPEN:
                $this->onTicketOpen($payload['ticketId'] ?? null);
                break;

            case HookPoints::TICKET_REPLY:
                $this->onTicketReply($payload['ticketId'] ?? null, (string) ($payload['authorType'] ?? ''));
                break;

            case HookPoints::CLIENT_REGISTERED:
                $this->onClientRegistered($payload['clientId'] ?? null);
                break;
        }
    }

    /**
     * Sends to one client phone when the audience toggle allows it — used
     * by the AUTOMATED event notifications.
     */
    public function notifyClient(?string $rawPhone, string $message): bool
    {
        if (!$this->settings->notifyClients()) {
            return false;
        }

        return $this->sendToClient($rawPhone, $message);
    }

    /**
     * Sends to one client phone regardless of the audience toggle — used by
     * ADMIN-INITIATED sends (reminders, broadcasts): the admin explicitly
     * clicked send, so the automation switch must not veto them. Still
     * normalises, logs and fails soft exactly like every other send.
     */
    public function sendToClient(?string $rawPhone, string $message): bool
    {
        if ($rawPhone === null || trim($rawPhone) === '') {
            return false;
        }

        $to = TwilioWhatsAppSender::normalizeNumber($rawPhone, $this->settings->defaultCountryCode());

        if ($to === null) {
            $this->log('client ' . $rawPhone . ' — skipped, not a usable phone number');

            return false;
        }

        return $this->deliver($to, $message, 'client');
    }

    /** Fans one message out to every configured admin number. */
    public function notifyAdmins(string $message): void
    {
        if (!$this->settings->notifyAdmins()) {
            return;
        }

        foreach ($this->settings->adminNumbers() as $raw) {
            $to = TwilioWhatsAppSender::normalizeNumber($raw, '');

            if ($to === null) {
                $this->log('admin ' . $raw . ' — skipped, not a usable phone number');
                continue;
            }

            $this->deliver($to, $message, 'admin');
        }
    }

    /**
     * The admin page's "send test message" action — returns a result shape
     * the controller can flash verbatim (the notifier owns normalisation).
     *
     * @return array{ok: bool, to: ?string, error: ?string}
     */
    public function sendTest(string $rawPhone, string $body = ''): array
    {
        $to = TwilioWhatsAppSender::normalizeNumber($rawPhone, $this->settings->defaultCountryCode());

        if ($to === null) {
            $this->log('test to ' . $rawPhone . ' — skipped, not a usable phone number');

            return ['ok' => false, 'to' => null, 'error' => '"' . $rawPhone . '" is not a usable phone number — use an international number like +2348012345678.'];
        }

        $sent = $this->deliver($to, $body !== '' ? $body : $this->testMessage(), 'test');

        return ['ok' => $sent, 'to' => $to, 'error' => $sent ? null : $this->sender->lastError()];
    }

    public function testMessage(): string
    {
        return '✅ ' . $this->companyName() . ' — WHMP WhatsApp test message. If you can read this, Twilio WhatsApp alerts are working.';
    }

    public function lastError(): ?string
    {
        return $this->sender->lastError();
    }

    // ── Event handlers ──────────────────────────────────────────────────────

    private function onInvoice(mixed $invoiceId, bool $created): void
    {
        if ($invoiceId === null) {
            return;
        }

        $invoice = $this->db->selectOne('SELECT * FROM invoices WHERE id = ?', [(int) $invoiceId]);

        if ($invoice === null) {
            return;
        }

        $client = $this->clientById((int) ($invoice['client_id'] ?? 0));
        $company = $this->companyName();
        $amount = self::amountLabel($invoice, $this->currencyCode($invoice['currency_id'] ?? null));

        $clientMessage = $created
            ? self::invoiceCreatedClientMessage($company, self::invoiceLabel($invoice), $amount, (string) ($invoice['due_date'] ?? ''))
            : self::invoicePaidClientMessage($company, self::invoiceLabel($invoice), $amount);

        if ($created) {
            $this->notifyClient($client['phone'] ?? null, $clientMessage);
            $this->notifyAdmins(self::invoiceCreatedAdminMessage(self::invoiceLabel($invoice), $amount, (string) ($client['email'] ?? 'unknown client')));
        } else {
            $this->notifyClient($client['phone'] ?? null, $clientMessage);
            $this->notifyAdmins(self::invoicePaidAdminMessage(self::invoiceLabel($invoice), $amount, (string) ($client['email'] ?? 'unknown client')));
        }
    }

    private function onServiceStatus(mixed $serviceId, string $status): void
    {
        if ($serviceId === null || $status === '') {
            return;
        }

        $service = $this->db->selectOne('SELECT * FROM services WHERE id = ?', [(int) $serviceId]);

        if ($service === null) {
            return;
        }

        $client = $this->clientById((int) ($service['client_id'] ?? 0));

        $this->notifyClient(
            $client['phone'] ?? null,
            self::serviceStatusClientMessage($this->companyName(), (string) ($service['product_name'] ?? 'your service'), $status)
        );
        $this->notifyAdmins(self::serviceStatusAdminMessage((int) $serviceId, (string) ($service['product_name'] ?? ''), $status));
    }

    private function onDomainRenewed(mixed $domainId): void
    {
        if ($domainId === null) {
            return;
        }

        $domain = $this->db->selectOne('SELECT * FROM domains WHERE id = ?', [(int) $domainId]);

        if ($domain === null) {
            return;
        }

        $client = $this->clientById((int) ($domain['client_id'] ?? 0));

        $this->notifyClient(
            $client['phone'] ?? null,
            self::domainRenewedClientMessage($this->companyName(), (string) ($domain['domain_name'] ?? ''), (string) ($domain['expiry_date'] ?? ''))
        );
        $this->notifyAdmins(self::domainRenewedAdminMessage((string) ($domain['domain_name'] ?? '')));
    }

    private function onTicketOpen(mixed $ticketId): void
    {
        if ($ticketId === null) {
            return;
        }

        $ticket = $this->db->selectOne('SELECT * FROM tickets WHERE id = ?', [(int) $ticketId]);

        if ($ticket === null) {
            return;
        }

        $subject = (string) ($ticket['subject'] ?? '');
        $client = $this->clientById((int) ($ticket['client_id'] ?? 0));

        $this->notifyClient(
            $client['phone'] ?? null,
            self::ticketOpenClientMessage($this->companyName(), (int) $ticketId, $subject)
        );
        $this->notifyAdmins(self::ticketOpenAdminMessage((int) $ticketId, $subject, (string) ($ticket['email'] ?? ($client['email'] ?? 'unknown client'))));
    }

    private function onTicketReply(mixed $ticketId, string $authorType): void
    {
        if ($ticketId === null) {
            return;
        }

        $ticket = $this->db->selectOne('SELECT * FROM tickets WHERE id = ?', [(int) $ticketId]);

        if ($ticket === null) {
            return;
        }

        // A SUPPORT reply reaches the client; a CLIENT reply alerts the admins.
        $supportSide = in_array($authorType, ['admin', 'reseller'], true);
        $db = $this->db;
        $reply = $db->selectOne('SELECT * FROM ticket_replies WHERE ticket_id = ? ORDER BY id DESC LIMIT 1', [(int) $ticketId]);
        $excerpt = mb_substr(trim((string) ($reply['message'] ?? '')), 0, 160);

        if ($supportSide) {
            $client = $this->clientById((int) ($ticket['client_id'] ?? 0));
            $this->notifyClient(
                $client['phone'] ?? null,
                self::ticketReplyClientMessage($this->companyName(), (int) $ticketId, (string) ($ticket['subject'] ?? ''), $excerpt)
            );

            return;
        }

        $this->notifyAdmins(self::ticketReplyAdminMessage((int) $ticketId, (string) ($ticket['subject'] ?? ''), (string) ($ticket['email'] ?? 'unknown client'), $excerpt));
    }

    private function onClientRegistered(mixed $clientId): void
    {
        if ($clientId === null) {
            return;
        }

        $client = $this->clientById((int) $clientId);

        if ($client === null) {
            return;
        }

        $firstName = (string) ($client['first_name'] ?? '');
        $email = (string) ($client['email'] ?? '');

        $this->notifyClient($client['phone'] ?? null, self::clientWelcomeMessage($this->companyName(), $firstName));
        $this->notifyAdmins(self::clientRegisteredAdminMessage($firstName, $email));
    }

    // ── Message builders (pure — the scenario asserts these verbatim) ───────

    public static function invoiceLabel(array $invoice): string
    {
        return 'INV-' . (string) ($invoice['id'] ?? '?');
    }

    public static function amountLabel(array $invoice, string $currencyCode): string
    {
        $total = (string) ($invoice['total'] ?? '');
        $total = rtrim(rtrim($total, '0'), '.');
        $total = $total === '' ? '0' : $total;

        return $currencyCode !== '' ? $currencyCode . ' ' . $total : $total;
    }

    public static function invoiceCreatedClientMessage(string $company, string $invoiceLabel, string $amount, string $dueDate): string
    {
        $msg = '📄 ' . $company . ': new invoice ' . $invoiceLabel . ' for ' . $amount;

        if ($dueDate !== '') {
            $msg .= ', due ' . $dueDate;
        }

        return $msg . '. Pay online in your client area.';
    }

    public static function invoicePaidClientMessage(string $company, string $invoiceLabel, string $amount): string
    {
        return '✅ ' . $company . ': payment received for invoice ' . $invoiceLabel . ' (' . $amount . ') — thank you!';
    }

    public static function invoiceCreatedAdminMessage(string $invoiceLabel, string $amount, string $clientEmail): string
    {
        return '🧾 New invoice ' . $invoiceLabel . ' for ' . $amount . ' — ' . $clientEmail;
    }

    public static function invoicePaidAdminMessage(string $invoiceLabel, string $amount, string $clientEmail): string
    {
        return '💰 ' . $invoiceLabel . ' PAID — ' . $amount . ' (' . $clientEmail . ')';
    }

    public static function serviceStatusClientMessage(string $company, string $productName, string $status): string
    {
        return '🖥 ' . $company . ': your service "' . $productName . '" is now ' . $status . '.';
    }

    public static function serviceStatusAdminMessage(int $serviceId, string $productName, string $status): string
    {
        return '🖥 Service #' . $serviceId . ' (' . $productName . ') status → ' . $status;
    }

    public static function domainRenewedClientMessage(string $company, string $domainName, string $expiryDate): string
    {
        $msg = '🌐 ' . $company . ': ' . $domainName . ' has been renewed';

        if ($expiryDate !== '') {
            $msg .= ' — new expiry ' . $expiryDate;
        }

        return $msg . '.';
    }

    public static function domainRenewedAdminMessage(string $domainName): string
    {
        return '🌐 Domain renewed: ' . $domainName;
    }

    public static function ticketOpenClientMessage(string $company, int $ticketId, string $subject): string
    {
        return '🎫 ' . $company . ': we received your ticket #' . $ticketId . ' ("' . mb_substr($subject, 0, 80) . '") — our support team will reply here and by email.';
    }

    public static function ticketOpenAdminMessage(int $ticketId, string $subject, string $clientEmail): string
    {
        return '🎫 New ticket #' . $ticketId . ': ' . mb_substr($subject, 0, 80) . ' (' . $clientEmail . ')';
    }

    public static function ticketReplyClientMessage(string $company, int $ticketId, string $subject, string $excerpt): string
    {
        $msg = '💬 ' . $company . ' replied to your ticket #' . $ticketId . ' ("' . mb_substr($subject, 0, 80) . '")';

        if ($excerpt !== '') {
            $msg .= ': ' . $excerpt;
        }

        return $msg;
    }

    public static function ticketReplyAdminMessage(int $ticketId, string $subject, string $clientEmail, string $excerpt): string
    {
        $msg = '💬 Ticket #' . $ticketId . ' new client reply (' . $clientEmail . ')';

        if ($excerpt !== '') {
            $msg .= ': ' . $excerpt;
        }

        return $msg;
    }

    public static function clientWelcomeMessage(string $company, string $firstName): string
    {
        return '👋 Welcome to ' . $company . ($firstName !== '' ? ', ' . $firstName : '') . '! Your account is verified and ready — log in to the client area to get started.';
    }

    public static function clientRegisteredAdminMessage(string $firstName, string $clientEmail): string
    {
        return '🆕 New client registered: ' . ($firstName !== '' ? $firstName . ' ' : '') . $clientEmail;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private function clientById(int $clientId): ?array
    {
        if ($clientId <= 0) {
            return null;
        }

        return $this->db->selectOne('SELECT * FROM clients WHERE id = ?', [$clientId]);
    }

    private function currencyCode(mixed $currencyId): string
    {
        if ($currencyId === null || (int) $currencyId <= 0) {
            return '';
        }

        $row = $this->db->selectOne('SELECT code FROM currencies WHERE id = ?', [(int) $currencyId]);

        return is_array($row) ? (string) ($row['code'] ?? '') : '';
    }

    private function companyName(): string
    {
        $setting = trim((string) ($this->settingsRepository->get('theme.brand_name', '') ?? ''));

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

    private function deliver(string $to, string $message, string $channel): bool
    {
        $sent = $this->sender->send($to, $message);
        $error = $this->sender->lastError();

        $this->log($channel . ' → ' . $to . ' — ' . ($sent ? 'sent' : 'FAILED' . ($error !== null ? ' (' . $error . ')' : '')));

        return $sent;
    }

    private function log(string $line): void
    {
        $path = __DIR__ . self::LOG_FILE;

        try {
            $dir = dirname($path);

            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            // Same size-guard policy as the payment gateway log: keep the
            // tail, drop the oldest half, never grow unbounded.
            if (is_file($path) && (int) @filesize($path) > 524288) {
                $contents = (string) @file_get_contents($path);
                @file_put_contents($path, mb_substr($contents, -393216), LOCK_EX);
            }

            @file_put_contents($path, '[' . date('Y-m-d H:i:s') . '] WhatsApp ' . $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Logging must never throw.
        }
    }
}
