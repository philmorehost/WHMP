<?php

declare(strict_types=1);

namespace CodeVault\Security;

use CodeVault\Response;

/**
 * Baseline security headers applied to every response (blueprint §5
 * security hardening). script-src has no 'unsafe-inline' — every inline
 * onclick/onchange/onsubmit in the view layer was moved to
 * public/assets/js/app.js's event-delegation listeners specifically so
 * this could be locked down. style-src keeps 'unsafe-inline' for the
 * per-request theme-color <style> block (blueprint §5 theme system) —
 * CSS injection is a materially smaller attack surface than script
 * injection, so that's a deliberate, narrower trade-off than script-src.
 */
final class SecurityHeaders
{
    private static ?string $nonce = null;

    /**
     * Whether the Tawk.To live-chat widget may load on this response.
     *
     * Only set when the tawk-to addon is active AND a widget code is saved
     * AND the current page is in its target list (partials/tawk-widget.php).
     * When true, script/connect sources for tawk.to are added to the CSP so
     * the embed — an inline <script> that injects a loader from
     * https://embed.tawk.to and talks to *.tawk.to over WebSocket — is
     * allowed to run. Set from the widget partial, which renders before
     * SecurityHeaders::apply() is called in Kernel::handle().
     */
    private static bool $allowTawkTo = false;

    public static function setAllowTawkTo(bool $allowed): void
    {
        self::$allowTawkTo = $allowed;
    }

    /**
     * Per-request nonce for the app's own inline <script> blocks.
     *
     * Ten views still carried inline scripts (ticket filters, the invoice
     * grid/list toggle, the domain spinner, mass-pay button state). With
     * script-src 'self' and no 'unsafe-inline' the browser silently refused to
     * run any of them, so those controls did nothing at all — the failure mode
     * that made the product-details accordion and the TLD bulk-add buttons
     * look unimplemented.
     *
     * A nonce fixes them without weakening anything: it is generated fresh per
     * response and an injected script can't carry a value it cannot predict.
     * That is strictly safer than 'unsafe-inline', which would re-enable every
     * injected script — the thing this class exists to prevent.
     *
     * Inline event handler attributes (onclick=, onchange=) are NOT covered by
     * a nonce under CSP; those still have to move to app.js.
     */
    public static function nonce(): string
    {
        return self::$nonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Stamp the per-response nonce onto inline `<script>` tags.
     *
     * `script-src` carries no 'unsafe-inline', so a script we emit ourselves does
     * not run unless it carries the nonce. Only tags with NO `src` are touched:
     * external scripts are allowed by origin instead, and a nonce on one would
     * mean nothing. A tag that already has a nonce is left alone, so this is safe
     * to apply to markup that has been through it before.
     *
     * Shared rather than repeated because it is the same rule for every widget the
     * application embeds itself, and a second copy of a security regex is a copy
     * that eventually stops matching the first.
     */
    public static function stampInlineScripts(string $html): string
    {
        return (string) preg_replace(
            '/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)([^>]*)>/i',
            '<script$1 nonce="' . self::nonce() . '">',
            $html
        );
    }

    public static function apply(Response $response): Response
    {
        // merchant.payhub.com.ng is allowed as a script/frame/connect
        // source so PayHub's inline checkout can load and run its popup.
        // script-src deliberately does NOT carry 'unsafe-inline': the
        // PayHub integration lives in app.js behind a [data-payhub-pay]
        // delegated listener precisely so this stays locked down —
        // re-adding it would silently re-enable every injected inline
        // script across the app, which is what this class exists to stop.
        //
        // blockpayne.payhub.com.ng serves BlockPayne's crypto inline.js the
        // same way: the SDK is injected on demand by app.js behind a
        // [data-blockpayne-pay] button, its modal is an iframe on that
        // origin, and neither origin ever earns 'unsafe-inline'.
        //
        // Tawk.To (the tawk-to addon's live-chat widget) is allowed only
        // when the addon is actively rendering a widget on this page — the
        // inline embed is nonce-stamped by the widget partial and the loader
        // script + websocket origins are appended here. Off by default so a
        // deactivated addon doesn't widen the surface at all.
        $scriptSrc = "'self' 'nonce-" . self::nonce() . "' https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng";
        $connectSrc = "'self' https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng";
        // Google Fonts is loaded by every layout (client/admin/installer,
        // via <link preconnect> + stylesheet) and the 404 page. The
        // stylesheet comes from fonts.googleapis.com (style-src), the font
        // files from fonts.gstatic.com (font-src), and the <link
        // rel="preconnect"> hints need both origins in connect-src or the
        // browser won't open the early connection.
        $styleSrc = "'self' 'unsafe-inline' https://fonts.googleapis.com";
        $fontSrc = "'self' https://fonts.gstatic.com";
        $connectSrc .= " https://fonts.googleapis.com https://fonts.gstatic.com";

        if (self::$allowTawkTo) {
            $scriptSrc .= " https://embed.tawk.to https://*.tawk.to";
            $connectSrc .= " https://*.tawk.to wss://*.tawk.to";
            // The widget's stylesheets and icon fonts are served from
            // embed.tawk.to. Without them in style-src/font-src the bubble
            // renders unstyled — i.e. invisible — which is exactly the
            // "widget doesn't show" report.
            $styleSrc .= " https://embed.tawk.to https://*.tawk.to";
            $fontSrc .= " https://embed.tawk.to https://*.tawk.to";
        }

        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'self'; script-src {$scriptSrc}; style-src {$styleSrc}; "
                . "img-src 'self' data: https:; font-src {$fontSrc}; connect-src {$connectSrc}; "
                . "frame-src 'self' https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https:"
            );
    }
}
