<?php

declare(strict_types=1);

namespace CodeVault;

use CodeVault\Activity\ActivityLogger;
use CodeVault\Api\ApiAuthenticator;
use CodeVault\Api\ApiCredentialRepository;
use CodeVault\Api\DatabaseApiCredentialRepository;
use CodeVault\Auth\AdminRepository;
use CodeVault\Auth\AuthGuard;
use CodeVault\Auth\AuthManager;
use CodeVault\Billing\ClientCreditRepository;
use CodeVault\Billing\CreditService;
use CodeVault\Billing\InvoiceRepository;
use CodeVault\Billing\ServiceRenewalService;
use CodeVault\Billing\CancellationRequestRepository;
use CodeVault\Billing\CancellationRequestService;
use CodeVault\Billing\CancellationCronJob;
use CodeVault\Billing\OrderCancellationService;
use CodeVault\Billing\InvoiceCancellationService;
use CodeVault\Billing\FlutterwaveGateway;
use CodeVault\Billing\CryptoManualGateway;
use CodeVault\Billing\ManualGateway;
use CodeVault\Billing\ManualCryptoAutoClose;
use CodeVault\Billing\PaystackGateway;
use CodeVault\Billing\PayhubGateway;
use CodeVault\Billing\PaypalGateway;
use CodeVault\Billing\BlockPayneGateway;
use CodeVault\Billing\OrderRepository;
use CodeVault\Billing\PaymentGatewayRepository;
use CodeVault\Billing\PaymentService;
use CodeVault\Billing\DunningJob;
use CodeVault\Billing\ServiceLifecycleSettings;
use CodeVault\Billing\CurrencySelection;
use CodeVault\Localization\LanguageRepository;
use CodeVault\Notifications\DiscordNotificationModule;
use CodeVault\Notifications\NotificationDispatcher;
use CodeVault\Notifications\WhatsApp\TwilioWhatsAppSettings;
use CodeVault\Notifications\WhatsApp\WhatsAppNotifier;
use CodeVault\Notifications\WhatsApp\WhatsAppTransport;
use CodeVault\Notifications\WhatsApp\WhatsAppTransportFactory;
use CodeVault\Localization\LocalizationService;
use CodeVault\Localization\TranslationOverrideRepository;
use CodeVault\Billing\CurrencyService;
use CodeVault\Billing\PromotionRepository;
use CodeVault\Billing\PromotionService;
use CodeVault\Billing\ProrationService;
use CodeVault\Billing\RecurringBillingService;
use CodeVault\Billing\ServiceRepository;
use CodeVault\Billing\TaxCalculator;
use CodeVault\Billing\TaxRuleRepository;
use CodeVault\Billing\TaxSettings;
use CodeVault\Billing\VatLookupService;
use CodeVault\Billing\VatNumberValidator;
use CodeVault\Billing\ViesVatLookupService;
use CodeVault\Billing\TransactionRepository;
use CodeVault\Catalog\ConfigurableOptionGroupRepository;
use CodeVault\Catalog\ConfigurableOptionPricingRepository;
use CodeVault\Catalog\ConfigurableOptionRepository;
use CodeVault\Catalog\ProductGroupRepository;
use CodeVault\Catalog\ProductPricingRepository;
use CodeVault\Catalog\ProductRepository;
use CodeVault\Cart\Cart;
use CodeVault\Cart\CartService;
use CodeVault\Cart\CheckoutService;
use CodeVault\Clients\ClientAuthGuard;
use CodeVault\Clients\ClientAuthManager;
use CodeVault\Clients\ClientContactRepository;
use CodeVault\Clients\ClientGroupRepository;
use CodeVault\Clients\ClientRepository;
use CodeVault\Cron\CronScheduler;
use CodeVault\CustomFields\CustomFieldRepository;
use CodeVault\CustomFields\CustomFieldValueRepository;
use CodeVault\Database\Migrator;
use CodeVault\Hooks\HookDispatcher;
use CodeVault\Hooks\HookPoints;
use CodeVault\Integrity\CurlIntegrityHttpClient;
use CodeVault\Integrity\IntegrityHttpClient;
use CodeVault\Integrity\IntegrityManager;
use CodeVault\Integrity\IntegrityTokenCipher;
use CodeVault\Mail\EmailDispatcher;
use CodeVault\Mail\EmailLogRepository;
use CodeVault\Mail\EmailTemplateRepository;
use CodeVault\Mail\LogMailer;
use CodeVault\Mail\SmtpMailer;
use CodeVault\Mail\Mailer;
use CodeVault\Modules\AddonModule;
use CodeVault\Modules\AddonModuleRepository;
use CodeVault\Modules\AddonModuleService;
use CodeVault\Modules\Addons\DomainChangerAddon;
use CodeVault\Modules\Addons\SystemDiagnosticsAddon;
use CodeVault\Modules\Addons\TawkToAddon;
use CodeVault\Modules\GatewayModule;
use CodeVault\Modules\ModuleManager;
use CodeVault\Modules\ProvisioningModule;
use CodeVault\Modules\NotificationModule;
use CodeVault\Modules\WidgetModule;
use CodeVault\Modules\ReportModule;
use CodeVault\Modules\SecurityQuestionModule;
use CodeVault\Provisioning\CpanelProvisioningModule;
use CodeVault\Provisioning\CurlHttpClient;
use CodeVault\Provisioning\CyberPanelProvisioningModule;
use CodeVault\Provisioning\HttpClient;
use CodeVault\Provisioning\InterServerVpsProvisioningModule;
use CodeVault\Provisioning\InterServerDedicatedProvisioningModule;
use CodeVault\Provisioning\ResellerClubEmailProvisioningModule;
use CodeVault\Provisioning\NocixDedicatedServerModule;
use CodeVault\Provisioning\LocalProvisioningModule;
use CodeVault\Provisioning\ProvisioningService;
use CodeVault\Domains\ConnectResellerRegistrarModule;
use CodeVault\Domains\NamecheapRegistrarModule;
use CodeVault\Domains\ResellerClubRegistrarModule;
use CodeVault\Domains\DomainRenewalBillingJob;
use CodeVault\Domains\DomainRenewalBillingService;
use CodeVault\Domains\DomainRepository;
use CodeVault\Domains\DomainPricingRepository;
use CodeVault\Domains\DomainService;
use CodeVault\Domains\DomainSettings;
use CodeVault\Domains\DomainSyncJob;
use CodeVault\Domains\LocalRegistrarModule;
use CodeVault\Domains\RegistrarRepository;
use CodeVault\Domains\UpperlinkRegistrarModule;
use CodeVault\Import\WhmcsImportService;
use CodeVault\Modules\RegistrarModule;
use CodeVault\Provisioning\ServerGroupRepository;
use CodeVault\Provisioning\ServerRepository;
use CodeVault\Queue\QueueInterface;
use CodeVault\Queue\DatabaseQueue;
use CodeVault\Queue\RedisQueue;
use CodeVault\Queue\SyncQueue;
use CodeVault\Security\AccountLockRepository;
use CodeVault\Security\BruteGuard;
use CodeVault\Security\CountryRuleRepository;
use CodeVault\Api\ApiRateLimiter;
use CodeVault\Security\CsrfToken;
use CodeVault\Security\GeoIpResolver;
use CodeVault\Security\IpRuleRepository;
use CodeVault\Security\LoginAttemptRepository;
use CodeVault\Security\SecretBox;
use CodeVault\Security\NullGeoIpResolver;
use CodeVault\Security\PhpassHasher;
use CodeVault\Session\SessionManager;
use CodeVault\Staff\RoleRepository;
use CodeVault\Affiliates\AffiliateCommissionRepository;
use CodeVault\Affiliates\AffiliatePayoutRequestRepository;
use CodeVault\Affiliates\AffiliateReferralRepository;
use CodeVault\Affiliates\AffiliateRepository;
use CodeVault\Affiliates\AffiliateService;
use CodeVault\Ai\AiProvider;
use CodeVault\Ai\DeepSeekProvider;
use CodeVault\Billing\BillableItemInvoicingJob;
use CodeVault\Billing\BillableItemRepository;
use CodeVault\Downloads\DownloadCategoryController;
use CodeVault\Downloads\DownloadCategoryRepository;
use CodeVault\Downloads\DownloadController;
use CodeVault\Downloads\DownloadRepository;
use CodeVault\Downloads\PublicDownloadController;
use CodeVault\Fraud\DeepSeekFraudTriageModule;
use CodeVault\Fraud\FraudService;
use CodeVault\Fraud\RuleBasedFraudModule;
use CodeVault\Modules\FraudModule;
use CodeVault\Knowledgebase\KbArticleRepository;
use CodeVault\Reports\ReportRepository;
use CodeVault\Reports\ServiceChurnReport;
use CodeVault\Reports\AiInsightsWidget;
use CodeVault\Reports\TopClientsWidget;
use CodeVault\Security\MotherMaidenNameQuestion;
use CodeVault\Cache\ArrayCache;
use CodeVault\Cache\Cache;
use CodeVault\Cache\RedisCache;
use CodeVault\Media\ImageController;
use CodeVault\Media\WebpImageService;
use CodeVault\Seo\AiVisibilityScorer;
use CodeVault\Seo\InProcessPageFetcher;
use CodeVault\Seo\PageFetcher;
use CodeVault\Seo\SeoTags;
use CodeVault\Knowledgebase\KbCategoryRepository;
use CodeVault\Settings\SettingsRepository;
use CodeVault\Support\AnnouncementRepository;
use CodeVault\Support\BlockedEmailSenderRepository;
use CodeVault\Support\CannedReplyRepository;
use CodeVault\Support\DepartmentRepository;
use CodeVault\Support\ImapMailboxClient;
use CodeVault\Support\MailboxClient;
use CodeVault\Support\MailPipingJob;
use CodeVault\Support\NetworkIssueRepository;
use CodeVault\Support\TicketAttachmentRepository;
use CodeVault\Support\TicketAutoCloseJob;
use CodeVault\Support\TicketEscalationJob;
use CodeVault\Support\TicketReplyRepository;
use CodeVault\Support\TicketRepository;
use CodeVault\Backup\BackupRunRepository;
use CodeVault\Backup\BackupService;
use CodeVault\Security\SecurityHeaders;
use CodeVault\Reseller\CurrentReseller;
use CodeVault\Reseller\MailDomainAlignment;
use CodeVault\Reseller\ResellerMailIdentity;
use CodeVault\Reseller\ResellerRetailPricing;
use CodeVault\Reseller\ResellerStoreLocator;
use CodeVault\Reseller\ResellerStoreRepository;
use CodeVault\Theme\ThemeSettings;
use CodeVault\Support\TicketService;
use CodeVault\Update\BackupManager;
use CodeVault\Update\ChecksumVerifier;
use CodeVault\Update\CurlDownloader;
use CodeVault\Update\Downloader;
use CodeVault\Update\UpdateChecker;
use CodeVault\Update\UpdateInstaller;
use Throwable;

/**
 * Application bootstrap: wires the container, loads routes, and turns a
 * Request into a Response. This is the one class `public/index.php` (and
 * the cron/worker CLI entry points) talk to.
 */
class Kernel
{
    public readonly Container $container;

    public function __construct(
        private readonly string $basePath
    ) {
        $this->container = new Container();
        $this->registerCoreBindings();
        \CodeVault\Support\App::setContainer($this->container);
        $this->applyTimezone();
    }

    /**
     * Puts PHP — and the database session — on the admin's timezone.
     *
     * Nothing set this before, so PHP used its ini default (UTC on most
     * hosts) while the business runs on local time. Every generated date was
     * an hour out for a UTC+1 install: the automation screen reported the
     * wrong "server time", and a daily run time of 10:10 fired at 11:10
     * locally.
     *
     * The database session is aligned to the same offset because a handful of
     * queries use MySQL's own NOW() rather than a PHP timestamp — without
     * that, those few rows would be written an hour apart from every other
     * date in the system.
     */
    private function applyTimezone(): void
    {
        $timezone = 'UTC';

        try {
            $configured = trim((string) $this->container->make(Config::class)->env('APP_TIMEZONE', ''));

            if ($configured === '') {
                // Settings live in the database, which may not exist yet during
                // install — hence the try/catch around the whole lookup.
                $configured = trim((string) ($this->container
                    ->make(\CodeVault\Settings\SettingsRepository::class)
                    ->get('general.timezone', '') ?? ''));
            }

            if ($configured !== '' && in_array($configured, \DateTimeZone::listIdentifiers(), true)) {
                $timezone = $configured;
            }
        } catch (\Throwable) {
            // No config/database yet — UTC is the safe default.
        }

        date_default_timezone_set($timezone);

        try {
            // A named zone would need MySQL's tz tables loaded, which many
            // shared hosts skip; the numeric offset always works.
            $offset = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('P');
            $this->container->make(Database::class)->statement('SET time_zone = ?', [$offset]);
        } catch (\Throwable) {
            // Database unavailable, or the session variable is restricted —
            // PHP is still on the right zone, which covers almost every date.
        }
    }

