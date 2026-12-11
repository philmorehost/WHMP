<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

/**
 * One seam between WhatsAppNotifier and whichever WhatsApp provider is
 * configured — Twilio, Meta's WhatsApp Cloud API, or Termii. A send is
 * fire-and-report: true = accepted (queued) by the provider, false =
 * rejected or unreachable, with a human-readable reason in lastError()
 * for the log and the admin test button.
 */
interface WhatsAppTransport
{
    /** $to is already normalised E.164 ("+2348012345678"). */
    public function send(string $to, string $body): bool;

    public function lastError(): ?string;
}
