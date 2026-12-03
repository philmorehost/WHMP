<?php

declare(strict_types=1);

namespace CodeVault\Provisioning;

/**
 * Upstream provider names never reach a client. Reseller stores are
 * white-labelled: module/API messages routinely interpolate provider brands —
 * "Nocix API error (HTTP 500)", "Could not reach the ResellerClub API",
 * "Could not extract EPP code from Upperlink response" — and every string
 * that is about to land in a client-visible surface (support ticket body,
 * client-area toast, client domain flash, client JSON, client email) goes
 * through WhiteLabel::text() first. This covers BOTH upstream families:
 * server providers (Nocix, InterServer, WholesaleInternet) and registrar
 * API providers (Upperlink/GO54, ConnectReseller, ResellerClub, Namecheap —
 * the companies whose APIs this platform resells through; to a client, WE
 * are the registrar). Admin surfaces (activity log, admin domain/service
 * pages, admin emails) deliberately keep the real names: staff need them
 * to operate.
 */
final class WhiteLabel
{
    /**
     * Longest/most specific first so "my.nocix.net" is consumed before the
     * bare brand would be, and "client.upperlink.ng" before "upperlink" —
     * order is load-bearing.
     *
     * @var array<string, string>
     */
    private const NAMES = [
        'my.nocix.net' => 'the provider portal',
        'manage.nocix.net' => 'the provider portal',
        'nocix.net' => 'the provider',
        'my.wholesaleinternet.net' => 'the provider portal',
        'wholesaleinternet.net' => 'the provider',
        'wholesale internet' => 'the provider',
        'nocix' => 'the server provider',
        'my.interserver.net' => 'the provider portal',
        'interserver.net' => 'the provider',
        'interserver' => 'the server provider',
        'client.upperlink.ng' => 'the registrar portal',
        'upperlink.ng' => 'the registrar',
        'upperlink' => 'the registrar',
        'connectreseller' => 'the registrar',
        'resellerclub' => 'the registrar',
        'namecheap' => 'the registrar',
        'go54' => 'the registrar',
        'domainsreseller' => 'the registrar',
        'stargate' => 'the registrar',
        'whmcs' => 'your previous billing system',
    ];

    public static function text(string $text): string
    {
        foreach (self::NAMES as $name => $replacement) {
            $quoted = preg_quote($name, '/');
            $text = (string) preg_replace_callback(
                // Consume an optional preceding "the" so "the Nocix API"
                // becomes "the server provider API" rather than the
                // ungrammatical "the the server provider API", and an
                // optional trailing "portal" so "the my.nocix.net portal"
                // does not end up saying "portal portal".
                '/\b(the\s+)?' . $quoted . '(\s+portal)?\b/i',
                static function (array $match) use ($replacement): string {
                    $hadPortal = ($match[2] ?? '') !== '';
                    $endsInPortal = str_ends_with(strtolower($replacement), 'portal');

                    return $replacement . ($hadPortal && !$endsInPortal ? ' portal' : '');
                },
                $text
            );
        }

        return $text;
    }
}
