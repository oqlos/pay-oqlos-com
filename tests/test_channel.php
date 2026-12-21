<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/ChannelConfig.php';
require_once dirname(__DIR__) . '/app/lib/ChannelAuth.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRouterClient.php';
require_once dirname(__DIR__) . '/app/lib/ChannelStore.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRenderer.php';

use Onitok\Channel\ChannelAuth;
use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRenderer;
use Onitok\Channel\ChannelRouterClient;
use Onitok\Channel\ChannelStore;

function assertCh(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$routerRepo = '/home/tom/github/prototypowanie/api-prototypowanie-pl';
$tmp = sys_get_temp_dir() . '/pay-oqlos-com-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    // 1. Auth gate renderer test (XSS + PersonAuth CTA)
    $cfg = ChannelConfig::load();
    $gateHtml = ChannelRenderer::renderLoginGate($cfg);
    assertCh(str_contains($gateHtml, '/api.php?op=auth/login'), 'login gate links to PersonAuth');
    $portalHtml = ChannelRenderer::renderPortal($cfg, ['email' => 'buyer@example.pl'], ChannelConfig::plans(), [], 'csrf');
    assertCh(str_contains($portalHtml, 'id="lookupVatBtn"') && str_contains($portalHtml, 'id="vatStatus"') && str_contains($portalHtml, 'id="nameIn"') && str_contains($portalHtml, 'id="addrIn"') && str_contains($portalHtml, 'IE — Irlandia'), 'portal UI includes VAT autocomplete and full EU countries');

    // 2. Geo fallback routing rules (PL / DE VAT-UE / US)
    $pl = ChannelRouterClient::localGeoFallback('PL', 'subscription', 'PLN', '5250001009');
    $de = ChannelRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
    $us = ChannelRouterClient::localGeoFallback('US', 'payment', 'USD', '');
    assertCh($pl['region'] === 'PL' && $pl['vat_bps'] === 2300 && $pl['provider_order'][0] === 'stripe', 'PL sub routes via stripe/P24 with 23%');
    assertCh($de['region'] === 'EU' && $de['vat_bps'] === 0, 'DE VAT-UE 0% Reverse Charge');
    assertCh($us['region'] === 'GLOBAL' && $us['vat_bps'] === 0, 'US export 0%');

    // 3. Spin up local api.prototypowanie.pl + this channel server and verify 401 gate + live routing
    $secret = 'ch_secret_' . bin2hex(random_bytes(6));
    $routerCfgFile = $tmp . '/router.config.php';
    $routerDbFile = $tmp . '/router.sqlite';
    $chCfgFile = $tmp . '/channel.config.php';
    $chDbFile = $tmp . '/channel.sqlite';
    $routerPort = 18981;
    $chPort = 18982;

    file_put_contents($routerCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$routerPort}",
        'db_path' => $routerDbFile,
        'routing_rules_file' => $routerRepo . '/config/routing.rules.json',
        'channels_registry_file' => $routerRepo . '/config/channels.registry.json',
        'company_db_path' => $tmp . '/router-company.sqlite',
        'channels' => [ChannelConfig::CHANNEL_ID => ['secret' => $secret, 'domain' => ChannelConfig::DOMAIN]],
        'providers' => ['bank_transfer' => ['enabled' => true], 'sandbox' => ['enabled' => true]],
    ], true) . ";\n");

    file_put_contents($chCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$chPort}",
        'router_api_url' => "http://127.0.0.1:{$routerPort}",
        'channel_secret' => $secret,
        'db_path' => $chDbFile,
        'allow_loopback' => true,
    ], true) . ";\n");

    $pidR = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_ROUTER_LIB_DIR=%s PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($routerRepo . '/app/lib'), escapeshellarg($routerCfgFile), escapeshellarg($routerDbFile), $routerPort, escapeshellarg($routerRepo . '/app/public')
    )));
    $pidC = (int)trim((string)shell_exec(sprintf(
        'PAY_CHANNEL_LIB_DIR=%s PAY_CHANNEL_CONFIG=%s PAY_CHANNEL_DB=%s PAY_CHANNEL_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg(dirname(__DIR__) . '/app/lib'), escapeshellarg($chCfgFile), escapeshellarg($chDbFile), $chPort, escapeshellarg(dirname(__DIR__) . '/app/public')
    )));

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $hr = @file_get_contents("http://127.0.0.1:{$routerPort}/api.php?op=healthz");
            $hc = @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=healthz");
            if (is_string($hr) && str_contains($hr, 'api-prototypowanie-pl') && is_string($hc) && str_contains($hc, ChannelConfig::CHANNEL_ID)) {
                $ready = true;
                break;
            }
        }
        assertCh($ready, 'router and channel servers started');

        $ctx401 = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents("http://127.0.0.1:{$chPort}/", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET / returns 401');
        $hasCsp = false;
        foreach ($http_response_header ?? [] as $hdr) {
            if (stripos($hdr, 'Content-Security-Policy:') === 0 && str_contains($hdr, "default-src 'self'")) {
                $hasCsp = true;
                break;
            }
        }
        assertCh($hasCsp, 'GET / sets strict Content-Security-Policy header');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=plans", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=plans returns 401');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=company/lookup&nip=5252344078", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=company/lookup returns 401');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=auth/login", false, $ctx401);
        $loc = '';
        foreach ($http_response_header ?? [] as $hdr) {
            if (stripos($hdr, 'Location:') === 0) {
                $loc = trim(substr($hdr, 9));
            }
        }
        assertCh(str_contains($loc, 'https://personauth.com/oauth/authorize') && str_contains($loc, 'client_id=' . ChannelConfig::CHANNEL_ID), 'auth/login redirects to PersonAuth with channel client_id');

        putenv("PAY_CHANNEL_CONFIG={$chCfgFile}");
        putenv("PAY_CHANNEL_DB={$chDbFile}");
        $loadedCfg = ChannelConfig::load();
        $plans = ChannelConfig::plans();
        $routed = ChannelRouterClient::resolveAndCreateIntent($loadedCfg, [
            'external_order_id' => 'ch_test_001',
            'mode' => $plans[0]['mode'],
            'billing_interval' => $plans[0]['interval'],
            'plan_id' => $plans[0]['id'],
            'plan_name' => $plans[0]['name'],
            'currency' => $plans[0]['currency'],
            'amount_minor' => (int)$plans[0]['net_minor'],
            'vat_minor' => (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'gross_minor' => (int)$plans[0]['net_minor'] + (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'buyer_email' => 'customer@example.pl',
            'buyer_country' => 'PL',
        ]);
        assertCh($routed['routing_source'] === 'api.prototypowanie.pl' && !empty($routed['intent']['id']), 'channel routed intent to api.prototypowanie.pl');

        $badNipErr = 0;
        try {
            ChannelRouterClient::lookupCompany($loadedCfg, '1234567890', 'PL');
        } catch (\RuntimeException $e) {
            $badNipErr = $e->getCode();
        }
        assertCh($badNipErr === 422, 'invalid NIP rejected with 422 from central router');

        $portalHtml = ChannelRenderer::renderPortal($loadedCfg, ['email' => 'customer@example.pl'], $plans, [], 'csrf_tok');
        assertCh(str_contains($portalHtml, 'id="intentNote"') && str_contains($portalHtml, 'URLSearchParams'), 'portal renders incoming intent handoff banner and plan selector');

        $handoff = ChannelAuth::sanitizeHandoff([
            'plan' => 'oqlos-pro',
            'intent' => 'rpay_11223344556677889900aabb',
            'order' => 'ord_aabbccddeeff00112233',
        ]);
        assertCh(
            count($handoff) === 3
            && ChannelAuth::buildReturnPath($handoff) === '/?plan=oqlos-pro&intent=rpay_11223344556677889900aabb&order=ord_aabbccddeeff00112233',
            'sanitizeHandoff & buildReturnPath accept valid plan, intent, order'
        );
        $badHandoff = ChannelAuth::sanitizeHandoff([
            'plan' => '../evil',
            'intent' => 'javascript:alert(1)',
            'order' => 'bad',
        ]);
        assertCh($badHandoff === [] && ChannelAuth::buildReturnPath($badHandoff) === '/', 'sanitizeHandoff rejects invalid or malicious parameters');
        $gateHtml = ChannelRenderer::renderLoginGate($loadedCfg, $handoff);
        assertCh(
            str_contains($gateHtml, '/api.php?op=auth/login&amp;plan=oqlos-pro&amp;intent=rpay_11223344556677889900aabb&amp;order=ord_aabbccddeeff00112233'),
            'login gate preserves sanitized handoff parameters in OAuth login URL'
        );
    } finally {
        if ($pidC > 0) shell_exec("kill {$pidC} 2>/dev/null || true");
        if ($pidR > 0) shell_exec("kill {$pidR} 2>/dev/null || true");
    }

    echo "PASS oqlos/pay-oqlos-com auth-only gate, PersonAuth client, and api.prototypowanie.pl routing\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