    private function registerCoreBindings(): void
    {
        $basePath = $this->basePath;

        $this->container->instance(Kernel::class, $this);

        $this->container->singleton(Config::class, fn () => new Config($basePath));

        // The reseller storefront this request belongs to, set in handle() from
        // the Host header once it has matched a known store. A singleton so the
        // theme layer, the brand helper and the URL builders all read the same
        // answer; null on the platform's own host.
        $this->container->singleton(CurrentReseller::class, fn () => new CurrentReseller());

        // "Sign in with Google" for whichever site is being served: the platform's
        // own Google app on the main website, a reseller's own app on their store.
        // A short timeout — someone is waiting on the sign-in page.
        $this->container->bind(\CodeVault\Clients\GoogleSignIn::class, fn (Container $c) => new \CodeVault\Clients\GoogleSignIn(
            $c->make(SettingsRepository::class),
            $c->make(Config::class),
            $c->make(CurrentReseller::class),
            new \CodeVault\Security\SecretBox($c->make(Config::class)),
            new CurlHttpClient(timeoutSeconds: 20)
        ));

        // Cloudflare add-on: the token is SecretBox-encrypted, and API calls get a
        // short timeout — a client may be waiting on the page.
        $this->container->bind(\CodeVault\Cloudflare\CloudflareSettings::class, fn (Container $c) => new \CodeVault\Cloudflare\CloudflareSettings(
            $c->make(SettingsRepository::class),
            new \CodeVault\Security\SecretBox($c->make(Config::class)),
            new CurlHttpClient(timeoutSeconds: 20)
        ));

        $this->container->bind(\CodeVault\Cloudflare\NameserverGateway::class, fn (Container $c) => $c->make(\CodeVault\Cloudflare\DomainServiceNameservers::class));
        $this->container->bind(\CodeVault\Cloudflare\OriginCertificateInstaller::class, fn (Container $c) => $c->make(\CodeVault\Cloudflare\CpanelOriginInstaller::class));
        $this->container->bind(\CodeVault\Cloudflare\OriginCertificateKeyGenerator::class, fn (Container $c) => $c->make(\CodeVault\Cloudflare\OpenSslOriginCertificateKeyGenerator::class));

        // What a storefront sells, for its SERVICES menu, footer and home page.
        // A singleton so the header, the page and the footer of one request
        // share one set of catalogue queries.
        $this->container->singleton(\CodeVault\Reseller\StorefrontCatalogue::class, fn (Container $c) => new \CodeVault\Reseller\StorefrontCatalogue(
            $c->make(Database::class),
            $c->make(CurrentReseller::class),
            $c->make(ResellerRetailPricing::class)
        ));

        $this->container->singleton(Database::class, function (Container $c) {
            /** @var Config $config */
            $config = $c->make(Config::class);

            return new Database(
                (string) $config->env('DB_HOST', '127.0.0.1'),
                (string) $config->env('DB_PORT', '3306'),
                (string) $config->env('DB_DATABASE', 'codevault'),
                (string) $config->env('DB_USERNAME', 'root'),
                (string) $config->env('DB_PASSWORD', ''),
            );
        });

        $this->container->singleton(View::class, function (Container $c) use ($basePath) {
            return new View($basePath . '/resources/views', $c->make(ThemeSettings::class));
        });

        $this->container->singleton(Migrator::class, function (Container $c) use ($basePath) {
            return new Migrator($c->make(Database::class), $basePath . '/database/migrations');
        });

        // Adds whatever the live database is missing compared with database/schema.php
        // (generated from the migrations) — see SchemaReconciler for why the Migrator
        // alone cannot guarantee that.
        $this->container->singleton(\CodeVault\Database\Schema\SchemaReconciler::class, function (Container $c) use ($basePath) {
            return new \CodeVault\Database\Schema\SchemaReconciler($c->make(Database::class), $basePath . '/database/schema.php');
        });

        $this->container->singleton(LocalizationService::class, function (Container $c) use ($basePath) {
            return new LocalizationService(
                $c->make(LanguageRepository::class),
                $c->make(TranslationOverrideRepository::class),
                $basePath . '/resources/lang'
            );
        });

        $this->container->singleton(IntegrityHttpClient::class, fn () => new CurlIntegrityHttpClient());

        // External REST API: bind the ApiCredentialRepository interface to the
        // DB-backed implementation so ApiAuthenticator can resolve it (the
        // interface existed since R0 but had no implementation — /api/* could
        // never authenticate, which is why only /api/ping existed).
        $this->container->singleton(
            ApiCredentialRepository::class,
            fn (Container $c) => new DatabaseApiCredentialRepository($c->make(Database::class))
        );

        $this->container->singleton(IntegrityManager::class, function (Container $c) use ($basePath) {
            /** @var Config $config */
            $config = $c->make(Config::class);
            $domain = $_SERVER['HTTP_HOST'] ?? null;
            if ($domain === null) {
                $domain = (string) (parse_url((string) $config->env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost');
            }
            $domain = explode(':', $domain)[0];

            return new IntegrityManager(
                $c->make(Database::class),
                $c->make(IntegrityHttpClient::class),
                new IntegrityTokenCipher((string) $config->env('APP_KEY', 'insecure-default-change-me-please')),
                $domain,
                'https://manager.pmhserver.name.ng/api.php',
                $basePath . '/storage/system/activation.token',
                $basePath . '/storage/system/.integrity.lock',
            );
        });

        $this->container->singleton(Downloader::class, fn () => new CurlDownloader());

        $this->container->singleton(ChecksumVerifier::class, fn () => new ChecksumVerifier());

        $this->container->singleton(BackupManager::class, function (Container $c) {
            return new BackupManager($c->make(Database::class));
        });

        $this->container->singleton(BackupService::class, function (Container $c) use ($basePath) {
            return new BackupService(
                $c->make(BackupManager::class),
                $c->make(BackupRunRepository::class),
                $basePath,
                $basePath . '/storage/backups',
                $c->make(\CodeVault\Settings\SettingsRepository::class)
            );
        });

        $this->container->singleton(UpdateInstaller::class, function (Container $c) use ($basePath) {
            return new UpdateInstaller(
                $c->make(Database::class),
                $c->make(BackupManager::class),
                $c->make(ChecksumVerifier::class),
                $basePath,
                $basePath . '/storage/backups',
                $basePath . '/storage/cache/update-staging',
            );
        });

        $this->container->singleton(UpdateChecker::class, function (Container $c) {
            return new UpdateChecker($c->make(IntegrityHttpClient::class), 'https://manager.pmhserver.name.ng/update-check.php');
        });

        $this->container->singleton(SessionManager::class, function (Container $c) {
            return new SessionManager($c->make(Config::class));
        });

        $this->container->singleton(CsrfToken::class, function (Container $c) {
            return new CsrfToken($c->make(SessionManager::class));
        });

        $this->container->singleton(LoginAttemptRepository::class, function (Container $c) {
            return new LoginAttemptRepository($c->make(Database::class));
        });

        $this->container->singleton(IpRuleRepository::class, function (Container $c) {
            return new IpRuleRepository($c->make(Database::class));
        });

        $this->container->singleton(CountryRuleRepository::class, function (Container $c) {
            return new CountryRuleRepository($c->make(Database::class));
        });

        $this->container->singleton(AccountLockRepository::class, function (Container $c) {
            return new AccountLockRepository($c->make(Database::class));
        });

        // No MaxMind .mmdb file is available yet — country rules are wired
        // but inert until a real GeoIpResolver is bound in its place.
        $this->container->singleton(GeoIpResolver::class, fn () => new NullGeoIpResolver());

        $this->container->singleton(BruteGuard::class, function (Container $c) {
            return new BruteGuard(
                $c->make(LoginAttemptRepository::class),
                $c->make(IpRuleRepository::class),
                $c->make(CountryRuleRepository::class),
                $c->make(AccountLockRepository::class),
                $c->make(GeoIpResolver::class),
                $c->make(HookDispatcher::class),
            );
        });

        $this->container->singleton(RoleRepository::class, function (Container $c) {
            return new RoleRepository($c->make(Database::class));
        });

        $this->container->singleton(AdminRepository::class, function (Container $c) {
            return new AdminRepository($c->make(Database::class));
        });

        $this->container->singleton(AuthGuard::class, function (Container $c) {
            return new AuthGuard($c->make(SessionManager::class), $c->make(AdminRepository::class), $c->make(RoleRepository::class));
        });

        $this->container->singleton(AuthManager::class, function (Container $c) {
            return new AuthManager(
                $c->make(AdminRepository::class),
                $c->make(BruteGuard::class),
                $c->make(AccountLockRepository::class),
                $c->make(HookDispatcher::class),
                $c->make(SettingsRepository::class)
            );
        });

        $this->container->singleton(ActivityLogger::class, function (Container $c) {
            return new ActivityLogger($c->make(Database::class));
        });

        $this->container->singleton(ClientRepository::class, function (Container $c) {
            return new ClientRepository($c->make(Database::class));
        });

        $this->container->singleton(ClientGroupRepository::class, function (Container $c) {
            return new ClientGroupRepository($c->make(Database::class));
        });

        $this->container->singleton(ClientContactRepository::class, function (Container $c) {
            return new ClientContactRepository($c->make(Database::class));
        });

        $this->container->singleton(ClientAuthGuard::class, function (Container $c) {
            return new ClientAuthGuard($c->make(SessionManager::class), $c->make(ClientRepository::class));
        });

        $this->container->singleton(ClientAuthManager::class, function (Container $c) {
            return new ClientAuthManager($c->make(ClientRepository::class), $c->make(BruteGuard::class), $c->make(SettingsRepository::class), new PhpassHasher());
        });

        $this->container->singleton(CustomFieldRepository::class, function (Container $c) {
            return new CustomFieldRepository($c->make(Database::class));
        });

        $this->container->singleton(CustomFieldValueRepository::class, function (Container $c) {
            return new CustomFieldValueRepository($c->make(Database::class));
        });

        $this->container->singleton(ProductGroupRepository::class, function (Container $c) {
            return new ProductGroupRepository($c->make(Database::class));
        });

        $this->container->singleton(ProductRepository::class, function (Container $c) {
            return new ProductRepository($c->make(Database::class));
        });

        $this->container->singleton(ProductPricingRepository::class, function (Container $c) {
            return new ProductPricingRepository($c->make(Database::class));
        });

        $this->container->singleton(ConfigurableOptionGroupRepository::class, function (Container $c) {
            return new ConfigurableOptionGroupRepository($c->make(Database::class));
        });

        $this->container->singleton(ConfigurableOptionRepository::class, function (Container $c) {
            return new ConfigurableOptionRepository($c->make(Database::class));
        });

        $this->container->singleton(ConfigurableOptionPricingRepository::class, function (Container $c) {
            return new ConfigurableOptionPricingRepository($c->make(Database::class));
        });

        $this->container->singleton(Cart::class, function (Container $c) {
            return new Cart($c->make(SessionManager::class));
        });

        $this->container->singleton(CartService::class, function (Container $c) {
            return new CartService(
                $c->make(Cart::class),
                $c->make(ProductRepository::class),
                $c->make(ProductPricingRepository::class),
                $c->make(ConfigurableOptionRepository::class),
                $c->make(ConfigurableOptionPricingRepository::class),
                $c->make(PromotionService::class),
                $c->make(Database::class),
                // The storefront this request is on (null on the platform's own
                // site) and the engine that turns catalogue prices into retail.
                $c->make(CurrentReseller::class),
                $c->make(ResellerRetailPricing::class)
            );
        });

        $this->container->singleton(ServiceRepository::class, function (Container $c) {
            return new ServiceRepository($c->make(Database::class));
        });

        $this->container->singleton(TaxRuleRepository::class, function (Container $c) {
            return new TaxRuleRepository($c->make(Database::class));
        });

        $this->container->singleton(TaxCalculator::class, function (Container $c) {
            return new TaxCalculator(
                $c->make(TaxRuleRepository::class),
                $c->make(VatNumberValidator::class),
                $c->make(TaxSettings::class)
            );
        });

        $this->container->singleton(VatLookupService::class, function (Container $c) {
            return new ViesVatLookupService($c->make(HttpClient::class));
        });

        $this->container->singleton(ClientCreditRepository::class, function (Container $c) {
            return new ClientCreditRepository($c->make(Database::class));
        });

        $this->container->singleton(CreditService::class, function (Container $c) {
            return new CreditService(
                $c->make(ClientCreditRepository::class),
                $c->make(InvoiceRepository::class),
                $c->make(TransactionRepository::class),
                $c->make(PaymentService::class),
                $c->make(HookDispatcher::class),
            );
        });

        $this->container->singleton(CheckoutService::class, function (Container $c) {
            return new CheckoutService(
                $c->make(Cart::class),
                $c->make(CartService::class),
                $c->make(ProductRepository::class),
                $c->make(ClientRepository::class),
                $c->make(ServiceRepository::class),
                $c->make(TaxCalculator::class),
                $c->make(CurrencyService::class),
                $c->make(CurrencySelection::class),
                $c->make(PromotionRepository::class),
                $c->make(Database::class),
                $c->make(HookDispatcher::class),
                $c->make(DomainSettings::class),
            );
        });

        $this->container->singleton(ProrationService::class, function (Container $c) {
            return new ProrationService(
                $c->make(ServiceRepository::class),
                $c->make(ClientRepository::class),
                $c->make(TaxCalculator::class),
                $c->make(ClientCreditRepository::class),
                $c->make(CreditService::class),
                $c->make(CurrencyService::class),
                $c->make(Database::class),
                $c->make(HookDispatcher::class),
            );
        });

        $this->container->singleton(RecurringBillingService::class, function (Container $c) {
            return new RecurringBillingService(
                $c->make(ServiceRepository::class),
                $c->make(ClientRepository::class),
                $c->make(TaxCalculator::class),
                $c->make(CurrencyService::class),
                $c->make(Database::class),
                $c->make(HookDispatcher::class),
            );
        });

        $this->container->singleton(DunningJob::class, function (Container $c) {
            return new DunningJob(
                $c->make(InvoiceRepository::class),
                $c->make(ClientRepository::class),
                $c->make(EmailDispatcher::class),
                $c->make(HookDispatcher::class),
                $c->make(CurrencyService::class),
                $c->make(Database::class),
                $c->make(SettingsRepository::class),
                $c->make(ServiceLifecycleSettings::class),
            );
        });

        // The SPF/DKIM checker the reseller mail page and the mailbox job use. Bound here
        // rather than constructed at each call site because it must be DNS-backed in
        // production and FAKEABLE in tests: a class that builds its own resolver cannot be
        // substituted, and a test that depends on real DNS fails when a resolver is slow.
        //
        // The SPF include is DERIVED from the platform's own sending address, because that
        // is by definition the domain a reseller has to authorise; the settings override it
        // when the mail domain is not the platform domain.
        $this->container->singleton(MailDomainAlignment::class, function (Container $c) {
            $settings = $c->make(SettingsRepository::class);
            $include = trim((string) $settings->get('reseller.mail_spf_include', ''));

            if ($include === '') {
                $sender = trim((string) $settings->get('smtp.from_email', ''));
                $include = str_contains($sender, '@') ? (string) substr(strrchr($sender, '@'), 1) : '';
            }

            $selector = trim((string) $settings->get('reseller.mail_dkim_selector', ''));

            return MailDomainAlignment::withDns($include, $selector !== '' ? $selector : 'default');
        });

        $this->container->singleton(CancellationCronJob::class, function (Container $c) {
            return new CancellationCronJob($c->make(CancellationRequestService::class));
        });

        $this->container->singleton(OrderCancellationService::class, function (Container $c) {
            return new OrderCancellationService(
                $c->make(OrderRepository::class),
                $c->make(EmailDispatcher::class),
                $c->make(Database::class),
                $c->make(InvoiceRepository::class),
                $c->make(ServiceRepository::class),
                $c->make(DomainRepository::class)
            );
        });

        $this->container->singleton(InvoiceCancellationService::class, function (Container $c) {
            return new InvoiceCancellationService(
                $c->make(InvoiceRepository::class),
                $c->make(EmailDispatcher::class),
                $c->make(Database::class)
            );
        });

        // No SMTP server is configured in this environment — LogMailer
        // writes rendered emails to storage/cache/mail.log instead of
        // transmitting them. Swap for a real SMTP-backed Mailer once
        // credentials exist; nothing else in the pipeline changes.
        $this->container->singleton(Mailer::class, function (Container $c) use ($basePath) {
            $settings = $c->make(\CodeVault\Settings\SettingsRepository::class);
            $config = $c->make(\CodeVault\Config::class);
            $driver = strtolower((string) ($settings->get('mail.driver') ?: $config->env('MAIL_DRIVER', 'smtp')));
            if ($driver === 'log') {
                return new LogMailer($basePath . '/storage/cache/mail.log');
            }
            return new SmtpMailer($settings, $config);
        });

        $this->container->singleton(EmailTemplateRepository::class, function (Container $c) {
            return new EmailTemplateRepository($c->make(Database::class));
        });

        $this->container->singleton(EmailLogRepository::class, function (Container $c) {
            return new EmailLogRepository($c->make(Database::class));
        });

        $this->container->singleton(EmailDispatcher::class, function (Container $c) {
            return new EmailDispatcher(
                $c->make(EmailTemplateRepository::class),
                $c->make(EmailLogRepository::class),
                $c->make(QueueInterface::class),
                $c->make(\CodeVault\Settings\SettingsRepository::class),
                $c->make(\CodeVault\Config::class),
                $c->make(\CodeVault\Notifications\ClientNotificationRepository::class),
                // Decides, per message, whether it is written as the platform or as
                // the reseller store whose customer it is for (white-label mail).
                $c->make(\CodeVault\Reseller\StoreMailBranding::class),
                // Invalid Email Blocker addon: skips addresses Email Validation marked
                // invalid, for every email type. A no-op until the addon is activated.
                $c->make(\CodeVault\Mail\EmailSuppression::class),
            );
        });

        $this->container->singleton(HookDispatcher::class, fn () => new HookDispatcher());

        $this->container->singleton(ServerGroupRepository::class, function (Container $c) {
            return new ServerGroupRepository($c->make(Database::class));
        });

        $this->container->singleton(ServerRepository::class, function (Container $c) {
            return new ServerRepository($c->make(Database::class));
        });

        $this->container->singleton(LocalProvisioningModule::class, fn () => new LocalProvisioningModule(
            $basePath . '/storage/cache/local-provisioning'
        ));

        // 120s, not the 15s default — confirmed live against a real WHM
        // server that a real createacct call (DNS zone, mail, AutoSSL)
        // can comfortably exceed 60s. Cheap calls (version, suspend) still
        // return in well under a second either way.
        $this->container->singleton(HttpClient::class, fn () => new CurlHttpClient(timeoutSeconds: 120));

        // 300s for the cPanel module specifically — a live createacct
        // (DNS zone, mail, AutoSSL) has been observed to exceed 120s, which
        // timed out client-side even though WHM finished creating the account.
        // create() also re-verifies via accountsummary after a dropped
        // connection, so a slow-but-successful create reports success.
        $this->container->singleton(CpanelProvisioningModule::class, function (Container $c) {
            // The second client is for verify_new_username, which a person
            // waits on while typing in the username changer: 6s, so a hung
            // WHM reports "couldn't reach the server" instead of a spinner.
            return new CpanelProvisioningModule(
                new CurlHttpClient(timeoutSeconds: 300, verifySsl: false),
                new CurlHttpClient(timeoutSeconds: 6, verifySsl: false)
            );
        });

        $this->container->singleton(\CodeVault\CpanelTools\CpanelUapiClient::class, function (Container $c) {
            return new \CodeVault\CpanelTools\CpanelUapiClient(new CurlHttpClient(timeoutSeconds: 120, verifySsl: false));
        });

        $this->container->singleton(CyberPanelProvisioningModule::class, function (Container $c) {
            return new CyberPanelProvisioningModule($c->make(HttpClient::class));
        });

        // InterServer and Nocix sit behind Cloudflare. When it blocks this server's IP,
        // PROVIDER_HTTP_PROXY sends just these calls out through another server, and
        // PROVIDER_FORCE_IPV4=1 avoids an IPv6 range Cloudflare distrusts, and
        // PROVIDER_HTTP_USER_AGENT sends the User-Agent a provider asks for.
        $providerHttp = function (Container $c): HttpClient {
            $config = $c->make(Config::class);
            $proxy = trim((string) $config->env('PROVIDER_HTTP_PROXY', ''));
            $ipv4 = in_array(strtolower(trim((string) $config->env('PROVIDER_FORCE_IPV4', ''))), ['1', 'true', 'yes', 'on'], true);
            $agent = trim((string) $config->env('PROVIDER_HTTP_USER_AGENT', ''));

            return $proxy === '' && !$ipv4 && $agent === ''
                ? $c->make(HttpClient::class)
                : new CurlHttpClient(
                    timeoutSeconds: 120,
                    proxy: $proxy !== '' ? $proxy : null,
                    forceIpv4: $ipv4,
                    userAgent: $agent !== '' ? $agent : null
                );
        };

        $this->container->singleton(InterServerVpsProvisioningModule::class, function (Container $c) use ($providerHttp) {
            return new InterServerVpsProvisioningModule($providerHttp($c));
        });

        $this->container->singleton(InterServerDedicatedProvisioningModule::class, function (Container $c) use ($providerHttp) {
            return new InterServerDedicatedProvisioningModule($providerHttp($c));
        });

        $this->container->singleton(ResellerClubEmailProvisioningModule::class, function (Container $c) {
            return new ResellerClubEmailProvisioningModule($c->make(HttpClient::class), $c->make(RegistrarRepository::class));
        });

        $this->container->singleton(NocixDedicatedServerModule::class, function (Container $c) use ($providerHttp) {
            return new NocixDedicatedServerModule($providerHttp($c));
        });

        $this->container->singleton(LocalRegistrarModule::class, fn () => new LocalRegistrarModule(
            $basePath . '/storage/cache/local-registrar'
        ));

        $this->container->singleton(UpperlinkRegistrarModule::class, function (Container $c) {
            return new UpperlinkRegistrarModule($c->make(HttpClient::class));
        });

        $this->container->singleton(ConnectResellerRegistrarModule::class, function (Container $c) {
            return new ConnectResellerRegistrarModule($c->make(HttpClient::class));
        });

        $this->container->singleton(ResellerClubRegistrarModule::class, function (Container $c) {
            return new ResellerClubRegistrarModule($c->make(HttpClient::class));
        });

        $this->container->singleton(NamecheapRegistrarModule::class, function (Container $c) {
            return new NamecheapRegistrarModule($c->make(HttpClient::class));
        });

        $this->container->singleton(PaystackGateway::class, function (Container $c) {
            return new PaystackGateway($c->make(HttpClient::class));
        });

        $this->container->singleton(FlutterwaveGateway::class, function (Container $c) {
            return new FlutterwaveGateway($c->make(HttpClient::class));
        });

        $this->container->singleton(PayhubGateway::class, function (Container $c) {
            return new PayhubGateway($c->make(HttpClient::class));
        });

        $this->container->singleton(BlockPayneGateway::class, function (Container $c) {
            return new BlockPayneGateway($c->make(HttpClient::class));
        });

        $this->container->singleton(PaypalGateway::class, function (Container $c) {
            return new PaypalGateway($c->make(HttpClient::class));
        });

        $this->container->singleton(ModuleManager::class, function (Container $c) {
            $manager = new ModuleManager($c->make(HookDispatcher::class));
            $manager->register(GatewayModule::class, 'manual', $c->make(ManualGateway::class));
            $manager->register(GatewayModule::class, 'paystack', $c->make(PaystackGateway::class));
            $manager->register(GatewayModule::class, 'flutterwave', $c->make(FlutterwaveGateway::class));
            $manager->register(GatewayModule::class, 'payhub', $c->make(PayhubGateway::class));
            $manager->register(GatewayModule::class, 'blockpayne', $c->make(BlockPayneGateway::class));
            $manager->register(GatewayModule::class, 'crypto_manual', $c->make(CryptoManualGateway::class));
            $manager->register(GatewayModule::class, 'paypal', $c->make(PaypalGateway::class));
            $manager->register(ProvisioningModule::class, 'local', $c->make(LocalProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'cpanel', $c->make(CpanelProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'cyberpanel', $c->make(CyberPanelProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'interserver-vps', $c->make(InterServerVpsProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'interserver_vps', $c->make(InterServerVpsProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'interserver-dedicated', $c->make(InterServerDedicatedProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'interserver_dedicated', $c->make(InterServerDedicatedProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'resellerclub-email', $c->make(ResellerClubEmailProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'resellerclub_email', $c->make(ResellerClubEmailProvisioningModule::class));
            $manager->register(ProvisioningModule::class, 'nocix-dedicated', $c->make(NocixDedicatedServerModule::class));
            $manager->register(ProvisioningModule::class, 'nocix_dedicated', $c->make(NocixDedicatedServerModule::class));
            $manager->register(ProvisioningModule::class, 'nocix', $c->make(NocixDedicatedServerModule::class));
            $manager->register(RegistrarModule::class, 'local', $c->make(LocalRegistrarModule::class));
            $manager->register(RegistrarModule::class, 'upperlink', $c->make(UpperlinkRegistrarModule::class));
            $manager->register(RegistrarModule::class, 'connectreseller', $c->make(ConnectResellerRegistrarModule::class));
            $manager->register(RegistrarModule::class, 'resellerclub', $c->make(ResellerClubRegistrarModule::class));
            $manager->register(RegistrarModule::class, 'namecheap', $c->make(NamecheapRegistrarModule::class));
            $manager->register(FraudModule::class, 'rules', $c->make(RuleBasedFraudModule::class));
            $manager->register(FraudModule::class, 'deepseek', $c->make(DeepSeekFraudTriageModule::class));
            $manager->register(AddonModule::class, 'system-diagnostics', $c->make(SystemDiagnosticsAddon::class));
            $manager->register(AddonModule::class, 'domain-changer', $c->make(DomainChangerAddon::class));
            $manager->register(AddonModule::class, 'tawk-to', $c->make(TawkToAddon::class));
            $manager->register(AddonModule::class, 'cpanel-username-changer', $c->make(\CodeVault\UsernameChanger\UsernameChangerAddon::class));
            $manager->register(AddonModule::class, \CodeVault\Mail\EmailSuppression::SLUG, $c->make(\CodeVault\Modules\Addons\InvalidEmailBlockerAddon::class));
            $manager->register(AddonModule::class, \CodeVault\Cloudflare\CloudflareCronJob::SLUG, $c->make(\CodeVault\Cloudflare\CloudflareAddon::class));
            $manager->register(WidgetModule::class, 'top-clients', $c->make(TopClientsWidget::class));
            $manager->register(WidgetModule::class, 'ai-insights', $c->make(AiInsightsWidget::class));
            $manager->register(ReportModule::class, 'service-churn', $c->make(ServiceChurnReport::class));
            $manager->register(SecurityQuestionModule::class, 'mother-maiden-name', $c->make(MotherMaidenNameQuestion::class));
            $manager->register(NotificationModule::class, 'discord', $c->make(DiscordNotificationModule::class));

            return $manager;
        });

        $this->container->singleton(ProvisioningService::class, function (Container $c) {
            return new ProvisioningService(
                $c->make(ServiceRepository::class),
                $c->make(ProductRepository::class),
                $c->make(ServerRepository::class),
                $c->make(ModuleManager::class),
                $c->make(HookDispatcher::class),
                // Decrypts servers.account_secret (the InterServer ACCOUNT password
                // reinstall/restore re-check) into server.account_password. Without
                // this the saved ciphertext is never readable and those two client
                // actions open support tickets forever, no matter what is saved.
                $c->make(SecretBox::class),
            );
        });

        $this->container->singleton(InvoiceRepository::class, function (Container $c) {
            return new InvoiceRepository($c->make(Database::class), $c->make(HookDispatcher::class));
        });

        $this->container->singleton(CancellationRequestRepository::class, function (Container $c) {
            return new CancellationRequestRepository($c->make(Database::class));
        });

        $this->container->singleton(CancellationRequestService::class, function (Container $c) {
            return new CancellationRequestService(
                $c->make(CancellationRequestRepository::class),
                $c->make(ServiceRepository::class),
                $c->make(EmailDispatcher::class),
                $c->make(Database::class),
                $c->make(InvoiceRepository::class),
                $c->make(ServerRepository::class),
                $c->make(ProvisioningService::class)
            );
        });

        $this->container->singleton(TransactionRepository::class, function (Container $c) {
            return new TransactionRepository($c->make(Database::class));
        });

        $this->container->singleton(PaymentGatewayRepository::class, function (Container $c) {
            return new PaymentGatewayRepository($c->make(Database::class));
        });

        $this->container->singleton(PaymentService::class, function (Container $c) {
            return new PaymentService(
                $c->make(InvoiceRepository::class),
                $c->make(TransactionRepository::class),
                $c->make(HookDispatcher::class),
                // Needed to turn a settled deposit invoice into wallet credit;
                // PaymentService used to reach for these through the global
                // container at payment time instead of being handed them.
                $c->make(Database::class),
                $c->make(ClientCreditRepository::class),
            );
        });

        $this->container->singleton(ManualGateway::class, fn () => new ManualGateway());

        $this->container->singleton(OrderRepository::class, function (Container $c) {
            return new OrderRepository($c->make(Database::class));
        });

        $this->container->singleton(CronScheduler::class, fn () => new CronScheduler(
            $basePath . '/storage/cache/cron-state.json'
        ));

        $this->container->singleton(SystemDiagnosticsAddon::class, function (Container $c) use ($basePath) {
            return new SystemDiagnosticsAddon($c->make(Database::class), $c->make(Config::class), $basePath, $c->make(Migrator::class), $c->make(\CodeVault\Database\Schema\SchemaReconciler::class));
        });

        $this->container->singleton(DomainChangerAddon::class, function (Container $c) {
            return new DomainChangerAddon($c->make(Database::class));
        });

        // cPanel Username Changer — every collaborator shared per request, so the
        // settings memo and the resolver's lookups are built once.
        foreach ([
            \CodeVault\UsernameChanger\UsernameChangeRepository::class,
            \CodeVault\UsernameChanger\UsernameChangerSettings::class,
            \CodeVault\UsernameChanger\PolicyResolver::class,
            \CodeVault\UsernameChanger\UsernameAvailability::class,
            \CodeVault\UsernameChanger\UsernameChangeNotifier::class,
            \CodeVault\UsernameChanger\UsernameChangeService::class,
            \CodeVault\UsernameChanger\UsernameChangeExecutor::class,
            \CodeVault\UsernameChanger\UsernameChangerAddon::class,
        ] as $usernameChangerClass) {
            $this->container->singleton($usernameChangerClass);
        }

        $this->container->singleton(TawkToAddon::class, function (Container $c) {
            return new TawkToAddon($c->make(AddonModuleRepository::class));
        });

        $this->container->singleton(Router::class, function (Container $c) {
            return new Router($c);
        });

        $this->container->singleton(QueueInterface::class, function (Container $c) {
            /** @var Config $config */
            $config = $c->make(Config::class);

            if ($config->env('QUEUE_DRIVER', 'sync') === 'redis' && extension_loaded('redis')) {
                try {
                    return new RedisQueue(
                        (string) $config->env('REDIS_HOST', '127.0.0.1'),
                        (int) $config->env('REDIS_PORT', 6379),
                        (string) $config->env('REDIS_PASSWORD', ''),
                        (int) $config->env('REDIS_DB', 0),
                    );
                } catch (Throwable) {
                    // Redis unreachable — fall through to the sync queue.
                }
            }

            // Shared-hosting option: jobs land in the queue_jobs table (web
            // requests only INSERT) and bin/cron.php drains them under its
            // overlap lock. Recommended with QUEUE_CRON_DRAIN=1 in .env.
            if ($config->env('QUEUE_DRIVER', 'sync') === 'database') {
                return new DatabaseQueue($c->make(Database::class));
            }

            return new SyncQueue();
        });

        // WhatsApp transport — resolved per request from the admin-chosen
        // provider (twilio / meta_cloud); the rest of the module
        // never learns which one it talks to.
        $this->container->singleton(WhatsAppTransport::class, function (Container $c) {
            return $c->make(WhatsAppTransportFactory::class)->make($c->make(TwilioWhatsAppSettings::class));
        });

        $this->container->singleton(Cache::class, function (Container $c) {
            /** @var Config $config */
            $config = $c->make(Config::class);

            if ($config->env('CACHE_DRIVER', 'array') === 'redis' && extension_loaded('redis')) {
                try {
                    return new RedisCache(
                        (string) $config->env('REDIS_HOST', '127.0.0.1'),
                        (int) $config->env('REDIS_PORT', 6379),
                        (string) $config->env('REDIS_PASSWORD', ''),
                        (int) $config->env('REDIS_DB', 0),
                    );
                } catch (Throwable) {
                    // Redis unreachable — fall through to the array cache.
                }
            }

            return new ArrayCache();
        });

        $this->container->singleton(WebpImageService::class, fn (Container $c) => new WebpImageService($basePath));
        $this->container->singleton(ImageController::class, fn (Container $c) => new ImageController(
            $c->make(WebpImageService::class),
            $basePath
        ));

        $this->container->singleton(DomainRepository::class, function (Container $c) {
            return new DomainRepository($c->make(Database::class));
        });

        $this->container->singleton(DomainPricingRepository::class, function (Container $c) {
            return new DomainPricingRepository($c->make(Database::class));
        });

        $this->container->singleton(RegistrarRepository::class, function (Container $c) {
            return new RegistrarRepository($c->make(Database::class));
        });

        $this->container->singleton(WhmcsImportService::class, function (Container $c) {
            return new WhmcsImportService(
                $c->make(Database::class),
                $c->make(DomainPricingRepository::class),
                $c->make(RegistrarRepository::class),
                $c->make(ProductPricingRepository::class),
                $c->make(DomainSettings::class)
            );
        });

        $this->container->singleton(DomainService::class, function (Container $c) {
            return new DomainService(
                $c->make(DomainRepository::class),
                $c->make(RegistrarRepository::class),
                $c->make(ModuleManager::class),
                $c->make(HookDispatcher::class),
                $c->make(ClientRepository::class),
                $c->make(Database::class),
                $c->make(ActivityLogger::class),
                $c->make(ClientContactRepository::class),
            );
        });

        $this->container->singleton(DomainRenewalBillingService::class, function (Container $c) {
            return new DomainRenewalBillingService(
                $c->make(DomainRepository::class),
                $c->make(ClientRepository::class),
                $c->make(TaxCalculator::class),
                $c->make(Database::class),
                $c->make(HookDispatcher::class),
                $c->make(CurrencyService::class),
            );
        });

        $this->container->singleton(DomainRenewalBillingJob::class, function (Container $c) {
            return new DomainRenewalBillingJob($c->make(DomainRenewalBillingService::class));
        });

        $this->container->singleton(DomainSyncJob::class, function (Container $c) {
            return new DomainSyncJob($c->make(DomainRepository::class), $c->make(DomainService::class));
        });

        // Domain renewal is payment-gated: the renewal invoice generates
        // ahead of expiry (DomainRenewalBillingJob), but the actual
        // registrar renew() call — which can cost real money — only fires
        // once that invoice is paid, not before.
        $hooks = $this->container->make(HookDispatcher::class);
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            $invoice = $this->container->make(InvoiceRepository::class)->find((int) $invoiceId);

            if ($invoice === null || $invoice['domain_id'] === null) {
                return;
            }

            $this->container->make(DomainService::class)->renew((int) $invoice['domain_id']);
        });

        // Paying a renewal invoice is what lifts a suspension: the service
        // rolls to its next due date and, if it was suspended for non-payment,
        // is unsuspended on the control panel too. Without this a client who
        // paid stayed locked out until an admin noticed, which is the whole
        // point of "renew to continue using the service".
        //
        // Independent of the domain listener above so a failure in one can't
        // swallow the other, and wrapped because a payment must never be
        // rejected just because the reactivation step had a problem — the
        // money is already taken by this point.
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $invoice = $this->container->make(InvoiceRepository::class)->find((int) $invoiceId);

                if ($invoice === null || ($invoice['service_id'] ?? null) === null) {
                    return;
                }

                $this->container->make(ServiceRenewalService::class)->renewPaidService((int) $invoice['service_id']);
            } catch (\Throwable) {
                // Reactivation is retried by the admin or the next payment;
                // never fail the payment itself.
            }
        });

        // Paying a store's invoice is what puts money in the reseller's account
        // (payout plan section 2). Accruing on PAYMENT rather than on order
        // placement is the decision that keeps the balance honest: crediting at
        // order time would create a withdrawable balance funded by money nobody
        // has paid.
        //
        // Independent of the listeners above and wrapped for the same reason --
        // the money is already taken by this point, so a bookkeeping failure must
        // not turn a successful payment into an error. ResellerLedgerService
        // re-checks the invoice's own PAID state, so a hook that fires twice is a
        // no-op rather than a double credit, and most invoices belong to no store
        // at all (the ordinary case returns null without doing anything).
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $this->container->make(\CodeVault\Reseller\ResellerLedgerService::class)
                    ->accrueStoreReceipt((int) $invoiceId);
            } catch (\Throwable) {
                // The account records money we already hold; it is reconciled by
                // the report, not by failing the payment.
            }
        });

        // The other side of the same account, and the one that carries real risk:
        // a refund gives the customer their money back, so the receipt it funded
        // must come off the reseller's balance. RefundService already fires this
        // hook (for wallet and gateway refunds alike, partial or full), so the
        // account is wired to the refund the same way it is wired to the payment.
        //
        // See reverseStoreReceipt() for why the reversal is NOT held again for the
        // holding period: that period covers the chargeback window on money we are
        // holding, and a refund is money we no longer hold. Held again, the receipt
        // would stay withdrawable and the reseller could be paid it after the
        // customer had been reimbursed.
        //
        // Wrapped like every listener here — the refund has already happened by the
        // time this runs, so a bookkeeping failure must not surface as an error.
        // cPanel Username Changer: a paid fee invoice releases its request to the
        // rename queue and credits the resellers' resale margins; a refund takes the
        // margins back. Registered whether or not the add-on is active, so an invoice
        // raised while it was on is still honoured if it is paid after it is switched
        // off. One indexed lookup by invoice_id — nothing at all for other invoices.
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $this->container->make(\CodeVault\UsernameChanger\UsernameChangeService::class)->invoicePaid((int) $invoiceId);
            } catch (\Throwable) {
                // Cron reconciles awaiting_payment requests against invoice status.
            }
        });

