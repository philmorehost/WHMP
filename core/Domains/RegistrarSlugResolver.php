<?php

declare(strict_types=1);

namespace CodeVault\Domains;

/**
 * Maps a domain's stored registrar slug onto the registrar module this app
 * actually ships — the piece that made WHMCS-imported domains unmanageable.
 *
 * The WHMCS importer copies tbldomains.registrar verbatim, and that column
 * holds the WHMCS registrar MODULE's folder name. For domains that came in
 * through the WHMCS "Domains Reseller" addon ecosystem that name is the
 * provider's own branding ("the folder and module name … is customized by
 * the provider", per the addon's documentation) — so imported rows store
 * things like "DomainsReseller" or the provider's name, none of which
 * matched a module slug here. Every action on such a domain failed with
 * "Unknown registrar module …", and registrar-scoped bulk sync never even
 * selected the rows.
 *
 * Matching is by FAMILY, not exact string: a WHMCS module wrapping the
 * Domains-Reseller addon API is served by our upperlink module (same API,
 * the admin's own reseller credentials); WHMCS's built-in Stargate /
 * ResellerID modules speak the same HTTPDI API as ResellerClub. An
 * unrecognised name resolves to '' — callers fail with an actionable
 * message and the admin re-points the domain at the real registrar; nothing
 * is ever silently guessed onto the wrong provider's credentials.
 */
final class RegistrarSlugResolver
{
    /**
     * Family => the lowercase substrings that identify it. Needle matching
     * runs against a normalised form of the stored slug (lowercased,
     * [-_.] collapsed to spaces), so spell both the concatenated and the
     * separated form of every multi-word name.
     */
    private const FAMILIES = [
        'upperlink' => ['upperlink', 'domainsreseller', 'domains reseller', 'go54'],
        'connectreseller' => ['connectreseller', 'connect reseller'],
        'resellerclub' => ['resellerclub', 'stargate', 'resellerid', 'reseller id', 'httpdi'],
        'namecheap' => ['namecheap'],
        'local' => ['local'],
    ];

    /** The canonical module slug for $raw, or '' when nothing matches. */
    public static function resolve(string $raw): string
    {
        $needle = self::normalize($raw);

        if ($needle === '') {
            return '';
        }

        foreach (self::FAMILIES as $canonical => $needles) {
            foreach ($needles as $candidate) {
                if (str_contains($needle, $candidate)) {
                    return $canonical;
                }
            }
        }

        return '';
    }

    /**
     * Lowercase SQL LIKE needles (no % wildcards) that match every stored
     * slug spelling belonging to $canonical's family. Used by
     * DomainRepository::allForRegistrar() so "Bulk Sync — Upperlink" also
     * sweeps the rows a WHMCS import filed under a branded addon name.
     *
     * @return array<int, string>
     */
    public static function patterns(string $canonical): array
    {
        $key = strtolower(trim($canonical));

        return self::FAMILIES[$key] ?? [$key];
    }

    /**
     * The SQL-side counterpart of normalize(): a REPLACE chain turning
     * every separator into a space so a LIKE needle can be compared against
     * stored spellings like "Domains_Reseller" or "GO-54".
     */
    public static function sqlNormalizeExpression(string $column): string
    {
        return "LOWER(REPLACE(REPLACE(REPLACE({$column}, '-', ' '), '_', ' '), '.', ' '))";
    }

    private static function normalize(string $raw): string
    {
        $needle = strtolower(str_replace(['-', '_', '.'], ' ', trim($raw)));

        return trim((string) preg_replace('/\s+/', ' ', $needle));
    }
}
