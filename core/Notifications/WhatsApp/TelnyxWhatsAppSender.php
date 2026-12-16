<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Telnyx WhatsApp transport — the dedicated WhatsApp messaging endpoint:
 *
 *   POST https://api.telnyx.com/v2/messages/whatsapp
 *   Authorization: Bearer {Telnyx API key}
 *   {"from":"+15551234567","to":"+2348012345678",
 *    "whatsapp_message":{"type":"text","text":"…"}}
 *
 * Both numbers are E.164 WITH the leading "+" (Telnyx requires it — the
 * messaging profile is resolved from the from number). 2xx = accepted;
 * Telnyx explains failures as {"errors":[{code,title,detail}]}, surfaced
 * verbatim in lastError(). Pay-as-you-go, no monthly platform fee; the
 * same Meta 24-hour rule applies (text needs an open window, an approved
 * template starts conversations).
 */
final class TelnyxWhatsAppSender implements WhatsAppTransport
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

        $apiKey = $this->settings->telnyxApiKey();
        $from = $this->settings->fromNumber();

        if ($apiKey === '' || $from === '') {
            $this->lastError = 'Telnyx WhatsApp is not configured — an API key and your WhatsApp sender number are both required.';

            return false;
        }

        $url = 'https://api.telnyx.com/v2/messages/whatsapp';
        $payload = json_encode([
            'from' => $from,
            'to' => $to,
            'whatsapp_message' => [
                'type' => 'text',
                // WhatsApp text bodies cap around 4096 bytes; stay well inside.
                'text' => mb_substr($body, 0, 1000),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->http->request('POST', $url, [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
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
        $this->lastError = 'Telnyx error (HTTP ' . $status . ')' . $this->errorText($decoded);

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Telnyx failure bodies look like
     * {"errors":[{"code":"10004","title":"Bad Request","detail":"Invalid source number"}]}.
     */
    private function errorText(?array $decoded): string
    {
        if (is_array($decoded) && is_array($decoded['errors'] ?? null) && $decoded['errors'] !== []) {
            $first = is_array($decoded['errors'][0] ?? null) ? $decoded['errors'][0] : [];
            $code = trim((string) ($first['code'] ?? ''));
            $detail = trim((string) ($first['detail'] ?? $first['title'] ?? ''));

            if ($detail !== '') {
                return ($code !== '' ? ' ' . $code : '') . ': ' . $detail;
            }
        }

        return ': the response body did not explain the failure';
    }
}
