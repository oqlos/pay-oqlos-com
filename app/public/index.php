<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/pay-oqlos-com-app/lib')
    ? dirname(__DIR__) . '/pay-oqlos-com-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';
require_once $libDir . '/ChannelStore.php';
require_once $libDir . '/ChannelRenderer.php';

use Onitok\Channel\ChannelAuth;
use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRenderer;
use Onitok\Channel\ChannelStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$cfg = ChannelConfig::load();
$actor = ChannelAuth::actor($cfg);
if ($actor === null) {
    http_response_code(401);
    echo ChannelRenderer::renderLoginGate($cfg);
    exit;
}
$store = new ChannelStore((string)$cfg['db_path']);
echo ChannelRenderer::renderPortal($cfg, $actor, ChannelConfig::plans(), $store->listByCustomer((string)$actor['email']), ChannelAuth::csrfToken());
