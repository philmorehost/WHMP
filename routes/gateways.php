<?php

declare(strict_types=1);

use CodeVault\Billing\GatewayController;

/** @var CodeVault\Router $router */

$router->get('/admin/gateways', [GatewayController::class, 'index']);
$router->post('/admin/gateways/{slug}/toggle', [GatewayController::class, 'toggle']);
$router->post('/admin/gateways/{slug}/toggle-reseller', [GatewayController::class, 'toggleReseller']);
$router->post('/admin/gateways/{slug}/config', [GatewayController::class, 'updateConfig']);
// BlockPayne coin-list re-sync ("⟳ Sync coin lists now") — reports the exact
// per-endpoint failure reason when a sync comes back empty.
$router->post('/admin/gateways/{slug}/sync', [GatewayController::class, 'sync']);
