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

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$sendCacheableJson = static function (array $payload): never {
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = is_string($body) ? $body : '{}';
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=60, must-revalidate', true);

    $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch !== '') {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $tag = trim($candidate);
            if ($tag === '*' || $tag === $etag || $tag === 'W/' . $etag) {
                http_response_code(304);
                exit;
            }
        }
    }

    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo $body;
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = ChannelConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $sendCacheableJson([
            'ok' => true,
            'service' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'auth_required' => true,
            'router_api_url' => $cfg['router_api_url'],
            'plans_count' => count(ChannelConfig::plans()),
            'schema' => 'oqlos.pay-channel/v1',
        ]);
    }
    if ($op === 'security' && $method === 'GET') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Contact: mailto:security@oqlos.com\n";
        echo 'Expires: ' . gmdate('Y-m-d\TH:i:s\Z', time() + 31536000) . "\n";
        echo "Preferred-Languages: pl, en\n";
        exit;
    }
    if ($op === 'openapi' && $method === 'GET') {
        $sendCacheableJson([
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'pay.oqlos.com Channel API',
                'version' => '1.0.0',
                'description' => 'Auth-gated B2B payment channel backed by api.prototypowanie.pl',
            ],
            'servers' => [
                ['url' => 'https://' . (string)$cfg['domain']],
            ],
            'x-channel-auth' => 'personauth-oidc-required',
            'paths' => [
                '/api.php?op=healthz' => ['get' => ['summary' => 'Public channel health check']],
                '/api.php?op=catalog' => ['get' => ['summary' => 'Public channel live catalog sourced from api.prototypowanie.pl']],
                '/api.php?op=openapi' => ['get' => ['summary' => 'Public OpenAPI 3.1.0 discovery document']],
                '/api.php?op=security' => ['get' => ['summary' => 'Public RFC 9116 security.txt (Contact: mailto:security@oqlos.com)']],
                '/api.php?op=session' => ['get' => ['summary' => 'Inspect active PersonAuth session and CSRF token']],
                '/api.php?op=plans' => ['get' => ['summary' => 'List authenticated checkout plans']],
                '/api.php?op=company/lookup' => ['get' => ['summary' => 'Lookup company VAT/NIP via central router']],
                '/api.php?op=route' => ['post' => ['summary' => 'Preview geo/provider routing decision']],
                '/api.php?op=orders' => ['get' => ['summary' => 'List customer payment channel orders']],
                '/api.php?op=orders/summary' => ['get' => ['summary' => 'Aggregate customer order counts and net/vat/gross totals by status']],
                '/api.php?op=orders/create' => ['post' => ['summary' => 'Create routed payment intent and channel order']],
                '/api.php?op=orders/receipt' => [
                    'get' => [
                        'summary' => 'Fetch structured oqlos.pay-receipt/v1 receipt as JSON (default) or safe static HTML when format=html',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
                            ['name' => 'format', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['json', 'html']]],
                        ],
                    ],
                ],
                '/api.php?op=orders/export.csv' => ['get' => ['summary' => 'Export customer channel orders as RFC-4180 CSV']],
            ],
        ]);
    }
    if ($op === 'catalog' && $method === 'GET') {
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendCacheableJson([
            'ok' => true,
            'channel_id' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'source' => $live['source'],
            'plans_sha256' => $live['plans_sha256'],
            'plans' => $live['plans'],
        ]);
    }
    if ($op === 'auth/login' && $method === 'GET') {
        ChannelAuth::beginLogin(
            $cfg,
            (string)($_GET['plan'] ?? ''),
            (string)($_GET['intent'] ?? ''),
            (string)($_GET['order'] ?? '')
        );
    }
    if ($op === 'auth/callback' && $method === 'GET') {
        $dest = ChannelAuth::handleCallback($cfg, $_GET);
        header('Location: ' . $dest, true, 302);
        exit;
    }
    if ($op === 'session' && $method === 'GET') {
        $actor = ChannelAuth::actor($cfg);
        $sendJson(200, ['ok' => true, 'authenticated' => $actor !== null, 'email' => $actor['email'] ?? null, 'csrf' => ChannelAuth::csrfToken()]);
    }
    if ($op === 'auth/logout' && $method === 'POST') {
        ChannelAuth::requireCsrf();
        ChannelAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    $actor = ChannelAuth::requireUser($cfg);

    if ($op === 'plans' && $method === 'GET') {
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendJson(200, ['ok' => true, 'source' => $live['source'], 'plans' => $live['plans']]);
    }
    if ($op === 'company/lookup') {
        $body = [];
        if ($method === 'POST') {
            ChannelAuth::requireCsrf();
            $raw = (string)file_get_contents('php://input', false, null, 0, 8192);
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        } elseif ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }
        $nip = trim((string)($body['nip'] ?? $body['vat'] ?? $_GET['nip'] ?? $_GET['vat'] ?? ''));
        $cc = trim((string)($body['country'] ?? $_GET['country'] ?? 'PL'));
        $sendJson(200, ChannelRouterClient::lookupCompany($cfg, $nip, $cc));
    }
    if ($op === 'route') {
        if ($method === 'POST') {
            ChannelAuth::requireCsrf();
        } elseif ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }
        $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, 16384) : '';
        $body = $method === 'POST' ? (json_decode($raw, true) ?: []) : $_GET;
        $route = ChannelRouterClient::localGeoFallback(
            (string)($body['country'] ?? 'PL'),
            (string)($body['mode'] ?? 'subscription'),
            (string)($body['currency'] ?? 'PLN'),
            (string)($body['vat_id'] ?? '')
        );
        $sendJson(200, ['ok' => true, 'route' => $route]);
    }

    $store = new ChannelStore((string)$cfg['db_path']);

    if ($op === 'orders' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'items' => $store->listByCustomer((string)$actor['email'])]);
    }
    if ($op === 'orders/summary' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'summary' => $store->summarizeByCustomer((string)$actor['email'])]);
    }
    if ($op === 'orders/receipt' && $method === 'GET') {
        $id = trim((string)($_GET['id'] ?? ''));
        if ($id === '') {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagany parametr id zamówienia.']);
        }
        $ord = $store->getOrder($id);
        $owned = is_array($ord) && (
            strtolower((string)($ord['customer_email'] ?? '')) === strtolower((string)$actor['email'])
            || (string)($ord['customer_sub'] ?? '') === (string)($actor['sub'] ?? '')
        );
        if (!$owned) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono zamówienia kanału.']);
        }
        $receipt = ChannelStore::buildReceipt($ord, $cfg);
        $format = strtolower(trim((string)($_GET['format'] ?? 'json')));
        if ($format === 'html') {
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Frame-Options: DENY');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
            echo ChannelRenderer::renderReceiptHtml($receipt);
            exit;
        }
        $sendJson(200, ['ok' => true, 'receipt' => $receipt]);
    }
    if ($op === 'orders/export.csv' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="pay-oqlos-orders.csv"');
        header('X-Content-Type-Options: nosniff');
        echo ChannelStore::renderOrdersCsv($store->listByCustomer((string)$actor['email']));
        exit;
    }
    if ($op === 'orders/create' && $method === 'POST') {
        ChannelAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $planId = trim((string)($body['plan_id'] ?? ''));
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $selected = null;
        foreach ($live['plans'] as $p) {
            if ($p['id'] === $planId) {
                $selected = $p;
                break;
            }
        }
        if ($selected === null) {
            $selected = ChannelConfig::findPlan($planId);
        }
        if ($selected === null) {
            $sendJson(422, ['ok' => false, 'error' => 'Nieznany plan.']);
        }
        $extId = 'ch_' . bin2hex(random_bytes(10));
        $cc = strtoupper(trim((string)($body['buyer_country'] ?? 'PL'))) ?: 'PL';
        $vatId = trim((string)($body['buyer_vat_id'] ?? ''));
        $buyerStreet = trim((string)($body['buyer_street'] ?? ''));
        $buyerLine2 = trim((string)($body['buyer_address_line2'] ?? ''));
        $buyerPostal = trim((string)($body['buyer_postal_code'] ?? ''));
        $buyerCity = trim((string)($body['buyer_city'] ?? ''));
        $line1 = trim($buyerStreet . ($buyerLine2 !== '' ? ' ' . $buyerLine2 : ''));
        $line2 = trim($buyerPostal . ($buyerCity !== '' ? ' ' . $buyerCity : ''));
        $composedAddress = implode(', ', array_values(array_filter([$line1, $line2], static fn(string $v): bool => $v !== '')));
        $buyerAddress = $composedAddress !== '' ? $composedAddress : trim((string)($body['buyer_address'] ?? ''));
        $previewRoute = ChannelRouterClient::localGeoFallback($cc, (string)$selected['mode'], (string)$selected['currency'], $vatId);
        $net = (int)$selected['net_minor'];
        $vat = (int)round($net * (((int)$previewRoute['vat_bps']) / 10000));
        $routed = ChannelRouterClient::resolveAndCreateIntent($cfg, [
            'external_order_id' => $extId,
            'mode' => $selected['mode'],
            'billing_interval' => $selected['interval'],
            'plan_id' => $selected['id'],
            'plan_name' => $selected['name'],
            'currency' => $selected['currency'],
            'amount_minor' => $net,
            'vat_minor' => $vat,
            'gross_minor' => $net + $vat,
            'buyer_email' => $actor['email'],
            'buyer_country' => $cc,
            'buyer_vat_id' => $vatId,
            'buyer_name' => trim((string)($body['buyer_name'] ?? '')),
            'buyer_street' => $buyerStreet,
            'buyer_address_line2' => $buyerLine2,
            'buyer_postal_code' => $buyerPostal,
            'buyer_city' => $buyerCity,
            'buyer_address' => $buyerAddress,
            'return_url' => rtrim((string)$cfg['base_url'], '/') . '/?paid=1&order=' . rawurlencode($extId),
            'cancel_url' => rtrim((string)$cfg['base_url'], '/') . '/?cancelled=1&order=' . rawurlencode($extId),
        ]);
        $order = $store->createOrder($actor, $selected, $body + ['external_order_id' => $extId, 'buyer_address' => $buyerAddress], $routed);
        $checkoutUrl = trim((string)($routed['intent']['checkout_url'] ?? $routed['checkout_url'] ?? ''));
        $sendJson(200, [
            'ok' => true,
            'checkout_url' => ($checkoutUrl !== '' ? $checkoutUrl : null),
            'order' => $order,
            'routing' => $routed,
        ]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API kanału.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
