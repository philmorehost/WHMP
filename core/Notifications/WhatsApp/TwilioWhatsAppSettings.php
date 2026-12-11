<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Hooks\HookPoints;
use CodeVault\Settings\SettingsRepository;

/**
 * Twilio WhatsApp settings — stored in the general key/value settings store
 * (blueprint §4.3), one row per option, so the module needs no schema of its
 * own and the admin page can save the whole form in one pass.
 *
 * The event toggles live in ONE JSON row (`whatsapp_events`): a map of
 * HookPoints constant → bool. A hook point missing from the map (never
 * saved before) defaults to ON — switching the module on announces every
 * supported event until the admin unticks specific ones.
 */
final class TwilioWhatsAppSettings
{
    /** The hook points WhatsApp can announce, with their admin-facing labels. */
    public const EVENTS = [
        HookPoints::INVOICE_CREATED => 'Invoice created',
        HookPoints::INVOICE_PAID => 'Payment received (invoice paid)',
        HookPoints::SERVICE_STATUS_CHANGED => 'Service status changes',
        HookPoints::DOMAIN_RENEWED => 'Domain renewals',
        HookPoints::TICKET_OPEN => 'New support tickets',
        HookPoints::TICKET_REPLY => 'Support ticket replies',
        HookPoints::CLIENT_REGISTERED => 'Registration verified / welcome',
    ];

    private const KEY_ENABLED = 'whatsapp_enabled';
    public const KEY_DRIVER = 'whatsapp_driver';
    private const KEY_ACCOUNT_SID = 'whatsapp_account_sid';
    private const KEY_AUTH_TOKEN = 'whatsapp_auth_token';
    private const KEY_FROM_NUMBER = 'whatsapp_from_number';
    private const KEY_ADMIN_NUMBERS = 'whatsapp_admin_numbers';
    private const KEY_DEFAULT_CC = 'whatsapp_default_country_code';
    private const KEY_NOTIFY_CLIENTS = 'whatsapp_notify_clients';
    private const KEY_NOTIFY_ADMINS = 'whatsapp_notify_admins';
    private const KEY_META_TOKEN = 'whatsapp_meta_token';
    private const KEY_META_PHONE_ID = 'whatsapp_meta_phone_id';
    private const KEY_TERMII_API_KEY = 'whatsapp_termii_api_key';
    private const KEY_EVENTS = 'whatsapp_events';

    /** @var array<string, string>|null per-process memo of the settings rows */
    private ?array $memo = null;

    public function __construct(
        private readonly SettingsRepository $settings
    ) {
    }

    public function enabled(): bool
    {
        return $this->raw(self::KEY_ENABLED) === '1';
    }

    /**
     * Which provider transport sends the messages. 'twilio' (the original
     * integration), 'meta_cloud' (Meta's official WhatsApp Cloud API —
     * pay per conversation directly with Meta) and 'termii' (Nigerian,
     * Naira wallet, API-key-only setup). Unknown values fall back to
     * twilio so a mangled row can never leave the module dead.
     */
    public function driver(): string
    {
        $driver = strtolower(trim((string) $this->raw(self::KEY_DRIVER)));

        return in_array($driver, ['twilio', 'meta_cloud', 'termii'], true) ? $driver : 'twilio';
    }

    public function metaAccessToken(): string
    {
        return trim((string) $this->raw(self::KEY_META_TOKEN));
    }

    public function metaPhoneNumberId(): string
    {
        return trim((string) $this->raw(self::KEY_META_PHONE_ID));
    }

    public function termiiApiKey(): string
    {
        return trim((string) $this->raw(self::KEY_TERMII_API_KEY));
    }

    public function accountSid(): string
    {
        return trim((string) $this->raw(self::KEY_ACCOUNT_SID));
    }

    public function authToken(): string
    {
        return trim((string) $this->raw(self::KEY_AUTH_TOKEN));
    }

    /** The WhatsApp sender, e.g. "+15551234567" (already E.164 as Twilio issued it). */
    public function fromNumber(): string
    {
        return trim((string) $this->raw(self::KEY_FROM_NUMBER));
    }

