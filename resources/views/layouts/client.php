<?php
/** @var CodeVault\View $view */
/** @var string $title */
/** @var string $content */
/** @var string|null $canonicalUrl */
/** @var string|null $metaDescription */
/** @var array<int, array<string, mixed>> $jsonLd */
/** @var array<int, array<string, mixed>>|null $currencies */
/** @var array<string, mixed>|null $selectedCurrency */
/** @var CodeVault\Localization\Translation|null $t */
/** @var array<int, array<string, mixed>>|null $languages */
/** @var array{brandName: string, logoUrl: ?string, primaryColor: string, primaryColorDark: string}|null $theme */
$canonicalUrl ??= null;
$metaDescription ??= null;
$jsonLd ??= [];
$currencies ??= null;
$selectedCurrency ??= null;
$t ??= null;
$languages ??= null;
$theme ??= ['brandName' => 'CodeVault', 'logoUrl' => null, 'primaryColor' => '#2f6fed', 'primaryColorDark' => '#26569c'];

// A reseller's website gets the storefront chrome — premium header with the
// SERVICES menu, page banner, four-column footer — instead of the platform's
// client-area bar. Decided by the host that matched (CurrentReseller), never by
// anything the visitor sends. $storefrontStore can be passed to force it (tests).
$storefrontHome ??= false;
$storefrontStore ??= current_storefront();
$isStorefront = is_array($storefrontStore);
// The MAIN website wears the same premium chrome (Admin → Theme → Website design,
// on by default), with the platform's own extras switched on by `platform => true`
// below. Never on a store: $platformPremium is forced false whenever a store matched.
$platformPremium = !$isStorefront && (bool) ($platformPremium ?? platform_premium_site());
$premiumChrome = $isStorefront || $platformPremium;
$storefrontPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
// The reseller control panel gets its own modern skin, scoped to one class on <main>
// so nothing outside /client/reseller changes.
$resellerPanel = \CodeVault\Reseller\ResellerEligibility::isResellerAreaPath($storefrontPath);
// The client area keeps its own page headings; the public pages and the sign-in
// pages get the storefront's title banner.
// Pages that open with their own full-width hero (the Free Reseller landing and
// welcome pages) skip it; a controller can also pass pageBanner => false.
$pageBanner ??= null;
$storefrontBanner = $premiumChrome && !$storefrontHome && $pageBanner !== false
    && !in_array(rtrim($storefrontPath, '/'), ['/free-reseller', '/free-reseller/welcome'], true) && (
    !str_starts_with($storefrontPath, '/client/')
    || in_array(rtrim($storefrontPath, '/'), ['/client/login', '/client/register', '/client/forgot-password', '/client/reset-password'], true)
);
?>
<!doctype html>
<html lang="<?= e($t?->code() ?? 'en') ?>" dir="<?= e($t?->dir() ?? 'ltr') ?>" data-skin="client">
<head>
    <meta charset="utf-8">
    <!-- Without this, a phone renders the page at a ~980px virtual viewport and
         scales it down: every CSS media query below that width never matches,
         so the whole client area shows its desktop layout shrunk to fit. The
         admin and installer layouts have always carried this; the client one
         did not. -->
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= $view->partial('partials.speculation-rules') ?>
    <?php
    // Was a str_replace list of exact "CodeVault " prefixes, which missed a
    // bare 'CodeVault' title — the client login and register pages pass
    // exactly that, so their tabs read "CodeVault — Brand". page_title()
    // substitutes the brand for the product name wherever it appears.
    ?>
    <title><?php
        echo e(page_title($title ?? null, $theme['brandName'] ?? null));
    ?></title>
    <?php if (!empty($theme['faviconUrl'])): ?>
        <link rel="icon" href="<?= e($theme['faviconUrl']) ?>">
    <?php endif; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@600;700;800&family=Inter:wght@400;600&family=JetBrains+Mono:wght@600&display=swap" rel="stylesheet">
    <script src="/assets/js/theme-init.js"></script>
    <?php if ($metaDescription !== null): ?>
        <meta name="description" content="<?= e($metaDescription) ?>">
    <?php endif; ?>
    <?php if ($canonicalUrl !== null): ?>
        <link rel="canonical" href="<?= e($canonicalUrl) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/components.css">
    <?php if ($t?->isRtl()): ?>
        <link rel="stylesheet" href="/assets/css/rtl.css">
    <?php endif; ?>
    <style>:root { --cv-color-brand-500: <?= e($theme['primaryColor']) ?>; --cv-color-brand-600: <?= e($theme['primaryColorDark']) ?>; }</style>
    <?php if ($premiumChrome): ?>
        <link rel="stylesheet" href="<?= asset('assets/css/storefront.css') ?>">
        <script src="<?= asset('assets/js/storefront.js') ?>" defer></script>
    <?php endif; ?>
    <?php if ($platformPremium): ?>
        <link rel="stylesheet" href="<?= asset('assets/css/platform.css') ?>">
    <?php endif; ?>
    <?php foreach ($jsonLd as $schema): ?>
        <script type="application/ld+json"><?= json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
    <?php endforeach; ?>
    <?php if ($resellerPanel): ?>
        <link rel="stylesheet" href="<?= asset('assets/css/reseller.css') ?>">
    <?php endif; ?>
    <script src="<?= asset('assets/js/app.js') ?>" defer></script>
