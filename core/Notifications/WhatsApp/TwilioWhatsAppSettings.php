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
    private const KEY_TWILIO_CONTENT_SID = 'whatsapp_twilio_content_sid';
    private const KEY_TELNYX_API_KEY = 'whatsapp_telnyx_api_key';
    private const KEY_VONAGE_API_KEY = 'whatsapp_vonage_api_key';
    private const KEY_VONAGE_API_SECRET = 'whatsapp_vonage_api_secret';
    private const KEY_INFOBIP_API_KEY = 'whatsapp_infobip_api_key';
    private const KEY_INFOBIP_BASE_URL = 'whatsapp_infobip_base_url';
    private const KEY_META_TOKEN = 'whatsapp_meta_token';
    private const KEY_META_PHONE_ID = 'whatsapp_meta_phone_id';
    private const KEY_META_APP_ID = 'whatsapp_meta_app_id';
    private const KEY_META_APP_SECRET = 'whatsapp_meta_app_secret';
    private const KEY_META_CONFIG_ID = 'whatsapp_meta_config_id';
    private const KEY_META_TOKEN_EXPIRES = 'whatsapp_meta_token_expires_at';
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
     * integration) or 'meta_cloud' (Meta's official WhatsApp Cloud API —
     * pay per conversation directly with Meta). Unknown values fall back
     * to twilio so a mangled row can never leave the module dead.
     */
    public function driver(): string
    {
        $driver = strtolower(trim((string) $this->raw(self::KEY_DRIVER)));

        return in_array($driver, ['twilio', 'meta_cloud', 'telnyx', 'vonage', 'infobip'], true) ? $driver : 'twilio';
    }

    public function metaAccessToken(): string
    {
        return trim((string) $this->raw(self::KEY_META_TOKEN));
    }

    public function metaPhoneNumberId(): string
    {
        return trim((string) $this->raw(self::KEY_META_PHONE_ID));
    }

    /**
     * Facebook App ID + App Secret + Login-for-Business config ID — the
     * three values the one-click "Connect with Facebook" flow needs
     * before it can open Meta's grant dialog. They come from either the
     * settings rows (an admin who connected their OWN Meta app) or —
     * prefilled, no typing at all — from the server's .env, which the
     * hosting provider configures once per server:
     *
     *   WHATSAPP_META_APP_ID, WHATSAPP_META_APP_SECRET,
     *   WHATSAPP_META_CONFIG_ID
     *
     * A saved settings row always wins over the env preset, so an admin
     * can still swap in their own app on a preset server.
     */
    public function metaAppId(): string
    {
        return $this->raw(self::KEY_META_APP_ID) !== '' ? trim((string) $this->raw(self::KEY_META_APP_ID)) : $this->envFallback(self::ENV_META_APP_ID);
    }

    public function metaAppSecret(): string
    {
        return $this->raw(self::KEY_META_APP_SECRET) !== '' ? trim((string) $this->raw(self::KEY_META_APP_SECRET)) : $this->envFallback(self::ENV_META_APP_SECRET);
    }

    public function metaConfigId(): string
    {
        return $this->raw(self::KEY_META_CONFIG_ID) !== '' ? trim((string) $this->raw(self::KEY_META_CONFIG_ID)) : $this->envFallback(self::ENV_META_CONFIG_ID);
    }

    /** All three Meta app values come from the server env — no form fields needed. */
    public function metaAppPreset(): bool
    {
        return $this->envFallback(self::ENV_META_APP_ID) !== ''
            && $this->envFallback(self::ENV_META_APP_SECRET) !== ''
            && $this->envFallback(self::ENV_META_CONFIG_ID) !== '';
    }

    private const ENV_META_APP_ID = 'WHATSAPP_META_APP_ID';
    private const ENV_META_APP_SECRET = 'WHATSAPP_META_APP_SECRET';
    private const ENV_META_CONFIG_ID = 'WHATSAPP_META_CONFIG_ID';

    private function envFallback(string $key): string
    {
        $value = $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }

    public function metaConnectReady(): bool
    {
        return $this->metaAppId() !== '' && $this->metaAppSecret() !== '' && $this->metaConfigId() !== '';
    }

    /**
     * Unix timestamp at which the connected Meta user access token stops
     * working (0 = unknown — e.g. a token pasted manually).
     */
    public function metaTokenExpiresAt(): int
    {
        return (int) $this->raw(self::KEY_META_TOKEN_EXPIRES);
    }

    /**
     * Persists the result of a (re)connect: the access token and its
     * expiry always, and — when the flow discovered the WhatsApp phone
     * number — its ID plus switching the driver to Meta. Clearing token
     * and expiry (empty token, 0) disconnects without touching other
     * settings rows.
     */
    public function saveMetaConnection(string $token, int $expiresAt, ?string $phoneId): void
    {
        $this->settings->set(self::KEY_META_TOKEN, $token);
        $this->settings->set(self::KEY_META_TOKEN_EXPIRES, (string) $expiresAt);

        if ($phoneId !== null) {
            $this->settings->set(self::KEY_META_PHONE_ID, $phoneId);
            $this->settings->set(self::KEY_DRIVER, 'meta_cloud');
        }

        $this->memo = null;
    }

    /**
     * Forgets the whole Meta connection — token, expiry, phone number ID —
     * and falls back to the Twilio driver (a tokenless meta_cloud driver
     * could only ever fail sends).
     */
    public function clearMetaConnection(): void
    {
        $this->settings->set(self::KEY_META_TOKEN, '');
        $this->settings->set(self::KEY_META_TOKEN_EXPIRES, '0');
        $this->settings->set(self::KEY_META_PHONE_ID, '');
        $this->settings->set(self::KEY_DRIVER, 'twilio');
        $this->memo = null;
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

    /**
     * Optional Twilio Content Template SID ("HX…") — an approved WhatsApp
     * template. Since Meta's April-2025 policy (enforced by Twilio), a
     * business-initiated message OUTSIDE the 24-hour customer-service
     * window is rejected unless it is sent through a template (Twilio
     * error 21654/63016). When this is set, WHMP sends every alert
     * through it (the whole alert body rides as template variable 1),
     * which is deliverable at any time; when blank, alerts go out as
     * free-form messages that need an open window.
     */
    public function twilioContentSid(): string
    {
        return trim((string) $this->raw(self::KEY_TWILIO_CONTENT_SID));
    }

    /** Telnyx API key (Developer Center → API Keys) — Bearer secret. */
    public function telnyxApiKey(): string
    {
        return trim((string) $this->raw(self::KEY_TELNYX_API_KEY));
    }

    /** Vonage API key (Dashboard → API settings) — sent as Basic auth with the secret. */
    public function vonageApiKey(): string
    {
        return trim((string) $this->raw(self::KEY_VONAGE_API_KEY));
    }

    /** Vonage API secret — Basic auth, kept out of every echo. */
    public function vonageApiSecret(): string
    {
        return trim((string) $this->raw(self::KEY_VONAGE_API_SECRET));
    }

    /** Infobip API key (Portal → API Keys) — sent as `Authorization: App …`. */
    public function infobipApiKey(): string
    {
        return trim((string) $this->raw(self::KEY_INFOBIP_API_KEY));
    }

    /**
     * Infobip's ACCOUNT-SPECIFIC base domain, e.g. "abc123.api.infobip.com"
     * (shown in the portal beside the API key). Saved bare; the sender
     * builds the https://… URL around it.
     */
    public function infobipBaseUrl(): string
    {
        return trim((string) $this->raw(self::KEY_INFOBIP_BASE_URL));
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
            'telnyx' => $this->telnyxApiKey() !== '' && $this->fromNumber() !== '',
            'vonage' => $this->vonageApiKey() !== '' && $this->vonageApiSecret() !== '' && $this->fromNumber() !== '',
            'infobip' => $this->infobipApiKey() !== '' && $this->infobipBaseUrl() !== '' && $this->fromNumber() !== '',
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
        // Every secret the form may leave blank must be carried over from
        // its saved row — a blank field means "keep", never "wipe".
        foreach (self::prepare($inputs, [
            'whatsapp_auth_token' => $this->authToken(),
            'whatsapp_meta_token' => $this->metaAccessToken(),
            'whatsapp_meta_app_secret' => $this->metaAppSecret(),
            'whatsapp_telnyx_api_key' => $this->telnyxApiKey(),
            'whatsapp_vonage_api_secret' => $this->vonageApiSecret(),
            'whatsapp_infobip_api_key' => $this->infobipApiKey(),
        ]) as $key => $value) {
            $this->settings->set($key, $value);
        }

        $this->memo = null;
    }

    /**
     * Pure form → settings-row mapping (unit-tested without a database).
     *
     * @param array<string, mixed> $inputs
     * @param string|array<string, string>|null $saved the saved secret(s) —
     *   a plain string means the (twilio) auth token; an array keys the
     *   provider secrets by their settings-row names so a blank field keeps
     *   the saved value instead of wiping it.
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

        $metaAppSecret = trim((string) ($inputs['meta_app_secret'] ?? ''));
        if ($metaAppSecret === '') {
            $metaAppSecret = (string) ($saved['whatsapp_meta_app_secret'] ?? '');
        }

        $telnyxApiKey = trim((string) ($inputs['telnyx_api_key'] ?? ''));
        if ($telnyxApiKey === '') {
            $telnyxApiKey = (string) ($saved['whatsapp_telnyx_api_key'] ?? '');
        }

        $vonageApiSecret = trim((string) ($inputs['vonage_api_secret'] ?? ''));
        if ($vonageApiSecret === '') {
            $vonageApiSecret = (string) ($saved['whatsapp_vonage_api_secret'] ?? '');
        }

        $infobipApiKey = trim((string) ($inputs['infobip_api_key'] ?? ''));
        if ($infobipApiKey === '') {
            $infobipApiKey = (string) ($saved['whatsapp_infobip_api_key'] ?? '');
        }

        $cc = preg_replace('/\D/', '', (string) ($inputs['default_country_code'] ?? '')) ?? '';

        $events = [];
        foreach (array_keys(self::EVENTS) as $hookPoint) {
            $events[$hookPoint] = !empty($inputs['event_' . $hookPoint]);
        }

        $driver = strtolower(trim((string) ($inputs['driver'] ?? 'twilio')));

        return [
            self::KEY_ENABLED => !empty($inputs['enabled']) ? '1' : '0',
            self::KEY_DRIVER => in_array($driver, ['twilio', 'meta_cloud', 'telnyx', 'vonage', 'infobip'], true) ? $driver : 'twilio',
            self::KEY_ACCOUNT_SID => $sid,
            self::KEY_AUTH_TOKEN => $token,
            self::KEY_META_TOKEN => $metaToken,
            self::KEY_META_PHONE_ID => trim((string) ($inputs['meta_phone_id'] ?? '')),
            self::KEY_META_APP_ID => trim((string) ($inputs['meta_app_id'] ?? '')),
            self::KEY_META_APP_SECRET => $metaAppSecret,
            self::KEY_META_CONFIG_ID => trim((string) ($inputs['meta_config_id'] ?? '')),
            self::KEY_FROM_NUMBER => trim((string) ($inputs['from_number'] ?? '')),
            self::KEY_TWILIO_CONTENT_SID => trim((string) ($inputs['twilio_content_sid'] ?? '')),
            self::KEY_TELNYX_API_KEY => $telnyxApiKey,
            self::KEY_VONAGE_API_KEY => trim((string) ($inputs['vonage_api_key'] ?? '')),
            self::KEY_VONAGE_API_SECRET => $vonageApiSecret,
            self::KEY_INFOBIP_API_KEY => $infobipApiKey,
            self::KEY_INFOBIP_BASE_URL => trim((string) ($inputs['infobip_base_url'] ?? '')),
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
            foreach ([self::KEY_ENABLED, self::KEY_DRIVER, self::KEY_ACCOUNT_SID, self::KEY_AUTH_TOKEN, self::KEY_FROM_NUMBER, self::KEY_TWILIO_CONTENT_SID, self::KEY_TELNYX_API_KEY, self::KEY_VONAGE_API_KEY, self::KEY_VONAGE_API_SECRET, self::KEY_INFOBIP_API_KEY, self::KEY_INFOBIP_BASE_URL, self::KEY_ADMIN_NUMBERS, self::KEY_DEFAULT_CC, self::KEY_META_TOKEN, self::KEY_META_PHONE_ID, self::KEY_META_APP_ID, self::KEY_META_APP_SECRET, self::KEY_META_CONFIG_ID, self::KEY_META_TOKEN_EXPIRES, self::KEY_NOTIFY_CLIENTS, self::KEY_NOTIFY_ADMINS, self::KEY_EVENTS] as $k) {
                $this->memo[$k] = (string) ($this->settings->get($k, '') ?? '');
            }
        }

        return $this->memo[$key] ?? '';
    }
}
