<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Vonage (Nexmo) WhatsApp transport — the Messages API v1:
 *
 *   POST https://api.nexmo.com/v1/messages
 *   Authorization: Basic {api_key}:{api_secret}
 *   {"from":"15551234567","to":"2348012345678",
 *    "channel":"whatsapp","message_type":"text","text":"…"}
 *
 * Vonage wants numbers WITHOUT the leading "+" (bare country-code digits),
 * Basic auth is officially supported (JWT is the alternative), and 2xx
 * answers {"message_uuid":"…"}. Failures come back in either the current
 * {"type","title","detail"} shape or the legacy
 * {"error-code","error-code-label"} shape — both are surfaced verbatim.
 * Pay-as-you-go credit, no monthly platform fee; the same Meta 24-hour
 * rule applies (text needs an open window, an approved template starts
 * conversations).
 */
final class VonageWhatsAppSender implements WhatsAppTransport
{
    private ?string $lastError = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly TwilioWhatsAppSettings $settings
    ) {
    }

    public function send(string $to, string $body): bool
    {
        $this->lastError = null;

        $apiKey = $this->settings->vonageApiKey();
        $apiSecret = $this->settings->vonageApiSecret();
        $from = $this->settings->fromNumber();

        if ($apiKey === '' || $apiSecret === '' || $from === '') {
            $this->lastError = 'Vonage WhatsApp is not configured — an API key, an API secret and your WhatsApp sender number are all required.';

            return false;
        }

        $url = 'https://api.nexmo.com/v1/messages';
        $payload = json_encode([
            // Vonage takes E.164 digits WITHOUT the leading "+".
            'from' => ltrim($from, '+'),
            'to' => ltrim($to, '+'),
            'channel' => 'whatsapp',
            'message_type' => 'text',
            // WhatsApp text bodies cap around 4096 chars; stay well inside.
            'text' => mb_substr($body, 0, 1000),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->http->request('POST', $url, [
                'Authorization' => 'Basic ' . base64_encode($apiKey . ':' . $apiSecret),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ], (string) $payload);
        } catch (Throwable $e) {
            $this->lastError = 'Connection failed: ' . mb_substr($e->getMessage(), 0, 200);

            return false;
        }

        $status = (int) ($result['status'] ?? 0);

        if ($status >= 200 && $status < 300) {
            return true;
        }

        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $this->lastError = 'Vonage error (HTTP ' . $status . ')' . $this->errorText($decoded);

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Current shape: {"type":"…","title":"…","detail":"…"} —
     * legacy shape: {"error-code":"…","error-code-label":"…"}.
     */
    private function errorText(?array $decoded): string
    {
        if (!is_array($decoded)) {
            return ': the response body did not explain the failure';
        }

        $title = trim((string) ($decoded['title'] ?? ''));
        $detail = trim((string) ($decoded['detail'] ?? ''));
        $type = trim((string) ($decoded['type'] ?? ''));

        if ($title !== '' || $detail !== '') {
            return ($type !== '' ? ' [' . $type . ']' : '')
                . ($title !== '' ? ' ' . $title : '')
                . ($detail !== '' ? ': ' . $detail : '');
        }

        $legacyCode = trim((string) ($decoded['error-code'] ?? ''));
        $legacyLabel = trim((string) ($decoded['error-code-label'] ?? ''));

        if ($legacyLabel !== '') {
            return ($legacyCode !== '' ? ' ' . $legacyCode : '') . ': ' . $legacyLabel;
        }

        return ': the response body did not explain the failure';
    }
}