</head>
<body data-skin="client"<?= $premiumChrome ? ' class="sf' . ($platformPremium ? ' sf--platform' : '') . ($storefrontHome ? ' sf--home' : '') . '"' : '' ?>>
<?= $view->partial('partials.promo-banner') ?>
<?php
// Signed in on the customer's behalf through a one-time link (ClientImpersonation) —
// a reseller for its customer, or an admin on a store's website. Always visible, so
// nobody forgets whose account they are in.
$cvImpersonation = \CodeVault\Clients\ClientImpersonation::activeIn(
    $_SESSION[\CodeVault\Clients\ClientImpersonation::SESSION_KEY] ?? null,
    $_SESSION['client_id'] ?? null
);
?>
<?php if ($cvImpersonation !== null): ?>
    <div class="cv-no-print" role="status" style="background:#7c3aed;color:#ffffff;padding:var(--cv-space-2) var(--cv-space-6);display:flex;flex-wrap:wrap;gap:var(--cv-space-2);justify-content:space-between;align-items:center;font-size:var(--cv-text-sm);font-weight:600;z-index:9999;position:relative;">
        <span>👤 You are viewing <strong><?= e((string) ($cvImpersonation['client_name'] ?? 'this customer')) ?></strong>'s account
            as <?= e((string) ($cvImpersonation['actor_label'] ?? '')) ?>.
            <?php if (($cvImpersonation['actor_type'] ?? '') === 'reseller'): ?>
                <span style="font-weight:400;opacity:.9;">Password, security and saved-card settings are left to the customer.</span>
            <?php endif; ?>
        </span>
        <a href="/client/impersonate/end" style="color:#ffffff;text-decoration:underline;font-weight:700;">
            <?= ($cvImpersonation['actor_type'] ?? '') === 'admin' ? 'Return to Admin Panel' : 'Return to your reseller area' ?> &rarr;
        </a>
    </div>
<?php elseif (!empty($_SESSION['original_admin_id'])): ?>
    <div class="cv-no-print" style="background:var(--cv-color-brand-500);color:#ffffff;padding:var(--cv-space-2) var(--cv-space-6);display:flex;justify-content:space-between;align-items:center;font-size:var(--cv-text-sm);font-weight:600;z-index:9999;position:relative;">
        <span>👤 You are logged in as a client.</span>
        <a href="/client/return-to-admin" style="color:#ffffff;text-decoration:underline;font-weight:700;">Return to Admin Panel &rarr;</a>
    </div>
<?php endif; ?>
<?php if ($platformPremium): ?>
    <?php // The platform's own marketing: only ever on the main website. ?>
    <?= $view->partial('partials.free-reseller-strip') ?>
<?php endif; ?>
<?php if ($premiumChrome): ?>
    <?= $view->partial('partials.storefront-header', [
        'platform' => $platformPremium,
        'store' => $storefrontStore,
        'home' => $storefrontHome,
        'currencies' => $currencies,
        'selectedCurrency' => $selectedCurrency,
        't' => $t,
        'languages' => $languages,
        'theme' => $theme,
    ]) ?>
    <?php if ($storefrontBanner): ?>
        <?= $view->partial('partials.storefront-page-banner', ['title' => $title ?? null, 'breadcrumbs' => $breadcrumbs ?? null]) ?>
    <?php endif; ?>
    <main class="cv-shell__main sf-main<?= $storefrontHome ? ' sf-main--home' : '' ?><?= $resellerPanel ? ' rs-panel' : '' ?>">
        <?php // "We can't email you" — main website's client area only, never on a store. ?>
        <?= $isStorefront ? '' : $view->partial('partials.invalid-email-notice') ?>
        <?= $content ?>
    </main>
    <?= $view->partial('partials.storefront-footer', ['store' => $storefrontStore, 't' => $t, 'theme' => $theme, 'platform' => $platformPremium]) ?>
<?php else: ?>
<?php // The platform's own marketing: only ever in this (main website) branch. ?>
<?= $view->partial('partials.free-reseller-strip') ?>
<?= $view->partial('partials.header', [
    'title' => $title ?? $theme['brandName'],
    'currencies' => $currencies,
    'selectedCurrency' => $selectedCurrency,
    't' => $t,
    'languages' => $languages,
    'theme' => $theme,
]) ?>
<main class="cv-shell__main<?= $resellerPanel ? ' rs-panel' : '' ?>">
    <?= $view->partial('partials.invalid-email-notice') ?>
    <?= $content ?>
</main>
<?= $view->partial('partials.footer', ['t' => $t, 'theme' => $theme]) ?>
<?php endif; ?>
<?php
// Which chat this page gets is a decision, not an include: a host that matched a
// store must show the STORE's chat and never the platform's. That rule lives in
// one partial rather than here, because the admin layout includes the platform's
// widget directly and the two must not drift.
?>
<?= $view->partial('partials.live-chat') ?>
</body>
</html>
