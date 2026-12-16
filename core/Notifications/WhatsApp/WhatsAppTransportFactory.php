<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Provisioning\HttpClient;

/**
 * Builds the transport for the configured provider. One place to add a
 * provider: the settings' driver() list, this switch, and the admin
 * form's provider dropdown.
 */
final class WhatsAppTransportFactory
{
    public function __construct(
        private readonly HttpClient $http
    ) {
    }

    public function make(TwilioWhatsAppSettings $settings): WhatsAppTransport
    {
        return match ($settings->driver()) {
            'meta_cloud' => new MetaCloudWhatsAppSender($this->http, $settings),
            'telnyx' => new TelnyxWhatsAppSender($this->http, $settings),
            'vonage' => new VonageWhatsAppSender($this->http, $settings),
            'infobip' => new InfobipWhatsAppSender($this->http, $settings),
            // 'twilio' and anything unknown — the default integration.
            default => new TwilioWhatsAppSender($this->http, $settings),
        };
    }
}
