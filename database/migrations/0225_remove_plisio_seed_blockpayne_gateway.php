<?php

declare(strict_types=1);

// BlockPayne replaces Plisio as the automated cryptocurrency gateway.
//
// Plisio is being removed from the platform entirely — its gateway module,
// kernel registration, views and fee schedule are gone — so the row it was
// configured in must go too: any admin-saved API key for a removed provider
// would otherwise linger in the database. BlockPayne is seeded in the same
// disabled-by-default way the other gateways are; the admin fills in the
// API key, webhook secret and checkout rail on its card and enables it.
return [
    'up' => [
        "DELETE FROM payment_gateways WHERE slug = 'plisio'",
        "INSERT INTO payment_gateways (slug, name, config, is_enabled, sort_order, created_at, updated_at) VALUES ('blockpayne', 'BlockPayne Crypto', NULL, 0, 4, NOW(), NOW())",
    ],
];
