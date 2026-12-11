<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Meta's WhatsApp Cloud API — the OFFICIAL, first-party transport. Pay
 * per conversation directly with Meta (no middleman), and setup needs
 * exactly two values copied from the Meta developer dashboard:
 *
 *   - a permanent System User access token with whatsapp_business_messaging
 *     (Business Settings → System Users → generate token), and
 *   - the WhatsApp Business phone number's ID (WhatsApp → API Setup).
 *
 *   POST https://graph.facebook.com/v21.0/{phone_number_id}/messages
 *   Authorization: Bearer {token}
 *   {"messaging_product":"whatsapp","to":"2348012345678","type":"text",
 *    "text":{"preview_url":false,"body":"..."}}
 *
 * 200 with a wamid = accepted; anything else carries Meta's own error
 * message, which is surfaced verbatim in lastError().
 */
final class MetaCloudWhatsAppSender implements WhatsAppTransport
{
    /** Pin the Graph API version the request shape was built against. */
    public const GRAPH_VERSION = 'v21.0';

    private ?string $lastError = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly TwilioWhatsAppSettings $settings
    ) {
    }

    public function send(string $to, string $body): bool
    {
        $this->lastError = null;

        $token = $this->settings->metaAccessToken();
        $phoneId = $this->settings->metaPhoneNumberId();

        if ($token === '' || $phoneId === '') {
            $this->lastError = 'Meta WhatsApp Cloud API is not configured — an access token and a WhatsApp phone number ID are both required.';

            return false;
        }

        $url = 'https://graph.facebook.com/' . self::GRAPH_VERSION . '/' . rawurlencode($phoneId) . '/messages';
        $payload = json_encode([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            // Cloud API accepts the E.164 number with or without the "+";
            // digits-only is what Meta's own examples use.
            'to' => ltrim($to, '+'),
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => mb_substr($body, 0, 1000)],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->http->request('POST', $url, [
                'Authorization' => 'Bearer ' . $token,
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

        // Meta errors look like: {"error":{"message":"…","type":"OAuthException","code":190}}
        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $metaMessage = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? (string) ($decoded['error']['message'] ?? '')
            : '';
        $metaCode = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? (string) ($decoded['error']['code'] ?? '')
            : '';

        $this->lastError = 'Meta Cloud API error' . ($metaCode !== '' ? ' ' . $metaCode : '') . ' (HTTP ' . $status . ')'
            . ($metaMessage !== '' ? ': ' . $metaMessage : ': the response body did not explain the failure');

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
