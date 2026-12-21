<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/pay-oqlos-com-app/lib')
    ? dirname(__DIR__) . '/pay-oqlos-com-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';
require_once $libDir . '/ChannelRouterClient.php';
require_once $libDir . '/ChannelStore.php';
require_once $libDir . '/ChannelRenderer.php';

use Onitok\Channel\ChannelAuth;
use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRenderer;
use Onitok\Channel\ChannelRouterClient;
use Onitok\Channel\ChannelStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; form-action 'self' https://personauth.com; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");

$cfg = ChannelConfig::load();
$actor = ChannelAuth::actor($cfg);
if ($actor === null) {
    http_response_code(401);
    echo ChannelRenderer::renderLoginGate($cfg, ChannelAuth::sanitizeHandoff($_GET));
    exit;
}
$store = new ChannelStore((string)$cfg['db_path']);
$live = ChannelRouterClient::fetchLivePlans($cfg);
echo ChannelRenderer::renderPortal($cfg, $actor, $live['plans'], $store->listByCustomer((string)$actor['email']), ChannelAuth::csrfToken());
