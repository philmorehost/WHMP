<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Infobip WhatsApp transport — the free-form text endpoint:
 *
 *   POST https://{account}.api.infobip.com/whatsapp/1/message/text
 *   Authorization: App {Infobip API key}
 *   {"from":"447860099299","to":"2348012345678",
 *    "content":{"text":"…"}}
 *
 * The base domain is ACCOUNT-SPECIFIC (shown beside the API key in the
 * portal) — saved bare in the settings, rebuilt into an https URL here.
 * Numbers are dialled as bare digits. 2xx = accepted
 * ({"messages":[{status:{groupName:"PENDING",…}}]}); failures come in
 * either the {requestError:{serviceException:{…}}} shape or the
 * {errorCode,description,action} shape — both surfaced verbatim.
 * Pay-as-you-go, no monthly platform fee; the same Meta 24-hour rule
 * applies (text needs an open window, an approved template starts
 * conversations).
 */
final class InfobipWhatsAppSender implements WhatsAppTransport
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

        $apiKey = $this->settings->infobipApiKey();
        $baseUrl = $this->settings->infobipBaseUrl();
        $from = $this->settings->fromNumber();

        if ($apiKey === '' || $baseUrl === '' || $from === '') {
            $this->lastError = 'Infobip WhatsApp is not configured — an API key, your account base URL (e.g. abc123.api.infobip.com) and your WhatsApp sender number are all required.';

            return false;
        }

        // The saved base may arrive with or without a scheme — always
        // build a clean https URL for the account-specific endpoint.
        $host = preg_replace('~^https?://~i', '', trim($baseUrl));
        $host = rtrim((string) $host, '/');

        if ($host === '' || !str_contains($host, '.')) {
            $this->lastError = 'The Infobip base URL does not look like a domain — copy the value shown in the Infobip portal beside your API key (e.g. abc123.api.infobip.com).';

            return false;
        }

        $url = 'https://' . $host . '/whatsapp/1/message/text';
        $payload = json_encode([
            // Infobip takes bare digits (no "+").
            'from' => ltrim($from, '+'),
            'to' => ltrim($to, '+'),
            'content' => [
                // WhatsApp text bodies cap around 4096 chars; stay well inside.
                'text' => mb_substr($body, 0, 1000),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->http->request('POST', $url, [
                'Authorization' => 'App ' . $apiKey,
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
        $this->lastError = 'Infobip error (HTTP ' . $status . ')' . $this->errorText($decoded);

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Infobip explains failures in two shapes:
     *   {requestError:{serviceException:{messageId,text}}}  (400-class)
     *   {errorCode,description,action,violations}           (401/403 observed)
     */
    private function errorText(?array $decoded): string
    {
        if (!is_array($decoded)) {
            return ': the response body did not explain the failure';
        }

        $service = is_array($decoded['requestError'] ?? null) ? $decoded['requestError'] : [];
        $service = is_array($service['serviceException'] ?? null) ? $service['serviceException'] : [];

        $messageId = trim((string) ($service['messageId'] ?? ''));
        $text = trim((string) ($service['text'] ?? ''));

        if ($text !== '') {
            return ($messageId !== '' ? ' ' . $messageId : '') . ': ' . $text;
        }

        $errorCode = trim((string) ($decoded['errorCode'] ?? ''));
        $description = trim((string) ($decoded['description'] ?? ''));

        if ($description !== '') {
            return ($errorCode !== '' ? ' ' . $errorCode : '') . ': ' . $description;
        }

        return ': the response body did not explain the failure';
    }
}
