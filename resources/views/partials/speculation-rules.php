<?php

use CodeVault\Security\SecurityHeaders;

/**
 * Speculation Rules — site-wide instant navigation.
 *
 * Emits a <script type="speculationrules"> document rule: the browser
 * prefetches internal links when the pointer rests on them (moderate
 * eagerness) and PRERENDERS the destination in a hidden tab, so clicking
 * paints the next page in ~0 ms — "speed of light" navigation.
 *
 * Why this and not a fetch-and-swap (InstantClick/pjax) implementation:
 * prerendering is a REAL browser navigation. Every fetched page carries its
 * own CSP with a FRESH per-request script nonce (SecurityHeaders::nonce()
 * generates a new random nonce per response), its own session/cookies, its
 * own CSRF tokens, its own scripts and lifecycle — everything the app
 * already does on a normal page load, handled natively. A JS document swap
 * would run the swapped-in markup under the ORIGINAL page's CSP, where the
 * new page's nonce does not match and every nonce'd inline script silently
 * dies; prerender has none of those problems, and browsers without support
 * (Firefox, older Safari) simply ignore this tag and navigate as usual —
 * strictly progressive enhancement.
 *
 * Side-effectful URLs are excluded: prerendering EXECUTES the GET, so
 * payment callbacks (which run server-side verification), logouts, file
 * downloads/PDFs/proofs, exports and the API are deliberately never
 * speculated.
 */
$speculationExclusions = [
    // Authentication state changes (a prerendered logout would log the user
    // out of an account they never chose to leave).
    '/logout', '/client/logout', '/admin/logout', '*/logout',
    // Payment flows: the callback runs gateway verification and records
    // money; the init endpoints create gateway invoices. Never speculate.
    '/pay/*', '*/pay/*',
    // File streams: PDFs, downloads, crypto-payment proofs, data exports.
    '*/pdf', '*/pdf?*', '*/download', '*/download/*', '*/downloads/*',
    '*/proof', '*/proof/*', '*/export', '*/export/*',
    // Machine surface: the public API and email-open tracking pixels.
    '/api/*', '*/track/*',
];
$speculationRules = [
    'prefetch' => [[
        'source' => 'document',
        'where' => ['href_matches' => '/*'],
        'eagerness' => 'moderate',
        'not' => ['href_matches' => $speculationExclusions],
    ]],
    'prerender' => [[
        'source' => 'document',
        'where' => ['href_matches' => '/*'],
        'eagerness' => 'moderate',
        'not' => ['href_matches' => $speculationExclusions],
    ]],
];
?>
<script type="speculationrules" nonce="<?= SecurityHeaders::nonce() ?>">
<?= json_encode($speculationRules, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>
</script>
