<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Twilio Messages API transport for WhatsApp.
 *
 * Posts form-encoded to
 *   POST https://api.twilio.com/2010-04-01/Accounts/{AccountSid}/Messages.json
 * with HTTP Basic auth (AccountSid:AuthToken) and From/To prefixed with the
 * `whatsapp:` address scheme Twilio uses to route WhatsApp traffic.
 * 2xx = queued; anything else (or a transport failure) returns false and
 * leaves a human-readable reason in lastError() — senders are best-effort
 * and must never break the billing flow that triggered them.
 */
final class TwilioWhatsAppSender implements WhatsAppTransport
{
    private ?string $lastError = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly TwilioWhatsAppSettings $settings
    ) {
    }

    /**
     * Normalises a human-entered phone number into E.164 ("+2348012345678").
     *
     * Accepted shapes: "+2348012…", "00 234 8012…", digits already carrying a
     * country code ("2348012…"), and local numbers with a leading trunk zero
     * ("08012345678" → "+{defaultCc}8012345678" when a default country code
     * is configured — Nigerian deployments save client numbers that way).
     * Returns null when nothing sensible can be made of the input; the
     * caller then simply skips that recipient.
     */
    public static function normalizeNumber(string $raw, string $defaultCountryCode = ''): ?string
    {
        $n = preg_replace('/[\s\-.()+]/', '', trim($raw)) ?? '';

        if ($n === '') {
            return null;
        }

        // The stored setting may carry formatting ("+234 (NG)") — dial with
        // digits only.
        $cc = preg_replace('/\D/', '', $defaultCountryCode) ?? '';

        if (str_starts_with($n, '+')) {
            $digits = substr($n, 1);
        } elseif (str_starts_with($n, '00')) {
            $digits = substr($n, 2);
        } elseif (str_starts_with($n, '0') && $cc !== '') {
            $digits = $cc . ltrim($n, '0');
        } elseif (ctype_digit($n) && !str_starts_with($n, '0')) {
            // Bare digits are assumed to already carry a country code; a bare
            // LOCAL number (leading trunk zero) without a configured default
            // country code is ambiguous — skipping beats dialling a guess.
            $digits = $n;
        } else {
            return null;
        }

        if ($digits === '' || !ctype_digit($digits) || strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+' . $digits;
    }

    /**
     * Sends one WhatsApp message. `$to` must be E.164 ("+234…") — normalise
     * first (normalizeNumber) at the call site.
     */
    public function send(string $to, string $body): bool
    {
        $this->lastError = null;

        $sid = $this->settings->accountSid();
        $token = $this->settings->authToken();
        $from = $this->settings->fromNumber();

        if ($sid === '' || $token === '' || $from === '') {
            $this->lastError = 'Twilio WhatsApp is not configured — Account SID, Auth Token and WhatsApp sender number are all required.';

            return false;
        }

        $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
        $contentSid = $this->settings->twilioContentSid();

        // The alert body must fit WhatsApp regardless of path; a template
        // send carries it whole as variable 1 (template sends must NOT
        // also pass Body — Twilio rejects the combination).
        $alertBody = mb_substr($body, 0, 1000);

        if ($contentSid !== '') {
            $params = [
                'From' => 'whatsapp:' . $from,
                'To' => 'whatsapp:' . $to,
                'ContentSid' => $contentSid,
                'ContentVariables' => json_encode(['1' => $alertBody], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        } else {
            $params = [
                'From' => 'whatsapp:' . $from,
                'To' => 'whatsapp:' . $to,
                'Body' => $alertBody,
            ];
        }

        $payload = http_build_query($params);

        try {
            $result = $this->http->request('POST', $url, [
                'Authorization' => 'Basic ' . base64_encode($sid . ':' . $token),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ], $payload);
        } catch (Throwable $e) {
            $this->lastError = 'Connection failed: ' . mb_substr($e->getMessage(), 0, 200);

            return false;
        }

        $status = (int) ($result['status'] ?? 0);

        if ($status >= 200 && $status < 300) {
            return true;
        }

        // Twilio explains rejections in a JSON body: {"code": 21211, "message": …}
        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $twilioMessage = is_array($decoded) ? (string) ($decoded['message'] ?? '') : '';
        $twilioCode = is_array($decoded) ? (string) ($decoded['code'] ?? '') : '';

        $this->lastError = 'Twilio error' . ($twilioCode !== '' ? ' ' . $twilioCode : '') . ' (HTTP ' . $status . ')'
            . ($twilioMessage !== '' ? ': ' . $twilioMessage : ': the response body did not explain the failure');

        // Meta's 24-hour rule, enforced server-side by Twilio since April
        // 2025 (21654 "ContentSid Required" / 63016 "outside messaging
        // window"): a business-initiated free-form message is only allowed
        // within 24 hours of the recipient's last inbound message. Saying
        // just that leaves the admin stuck — say exactly how out of it.
        if ($twilioCode === '21654' || $twilioCode === '63016'
            || str_contains(strtolower($twilioMessage), 'contentsid')
            || str_contains(strtolower($twilioMessage), 'messaging window')) {
            $this->lastError .= ' — WHY: WhatsApp only allows a business-initiated free-form message within 24 hours of the phone\'s last message to you. QUICK FIX: send any WhatsApp message from the recipient phone to ' . $from . ' (this opens a 24-hour window), then press Send test again. PERMANENT FIX: create ONE generic template in Twilio Console → Messaging → Content Template Builder (category Utility, body like: "Hello! Update regarding your account: {{1}} — reply to this message to continue."), submit it for WhatsApp approval (most are approved within minutes), copy its Content SID (HX…) into the "WhatsApp template Content SID" field on this page and Save — WHMP will then send every alert through the template, deliverable at any time.';
        }

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