        $hooks->register(HookPoints::INVOICE_REFUNDED, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $this->container->make(\CodeVault\UsernameChanger\UsernameChangeService::class)->invoiceRefunded((int) $invoiceId);
            } catch (\Throwable) {
            }
        });

        // Admin correction alert: a wrongly marked-paid invoice was reversed
        // back to Unpaid (PaymentReversalService). Off the same notification
        // bus the payment alert rides, so subscribed admins see the invoice's
        // payment status changed back.
        $hooks->register(HookPoints::INVOICE_PAYMENT_REVERSED, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::INVOICE_PAYMENT_REVERSED,
                sprintf('Invoice INV-%d payment reversed (%.2f) — it is Unpaid again', (int) $invoiceId, (float) ($payload['amount'] ?? 0)),
                ['invoiceId' => $invoiceId, 'amount' => (float) ($payload['amount'] ?? 0)]
            );
        });

        $hooks->register(HookPoints::INVOICE_REFUNDED, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $service = $this->container->make(\CodeVault\Reseller\ResellerLedgerService::class);

                // Both sides, because the plan's decision is that a refunded sale
                // un-winds: the receipt comes off the balance, and so does the cost we
                // billed for it. Each is a no-op when there is nothing to reverse — a
                // refunded order that was never billed writes no cost line, so the
                // exclusion below already dealt with it.
                $service->reverseStoreReceipt((int) $invoiceId, (float) ($payload['amount'] ?? 0.0));
                $service->reverseCostForInvoice((int) $invoiceId);
            } catch (\Throwable) {
                // Reconciled by the account report, not by failing the refund.
            }
        });

        $this->container->singleton(AffiliateRepository::class, function (Container $c) {
            return new AffiliateRepository($c->make(Database::class));
        });

        $this->container->singleton(AffiliateReferralRepository::class, function (Container $c) {
            return new AffiliateReferralRepository($c->make(Database::class));
        });

        $this->container->singleton(AffiliateCommissionRepository::class, function (Container $c) {
            return new AffiliateCommissionRepository($c->make(Database::class));
        });

        $this->container->singleton(AffiliatePayoutRequestRepository::class, function (Container $c) {
            return new AffiliatePayoutRequestRepository($c->make(Database::class));
        });

        $this->container->singleton(AffiliateService::class, function (Container $c) {
            return new AffiliateService(
                $c->make(AffiliateRepository::class),
                $c->make(AffiliateReferralRepository::class),
                $c->make(AffiliateCommissionRepository::class),
                $c->make(AffiliatePayoutRequestRepository::class),
                $c->make(InvoiceRepository::class),
                $c->make(SettingsRepository::class),
            );
        });

        // Commission accrues on every paid invoice from a referred
        // client — a second, independent INVOICE_PAID listener alongside
        // the domain-renewal one above.
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            $this->container->make(AffiliateService::class)->accrueCommission((int) $invoiceId);
        });

        // ── Prefund Wallet Mode (API resellers) ──────────────────────────────
        // A reseller running in prefund mode sells from THEIR OWN platform: their
        // customers pay the reseller's own gateway, money this platform never
        // sees. Their wholesale costs still accrue on the same running account,
        // so the account is kept funded by DEPOSITS. The self-serve path is a
        // normal invoice (item: "Prefund wallet deposit") paid through the same
        // gateways everything else uses — when it settles, this listener turns
        // the payment into a ledger deposit that cost invoices draw down and
        // that payouts can never pay out (withdrawable excludes the prefund
        // kinds). Mirrors creditWalletIfDeposit's description matching, but for
        // the reseller ledger and only in prefund mode.
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $ledgerService = $this->container->make(\CodeVault\Reseller\ResellerLedgerService::class);
                $stores = $this->container->make(\CodeVault\Reseller\ResellerStoreRepository::class);
                $invoices = $this->container->make(InvoiceRepository::class);
                $db = $this->container->make(Database::class);

                $invoice = $invoices->find((int) $invoiceId);

                if ($invoice === null) {
                    return;
                }

                $store = $stores->forClient((int) $invoice['client_id']);

                if ($store === null || (string) ($store['billing_mode'] ?? '') !== \CodeVault\Reseller\ResellerLedgerService::MODE_PREFUND) {
                    return;
                }

                $isPrefundInvoice = false;

                foreach ($db->select('SELECT description FROM invoice_items WHERE invoice_id = ?', [(int) $invoiceId]) as $item) {
                    if (stripos((string) $item['description'], 'Prefund wallet deposit') !== false) {
                        $isPrefundInvoice = true;
                        break;
                    }
                }

                if (!$isPrefundInvoice) {
                    return;
                }

                $facts = $db->selectOne('SELECT total, currency_id, currency_rate, client_id FROM invoices WHERE id = ?', [(int) $invoiceId]);

                if ($facts === null) {
                    return;
                }

                $reflection = new \ReflectionMethod(\CodeVault\Reseller\ResellerLedgerService::class, 'baseAmount');
                $reflection->setAccessible(true);
                $base = $reflection->invoke($ledgerService, (float) $facts['total'], $facts['currency_id'], (float) ($facts['currency_rate'] ?? 1.0));

                $ledgerService->recordPrefundDeposit(
                    (int) $store['id'],
                    $base,
                    'Prefund wallet deposit paid on INV-' . (int) $invoiceId,
                    null,
                    (int) $invoiceId
                );

            } catch (\Throwable) {
                // The invoice is paid; a deposit posting failure must not undo
                // or fail it. The cost billing run reconciles against the
                // account report either way.
            }
        });

        // A refunded prefund invoice takes its deposit back: the money is no
        // longer held, so the spending power it bought must go. RefundService
        // fires INVOICE_REFUNDED with the (possibly partial) refunded amount.
        $hooks->register(HookPoints::INVOICE_REFUNDED, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $ledgerService = $this->container->make(\CodeVault\Reseller\ResellerLedgerService::class);
                $deposit = $ledgerService->prefundDepositForInvoice((int) $invoiceId);

                if ($deposit === null) {
                    return;
                }

                $refunded = (float) ($payload['amount'] ?? 0.0);
                $deposited = abs((float) $deposit['amount']);
                $amount = min($refunded > 0.0 ? $refunded : $deposited, $deposited);

                $ledgerService->reversePrefundDeposit(
                    (int) $deposit['reseller_id'],
                    $amount,
                    'Prefund deposit reversed: INV-' . (int) $invoiceId . ' refunded',
                    (int) $invoiceId
                );
            } catch (\Throwable) {
                // The refund already happened; reconcile via the account report.
            }
        });

        $this->container->singleton(DepartmentRepository::class, function (Container $c) {
            return new DepartmentRepository($c->make(Database::class));
        });

        $this->container->singleton(TicketRepository::class, function (Container $c) {
            return new TicketRepository($c->make(Database::class));
        });

        $this->container->singleton(TicketReplyRepository::class, function (Container $c) {
            return new TicketReplyRepository($c->make(Database::class));
        });

        $this->container->singleton(CannedReplyRepository::class, function (Container $c) {
            return new CannedReplyRepository($c->make(Database::class));
        });

        $this->container->singleton(TicketService::class, function (Container $c) {
            return new TicketService(
                $c->make(TicketRepository::class),
                $c->make(TicketReplyRepository::class),
                $c->make(HookDispatcher::class),
                $c->make(TicketAttachmentRepository::class),
                $c->make(AdminRepository::class),
                $c->make(\CodeVault\Settings\SettingsRepository::class),
            );
        });

        $this->container->singleton(TicketEscalationJob::class, function (Container $c) {
            return new TicketEscalationJob($c->make(TicketRepository::class), $c->make(HookDispatcher::class));
        });

        $this->container->singleton(TicketAutoCloseJob::class, function (Container $c) {
            return new TicketAutoCloseJob($c->make(TicketRepository::class), $c->make(TicketService::class));
        });

        $this->container->singleton(BillableItemRepository::class, function (Container $c) {
            return new BillableItemRepository($c->make(Database::class));
        });

        $this->container->singleton(BillableItemInvoicingJob::class, function (Container $c) {
            return new BillableItemInvoicingJob(
                $c->make(BillableItemRepository::class),
                $c->make(ClientRepository::class),
                $c->make(TaxCalculator::class),
                $c->make(CurrencyService::class),
                $c->make(Database::class),
                $c->make(HookDispatcher::class),
            );
        });

        $this->container->singleton(KbCategoryRepository::class, function (Container $c) {
            return new KbCategoryRepository($c->make(Database::class));
        });

        $this->container->singleton(KbArticleRepository::class, function (Container $c) {
            return new KbArticleRepository($c->make(Database::class));
        });

        $this->container->singleton(DownloadCategoryRepository::class, function (Container $c) {
            return new DownloadCategoryRepository($c->make(Database::class));
        });

        $this->container->singleton(DownloadRepository::class, function (Container $c) {
            return new DownloadRepository($c->make(Database::class));
        });

        $this->container->singleton(DownloadController::class, function (Container $c) use ($basePath) {
            return new DownloadController(
                $c->make(AuthGuard::class),
                $c->make(View::class),
                $c->make(DownloadRepository::class),
                $c->make(DownloadCategoryRepository::class),
                $basePath . '/storage/downloads',
            );
        });

        $this->container->singleton(PublicDownloadController::class, function (Container $c) use ($basePath) {
            return new PublicDownloadController(
                $c->make(View::class),
                $c->make(DownloadRepository::class),
                $c->make(DownloadCategoryRepository::class),
                $basePath . '/storage/downloads',
                $c->make(SeoTags::class),
            );
        });

        $this->container->singleton(AnnouncementRepository::class, function (Container $c) {
            return new AnnouncementRepository($c->make(Database::class));
        });

        $this->container->singleton(NetworkIssueRepository::class, function (Container $c) {
            return new NetworkIssueRepository($c->make(Database::class));
        });

        $this->container->singleton(SettingsRepository::class, function (Container $c) {
            return new SettingsRepository($c->make(Database::class));
        });

        $this->container->singleton(BlockedEmailSenderRepository::class, function (Container $c) {
            return new BlockedEmailSenderRepository($c->make(Database::class));
        });

        $this->container->singleton(MailboxClient::class, fn () => new ImapMailboxClient());

        $this->container->singleton(MailPipingJob::class, function (Container $c) {
            return new MailPipingJob(
                $c->make(MailboxClient::class),
                $c->make(SettingsRepository::class),
                $c->make(DepartmentRepository::class),
                $c->make(TicketRepository::class),
                $c->make(TicketService::class),
                $c->make(ClientRepository::class),
                $c->make(BlockedEmailSenderRepository::class),
                // MailPipingJob uses the recipient address to attribute inbound
                // tickets to the correct reseller store (or the platform).
                $c->make(ResellerStoreRepository::class),
            );
        });

        $this->container->singleton(ReportRepository::class, function (Container $c) {
            return new ReportRepository($c->make(Database::class));
        });

        $this->container->singleton(SeoTags::class, function (Container $c) {
            return new SeoTags($c->make(Config::class), $c->make(CurrentReseller::class));
        });

        $this->container->singleton(PageFetcher::class, fn () => new InProcessPageFetcher($this));

        $this->container->singleton(AiVisibilityScorer::class, function (Container $c) {
            return new AiVisibilityScorer($c->make(PageFetcher::class));
        });

        $this->container->singleton(AiProvider::class, function (Container $c) {
            /** @var \CodeVault\Ai\AiSettings $ai */
            $ai = $c->make(\CodeVault\Ai\AiSettings::class);

            // Key/model come from the admin-managed AI settings (which fall
            // back to DEEPSEEK_API_KEY in .env); every call is metered into
            // ai_usage_log for the AI dashboard.
            return new DeepSeekProvider(
                $c->make(HttpClient::class),
                $ai->apiKey(),
                $ai->model(),
                'https://api.deepseek.com',
                $c->make(\CodeVault\Ai\AiUsageRepository::class),
            );
        });

        $this->container->singleton(DeepSeekFraudTriageModule::class, function (Container $c) {
            return new DeepSeekFraudTriageModule($c->make(AiProvider::class));
        });

        $this->container->singleton(FraudService::class, function (Container $c) {
            return new FraudService(
                $c->make(ModuleManager::class),
                $c->make(OrderRepository::class),
                $c->make(ClientRepository::class),
                $c->make(HookDispatcher::class),
                $c->make(CurrencyService::class),
            );
        });

        // Fraud scoring runs right after an order lands, before an admin
        // ever sees it — matches WHMCS's "score at order time, hold if
        // risky" flow rather than a separate batch sweep.
        $this->container->make(HookDispatcher::class)->register(HookPoints::ORDER_PLACED, function (array $payload) {
            $orderId = $payload['orderId'] ?? null;

            if ($orderId === null) {
                return;
            }

            $this->container->make(FraudService::class)->evaluate((int) $orderId);
        });

        // Manual-crypto sweep: when invoices are cancelled (single, bulk,
        // dead-service sweep, per-service cascade — one hook point for every
        // path), pending USDT proofs attached to them can never be applied,
        // so they are closed automatically and the operator's notification
        // channels get the cancellation, closing the loop the "awaiting
        // review" ping opened.
        $hooks->register(HookPoints::INVOICES_CANCELLED, function (array $payload) {
            $invoiceIds = $payload['invoiceIds'] ?? [];

            if (!is_array($invoiceIds) || $invoiceIds === []) {
                return;
            }

            $this->container->make(ManualCryptoAutoClose::class)->handle($invoiceIds);
        });

        $this->registerNotificationListeners();
        $this->registerWhatsAppNotificationListeners();
    }

    /**
     * WhatsApp (Twilio) notification fan-out — every supported hook point
     * goes to WhatsAppNotifier::handleHook(), which applies the master
     * toggle, per-event toggles and audience toggles itself, so a disabled
     * module costs nothing beyond a settings read. Belt-and-braces
     * try/catch: a notification bug must never break a billing action.
     */
    private function registerWhatsAppNotificationListeners(): void
    {
        $hooks = $this->container->make(HookDispatcher::class);

        $hookPoints = [
            HookPoints::INVOICE_CREATED,
            HookPoints::INVOICE_PAID,
            HookPoints::SERVICE_STATUS_CHANGED,
            HookPoints::DOMAIN_RENEWED,
            HookPoints::TICKET_OPEN,
            HookPoints::TICKET_REPLY,
            HookPoints::CLIENT_REGISTERED,
        ];

        foreach ($hookPoints as $hookPoint) {
            $hooks->register($hookPoint, function (array $payload) use ($hookPoint) {
                try {
                    $this->container->make(WhatsAppNotifier::class)->handleHook($hookPoint, $payload);
                } catch (Throwable) {
                    // Best-effort: the flow that fired the hook wins.
                }
            });
        }
    }

    /**
     * Notification providers (blueprint §5): fans a curated set of events
     * out to any admin-configured Slack/webhook endpoint subscribed to
     * them — see NotificationEndpointController::WIRED_EVENTS for the
     * exact list a saved endpoint can subscribe to.
     */
    private function registerNotificationListeners(): void
    {
        $hooks = $this->container->make(HookDispatcher::class);

        $hooks->register(HookPoints::ORDER_PLACED, function (array $payload) {
            $orderId = $payload['orderId'] ?? null;

            if ($orderId === null) {
                return;
            }

            $order = $this->container->make(OrderRepository::class)->find((int) $orderId);

            if ($order === null) {
                return;
            }

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::ORDER_PLACED,
                "New order #{$orderId} placed — \${$order['total']} ({$order['client_email']})",
                ['orderId' => $orderId, 'total' => $order['total']]
            );
        });

        // A "Pay Selected Invoices" consolidation settles every invoice it absorbed.
        //
        // THIS IS THE HALF THAT WAS MISSING. ClientInvoiceController::massPay() built
        // the consolidation from its sources' amounts and recorded nothing about which
        // invoices they were, so paying it left every source `unpaid`: the customer was
        // shown, and dunned for, money already collected. Paying once left them owing
        // it twice.
        //
        // Registered at priority 5 so it runs BEFORE the provisioning and notification
        // listeners on the same event, which act on "an invoice was paid" and would
        // otherwise see the account mid-cascade.
        //
        // Guarded and idempotent on purpose: settleChildren() only touches children
        // still `unpaid`, and the payment path is already idempotent against duplicate
        // gateway deliveries (PaymentService::recordPayment swallows the duplicate
        // transaction). A cascade that threw on the second delivery would undo exactly
        // that protection.
        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            try {
                $invoices = $this->container->make(InvoiceRepository::class);
                $invoice = $invoices->find((int) $invoiceId);

                if ($invoice === null) {
                    return;
                }

                // The children are stamped with the PARENT's paid_at rather than NOW().
                // That is what makes the cascade reversible: releaseChildren() reverts
                // exactly the rows this settled, and leaves alone any invoice that
                // became `paid` by some other route.
                $paidAt = (string) ($invoice['paid_at'] ?? '');

                $invoices->settleChildren(
                    (int) $invoiceId,
                    $paidAt !== '' ? $paidAt : date('Y-m-d H:i:s')
                );
            } catch (\Throwable) {
                // A payment must never fail because a consolidation could not cascade —
                // the child invoices stay `unpaid` and the account remains reconcilable,
                // which is strictly better than losing the payment record.
            }
        }, 5);

        $hooks->register(HookPoints::INVOICE_PAID, function (array $payload) {
            $invoiceId = $payload['invoiceId'] ?? null;

            if ($invoiceId === null) {
                return;
            }

            $invoice = $this->container->make(InvoiceRepository::class)->find((int) $invoiceId);

            if ($invoice === null) {
                return;
            }

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::INVOICE_PAID,
                "Invoice INV-{$invoiceId} paid — \${$invoice['total']}",
                ['invoiceId' => $invoiceId, 'total' => $invoice['total']]
            );

            // Auto-provision services and domains associated with paid order if autosetup === 'payment'
            if (!empty($invoice['order_id'])) {
                $orderId = (int) $invoice['order_id'];
                $serviceRepo = $this->container->make(\CodeVault\Billing\ServiceRepository::class);
                $productRepo = $this->container->make(\CodeVault\Catalog\ProductRepository::class);
                $provisioning = $this->container->make(\CodeVault\Provisioning\ProvisioningService::class);
                $domainRepo = $this->container->make(\CodeVault\Domains\DomainRepository::class);
                $domainPricingRepo = $this->container->make(\CodeVault\Domains\DomainPricingRepository::class);
                $domainService = $this->container->make(\CodeVault\Domains\DomainService::class);

                $hasPendingApproval = false;

                foreach ($serviceRepo->forOrder($orderId) as $service) {
                    if ($service['status'] !== 'pending') {
                        continue;
                    }

                    $product = $productRepo->find((int) $service['product_id']);
                    $autosetup = $product['autosetup'] ?? 'payment';

                    if ($autosetup === 'payment') {
                        // One service throwing must never abort the rest of
                        // the paid order — the remaining services AND every
                        // domain still have to be provisioned/registered.
                        try {
                            $provisioning->provision((int) $service['id']);
                        } catch (\Throwable $e) {
                            // Payment is already recorded; surface the failure
                            // on the service so it's visible/retryable instead
                            // of silently skipping the other items.
                            $serviceRepo->recordProvisioningError((int) $service['id'], $e->getMessage());
                        }
                    } elseif (in_array($autosetup, ['on_accept', 'off'], true)) {
                        $hasPendingApproval = true;
                    }
                }

                foreach ($domainRepo->forOrder($orderId) as $domain) {
                    if ($domain['status'] !== 'pending') {
                        continue;
                    }

                    $tldPricing = $domainPricingRepo->findByTld((string) $domain['tld']);
                    $autosetup = $tldPricing['autosetup_registration'] ?? 'payment';

                    if ($autosetup === 'payment') {
                        try {
                            // Same guard as order acceptance: an incomplete
                            // registrant is blocked here rather than being
                            // sent to die on the registrar's validation error.
                            $incomplete = $domainService->registrantIncomplete((int) $domain['id']);

                            if ($incomplete !== null) {
                                $domainRepo->recordProvisioningError((int) $domain['id'], $incomplete);
                            } else {
                                $domainService->register((int) $domain['id']);
                            }
                        } catch (\Throwable $e) {
                            // Same rule: a registrar module throwing must not
                            // stop the remaining domains being registered.
                            $domainRepo->recordProvisioningError((int) $domain['id'], $e->getMessage());
                        }
                    } elseif (in_array($autosetup, ['on_accept', 'off'], true)) {
                        $hasPendingApproval = true;
                    }
                }

                if ($hasPendingApproval) {
                    try {
                        $client = $this->container->make(\CodeVault\Clients\ClientRepository::class)->find((int) $invoice['client_id']);
                        $adminRepo = $this->container->make(\CodeVault\Auth\AdminRepository::class);
                        $dispatcher = $this->container->make(\CodeVault\Mail\EmailDispatcher::class);
                        $currencyService = $this->container->make(\CodeVault\Billing\CurrencyService::class);

                        $clientName = $client ? trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')) : 'Client';
                        $clientEmail = $client['email'] ?? '';

                        // Format the invoice total in the client's actual
                        // currency (locked currency, then client preference)
                        // so the admin email never reports a bare "$" figure.
                        $formattedTotal = $currencyService->formatDocument(
                            (float) $invoice['total'],
                            $invoice['currency_id'] !== null ? (int) $invoice['currency_id'] : null,
                            (float) ($invoice['currency_rate'] ?? 1.0),
                            $client !== null ? $currencyService->resolveForClient($client) : null
                        );

                        foreach ($adminRepo->all() as $admin) {
                            if (!empty($admin['email'])) {
                                $dispatcher->sendTemplate('admin_pending_order_approval', (string) $admin['email'], [
                                    'order_id' => (string) $orderId,
                                    'client_name' => $clientName,
                                    'client_email' => $clientEmail,
                                    'order_total' => $formattedTotal,
                                    'company_name' => 'CodeVault',
                                ]);
                            }
                        }
                    } catch (\Throwable $e) {
                        // Ignore email errors
                    }
                }
            }
        });

        $ensureTemplate = function(string $key, string $name, string $subject, string $bodyHtml) {
            $db = $this->container->make(Database::class);
            $exists = $db->selectOne('SELECT id FROM email_templates WHERE `key` = ?', [$key]);
            if ($exists === null) {
                $now = date('Y-m-d H:i:s');
                $db->insert(
                    'INSERT INTO email_templates (`key`, name, subject, body_html, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$key, $name, $subject, $bodyHtml, $now, $now]
                );
            }
        };

        $hooks->register(HookPoints::TICKET_OPEN, function (array $payload) use ($ensureTemplate) {
            $ticketId = $payload['ticketId'] ?? null;

            if ($ticketId === null) {
                return;
            }

            $ticket = $this->container->make(TicketRepository::class)->find((int) $ticketId);

            if ($ticket === null) {
                return;
            }

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::TICKET_OPEN,
                "New support ticket #{$ticketId}: {$ticket['subject']}",
                ['ticketId' => $ticketId]
            );

            // Seed ticket_opened template
            $ensureTemplate(
                'ticket_opened',
                'Ticket Opened Confirmation',
                '[Ticket #{{ticket_id}}] {{ticket_subject}}',
                '<p>Dear {{client_name}},</p><p>Thank you for contacting our Support Department. A support ticket has been opened for you.</p><p><strong>Ticket Details:</strong><br>Ticket ID: #{{ticket_id}}<br>Subject: {{ticket_subject}}<br>Department: {{department_name}}</p><p>Our staff will review your request and reply shortly. You can view or update your ticket at any time by logging into the client area.</p><p>Thanks,<br>{{company_name}}</p>'
            );

            // Seed admin_ticket_opened template
            $ensureTemplate(
                'admin_ticket_opened',
                'Admin Ticket Opened Notification',
                '[New Ticket #{{ticket_id}}] {{ticket_subject}}',
                '<p>Hello Admin,</p><p>A new support ticket has been opened by <strong>{{client_name}}</strong> ({{client_email}}).</p><p><strong>Ticket Details:</strong><br>Ticket ID: #{{ticket_id}}<br>Subject: {{ticket_subject}}<br>Department: {{department_name}}</p><p>Please log in to the admin panel to view and reply to the ticket.</p><p>Thanks,<br>{{company_name}} System</p>'
            );

            $dispatcher = $this->container->make(EmailDispatcher::class);
            $settings = $this->container->make(SettingsRepository::class);
            $companyName = $settings->get('theme.brand_name', 'CodeVault') ?: 'CodeVault';

            // Send to client
            $clientName = $ticket['email'];
            if (!empty($ticket['client_id'])) {
                $client = $this->container->make(ClientRepository::class)->find((int) $ticket['client_id']);
                if ($client) {
                    $clientName = $client['first_name'] . ' ' . $client['last_name'];
                }
            }

            // The ticket's own store decides who the customer hears from — not the site
            // the ticket happened to be opened on (mail piping runs from cron, with no
            // site at all) and not a guess from the address (a guest has no account).
            $ticketStore = !empty($ticket['reseller_id'])
                ? $this->container->make(ResellerStoreRepository::class)->find((int) $ticket['reseller_id'])
                : null;
            $customerMail = $ticketStore !== null ? $dispatcher->onBehalfOfStore($ticketStore) : $dispatcher;

            $customerMail->sendTemplate('ticket_opened', $ticket['email'], [
                'ticket_id' => (string) $ticketId,
                'ticket_subject' => $ticket['subject'],
                'department_name' => $ticket['department_name'],
                'client_name' => $clientName,
                'company_name' => $companyName,
            ], !empty($ticket['client_id']) ? (int) $ticket['client_id'] : null);

            // Send to all admins
            $admins = $this->container->make(AdminRepository::class)->all();
            foreach ($admins as $admin) {
                if (!empty($admin['email'])) {
                    $dispatcher->onBehalfOfPlatform()->sendTemplate('admin_ticket_opened', $admin['email'], [
                        'ticket_id' => (string) $ticketId,
                        'ticket_subject' => $ticket['subject'],
                        'department_name' => $ticket['department_name'],
                        'client_name' => $clientName,
                        'client_email' => $ticket['email'],
                        'company_name' => $companyName,
                    ]);
                }
            }
        });

        $hooks->register(HookPoints::TICKET_REPLY, function (array $payload) use ($ensureTemplate) {
            $ticketId = $payload['ticketId'] ?? null;
            $authorType = $payload['authorType'] ?? null;

            if ($ticketId === null) {
                return;
            }

            $ticket = $this->container->make(TicketRepository::class)->find((int) $ticketId);
            if ($ticket === null) {
                return;
            }

            // Fetch the latest reply
            $db = $this->container->make(Database::class);
            $reply = $db->selectOne('SELECT * FROM ticket_replies WHERE ticket_id = ? ORDER BY id DESC LIMIT 1', [$ticketId]);
            if ($reply === null) {
                return;
            }

            // Seed reply templates
            $ensureTemplate(
                'ticket_reply',
                'Ticket Reply Notification',
                '[Ticket #{{ticket_id}}] Re: {{ticket_subject}}',
                '<p>Dear {{client_name}},</p><p>A staff member has replied to your support ticket.</p><p><strong>Latest Response:</strong><br>{{reply_message}}</p><p>You can view the full ticket and reply to it by logging into the client area.</p><p>Thanks,<br>{{company_name}}</p>'
            );

            $ensureTemplate(
                'admin_ticket_reply',
                'Admin Ticket Reply Notification',
                '[Ticket Update #{{ticket_id}}] Client Reply: {{ticket_subject}}',
                '<p>Hello Admin,</p><p>Client <strong>{{client_name}}</strong> has replied to support ticket #{{ticket_id}}.</p><p><strong>Latest Response:</strong><br>{{reply_message}}</p><p>Please log in to the admin panel to view and reply to the ticket.</p><p>Thanks,<br>{{company_name}} System</p>'
            );

            $dispatcher = $this->container->make(EmailDispatcher::class);
            $settings = $this->container->make(SettingsRepository::class);
            $platformName = $settings->get('theme.brand_name', 'CodeVault') ?: 'CodeVault';

            // A ticket that belongs to a store is the STORE's conversation. The customer
            // bought from the reseller and pays the reseller, so they must not be written
            // to as us — and that holds when WE answer the ticket too, because the store
            // passed it up precisely so the customer need never know we exist. Branding
            // only our own replies would hand that customer our brand, and our address to
            // reply to.
            $store = null;

            if (!empty($ticket['reseller_id'])) {
                $store = $this->container->make(ResellerStoreRepository::class)->find((int) $ticket['reseller_id']);
            }

            // Customer-facing mail is signed with the STORE's name; staff mail below is
            // signed with ours, because the admins reading it are ours. The dispatcher is
            // told explicitly whose ticket this is: the reply may have been written in OUR
            // admin panel, but the customer must still hear from the store — From name and
            // address, links and shell included (StoreMailBranding).
            $companyName = $store !== null ? ResellerMailIdentity::displayName($store) : $platformName;
            $customerMail = $store !== null ? $dispatcher->onBehalfOfStore($store) : $dispatcher;

            $clientName = $ticket['email'];
            if (!empty($ticket['client_id'])) {
                $client = $this->container->make(ClientRepository::class)->find((int) $ticket['client_id']);
                if ($client) {
                    $clientName = $client['first_name'] . ' ' . $client['last_name'];
                }
            }

            if ($authorType === 'reseller' || $authorType === 'admin') {
                // Tell the customer. 'reseller' was MISSING from this condition, so a
                // store answering its own customer notified nobody — the reply was
                // recorded, the ticket moved to 'answered', and the customer was never
                // told it existed. It is treated exactly as our own answer is, because
                // functionally that is what it is.
                $customerMail->sendTemplate('ticket_reply', $ticket['email'], [
                    'ticket_id' => (string) $ticketId,
                    'ticket_subject' => $ticket['subject'],
                    'client_name' => $clientName,
                    // The reply email is client-facing: white-label any
                    // upstream provider names the staff reply quotes (the
                    // admin-facing notification keeps the original text).
                    'reply_message' => nl2br(e(\CodeVault\Provisioning\WhiteLabel::text((string) $reply['message']))),
                    'company_name' => $companyName,
                ], !empty($ticket['client_id']) ? (int) $ticket['client_id'] : null);
            } elseif ($authorType === 'client') {
                // A customer has written in. On a store's ticket that is the STORE's work,
                // not ours, and mailing every admin about every reseller customer would
                // pull our staff into conversations that are not theirs. We are told only
                // when the store has actually asked for help — which is exactly what the
                // escalation marker records. Platform tickets are unchanged: every
                // customer reply still reaches staff.
                if ($store !== null && ($ticket['escalated_at'] ?? null) === null) {
                    return;
                }

                // Send reply notification to all admins
                $admins = $this->container->make(AdminRepository::class)->all();
                foreach ($admins as $admin) {
                    if (!empty($admin['email'])) {
                        $dispatcher->onBehalfOfPlatform()->sendTemplate('admin_ticket_reply', $admin['email'], [
                            'ticket_id' => (string) $ticketId,
                            'ticket_subject' => $ticket['subject'],
                            'client_name' => $clientName,
                            'reply_message' => nl2br(e($reply['message'])),
                            'company_name' => $platformName,
                        ]);
                    }
                }
            }
        });

        $hooks->register(HookPoints::ORDER_FRAUD_FLAGGED, function (array $payload) {
            $orderId = $payload['orderId'] ?? null;

            if ($orderId === null) {
                return;
            }

            $score = $payload['score'] ?? 0;

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::ORDER_FRAUD_FLAGGED,
                "Order #{$orderId} held for fraud review — score {$score}/100",
                ['orderId' => $orderId, 'score' => $score, 'reasons' => $payload['reasons'] ?? []]
            );
        });

        // A reseller has asked for their money. Payouts are released by hand, so
        // this is the trigger that tells somebody there is a transfer to make —
        // and it is the one notification here that is about money WE owe rather
        // than money owed to us, which is why it does double duty: an email to the
        // admins who can actually release it, plus the usual Slack/webhook fan-out.
        //
        // The email list is DERIVED from the permission that gates the payout
        // queue, not hard-coded to the super admin, so granting the queue to a
        // finance role does not leave them able to pay and never told.
        $hooks->register(HookPoints::RESELLER_PAYOUT_REQUESTED, function (array $payload) {
            $payoutId = $payload['payoutId'] ?? null;

            if ($payoutId === null) {
                return;
            }

            $payout = $this->container->make(\CodeVault\Reseller\ResellerPayoutRepository::class)
                ->find((int) $payoutId);

            if ($payout === null) {
                return;
            }

            $this->container->make(\CodeVault\Reseller\ResellerPayoutNotifier::class)->requested($payout);

            $this->container->make(NotificationDispatcher::class)->dispatch(
                HookPoints::RESELLER_PAYOUT_REQUESTED,
                "Reseller payout request #{$payoutId} — {$payout['amount']} awaiting bank transfer",
                ['payoutId' => $payoutId, 'amount' => $payout['amount'], 'resellerId' => $payout['reseller_id']]
            );
        });
    }

    public function loadRoutes(string ...$routeFiles): void
    {
        /** @var Router $router */
        $router = $this->container->make(Router::class);

        foreach ($routeFiles as $file) {
            $path = $this->basePath . '/routes/' . $file;

            if (is_file($path)) {
                (function (string $__path) use ($router) {
                    require $__path;
                })($path);
            }
        }
    }

    public function handle(Request $request): Response
    {
        if ($this->needsInstallRedirect($request)) {
            return Response::redirect('/install');
        }

        if (is_file($this->basePath('.installed.lock'))) {
            if ($this->systemSuspended() && $request->path() !== '/install') {
                return Response::html('503 System Suspended', 503);
            }

            // Check maintenance mode setting (admin routes /admin* and /login bypass maintenance mode)
            try {
                $settingsRepo = $this->container->make(\CodeVault\Settings\SettingsRepository::class);
                if ($settingsRepo->get('system.maintenance_mode', '0') === '1') {
                    $path = $request->path();
                    if (!str_starts_with($path, '/admin') && !str_starts_with($path, '/login') && !str_starts_with($path, '/assets') && $path !== '/health') {
                        // Themed page when the view layer can render it; a
                        // minimal inline fallback if it cannot (the DB is
                        // down mid-bootstrap, a theme setting is corrupt,
                        // etc). Either way the response is fail-closed —
                        // maintenance mode must never silently let visitors
                        // through because the fancy page failed to build.
                        try {
                            $body = $this->container->make(View::class)->render('errors.maintenance');
                        } catch (\Throwable) {
                            $body = '<!DOCTYPE html><html><head><title>Maintenance Mode</title><style>body{font-family:sans-serif;text-align:center;padding:50px;background:#0f172a;color:#e2e8f0;}h1{color:#f59e0b;}</style></head><body><h1>🛠️ System Maintenance</h1><p>We are currently performing scheduled maintenance. Please check back shortly.</p></body></html>';
                        }

                        return (new Response($body, 530))
                            ->withHeader('Retry-After', '3600')
                            ->withHeader('Cache-Control', 'no-store');
                    }
                }
            } catch (\Throwable) {
                // Ignore errors during bootstrap
            }

            try {
                // run(true): on the boot path one broken migration is logged and
                // skipped rather than aborting the run, because aborting leaves the
                // schema short by that file AND by every migration after it — the
                // cause of several unrelated "Table ... doesn't exist" fatals at
                // once. bin/migrate.php calls run() WITHOUT it, so an operator still
                // gets the error and a non-zero exit.
                $migrator = $this->container->make(Migrator::class);
                $migrator->run(true);

                // Then fill any gap the migrations leave: a table or column a live site
                // never got (a migration that failed on its MySQL and was later rewritten,
                // a file edited after the site ran it). Due once per deploy — when
                // database/schema.php changes — or hourly while a repair keeps failing,
                // so an ordinary request pays one small file read. Forced when the
                // Migrator skipped an "already exists" statement, since a multi-clause
                // ALTER skipped that way may have carried other changes.
                try {
                    $this->container->make(\CodeVault\Database\Schema\SchemaReconciler::class)->reconcileIfDue(
                        $this->basePath('storage/system/schema-reconcile.json'),
                        $migrator->tolerated() !== []
                    );
                } catch (\Throwable $e) {
                    error_log('[CodeVault] schema reconcile failed: ' . $e->getMessage());
                }

                $this->container->make(AddonModuleService::class)->bootActiveAddons();
            } catch (\Throwable $e) {
                // Not fatal on purpose — a boot that throws takes the whole site
                // down, and a database blip must not do that. But it must not be
                // SILENT either: a failed migration is never recorded, so the schema
                // quietly lags the code and whatever needs the new column dies later
                // with an error pointing at a query rather than at the migration.
                // That is exactly how "Unknown column 'i.parent_invoice_id'" reached
                // production with no trace of the failed 0196 anywhere.
                error_log('[CodeVault] boot step failed (migrations/addons): ' . $e->getMessage());
            }
        }

        // Which storefront is this? Resolved from the Host header, but only
        // ever to a store the database already knows about: the locator refuses
        // a custom domain we have not DNS-verified, and returns null for any
        // host that matches nothing — in which case this request is served
        // exactly as it was before storefronts existed. Wrapped because it
        // needs the database, and a storefront lookup must never be the reason
        // a site fails to boot.
        try {
            /** @var CurrentReseller $tenant */
            $tenant = $this->container->make(CurrentReseller::class);
            $match = $this->container->make(ResellerStoreLocator::class)->resolve($request->host());

            if ($match !== null) {
                $tenant->set($match['store'], $match['host']);

                // A suspended store is taken offline rather than falling back to
                // the platform site: serving OUR shop, at OUR prices, on the
                // reseller's own domain would be worse than an outage — their
                // customers would buy from us believing they were buying from
                // the reseller.
                if ($tenant->isSuspended()) {
                    return SecurityHeaders::apply(Response::html('503 Store Unavailable', 503));
                }
            }
        } catch (\Throwable) {
            // No tenant this request; carry on as the platform site.
        }

        /** @var SessionManager $session */
        $session = $this->container->make(SessionManager::class);
        $session->start();

        // External REST API rate limiting — the docs have always advertised
        // "429 Too many requests"; this is what enforces it, for every /api
        // route in one place (authentication alone bounds nothing: a valid
        // key could otherwise scrape install-wide endpoints as fast as the
        // database would answer). Counted per source IP, BEFORE credentials
        // are even looked at, so credential-guessing is bounded too.
        if (str_starts_with($request->path(), '/api')) {
            $limiter = new ApiRateLimiter($this->container->make(\CodeVault\Database::class));

            if ($limiter->hit('ip:' . $request->ip())) {
                return SecurityHeaders::apply(
                    Response::json([
                        'status' => 'error',
                        'message' => 'Rate limit exceeded. Slow down and retry shortly.',
                        'code' => 'RATE_LIMITED',
                    ], 429)->withHeader('Retry-After', (string) ApiRateLimiter::retryAfter())
                );
            }
        }

        if ($this->requiresCsrfCheck($request)) {
            /** @var CsrfToken $csrf */
            $csrf = $this->container->make(CsrfToken::class);

            if (!$csrf->verify($request->input('_token'))) {
                // An AJAX caller (fetch/XHR) can't do anything useful with
                // a 403 HTML body — it tries to JSON.parse it and reports a
                // generic failure. Hand those callers a JSON error with an
                // actionable message (the token goes stale when a session
                // rolls over, which is common on long-lived admin pages
                // like the WHMCS migrator) so the real cause is visible.
                $isAjax = $request->header('X-Requested-With') === 'XMLHttpRequest' || $request->input('ajax') === '1';

                if ($isAjax) {
                    // Pinpoint WHY the check failed so we stop guessing. The
                    // three booleans distinguish the real root causes:
                    //  - cookie_received false  => the browser never stored/
                    //    sent a session cookie (Secure flag over plain HTTP,
                    //    headers-already-sent, blocked cookie) — a fresh
                    //    token can never survive, which is why reloading
                    //    doesn't help.
                    //  - cookie_received true but session_has_token false =>
                    //    the cookie round-trips but the session STORE isn't
                    //    persisting data (broken Redis, unwritable save path).
                    //  - both true but submitted differs => a genuine stale/
                    //    mismatched token (the benign "reload fixes it" case).
                    $submitted = $request->input('_token');
                    $debug = [
                        'submitted_token_present' => is_string($submitted) && $submitted !== '',
                        'session_has_token' => $session->has('_csrf_token'),
                        'cookie_received' => isset($_COOKIE[session_name()]),
                        'session_id_present' => session_id() !== '',
                        'session_save_handler' => (string) ini_get('session.save_handler'),
                    ];

                    return SecurityHeaders::apply(Response::json([
                        'success' => false,
                        'message' => 'Security token expired or invalid — reload this page to get a fresh token, then submit again. (Nothing was changed.)',
                        // Retained for troubleshooting: distinguishes a lost
                        // session cookie (cookie_received=false) from a
                        // non-persisting session store (session_has_token=
                        // false) from a form that simply didn't submit the
                        // token (submitted_token_present=false).
                        'debug' => $debug,
                    ], 403));
                }

                return SecurityHeaders::apply(Response::html('403 Forbidden — invalid or missing CSRF token', 403));
            }
        }

        /** @var Router $router */
        $router = $this->container->make(Router::class);

        // Force existing clients without a Security PIN to set one before
        // accessing the client portal — but not when the session is an
        // admin's own impersonation of the client (ClientController::
        // loginAsClient(), which stamps 'original_admin_id' server-side and
        // only after the admin's own clients.manage permission check — a
        // client session can never set that key itself). An admin doing
        // "Login as Client" for support has no business choosing a
        // recovery PIN on the client's behalf; that secret only means
        // anything if the client themselves is the one who set it.
        $path = $request->path();

        // STRICT RESELLER ISOLATION: a reseller's customer is never opened from the
        // admin's client pages — /admin/clients/{id}[/...] for one goes to the
        // reseller's page instead (StoreCustomerAdminRedirect).
        if (\CodeVault\Reseller\StoreCustomerAdminRedirect::clientIdIn($path) !== null) {
            try {
                $storeCustomerTarget = $this->container->make(\CodeVault\Reseller\StoreCustomerAdminRedirect::class)->targetFor($path);
            } catch (\Throwable) {
                $storeCustomerTarget = null;
            }

            if ($storeCustomerTarget !== null) {
                return SecurityHeaders::apply(Response::redirect($storeCustomerTarget));
            }
        }

        // TWO TIERS OF RESELLERS, NEVER THREE: a customer of a sub-reseller's store may
        // not resell, so the whole Reseller area refuses them (ResellerEligibility).
        if (\CodeVault\Reseller\ResellerEligibility::isResellerAreaPath($path) && (int) $session->get('client_id', 0) > 0) {
            try {
                $resellerAreaClient = $this->container->make(\CodeVault\Clients\ClientAuthGuard::class)->currentClient();
                $resellerAreaAllowed = $resellerAreaClient === null
                    || $this->container->make(\CodeVault\Reseller\ResellerEligibility::class)->canResell($resellerAreaClient);
            } catch (\Throwable) {
                $resellerAreaAllowed = true;
            }

            if (!$resellerAreaAllowed) {
                return SecurityHeaders::apply(Response::html(
                    '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Not available</title>'
                    . '<div style="font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;">'
                    . '<h1 style="font-size:1.25rem;">The reseller programme is not available on this account</h1>'
                    . '<p>Your account is with a provider who is itself a reseller, and their customers cannot open reseller accounts. '
                    . 'You can still order and manage your own services.</p>'
                    . '<p><a href="/client/dashboard">Back to your dashboard</a></p></div>',
                    403
                ));
            }
        }

        // Signed in on a customer's behalf through a one-time link (a reseller for its
        // customer, or an admin): same reasoning as original_admin_id below for the
        // PIN, and a reseller additionally may not touch what would take the account
        // from the customer (ClientImpersonation::restrictedForReseller()).
        $impersonation = \CodeVault\Clients\ClientImpersonation::activeIn(
            $session->get(\CodeVault\Clients\ClientImpersonation::SESSION_KEY),
            $session->get('client_id')
        );

        if ($impersonation !== null
            && ($impersonation['actor_type'] ?? '') === 'reseller'
            && \CodeVault\Clients\ClientImpersonation::restrictedForReseller($request->method(), $path)
        ) {
            return SecurityHeaders::apply(Response::html(
                '<!doctype html><meta charset="utf-8"><title>Not available</title>'
                . '<div style="font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;">'
                . '<h1 style="font-size:1.25rem;">Not available while signed in for the customer</h1>'
                . '<p>Passwords, security settings, saved cards, the login email and privacy requests can only be '
                . 'changed by the customer. You can send them a password-reset email from their page in your reseller area.</p>'
                . '<p><a href="/client/dashboard">Back to the account</a> &middot; <a href="/client/impersonate/end">Return to your reseller area</a></p></div>',
                403
            ));
        }

        if (str_starts_with($path, '/client') && !str_starts_with($path, '/client/login') && !str_starts_with($path, '/client/logout') && !str_starts_with($path, '/client/register') && !str_starts_with($path, '/client/recover-pin') && !str_starts_with($path, '/client/set-pin') && !str_starts_with($path, '/client/impersonate') && !$session->has('original_admin_id') && $impersonation === null) {
            /** @var \CodeVault\Clients\ClientAuthGuard $clientGuard */
            $clientGuard = $this->container->make(\CodeVault\Clients\ClientAuthGuard::class);
            $currentClient = $clientGuard->currentClient();
            if ($currentClient !== null && empty($currentClient['security_pin_hash'])) {
                return SecurityHeaders::apply(Response::redirect('/client/set-pin'));
            }
        }

        // Last-resort handler: an uncaught failure (a database write refused
        // because the server is in InnoDB forced-recovery mode, a MySQL
        // outage, any unforeseen fatal) used to escape as a raw PHP fatal —
        // a blank page or a bare stack trace for the visitor, and just the
        // exception text in the log. It is logged here in full and the
        // visitor gets a calm, honest "try again shortly" page instead.
        // error_log keeps the complete class + message so the weekly health
        // report still sees the underlying cause verbatim.
        try {
            return SecurityHeaders::apply($router->dispatch($request));
        } catch (\Throwable $e) {
            error_log('[CodeVault] Unhandled exception serving ' . $request->method() . ' ' . $request->path()
                . ': ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());

            return SecurityHeaders::apply(Response::html(
                '<!doctype html><meta charset="utf-8"><title>Temporarily unavailable</title>'
                . '<div style="font-family:system-ui,sans-serif;max-width:36rem;margin:6rem auto;padding:0 1.5rem;text-align:center;">'
                . '<h1 style="font-size:1.4rem;">We&rsquo;re having technical difficulties</h1>'
                . '<p style="color:#475569;">This could not be completed right now — the service is temporarily unavailable.'
                . ' Please try again in a few minutes. If it keeps failing, our team is already on it.</p>'
                . '<p style="color:#94a3b8;font-size:.85rem;">Reference: ' . htmlspecialchars((string) time(), ENT_QUOTES) . '</p></div>',
                503
            ));
        }
    }

    /**
     * Fail-closed double-submit CSRF check (blueprint R11): every
     * state-changing request needs a `_token` field matching the
     * session's CsrfToken, checked before the request ever reaches a
     * route handler. SameSite=Lax cookies (SessionManager) already block
     * the primary CSRF vector in modern browsers — this is the fallback
     * for older browsers and edge cases (subdomain takeover, etc.) that
     * SameSite alone doesn't cover.
     *
     * Exempt: /api/* authenticates via a Bearer token (ApiAuthenticator),
     * not the ambient session cookie, so there's no session credential to
     * forge; /install/* runs before any account exists for an attacker to
     * act as; /pay/*\/webhook is called directly by the payment gateway's
     * own servers (Paystack/Flutterwave), which never have our session
     * cookie or CSRF token — PaymentCallbackController::webhook() verifies
     * each provider's own HMAC/shared-secret signature instead, which is
     * that route's actual anti-forgery protection.
     */
    private function requiresCsrfCheck(Request $request): bool
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'DELETE'], true)) {
            return false;
        }

        $path = $request->path();

        if ($path === '/api' || str_starts_with($path, '/api/')) {
            return false;
        }

        if ($path === '/install' || str_starts_with($path, '/install/')) {
            return false;
        }

        if (str_starts_with($path, '/pay/') && str_ends_with($path, '/webhook')) {
            return false;
        }

        return true;
    }

    /**
     * Install-redirect gate (ported from DGV7.11's `bc-connect.php`
     * pattern, blueprint §5): anything outside /install or /assets is
     * bounced to the installer until `.installed.lock` exists.
     */
    private function needsInstallRedirect(Request $request): bool
    {
        if (is_file($this->basePath('.installed.lock'))) {
            return false;
        }

        $path = $request->path();

        return $path !== '/install' && !str_starts_with($path, '/install/') && !str_starts_with($path, '/assets/');
    }

    /**
     * Cheap, DB-free check so the kill-switch works even if the database
     * is unreachable — a file existence check, not an IntegrityManager::check() call.
     */
    private function systemSuspended(): bool
    {
        return is_file($this->basePath('storage/system/.integrity.lock'));
    }

    public function basePath(string $path = ''): string
    {
        return $path === '' ? $this->basePath : $this->basePath . '/' . ltrim($path, '/');
    }
}