    /** @return array<int, string> admin alert recipients, split on commas */
    public function adminNumbers(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $n): string => trim($n),
            explode(',', (string) $this->raw(self::KEY_ADMIN_NUMBERS))
        ), static fn (string $n): bool => $n !== ''));
    }

    /** Assumed country code for clients saved as local numbers ("0703…" → +234703…). */
    public function defaultCountryCode(): string
    {
        return preg_replace('/\D/', '', (string) $this->raw(self::KEY_DEFAULT_CC)) ?? '';
    }

    public function notifyClients(): bool
    {
        return $this->raw(self::KEY_NOTIFY_CLIENTS) !== '0';
    }

    public function notifyAdmins(): bool
    {
        return $this->raw(self::KEY_NOTIFY_ADMINS) !== '0';
    }

    public function eventEnabled(string $hookPoint): bool
    {
        $map = json_decode((string) $this->raw(self::KEY_EVENTS), true);

        if (!is_array($map)) {
            return true;
        }

        return ($map[$hookPoint] ?? true) === true;
    }

    /**
     * Whether the module is configured enough to attempt a send (the admin
     * may have saved credentials but left the master toggle off).
     */
    public function isConfigured(): bool
    {
        return match ($this->driver()) {
            'meta_cloud' => $this->metaAccessToken() !== '' && $this->metaPhoneNumberId() !== '',
            'termii' => $this->termiiApiKey() !== '' && $this->fromNumber() !== '',
            // twilio (default): SID + token + WhatsApp sender number.
            default => $this->accountSid() !== '' && $this->authToken() !== '' && $this->fromNumber() !== '',
        };
    }

    /**
     * Persists the admin form. The auth token field is blank on every
     * reload (never echoed back) — a blank field means "keep the saved one".
     *
     * @param array<string, mixed> $inputs the raw POST body
     */
    public function saveFromInputs(array $inputs): void
    {
        foreach (self::prepare($inputs, $this->authToken()) as $key => $value) {
            $this->settings->set($key, $value);
        }

        $this->memo = null;
    }

    /**
     * Pure form → settings-row mapping (unit-tested without a database).
     *
     * @param array<string, mixed> $inputs
     * @param string|array<string, string>|null $saved the saved secret(s) —
     *   a plain string means the (twilio) auth token; an array keys meta/termii
     *   secrets by their settings-row names so a blank field keeps them.
     * @return array<string, string>
     */
    public static function prepare(array $inputs, string|array|null $saved): array
    {
        $saved = is_array($saved) ? $saved : ['whatsapp_auth_token' => (string) $saved];
        $sid = trim((string) ($inputs['account_sid'] ?? ''));
        $token = trim((string) ($inputs['auth_token'] ?? ''));
        if ($token === '') {
            $token = (string) ($saved['whatsapp_auth_token'] ?? '');
        }

        $metaToken = trim((string) ($inputs['meta_token'] ?? ''));
        if ($metaToken === '') {
            $metaToken = (string) ($saved['whatsapp_meta_token'] ?? '');
        }

        $termiiKey = trim((string) ($inputs['termii_api_key'] ?? ''));
        if ($termiiKey === '') {
            $termiiKey = (string) ($saved['whatsapp_termii_api_key'] ?? '');
        }

        $cc = preg_replace('/\D/', '', (string) ($inputs['default_country_code'] ?? '')) ?? '';

        $events = [];
        foreach (array_keys(self::EVENTS) as $hookPoint) {
            $events[$hookPoint] = !empty($inputs['event_' . $hookPoint]);
        }

        $driver = strtolower(trim((string) ($inputs['driver'] ?? 'twilio')));

        return [
            self::KEY_ENABLED => !empty($inputs['enabled']) ? '1' : '0',
            self::KEY_DRIVER => in_array($driver, ['twilio', 'meta_cloud', 'termii'], true) ? $driver : 'twilio',
            self::KEY_ACCOUNT_SID => $sid,
            self::KEY_AUTH_TOKEN => $token,
            self::KEY_META_TOKEN => $metaToken,
            self::KEY_META_PHONE_ID => trim((string) ($inputs['meta_phone_id'] ?? '')),
            self::KEY_TERMII_API_KEY => $termiiKey,
            self::KEY_FROM_NUMBER => trim((string) ($inputs['from_number'] ?? '')),
            self::KEY_ADMIN_NUMBERS => trim((string) ($inputs['admin_numbers'] ?? '')),
            self::KEY_DEFAULT_CC => $cc,
            self::KEY_NOTIFY_CLIENTS => !empty($inputs['notify_clients']) ? '1' : '0',
            self::KEY_NOTIFY_ADMINS => !empty($inputs['notify_admins']) ? '1' : '0',
            self::KEY_EVENTS => (string) json_encode($events),
        ];
    }

    /** Drops the per-process memo (settings changed elsewhere / tests). */
    public function refresh(): void
    {
        $this->memo = null;
    }

    private function raw(string $key): string
    {
        if ($this->memo === null) {
            $this->memo = [];
            foreach ([self::KEY_ENABLED, self::KEY_DRIVER, self::KEY_ACCOUNT_SID, self::KEY_AUTH_TOKEN, self::KEY_FROM_NUMBER, self::KEY_ADMIN_NUMBERS, self::KEY_DEFAULT_CC, self::KEY_META_TOKEN, self::KEY_META_PHONE_ID, self::KEY_TERMII_API_KEY, self::KEY_NOTIFY_CLIENTS, self::KEY_NOTIFY_ADMINS, self::KEY_EVENTS] as $k) {
                $this->memo[$k] = (string) ($this->settings->get($k, '') ?? '');
            }
        }

        return $this->memo[$key] ?? '';
    }
}
