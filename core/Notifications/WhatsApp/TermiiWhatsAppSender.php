<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;
use Throwable;

/**
 * Termii (termii.com) — the pay-as-you-go African messaging provider.
 * Wallet-funded in Naira, setup is literally "copy your API key from the
 * Termii dashboard and paste it here" (plus the WhatsApp sender/device
 * name shown on the same dashboard), which makes it the lowest-friction
 * option for Nigerian deployments:
 *
 *   POST https://api.ng.termii.com/api/sms/send
 *   {"api_key":"…","to":["2348012345678"],"from":"{device/sender}",
 *    "sms":"message text","type":"plain","channel":"whatsapp"}
 *
 * The api_key rides in the JSON body (Termii's auth model — no header).
 * 200 with {"message":"Successfully Sent"} = accepted.
 */
final class TermiiWhatsAppSender implements WhatsAppTransport
{
    public const BASE_URL = 'https://api.ng.termii.com/api';

    private ?string $lastError = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly TwilioWhatsAppSettings $settings
    ) {
    }

    public function send(string $to, string $body): bool
    {
        $this->lastError = null;

        $apiKey = $this->settings->termiiApiKey();
        $sender = $this->settings->fromNumber();

        if ($apiKey === '' || $sender === '') {
            $this->lastError = 'Termii is not configured — an API key and the WhatsApp sender/device name are both required.';

            return false;
        }

        $payload = json_encode([
            'api_key' => $apiKey,
            // Termii wants international format WITHOUT the leading "+".
            'to' => [ltrim($to, '+')],
            'from' => $sender,
            'sms' => mb_substr($body, 0, 1000),
            'type' => 'plain',
            'channel' => 'whatsapp',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->http->request('POST', self::BASE_URL . '/sms/send', [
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

        // Termii rejections: {"error":"…","code":"…" } or {"message":"…"} —
        // surface whatever words they sent.
        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $termiiWords = '';
        $termiiCode = '';

        if (is_array($decoded)) {
            foreach (['error', 'message'] as $key) {
                $value = $decoded[$key] ?? null;

                if (is_string($value) && $value !== '' && $value !== 'null') {
                    $termiiWords = $value;
                    break;
                }
            }

            $code = $decoded['code'] ?? null;

            if (is_string($code) || is_int($code)) {
                $termiiCode = (string) $code;
            }
        }

        $this->lastError = 'Termii error' . ($termiiCode !== '' ? ' ' . $termiiCode : '') . ' (HTTP ' . $status . ')'
            . ($termiiWords !== '' ? ': ' . $termiiWords : ': the response body did not explain the failure');

        return false;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
