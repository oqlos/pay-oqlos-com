<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/pay-oqlos-com-app/lib')
    ? dirname(__DIR__) . '/pay-oqlos-com-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';

use Onitok\Channel\ChannelAuth;
use Onitok\Channel\ChannelConfig;

try {
    $cfg = ChannelConfig::load();
    $dest = ChannelAuth::handleCallback($cfg, $_GET);
    header('Location: ' . $dest, true, 302);
    exit;
} catch (\Throwable $e) {
    http_response_code(403);
    echo 'Auth error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
