<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Cron\CronJob;
use Throwable;

/**
 * Keeps a connected Meta Cloud API install connected: Meta's long-lived
 * user tokens still expire (~60 days), so once a day the cron quietly
 * exchanges the stored token for a fresh long-lived one while the old
 * one is still valid (within 7 days of its expiry). The admin never
 * sees it happen — the connect card's "valid until" date simply keeps
 * moving forward.
 *
 * Requires the app secret to be available server-side (the .env preset
 * or a saved Meta app) — that is exactly the fully-automated setup this
 * job exists for. Tokens pasted manually with no known expiry are left
 * alone (they may be never-expiring System User tokens; exchanging one
 * would only produce noise).
 */
final class WhatsAppMetaTokenRefreshJob implements CronJob
{
    /** Refresh this many days before the stored token expires. */
    public const REFRESH_WINDOW_DAYS = 7;

    private const LOG_FILE = '/../../../storage/logs/whatsapp.log';

    public function __construct(
        private readonly TwilioWhatsAppSettings $settings,
        private readonly WhatsAppMetaConnect $metaConnect
    ) {
    }

    public function name(): string
    {
        return 'whatsapp-meta-token-refresh';
    }

    public function frequencyMinutes(): int
    {
        return 1440;
    }

    public function handle(): void
    {
        if (!$this->settings->enabled() || $this->settings->driver() !== 'meta_cloud') {
            return;
        }

        if (!$this->settings->metaConnectReady() || $this->settings->metaAppSecret() === '') {
            return;
        }

        $expiresAt = $this->settings->metaTokenExpiresAt();
        $token = $this->settings->metaAccessToken();

        if ($token === '' || $expiresAt === 0 || $expiresAt > time() + self::REFRESH_WINDOW_DAYS * 86400) {
            return;
        }

        $result = $this->metaConnect->refreshToken();
        $this->log('token refresh: ' . $result['status'] . ' — ' . $result['message']);
    }

    /**
     * Same log file and 512 KB tail-guard policy as WhatsAppNotifier —
     * one place to look for anything WhatsApp-related.
     */
    private function log(string $line): void
    {
        $path = __DIR__ . self::LOG_FILE;

        try {
            $dir = dirname($path);

            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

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
