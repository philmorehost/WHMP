<?php

declare(strict_types=1);

namespace CodeVault\Tests\Unit;

use CodeVault\Domains\RegistrarSlugResolver;
use CodeVault\Import\WhmcsImportService;
use PHPUnit\Framework\TestCase;

/**
 * WHMCS-imported domains store the SOURCE system's registrar module name in
 * tbldomains.registrar — and in the Domains-Reseller addon ecosystem that
 * name is provider-branded, so the stored value frequently names no module
 * this app ships. Resolver coverage here is the regression net for the
 * "can't sync registrar / can't renew domain" report: every action on such
 * a row failed with "Unknown registrar module …" before the family mapping.
 */
final class RegistrarSlugResolverTest extends TestCase
{
    public function test_resolves_the_domains_reseller_addon_family_to_the_upperlink_module(): void
    {
        $this->assertSame('upperlink', RegistrarSlugResolver::resolve('DomainsReseller'));
        $this->assertSame('upperlink', RegistrarSlugResolver::resolve('domains-reseller'));
        $this->assertSame('upperlink', RegistrarSlugResolver::resolve('Domains_Reseller'));
        $this->assertSame('upperlink', RegistrarSlugResolver::resolve('Upperlink'));
        $this->assertSame('upperlink', RegistrarSlugResolver::resolve('GO54'));
    }

    public function test_resolves_the_whmcs_resellerclub_module_family(): void
    {
        $this->assertSame('resellerclub', RegistrarSlugResolver::resolve('resellerclub'));
        $this->assertSame('resellerclub', RegistrarSlugResolver::resolve('ResellerClub'));
        // WHMCS's built-in Stargate and ResellerID modules speak the same API.
        $this->assertSame('resellerclub', RegistrarSlugResolver::resolve('Stargate'));
        $this->assertSame('resellerclub', RegistrarSlugResolver::resolve('ResellerID'));
    }

    public function test_resolves_the_other_shipped_families(): void
    {
        $this->assertSame('connectreseller', RegistrarSlugResolver::resolve('ConnectReseller'));
        $this->assertSame('connectreseller', RegistrarSlugResolver::resolve('connect-reseller'));
        $this->assertSame('namecheap', RegistrarSlugResolver::resolve('Namecheap'));
        $this->assertSame('local', RegistrarSlugResolver::resolve('local'));
    }

    public function test_an_unrecognised_registrar_name_resolves_to_nothing(): void
    {
        // Never guess: a brand this app doesn't ship must NOT be silently
        // mapped onto another provider's credentials.
        $this->assertSame('', RegistrarSlugResolver::resolve('SuperhostDomains'));
        $this->assertSame('', RegistrarSlugResolver::resolve('DomainRegister'));
        $this->assertSame('', RegistrarSlugResolver::resolve(''));
    }

    public function test_patterns_cover_the_requested_family_only(): void
    {
        $patterns = RegistrarSlugResolver::patterns('upperlink');
        $this->assertContains('upperlink', $patterns);
        $this->assertContains('domainsreseller', $patterns);
        $this->assertContains('go54', $patterns);
        $this->assertNotContains('namecheap', $patterns);

        $this->assertSame(['unknownbrand'], RegistrarSlugResolver::patterns('unknownbrand'));
    }

    public function test_the_sql_normalisation_expression_folds_separators_to_spaces(): void
    {
        $expr = RegistrarSlugResolver::sqlNormalizeExpression('d.registrar_slug');
        $this->assertStringContainsString("REPLACE(REPLACE(REPLACE(d.registrar_slug, '-', ' '), '_', ' '), '.', ' ')", $expr);
        $this->assertStringContainsString('LOWER(', $expr);
    }

    public function test_whmcs_domain_statuses_map_onto_the_local_enum(): void
    {
        $this->assertSame('active', WhmcsImportService::mapWhmcsDomainStatus('Active'));
        $this->assertSame('pending', WhmcsImportService::mapWhmcsDomainStatus('Pending'));
        $this->assertSame('pending', WhmcsImportService::mapWhmcsDomainStatus('Pending Transfer'));
        $this->assertSame('expired', WhmcsImportService::mapWhmcsDomainStatus('Expired'));
        $this->assertSame('cancelled', WhmcsImportService::mapWhmcsDomainStatus('Cancelled'));
        $this->assertSame('grace', WhmcsImportService::mapWhmcsDomainStatus('Grace'));
        $this->assertSame('redemption', WhmcsImportService::mapWhmcsDomainStatus('Redemption'));
        $this->assertSame('transferred_away', WhmcsImportService::mapWhmcsDomainStatus('Transferred Away'));
        $this->assertSame('pending', WhmcsImportService::mapWhmcsDomainStatus('something-new'));
        $this->assertSame('pending', WhmcsImportService::mapWhmcsDomainStatus(''));
    }

    public function test_whmcs_registrar_module_names_resolve_at_import_time(): void
    {
        $this->assertSame('upperlink', WhmcsImportService::mapWhmcsRegistrarSlug('DomainsReseller'));
        $this->assertSame('resellerclub', WhmcsImportService::mapWhmcsRegistrarSlug('ResellerClub'));
        $this->assertSame('local', WhmcsImportService::mapWhmcsRegistrarSlug(''));
        // Unrecognised names stay visible as-is: the admin re-points them
        // deliberately rather than the import guessing a provider.
        $this->assertSame('BrandXRegistrar', WhmcsImportService::mapWhmcsRegistrarSlug('BrandXRegistrar'));
    }
}
