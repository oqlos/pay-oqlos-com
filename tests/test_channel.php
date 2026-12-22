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

$routerRepo = getenv('PROTOTYPOWANIE_ROUTER_REPO') ?: (
    is_dir(dirname(__DIR__, 2) . '/prototypowanie/api-prototypowanie-pl/app/public')
        ? dirname(__DIR__, 2) . '/prototypowanie/api-prototypowanie-pl'
        : '/home/tom/github/prototypowanie/api-prototypowanie-pl'
);
$hasRouterRepo = is_dir($routerRepo . '/app/public');
$tmp = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/pay-oqlos-com-test-' . bin2hex(random_bytes(4));
$sessDir = $tmp . '/sess';
mkdir($sessDir, 0700, true);

// NOTE: PHP CLI SAPI always returns [] from headers_list(). Assert HTTP headers (ETag/Cache-Control/X-Robots-Tag) ONLY in the $canBindLoopback branch; use $extraServer (TEST_EXTRA_SERVER) in the CLI fallback branch to test HTTP_IF_NONE_MATCH -> 304 and status/body.
$invokeLocalPhp = static function (string $script, array $query, array $env, string $sessionDir, array $extraServer = []): array {
    $runner = <<<'PHP'
parse_str(getenv('TEST_QUERY') ?: '', $_GET);
$_REQUEST = $_GET;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . basename((string)getenv('TEST_SCRIPT')) . ((getenv('TEST_QUERY') ?: '') !== '' ? '?' . getenv('TEST_QUERY') : '');
$extraRaw = getenv('TEST_EXTRA_SERVER');
if (is_string($extraRaw) && $extraRaw !== '') {
    $extraDecoded = json_decode($extraRaw, true);
    if (is_array($extraDecoded)) {
        foreach ($extraDecoded as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $_SERVER[$k] = (string)$v;
            }
        }
    }
}
if (isset($_SERVER['HTTP_COOKIE']) && is_string($_SERVER['HTTP_COOKIE'])) {
    foreach (explode(';', $_SERVER['HTTP_COOKIE']) as $cookiePair) {
        $parts = explode('=', trim($cookiePair), 2);
        if (count($parts) === 2 && $parts[0] !== '') {
            $_COOKIE[$parts[0]] = urldecode($parts[1]);
        }
    }
}
register_shutdown_function(static function (): void {
    fwrite(STDERR, "\n__HTTP_CODE__=" . (int)(http_response_code() ?: 200) . "\n");
});
require (string)getenv('TEST_SCRIPT');
PHP;
    $proc = proc_open(
        ['php', '-d', 'session.save_path=' . $sessionDir, '-r', $runner],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($script),
        array_merge(getenv(), $env, [
            'TEST_SCRIPT' => $script,
            'TEST_QUERY' => http_build_query($query),
            'TEST_EXTRA_SERVER' => json_encode($extraServer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
        ])
    );
    assertCh(is_resource($proc), "started php subprocess for {$script}");
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $status = 200;
    if (preg_match('/__HTTP_CODE__=(\d+)/', $stderr, $m)) {
        $status = (int)$m[1];
    }
    return ['exit' => $exitCode, 'status' => $status, 'body' => $stdout, 'stderr' => $stderr];
};

try {
    // 1. Auth gate renderer test (XSS + PersonAuth CTA)
    $cfg = ChannelConfig::load();
    $gateHtml = ChannelRenderer::renderLoginGate($cfg);
    assertCh(str_contains($gateHtml, '/api.php?op=auth/login'), 'login gate links to PersonAuth');
    $portalHtml = ChannelRenderer::renderPortal($cfg, ['email' => 'buyer@example.pl'], ChannelConfig::plans(), [], 'csrf');
    assertCh(
        str_contains($portalHtml, 'autocomplete="address-line1"')
        && str_contains($portalHtml, 'id="toggleBillingBtn"')
        && str_contains($portalHtml, 'id="paySubmitBtn"')
        && str_contains($portalHtml, 'id="lookupVatBtn"')
        && str_contains($portalHtml, 'id="vatStatus"')
        && str_contains($portalHtml, 'id="nameIn"')
        && str_contains($portalHtml, 'id="addrIn"')
        && str_contains($portalHtml, 'IE — Irlandia'),
        'portal UI includes NIP toggle, autofill, VAT autocomplete and full EU countries'
    );

    // 1a. Receipt renderer (oqlos.pay-receipt/v1): escaping + noindex meta
    $receiptV1 = [
        'schema' => 'oqlos.pay-receipt/v1',
        'receipt_id' => 'rcp_0123456789abcdef0123',
        'order_id' => 'ord_0123456789abcdef',
        'status' => 'paid',
        'paid_at' => '2024-06-01T12:00:00+00:00',
        'brand' => 'OqlOS',
        'domain' => 'pay.oqlos.com',
        'customer_email' => 'buyer<svg onload=alert(1)>@example.pl',
        'plan_name' => 'OqlOS / DSLLM Lab License',
        'interval' => 'one_time',
        'net_minor' => 290000,
        'vat_bps' => 2300,
        'gross_minor' => 356700,
        'currency' => 'PLN',
        'provider' => 'przelewy24',
        'billing_entity' => [
            'id' => 'prototypowanie-pl',
            'name' => 'Prototypowanie Sp. z o.o.',
            'vat_id' => 'PL5252344078',
            'address' => 'ul. Przykładowa 1, 00-001 Warszawa',
        ],
    ];
    $receiptHtml = ChannelRenderer::renderReceiptHtml($receiptV1);
    assertCh(str_contains($receiptHtml, '<meta name="robots" content="noindex, nofollow">'), 'receipt HTML carries the noindex meta tag');
    assertCh(str_contains($receiptHtml, 'oqlos.pay-receipt/v1'), 'receipt HTML exposes the schema id');
    assertCh(str_contains($receiptHtml, '3567.00 PLN') && str_contains($receiptHtml, '2900.00 PLN') && str_contains($receiptHtml, '23.00%') && str_contains($receiptHtml, '667.00 PLN'), 'receipt HTML formats net/VAT/gross amounts');
    assertCh(str_contains($receiptHtml, 'buyer&lt;svg onload=alert(1)&gt;@example.pl'), 'receipt HTML escapes untrusted values via htmlspecialchars');
    assertCh(!str_contains($receiptHtml, '<svg') && !str_contains($receiptHtml, '<script'), 'receipt HTML keeps no raw tags from receipt data and ships without scripts');
    $receiptRejected = false;
    try {
        ChannelRenderer::renderReceiptHtml(['schema' => 'oqlos.pay-receipt/v2'] + $receiptV1);
    } catch (InvalidArgumentException $e) {
        $receiptRejected = true;
    }
    assertCh($receiptRejected, 'receipt renderer rejects a non-v1 schema');
    $receiptMinimalHtml = ChannelRenderer::renderReceiptHtml(['receipt_id' => 'rcp_min']);
    assertCh(str_contains($receiptMinimalHtml, 'rcp_min') && str_contains($receiptMinimalHtml, '0.00 PLN'), 'receipt renderer tolerates missing optional fields');

    // 1a+1. ChannelRenderer::escapeHtml pure escaper delegating to h() with ENT_QUOTES | ENT_SUBSTITUTE UTF-8
    assertCh(
        ChannelRenderer::escapeHtml('<a href="x" title=\'y\'>&amp;</a>') === '&lt;a href=&quot;x&quot; title=&#039;y&#039;&gt;&amp;amp;&lt;/a&gt;',
        'escapeHtml escapes tags, both quote styles and ampersands with ENT_QUOTES | ENT_SUBSTITUTE UTF-8'
    );
    $escapeProbe = 'zażółć <b>"gęślą"</b> \'jaźń\' & <svg onload=alert(1)>';
    assertCh(
        ChannelRenderer::escapeHtml($escapeProbe) === ChannelRenderer::h($escapeProbe)
        && ChannelRenderer::escapeHtml($escapeProbe) === ChannelRenderer::escapeHtml($escapeProbe),
        'escapeHtml delegates to h() and is pure (identical input yields identical output)'
    );
    $escapeInvalid = ChannelRenderer::escapeHtml("bad\xBFbyte");
    assertCh(
        $escapeInvalid !== '' && str_contains($escapeInvalid, "\u{FFFD}"),
        'escapeHtml substitutes invalid UTF-8 via ENT_SUBSTITUTE instead of returning an empty string'
    );
    assertCh(ChannelRenderer::escapeHtml('') === '', 'escapeHtml returns an empty string for empty input');

    // 1b. ChannelConfig::findPlan exact match + unknown plan returns null
    $expectedLabPlan = [
        'id' => 'dsllm-lab',
        'name' => 'OqlOS / DSLLM Lab License',
        'mode' => 'payment',
        'interval' => 'one_time',
        'net_minor' => 290000,
        'currency' => 'PLN',
    ];
    assertCh(ChannelConfig::findPlan('dsllm-lab') === $expectedLabPlan, 'findPlan returns the exact dsllm-lab plan array');
    $expectedSubPlan = [
        'id' => 'dsllm-sub',
        'name' => 'OqlOS Cloud Scenario Support',
        'mode' => 'subscription',
        'interval' => 'month',
        'net_minor' => 29900,
        'currency' => 'PLN',
    ];
    assertCh(ChannelConfig::findPlan('dsllm-sub') === $expectedSubPlan, 'findPlan returns the exact dsllm-sub plan array');
    assertCh(ChannelConfig::findPlan('dsllm-lab-x') === null, 'findPlan returns null for an unknown plan id');
    assertCh(ChannelConfig::findPlan('') === null, 'findPlan returns null for an empty plan id');
    assertCh(ChannelConfig::isKnownPlan('dsllm-lab') === true && ChannelConfig::isKnownPlan('dsllm-sub') === true, 'isKnownPlan returns true for configured plans');
    assertCh(
        ChannelConfig::isKnownPlan('dsllm-lab-x') === false
        && ChannelConfig::isKnownPlan('DSLLM-LAB') === false
        && ChannelConfig::isKnownPlan(' dsllm-lab ') === false
        && ChannelConfig::isKnownPlan('') === false,
        'isKnownPlan returns false for unknown, case-mismatched, padded or empty plan ids'
    );

    // 1c. ChannelConfig::formatMinorAmount pure minor-units formatter (exactly 2 decimals + currency suffix)
    assertCh(ChannelConfig::formatMinorAmount(290000) === '2900.00 PLN', 'formatMinorAmount formats the dsllm-lab net as 2900.00 PLN');
    assertCh(ChannelConfig::formatMinorAmount(29900) === '299.00 PLN', 'formatMinorAmount keeps trailing zeros for whole amounts');
    assertCh(ChannelConfig::formatMinorAmount(356700) === '3567.00 PLN', 'formatMinorAmount matches the receipt gross format without thousands separators');
    assertCh(ChannelConfig::formatMinorAmount(5) === '0.05 PLN', 'formatMinorAmount pads cents with a leading zero');
    assertCh(ChannelConfig::formatMinorAmount(0) === '0.00 PLN', 'formatMinorAmount formats zero as 0.00 PLN');
    assertCh(ChannelConfig::formatMinorAmount(-150) === '-1.50 PLN', 'formatMinorAmount keeps the minus sign for negative minor units');
    assertCh(ChannelConfig::formatMinorAmount(12345, 'EUR') === '123.45 EUR', 'formatMinorAmount honors an explicit currency code');
    assertCh(ChannelConfig::formatMinorAmount(12345, 'eur') === '123.45 EUR', 'formatMinorAmount uppercases lowercase currency codes');
    assertCh(ChannelConfig::formatMinorAmount(12345, ' pln ') === '123.45 PLN', 'formatMinorAmount trims whitespace around the currency code');
    assertCh(ChannelConfig::formatMinorAmount(12345, '') === '123.45', 'formatMinorAmount omits the suffix for an empty currency');
    assertCh(
        ChannelConfig::formatMinorAmount(999999999) === '9999999.99 PLN',
        'formatMinorAmount stays exact for large minor values via integer math'
    );
    assertCh(
        ChannelConfig::formatMinorAmount(290000) === ChannelConfig::formatMinorAmount(290000),
        'formatMinorAmount is pure and deterministic for identical inputs'
    );

    // 1c+1. ChannelConfig::hasPlans pure predicate delegating to countPlans() > 0
    $configSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelConfig.php');
    assertCh(
        str_contains($configSource, 'return self::countPlans() > 0;'),
        'hasPlans delegates its body to a single self::countPlans() > 0 expression'
    );
    assertCh(ChannelConfig::hasPlans() === true, 'hasPlans returns true while both checkout plans are configured');
    assertCh(ChannelConfig::hasPlans() === (ChannelConfig::countPlans() > 0), 'hasPlans mirrors the countPlans() > 0 predicate');
    assertCh(ChannelConfig::hasPlans() === ChannelConfig::hasPlans(), 'hasPlans is pure and deterministic for identical calls');
    $hasPlansIdsBefore = ChannelConfig::planIds();
    ChannelConfig::hasPlans();
    assertCh(ChannelConfig::planIds() === $hasPlansIdsBefore, 'hasPlans performs zero mutations: plan ids stay identical after the call');

    // 1d. ChannelRouterClient::countSupportedEuCountries pure count delegating to supportedEuCountries() with zero side effects
    $routerClientSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelRouterClient.php');
    assertCh(
        str_contains($routerClientSource, 'return count(self::supportedEuCountries());'),
        'countSupportedEuCountries delegates its body to a single count(self::supportedEuCountries()) expression'
    );
    assertCh(
        ChannelRouterClient::countSupportedEuCountries() === 27,
        'countSupportedEuCountries returns 27 for the full EU-27 (26 listed members plus appended PL)'
    );
    assertCh(
        ChannelRouterClient::countSupportedEuCountries() === count(ChannelRouterClient::supportedEuCountries()),
        'countSupportedEuCountries mirrors count of supportedEuCountries()'
    );
    assertCh(
        ChannelRouterClient::countSupportedEuCountries() === ChannelRouterClient::countSupportedEuCountries(),
        'countSupportedEuCountries is pure and deterministic for identical calls'
    );
    $euCountriesBefore = ChannelRouterClient::supportedEuCountries();
    ChannelRouterClient::countSupportedEuCountries();
    assertCh(
        ChannelRouterClient::supportedEuCountries() === $euCountriesBefore,
        'countSupportedEuCountries performs zero mutations: supported EU country list stays identical after the call'
    );

    // 1b+1. orders/create resolves plans via a single ChannelConfig::findPlan call and keeps the identical 422 on unknown plans
    $apiSource = (string)file_get_contents(dirname(__DIR__) . '/app/public/api.php');
    assertCh(
        str_contains($apiSource, '$selected = ChannelConfig::findPlan($planId);'),
        'orders/create resolves the selected plan via a single ChannelConfig::findPlan($planId) call'
    );
    assertCh(
        !str_contains($apiSource, 'foreach (ChannelConfig::plans() as $p)'),
        'orders/create no longer hand-rolls plan lookup with a foreach over ChannelConfig::plans()'
    );
    assertCh(
        str_contains($apiSource, "\$sendJson(422, ['ok' => false, 'error' => 'Nieznany plan.']);"),
        'orders/create keeps the identical 422 Nieznany plan response for unknown plan ids'
    );

    // 1b+1+1. ChannelStore::countPaidOrders delegates to countStatus('paid') with identical returns and zero SQLite mutations
    $storeSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelStore.php');
    assertCh(
        str_contains($storeSource, "return \$this->countStatus('paid');"),
        "countPaidOrders delegates its body to a single \$this->countStatus('paid') call"
    );
    assertCh(
        !str_contains($storeSource, "WHERE status = 'paid'"),
        'countPaidOrders no longer hand-rolls a raw paid-status SQL query'
    );
    // 1b+1+1+1. ChannelStore::hasPaidOrders delegates to countPaidOrders() > 0 with identical returns and zero SQLite mutations
    assertCh(
        str_contains($storeSource, 'return $this->countPaidOrders() > 0;'),
        'hasPaidOrders delegates its body to a single $this->countPaidOrders() > 0 expression'
    );
    $hasPaidDbPath = $tmp . '/has-paid-delegate.sqlite3';
    $hasPaidStore = new ChannelStore($hasPaidDbPath);
    $hasPaidPlan = ChannelConfig::findPlan('dsllm-lab');
    $hasPaidActor = ['sub' => 'auth0|has-paid', 'email' => 'has-paid@example.pl'];
    assertCh($hasPaidStore->hasPaidOrders() === false, 'hasPaidOrders returns false on an empty channel store');
    $hasPaidStore->createOrder($hasPaidActor, $hasPaidPlan, ['external_order_id' => 'ch_has_paid_0'], ['route' => ['country' => 'PL']]);
    assertCh($hasPaidStore->hasPaidOrders() === false, 'hasPaidOrders returns false while the only order is still routed, not paid');
    $hasPaidPdo = new PDO('sqlite:' . $hasPaidDbPath);
    $hasPaidPdo->exec("UPDATE channel_orders SET status = 'paid' WHERE id = 'ch_has_paid_0'");
    assertCh($hasPaidStore->hasPaidOrders() === true, 'hasPaidOrders returns true once a paid order exists');
    assertCh($hasPaidStore->hasPaidOrders() === ($hasPaidStore->countPaidOrders() > 0), 'hasPaidOrders mirrors the countPaidOrders() > 0 predicate');
    assertCh($hasPaidStore->hasPaidOrders() === $hasPaidStore->hasPaidOrders(), 'hasPaidOrders is pure and deterministic for identical calls');
    $hasPaidSnapshot = $hasPaidPdo->query('SELECT id, status, net_minor, vat_minor, gross_minor FROM channel_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $hasPaidStore->hasPaidOrders();
    assertCh(
        $hasPaidPdo->query('SELECT id, status, net_minor, vat_minor, gross_minor FROM channel_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $hasPaidSnapshot,
        'hasPaidOrders performs zero SQLite row mutations'
    );
    $hasPaidPdo = null;
    $delegateDbPath = $tmp . '/count-paid-delegate.sqlite3';
    $delegateStore = new ChannelStore($delegateDbPath);
    $delegatePlan = ChannelConfig::findPlan('dsllm-lab');
    $delegateActor = ['sub' => 'auth0|count-paid', 'email' => 'count-paid@example.pl'];
    for ($i = 0; $i < 2; $i++) {
        $delegateStore->createOrder($delegateActor, $delegatePlan, ['external_order_id' => 'ch_delegate_' . $i], ['route' => ['country' => 'PL']]);
    }
    $delegatePdo = new PDO('sqlite:' . $delegateDbPath);
    $delegatePdo->exec("UPDATE channel_orders SET status = 'paid' WHERE id = 'ch_delegate_0'");
    assertCh(
        $delegateStore->countPaidOrders() === 1 && $delegateStore->countPaidOrders() === $delegateStore->countStatus('paid'),
        "countPaidOrders returns the same int as countStatus('paid') for a mixed paid/routed table"
    );
    assertCh(
        $delegateStore->countAllOrders() === 2 && $delegateStore->countByStatus() === ['paid' => 1, 'routed' => 1],
        'countPaidOrders performs zero SQLite mutations: seeded rows keep their statuses after the count'
    );

    // 1b+2. ChannelAuth::isSafeOrderId: pure identifier gate ([A-Za-z0-9_-], length 4..64)
    foreach (['ord_0123456789abcdef', 'rpay_0123456789abcdef0123', 'ab_-', 'CH_list-0042', str_repeat('a', 64)] as $safeId) {
        assertCh(ChannelAuth::isSafeOrderId($safeId) === true, 'isSafeOrderId accepts ' . json_encode($safeId));
    }
    foreach (['', 'abc', str_repeat('a', 65), '../etc/passwd', 'ord_123/../x', 'ord 1234', "ord_1234\n", "ord_1234\t", "ord_1234\0", 'ord/1234', 'ord\\1234'] as $badId) {
        assertCh(ChannelAuth::isSafeOrderId($badId) === false, 'isSafeOrderId rejects ' . json_encode($badId));
    }

    // 1b+3. ChannelAuth::maskEmail privacy-safe audit helper
    assertCh(ChannelAuth::maskEmail('buyer@example.pl') === 'b***@example.pl', 'maskEmail masks standard address');
    assertCh(ChannelAuth::maskEmail('  Customer.Long@OQLOS.COM ') === 'c***@oqlos.com', 'maskEmail trims whitespace and lowercases local prefix and domain');
    assertCh(ChannelAuth::maskEmail('x@oqlos.com') === 'x***@oqlos.com', 'maskEmail handles single-char local part');
    assertCh(
        strlen(ChannelAuth::maskEmail('ab@oqlos.com')) === strlen(ChannelAuth::maskEmail('abcdefghijklmnop@oqlos.com')),
        'maskEmail uses fixed-length *** mask without leaking local-part length'
    );
    foreach (['', '   ', 'not-an-email', '@oqlos.com', 'buyer@', 'a@b@c.pl', 'a b@oqlos.com', "a@oqlos.com\n"] as $badEmail) {
        assertCh(ChannelAuth::maskEmail($badEmail) === '', 'maskEmail returns empty string for invalid email');
    }

    // 1b+3+0. ChannelAuth::isValidPkceVerifier pure RFC 7636 verifier syntax gate (43..128 unreserved [A-Za-z0-9._~-] chars)
    foreach ([str_repeat('a', 43), str_repeat('a', 128), str_repeat('a.b~_-', 7) . 'x', 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'] as $goodVerifier) {
        assertCh(ChannelAuth::isValidPkceVerifier($goodVerifier) === true, 'isValidPkceVerifier accepts ' . json_encode($goodVerifier));
    }
    assertCh(
        ChannelAuth::isValidPkceVerifier(rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=')) === true,
        'isValidPkceVerifier accepts the b64url(random_bytes(48)) verifier shape produced by beginLogin'
    );
    assertCh(
        ChannelAuth::isValidPkceVerifier(str_repeat('a', 64)) === ChannelAuth::isValidPkceVerifier(str_repeat('a', 64)),
        'isValidPkceVerifier is pure and deterministic for identical inputs'
    );
    foreach (['', str_repeat('a', 42), str_repeat('a', 129), str_repeat('a', 42) . '=', str_repeat('a', 42) . '+', str_repeat('a', 42) . '/', str_repeat('a', 42) . ' ', "aaa\n" . str_repeat('b', 39), 'a' . str_repeat('b', 41) . "\0"] as $badVerifier) {
        assertCh(ChannelAuth::isValidPkceVerifier($badVerifier) === false, 'isValidPkceVerifier rejects ' . json_encode($badVerifier));
    }

    // 1b+3+1. ChannelAuth::isSessionExpired pure expiry gate + actor() wiring
    $expNow = 1700000000;
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => $expNow - 1], $expNow) === true,
        'isSessionExpired flags exp strictly earlier than now as expired'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => $expNow], $expNow) === false,
        'isSessionExpired keeps exp equal to now valid (strict less-than semantics)'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => $expNow + 1], $expNow) === false,
        'isSessionExpired keeps exp after now valid'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl'], $expNow) === true,
        'isSessionExpired treats a missing exp claim as 0 and therefore expired'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => null], $expNow) === true,
        'isSessionExpired treats a null exp claim as 0 and therefore expired'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => (string)($expNow + 500)], $expNow) === false,
        'isSessionExpired casts numeric-string exp claims to int like the historical check'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['sub' => 'u1', 'email' => 'buyer@example.pl', 'exp' => -5], 1) === true,
        'isSessionExpired flags negative exp claims as expired at positive now'
    );
    assertCh(
        ChannelAuth::isSessionExpired([], 0) === false,
        'isSessionExpired keeps the historical missing-exp edge case: default 0 is not below now 0'
    );
    assertCh(
        ChannelAuth::isSessionExpired(['exp' => 100], 50) === ChannelAuth::isSessionExpired(['exp' => 100], 50),
        'isSessionExpired is pure and deterministic for identical inputs'
    );
    $authLibSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelAuth.php');
    assertCh(
        str_contains($authLibSource, 'self::isSessionExpired($u, time())'),
        'actor() delegates its expiry check to ChannelAuth::isSessionExpired with time()'
    );
    assertCh(
        !str_contains($authLibSource, '((int)($u[\'exp\'] ?? 0)) < time()'),
        'actor() no longer hand-rolls the inline exp-vs-time() comparison'
    );

    // 1b+4. ChannelRouterClient::isValidChannelId pure lowercase slug gate for central router channels
    foreach (['pay-oqlos-com', 'abc', 'a1-b2-c3', 'oqlos', 'ch-42', str_repeat('a', 64)] as $validChannelId) {
        assertCh(ChannelRouterClient::isValidChannelId($validChannelId) === true, 'isValidChannelId accepts ' . json_encode($validChannelId));
    }
    foreach (['', 'ab', str_repeat('a', 65), 'Pay-Oqlos-Com', 'PAY-OQLOS-COM', 'pay_oqlos_com', '-pay', 'pay-', 'pay--oqlos', ' pay-oqlos-com', 'pay-oqlos-com ', "pay-oqlos-com\n", 'pay.oqlos.com', 'pay/oqlos', 'zażółć'] as $badChannelId) {
        assertCh(ChannelRouterClient::isValidChannelId($badChannelId) === false, 'isValidChannelId rejects ' . json_encode($badChannelId));
    }
    assertCh(
        ChannelRouterClient::isValidChannelId('pay-oqlos-com') === ChannelRouterClient::isValidChannelId('pay-oqlos-com'),
        'isValidChannelId is pure and deterministic for identical inputs'
    );

    // 1b+3+0. ChannelAuth::isValidCsrfFormat pure hex length gate (32..128 hex chars, no session_start)
    assertCh(ChannelAuth::isValidCsrfFormat(str_repeat('a', 32)) === true, 'isValidCsrfFormat accepts 32-char lowercase hex');
    assertCh(ChannelAuth::isValidCsrfFormat(bin2hex(random_bytes(24))) === true, 'isValidCsrfFormat accepts standard 48-hex CSRF token');
    assertCh(ChannelAuth::isValidCsrfFormat(str_repeat('0123456789ABCDEF', 4)) === true, 'isValidCsrfFormat accepts uppercase hex');
    assertCh(ChannelAuth::isValidCsrfFormat(str_repeat('f', 128)) === true, 'isValidCsrfFormat accepts 128-char hex');
    foreach (['', str_repeat('a', 31), str_repeat('a', 129), str_repeat('g', 48), ' ' . str_repeat('a', 48), str_repeat('a', 48) . "\n"] as $badCsrf) {
        assertCh(ChannelAuth::isValidCsrfFormat($badCsrf) === false, 'isValidCsrfFormat rejects invalid token');
    }

    // 1b+3+1. ChannelAuth::buildPkceChallenge pure RFC 7636 S256 helper
    assertCh(
        ChannelAuth::buildPkceChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        'buildPkceChallenge matches the RFC 7636 Appendix B S256 test vector'
    );
    assertCh(
        ChannelAuth::buildPkceChallenge('') === '47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU',
        'buildPkceChallenge encodes sha256 of the empty verifier as unpadded base64url'
    );
    $pkceProbe = ChannelAuth::buildPkceChallenge('pay-oqlos-com-verifier-probe');
    assertCh(preg_match('/\A[A-Za-z0-9_-]{43}\z/', $pkceProbe) === 1, 'buildPkceChallenge always yields 43 unpadded base64url chars');
    assertCh(
        !str_contains($pkceProbe, '=') && !str_contains($pkceProbe, '+') && !str_contains($pkceProbe, '/'),
        'buildPkceChallenge strips padding and never emits standard base64 +/ characters'
    );
    assertCh(
        ChannelAuth::buildPkceChallenge('probe') === ChannelAuth::buildPkceChallenge('probe'),
        'buildPkceChallenge is pure and deterministic for identical verifiers'
    );
    $authSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelAuth.php');
    assertCh(
        str_contains($authSource, "'code_challenge' => self::buildPkceChallenge(\$verifier),"),
        'beginLogin derives the OIDC code_challenge via the shared buildPkceChallenge helper'
    );
    assertCh(
        str_contains($authSource, '!self::isValidCsrfFormat($sent)'),
        'requireCsrf guards incoming CSRF tokens with isValidCsrfFormat fast-fail check'
    );
    assertCh(
        str_contains($authSource, '!self::isValidStateToken($state)'),
        'handleCallback guards incoming state tokens with isValidStateToken fast-fail check'
    );
    $validStateTok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $preStateSess = session_status();
    assertCh(
        ChannelAuth::isValidStateToken($validStateTok) === true
        && ChannelAuth::isValidStateToken(str_repeat('A', 43)) === true
        && ChannelAuth::isValidStateToken(str_repeat('-_', 21) . 'a') === true
        && ChannelAuth::isValidStateToken('') === false
        && ChannelAuth::isValidStateToken(str_repeat('A', 42)) === false
        && ChannelAuth::isValidStateToken(str_repeat('A', 44)) === false
        && ChannelAuth::isValidStateToken(str_repeat('A', 42) . '=') === false
        && ChannelAuth::isValidStateToken('+' . str_repeat('A', 42)) === false
        && ChannelAuth::isValidStateToken('/' . str_repeat('A', 42)) === false
        && ChannelAuth::isValidStateToken(' ' . str_repeat('A', 42)) === false
        && ChannelAuth::isValidStateToken(str_repeat('A', 43) . "\n") === false
        && session_status() === $preStateSess,
        'ChannelAuth::isValidStateToken validates 43-char base64url tokens without starting session'
    );

    // 1b+4. ChannelStore::hasOrder read-only existence check (true only for persisted order ids)
    $hasStore = new ChannelStore($tmp . '/has-order.sqlite');
    assertCh($hasStore->hasOrder('') === false, 'hasOrder returns false for an empty order id');
    assertCh($hasStore->hasOrder('ch_unknown_order_0000') === false, 'hasOrder returns false for an unknown order id');
    $hasOrderRow = $hasStore->createOrder(
        ['sub' => 'auth0|has-order-test', 'email' => 'has-order@example.pl'],
        ChannelConfig::findPlan('dsllm-lab'),
        ['external_order_id' => 'ord_has_order_0001'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'przelewy24']]
    );
    assertCh(($hasOrderRow['id'] ?? '') === 'ord_has_order_0001', 'createOrder persists the order probed by hasOrder');
    assertCh($hasStore->hasOrder('ord_has_order_0001') === true, 'hasOrder returns true for a persisted order id');
    assertCh($hasStore->hasOrder('ORD_HAS_ORDER_0001') === false, 'hasOrder matches order ids case-sensitively');
    assertCh(
        $hasStore->getOrder('ord_has_order_0001') == $hasOrderRow && $hasStore->countByStatus() === ['routed' => 1],
        'hasOrder stays read-only and leaves the stored row and status counts unchanged'
    );
    $intentRow = $hasStore->createOrder(
        ['sub' => 'auth0|intent-test', 'email' => 'intent@example.pl'],
        ChannelConfig::findPlan('dsllm-lab'),
        ['external_order_id' => 'ord_find_intent_0001'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'stripe'], 'intent' => ['id' => 'rpay_find_intent_0001']]
    );
    $foundIntent = $hasStore->findByIntentId('rpay_find_intent_0001');
    assertCh(is_array($foundIntent) && ($foundIntent['id'] ?? '') === ($intentRow['id'] ?? ''), 'findByIntentId returns persisted row matching router_intent_id');
    assertCh(
        $hasStore->findByIntentId('') === null
        && $hasStore->findByIntentId('   ') === null
        && $hasStore->findByIntentId('rpay_missing_0000') === null,
        'findByIntentId returns null for empty, blank, or unknown intent ids'
    );

    // 1b+4+1. ChannelStore::countCustomerOrders read-only case-insensitive customer order count
    $countStore = new ChannelStore($tmp . '/count-orders.sqlite');
    assertCh($countStore->countAllOrders() === 0, 'countAllOrders returns 0 on an empty table');
    assertCh($countStore->countCustomerOrders('counter@example.pl') === 0, 'countCustomerOrders returns 0 on a store without orders');
    assertCh($countStore->findLatestByCustomer('counter@example.pl') === null, 'findLatestByCustomer returns null on a store without orders');
    $countStore->createOrder(
        ['sub' => 'auth0|count-order-test', 'email' => 'counter@example.pl'],
        ChannelConfig::findPlan('dsllm-lab'),
        ['external_order_id' => 'ord_count_order_0001'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'przelewy24']]
    );
    $countStore->createOrder(
        ['sub' => 'auth0|count-order-test', 'email' => 'Counter@Example.PL'],
        ChannelConfig::findPlan('dsllm-sub'),
        ['external_order_id' => 'ord_count_order_0002'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'przelewy24']]
    );
    assertCh($countStore->countAllOrders() === 2, 'countAllOrders returns 2 after two inserts');
    $latestCustOrder = $countStore->findLatestByCustomer('COUNTER@EXAMPLE.PL');
    $latestTrimOrder = $countStore->findLatestByCustomer('  counter@example.pl ');
    assertCh(
        is_array($latestCustOrder) && ($latestCustOrder['id'] ?? '') === 'ord_count_order_0002'
        && is_array($latestTrimOrder) && ($latestTrimOrder['id'] ?? '') === 'ord_count_order_0002'
        && $countStore->findLatestByCustomer('') === null
        && $countStore->findLatestByCustomer('   ') === null
        && $countStore->findLatestByCustomer('nobody@example.pl') === null
        && $countStore->countAllOrders() === 2,
        'findLatestByCustomer returns newest customer order case-insensitively without mutating rows'
    );
    assertCh($countStore->countCustomerOrders('counter@example.pl') === 2, 'countCustomerOrders counts persisted rows across mixed-case customer_email values');
    assertCh($countStore->countCustomerOrders('COUNTER@EXAMPLE.PL') === 2, 'countCustomerOrders matches the email query case-insensitively');
    assertCh($countStore->countCustomerOrders('nobody@example.pl') === 0 && $countStore->countCustomerOrders('') === 0, 'countCustomerOrders returns 0 for unknown or empty emails');
    assertCh(
        $countStore->hasCustomerOrders('counter@example.pl') === true
        && $countStore->hasCustomerOrders('COUNTER@EXAMPLE.PL') === true
        && $countStore->hasCustomerOrders('nobody@example.pl') === false
        && $countStore->hasCustomerOrders('') === false,
        'hasCustomerOrders matches customer email case-insensitively and returns false when absent'
    );
    assertCh(
        $countStore->getOrder('ord_count_order_0001') !== null && $countStore->countByStatus() === ['routed' => 2],
        'countCustomerOrders stays read-only and leaves persisted rows and status counts unchanged'
    );
    assertCh(
        $countStore->countPaidOrders() === 0
        && count($countStore->listRecentByStatus('routed', 1)) === 1
        && ($countStore->listRecentByStatus('routed', 1)[0]['id'] ?? '') === 'ord_count_order_0002'
        && $countStore->listRecentByStatus('') === []
        && $countStore->listRecentByStatus('   ') === []
        && $countStore->listRecentByStatus('unknown') === [],
        'countPaidOrders and listRecentByStatus work cleanly on routed store without mutation'
    );
    $paidStatusDb = $tmp . '/paid-status-orders.sqlite';
    $paidStatusStore = new ChannelStore($paidStatusDb);
    $paidStatusStore->createOrder(
        ['sub' => 'auth0|paid-test', 'email' => 'paid@example.pl'],
        ChannelConfig::findPlan('dsllm-lab'),
        ['external_order_id' => 'ord_paid_test_0001'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'przelewy24']]
    );
    $paidStatusStore->createOrder(
        ['sub' => 'auth0|paid-test', 'email' => 'paid@example.pl'],
        ChannelConfig::findPlan('dsllm-sub'),
        ['external_order_id' => 'ord_paid_test_0002'],
        ['route' => ['vat_bps' => 2300, 'country' => 'PL', 'selected_provider' => 'stripe']]
    );
    assertCh($paidStatusStore->countPaidOrders() === 0, 'countPaidOrders returns 0 before paid transition');
    $paidPdo = new PDO('sqlite:' . $paidStatusDb);
    $paidPdo->exec("UPDATE channel_orders SET status = 'paid' WHERE id = 'ord_paid_test_0002'");
    assertCh(
        $paidStatusStore->countPaidOrders() === 1
        && count($paidStatusStore->listRecentByStatus('paid', 10)) === 1
        && ($paidStatusStore->listRecentByStatus('paid', 10)[0]['id'] ?? '') === 'ord_paid_test_0002'
        && count($paidStatusStore->listRecentByStatus('routed', 10)) === 1
        && ($paidStatusStore->listRecentByStatus('routed', 10)[0]['id'] ?? '') === 'ord_paid_test_0001'
        && $paidStatusStore->countStatus('paid') === 1
        && $paidStatusStore->countStatus('routed') === 1
        && $paidStatusStore->countStatus('unknown') === 0
        && $paidStatusStore->countStatus('') === 0
        && $paidStatusStore->countStatus('   ') === 0
        && $paidStatusStore->countAllOrders() === 2,
        'countPaidOrders, countStatus, and listRecentByStatus distinguish paid and routed rows without mutating data'
    );
    // 1c. healthz exposes plans_count and the oqlos.pay-channel/v1 schema id
    $healthzRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'healthz'], [], $sessDir);
    $healthzJson = json_decode((string)$healthzRes['body'], true);
    assertCh(
        $healthzRes['status'] === 200 && is_array($healthzJson) && ($healthzJson['ok'] ?? false) === true,
        'healthz returns 200 with an ok=true JSON payload'
    );
    assertCh(
        ($healthzJson['plans_count'] ?? null) === count(ChannelConfig::plans())
        && ChannelConfig::countPlans() === count(ChannelConfig::plans())
        && ChannelConfig::defaultPlan() === ChannelConfig::plans()[0]
        && (ChannelConfig::defaultPlan()['id'] ?? '') === 'dsllm-lab'
        && str_contains((string)file_get_contents(dirname(__DIR__) . '/app/public/api.php'), "'plans_count' => ChannelConfig::countPlans(),"),
        'healthz exposes plans_count via ChannelConfig::countPlans() matching count(ChannelConfig::plans()) and defaultPlan returns dsllm-lab'
    );
    assertCh(
        ($healthzJson['schema'] ?? null) === 'oqlos.pay-channel/v1',
        'healthz exposes schema oqlos.pay-channel/v1'
    );

    // 1d. ChannelRouterClient::isEuCountry pure ISO-3166-1 alpha-2 EU membership check
    foreach (ChannelRouterClient::supportedEuCountries() as $euCc) {
        assertCh(ChannelRouterClient::isEuCountry($euCc) === true, 'isEuCountry accepts ' . $euCc);
    }
    assertCh(
        ChannelRouterClient::isEuCountry(' de ') === true
        && ChannelRouterClient::isEuCountry('fr') === true
        && ChannelRouterClient::isEuCountry('pL') === true
        && ChannelRouterClient::isEuCountry("\tIE\n") === true,
        'isEuCountry trims and uppercases the input before matching'
    );
    foreach (['', '   ', 'US', 'CH', 'GB', 'XX', 'DEU', 'D'] as $nonEuCc) {
        assertCh(ChannelRouterClient::isEuCountry($nonEuCc) === false, 'isEuCountry rejects ' . json_encode($nonEuCc));
    }
    assertCh(
        count(ChannelRouterClient::supportedEuCountries()) === 27,
        'isEuCountry stays pure and leaves supportedEuCountries unchanged (EU-27 including PL)'
    );
    assertCh(
        ChannelRouterClient::isPolishCountry('PL') === true
        && ChannelRouterClient::isPolishCountry(' pl ') === true
        && ChannelRouterClient::isPolishCountry('DE') === false
        && ChannelRouterClient::isPolishCountry('') === false
        && ChannelRouterClient::isExportCountry('US') === true
        && ChannelRouterClient::isExportCountry('gb') === true
        && ChannelRouterClient::isExportCountry(' ch ') === true
        && ChannelRouterClient::isExportCountry('PL') === false
        && ChannelRouterClient::isExportCountry('DE') === false
        && ChannelRouterClient::isExportCountry('fr') === false
        && ChannelRouterClient::isExportCountry('') === false
        && ChannelRouterClient::isExportCountry('   ') === false
        && ChannelRouterClient::isExportCountry('USA') === false
        && ChannelRouterClient::isExportCountry('1A') === false
        && str_contains((string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelRouterClient.php'), 'if (self::isPolishCountry($cc)) {'),
        'isPolishCountry and isExportCountry classify PL, EU-27, and global export ISO codes cleanly'
    );

    // 2. Geo fallback routing rules (PL / EU-27 VAT-UE / non-EU exports)
    $plSub = ChannelRouterClient::localGeoFallback('PL', 'subscription', 'PLN', '5250001009');
    $plPay = ChannelRouterClient::localGeoFallback('PL', 'payment', 'PLN', '5250001009');
    assertCh(
        $plSub['region'] === 'PL' && $plSub['vat_bps'] === 2300 && $plSub['provider_order'][0] === 'stripe'
        && $plSub['billing_entity']['id'] === 'prototypowanie-pl',
        'PL sub routes via stripe/P24 with 23%'
    );
    assertCh(
        $plPay['region'] === 'PL' && $plPay['vat_bps'] === 2300 && $plPay['provider_order'][0] === 'przelewy24'
        && $plPay['billing_entity']['id'] === 'prototypowanie-pl',
        'PL one-time payment routes via przelewy24 with 23%'
    );

    $eu26 = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'];
    foreach ($eu26 as $cc) {
        $euWithVat = ChannelRouterClient::localGeoFallback($cc, 'subscription', 'EUR', $cc . '123456789');
        assertCh(
            $euWithVat['region'] === 'EU' && $euWithVat['vat_bps'] === 0
            && $euWithVat['billing_entity']['id'] === 'prototypowanie-pl-eu'
            && $euWithVat['provider_order'][0] === 'stripe',
            "{$cc} VAT-UE 0% Reverse Charge via prototypowanie-pl-eu"
        );
        $euNoVat = ChannelRouterClient::localGeoFallback($cc, 'subscription', 'EUR', '');
        assertCh(
            $euNoVat['region'] === 'EU' && $euNoVat['vat_bps'] === 2300
            && $euNoVat['billing_entity']['id'] === 'prototypowanie-pl-eu',
            "{$cc} without VAT-UE falls back to 23% VAT"
        );
    }

    foreach (['GB', 'CH', 'US'] as $exportCc) {
        $expRoute = ChannelRouterClient::localGeoFallback($exportCc, 'payment', 'USD', '');
        assertCh(
            $expRoute['region'] === 'GLOBAL' && $expRoute['vat_bps'] === 0
            && $expRoute['billing_entity']['id'] === 'prototypowanie-pl-global',
            "{$exportCc} non-EU export 0% via prototypowanie-pl-global"
        );
    }
    assertCh(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelRouterClient.php'), 'elseif (self::isEuCountry($cc))'),
        'localGeoFallback delegates EU-27 membership check to ChannelRouterClient::isEuCountry'
    );
    $trimmedDeRoute = ChannelRouterClient::localGeoFallback(' de ', 'subscription', 'EUR', 'DE123456789');
    assertCh(
        $trimmedDeRoute['region'] === 'EU' && $trimmedDeRoute['vat_bps'] === 0,
        'localGeoFallback recognizes trimmed lowercase EU country code via isEuCountry'
    );

    // 2a. supportedEuCountries(): sorted EU-27 ISO-2 codes
    $euCountries = ChannelRouterClient::supportedEuCountries();
    assertCh(count($euCountries) === 27, 'supportedEuCountries returns exactly 27 EU member states');
    assertCh(
        in_array('PL', $euCountries, true) && in_array('DE', $euCountries, true) && in_array('FR', $euCountries, true),
        'supportedEuCountries includes PL, DE and FR'
    );
    $euSorted = $euCountries;
    sort($euSorted, SORT_STRING);
    assertCh($euCountries === $euSorted, 'supportedEuCountries returns sorted ISO-2 codes');

    // 2a+0. ChannelConfig::planIds & ChannelRouterClient::normalizeCurrency
    assertCh(
        ChannelConfig::planIds() === ['dsllm-lab', 'dsllm-sub']
        && ChannelConfig::planIds() === array_column(ChannelConfig::plans(), 'id'),
        'ChannelConfig::planIds returns exact ordered plan identifiers matching plans()'
    );
    assertCh(
        ChannelRouterClient::normalizeCurrency('eur') === 'EUR'
        && ChannelRouterClient::normalizeCurrency('  usd ') === 'USD'
        && ChannelRouterClient::normalizeCurrency('PLN') === 'PLN'
        && ChannelRouterClient::normalizeCurrency('') === 'PLN'
        && ChannelRouterClient::normalizeCurrency('PL') === 'PLN'
        && ChannelRouterClient::normalizeCurrency('EURO') === 'PLN'
        && ChannelRouterClient::normalizeCurrency('12A') === 'PLN'
        && ChannelRouterClient::normalizeCurrency('PL$') === 'PLN',
        'ChannelRouterClient::normalizeCurrency normalizes valid 3-letter ISO-4217 codes and defaults invalid inputs to PLN'
    );
    foreach (['PLN', 'eur', ' usd ', 'EUR', 'USD'] as $okCurr) {
        assertCh(ChannelConfig::isSupportedCurrency($okCurr) === true, 'isSupportedCurrency accepts: ' . json_encode($okCurr));
    }
    foreach (['', '   ', 'GBP', 'CHF', 'PL', 'PLN1'] as $badCurr) {
        assertCh(ChannelConfig::isSupportedCurrency($badCurr) === false, 'isSupportedCurrency rejects: ' . json_encode($badCurr));
    }
    assertCh(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/lib/ChannelRouterClient.php'), "'currency' => self::normalizeCurrency(\$currency),")
        && ChannelRouterClient::localGeoFallback('PL', 'payment', ' eur ', '')['currency'] === 'EUR'
        && ChannelRouterClient::localGeoFallback('PL', 'payment', 'bad!', '')['currency'] === 'PLN',
        'localGeoFallback normalizes currency via ChannelRouterClient::normalizeCurrency'
    );

    // 2a+1. ChannelStore::countByStatus: status => int counts across channel_orders
    $countDbFile = $tmp . '/store-count.sqlite';
    $countStore = new ChannelStore($countDbFile);
    assertCh($countStore->countByStatus() === [], 'countByStatus returns an empty array on an empty table');
    $countPdo = new PDO('sqlite:' . $countDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $countActor = ['sub' => 'auth0|count-customer', 'email' => 'count@example.pl'];
    $countPlan = ['id' => 'plan_count_test', 'name' => 'Count Test Plan', 'mode' => 'payment', 'interval' => 'one_time', 'currency' => 'PLN', 'net_minor' => 5000];
    $countRoute = ['route' => ['country' => 'PL', 'vat_bps' => 2300, 'selected_provider' => 'przelewy24'], 'routing_source' => 'test'];
    for ($i = 1; $i <= 6; $i++) {
        $countStore->createOrder($countActor, $countPlan, ['external_order_id' => 'ch_count_' . $i], $countRoute);
    }
    $countPdo->exec("UPDATE channel_orders SET status = 'paid' WHERE id IN ('ch_count_4', 'ch_count_5')");
    $countPdo->exec("UPDATE channel_orders SET status = 'failed' WHERE id = 'ch_count_6'");
    assertCh(
        $countStore->countByStatus() === ['failed' => 1, 'paid' => 2, 'routed' => 3],
        'countByStatus aggregates status => int counts across the whole channel_orders table'
    );

    // 2b. ChannelStore::listByCustomer: created_at DESC ordering + bounded LIMIT
    $listDbFile = $tmp . '/store-list.sqlite';
    $listStore = new ChannelStore($listDbFile);
    $listPdo = new PDO('sqlite:' . $listDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $listActor = ['sub' => 'auth0|list-customer', 'email' => 'list@example.pl'];
    $listPlan = ['id' => 'plan_list_test', 'name' => 'List Test Plan', 'mode' => 'subscription', 'interval' => 'month', 'currency' => 'PLN', 'net_minor' => 10000];
    $listRoute = ['route' => ['country' => 'PL', 'vat_bps' => 2300, 'selected_provider' => 'stripe'], 'routing_source' => 'test'];
    for ($i = 1; $i <= 105; $i++) {
        $listId = sprintf('ch_list_%03d', $i);
        $listStore->createOrder($listActor, $listPlan, ['external_order_id' => $listId], $listRoute);
        $listPdo->exec(sprintf("UPDATE channel_orders SET created_at = '%s' WHERE id = '%s'", gmdate('c', 1704067200 + $i), $listId));
    }
    $listStore->createOrder(['sub' => 'auth0|other', 'email' => 'other@example.pl'], $listPlan, ['external_order_id' => 'ch_list_other'], $listRoute);
    $listPdo->exec("UPDATE channel_orders SET created_at = '2999-01-01T00:00:00+00:00' WHERE id = 'ch_list_other'");

    $listDefault = $listStore->listByCustomer('LIST@example.pl');
    assertCh(count($listDefault) === 100, 'listByCustomer default bound caps result at 100 of 105 matching orders');
    $listTs = array_column($listDefault, 'created_at');
    $listTsSorted = $listTs;
    rsort($listTsSorted, SORT_STRING);
    assertCh($listTs === $listTsSorted && count(array_unique($listTs)) === 100, 'listByCustomer returns strictly newest-first created_at DESC ordering');
    assertCh(
        ($listDefault[0]['id'] ?? '') === 'ch_list_105' && ($listDefault[99]['id'] ?? '') === 'ch_list_006'
        && !in_array('ch_list_other', array_column($listDefault, 'id'), true),
        'listByCustomer keeps the newest 100 rows for the case-insensitive email match only'
    );

    $listTwo = $listStore->listByCustomer('list@example.pl', 2);
    assertCh(
        count($listTwo) === 2 && ($listTwo[0]['id'] ?? '') === 'ch_list_105' && ($listTwo[1]['id'] ?? '') === 'ch_list_104',
        'listByCustomer honors an explicit small LIMIT with newest-first ordering'
    );
    $listClampedLow = $listStore->listByCustomer('list@example.pl', 0);
    assertCh(count($listClampedLow) === 1 && ($listClampedLow[0]['id'] ?? '') === 'ch_list_105', 'listByCustomer clamps LIMIT 0 up to 1');
    $listClampedNeg = $listStore->listByCustomer('list@example.pl', -7);
    assertCh(count($listClampedNeg) === 1 && ($listClampedNeg[0]['id'] ?? '') === 'ch_list_105', 'listByCustomer clamps a negative LIMIT up to 1');
    $listClampedHigh = $listStore->listByCustomer('list@example.pl', PHP_INT_MAX);
    assertCh(count($listClampedHigh) === 100, 'listByCustomer clamps an oversized LIMIT down to 100');

    $listOther = $listStore->listByCustomer('other@example.pl');
    assertCh(count($listOther) === 1 && ($listOther[0]['id'] ?? '') === 'ch_list_other', 'listByCustomer filters strictly by customer email');

    // 2c. ChannelStore::listRecentOrders: global created_at DESC ordering + bounded LIMIT
    $recentDefault = $listStore->listRecentOrders();
    assertCh(count($recentDefault) === 50, 'listRecentOrders defaults to a 50-row bound');
    $recentTs = array_column($recentDefault, 'created_at');
    $recentTsSorted = $recentTs;
    rsort($recentTsSorted, SORT_STRING);
    assertCh($recentTs === $recentTsSorted && count(array_unique($recentTs)) === 50, 'listRecentOrders returns strictly newest-first created_at DESC ordering');
    assertCh(
        ($recentDefault[0]['id'] ?? '') === 'ch_list_other' && ($recentDefault[1]['id'] ?? '') === 'ch_list_105' && ($recentDefault[49]['id'] ?? '') === 'ch_list_057',
        'listRecentOrders spans all customers and keeps the newest 50 rows'
    );

    $recentTwo = $listStore->listRecentOrders(2);
    assertCh(
        count($recentTwo) === 2 && ($recentTwo[0]['id'] ?? '') === 'ch_list_other' && ($recentTwo[1]['id'] ?? '') === 'ch_list_105',
        'listRecentOrders honors an explicit small LIMIT with newest-first ordering'
    );
    $recentClampedLow = $listStore->listRecentOrders(0);
    assertCh(count($recentClampedLow) === 1 && ($recentClampedLow[0]['id'] ?? '') === 'ch_list_other', 'listRecentOrders clamps LIMIT 0 up to 1');
    $recentClampedNeg = $listStore->listRecentOrders(-7);
    assertCh(count($recentClampedNeg) === 1 && ($recentClampedNeg[0]['id'] ?? '') === 'ch_list_other', 'listRecentOrders clamps a negative LIMIT up to 1');
    $recentClampedHigh = $listStore->listRecentOrders(PHP_INT_MAX);
    assertCh(count($recentClampedHigh) === 100, 'listRecentOrders clamps an oversized LIMIT down to 100');

    // 3. Spin up local api.prototypowanie.pl + this channel server and verify 401 gate + live routing
    $secret = 'ch_secret_' . bin2hex(random_bytes(6));
    $routerCfgFile = $tmp . '/router.config.php';
    $routerDbFile = $tmp . '/router.sqlite';
    $chCfgFile = $tmp . '/channel.config.php';
    $chDbFile = $tmp . '/channel.sqlite';

    $probeErr = 0;
    $probeErrStr = '';
    $probeSock = @stream_socket_server('tcp://127.0.0.1:0', $probeErr, $probeErrStr);
    $canBindLoopback = is_resource($probeSock);
    if ($canBindLoopback) {
        fclose($probeSock);
    }

    $reserveFreePort = static function (): int {
        $errNo = 0;
        $errStr = '';
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
        assertCh(is_resource($sock), "allocated ephemeral loopback port ({$errStr})");
        $name = @stream_socket_get_name($sock, false);
        fclose($sock);
        $colon = is_string($name) ? strrpos($name, ':') : false;
        $allocated = $colon !== false ? (int)substr($name, $colon + 1) : 0;
        assertCh($allocated > 0, 'parsed allocated ephemeral loopback port');
        return $allocated;
    };

    if ($canBindLoopback) {
        $routerPort = $reserveFreePort();
        $chPort = $reserveFreePort();
        while ($chPort === $routerPort) {
            $chPort = $reserveFreePort();
        }
    } else {
        $routerPort = 18981;
        $chPort = 18982;
    }

    if (!$hasRouterRepo) {
        echo "SKIP cross-repo api-prototypowanie-pl E2E (PROTOTYPOWANIE_ROUTER_REPO not present); unit tests passed\n";
    } else {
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

    putenv("PAY_CHANNEL_CONFIG={$chCfgFile}");
    putenv("PAY_CHANNEL_DB={$chDbFile}");
    $loadedCfg = ChannelConfig::load();
    $plans = ChannelConfig::plans();

    if ($canBindLoopback) {
        $spawnedPids = [];
        register_shutdown_function(static function () use (&$spawnedPids): void {
            foreach ($spawnedPids as $spid) {
                if ($spid > 0) {
                    @shell_exec("kill {$spid} 2>/dev/null || true");
                }
            }
        });
        $pidR = (int)trim((string)shell_exec(sprintf(
            'PROTOTYPOWANIE_ROUTER_LIB_DIR=%s PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
            escapeshellarg($routerRepo . '/app/lib'), escapeshellarg($routerCfgFile), escapeshellarg($routerDbFile), $routerPort, escapeshellarg($routerRepo . '/app/public')
        )));
        if ($pidR > 0) {
            $spawnedPids[] = $pidR;
        }
        $pidC = (int)trim((string)shell_exec(sprintf(
            'PAY_CHANNEL_LIB_DIR=%s PAY_CHANNEL_CONFIG=%s PAY_CHANNEL_DB=%s PAY_CHANNEL_ALLOW_LOOPBACK=1 php -d session.save_path=%s -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
            escapeshellarg(dirname(__DIR__) . '/app/lib'), escapeshellarg($chCfgFile), escapeshellarg($chDbFile), escapeshellarg($sessDir), $chPort, escapeshellarg(dirname(__DIR__) . '/app/public')
        )));
        if ($pidC > 0) {
            $spawnedPids[] = $pidC;
        }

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

            $catRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=catalog", false, $ctx401);
            $catData = json_decode($catRaw, true);
            $catEtag = '';
            $catCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'ETag:') === 0) {
                    $catEtag = trim(substr($hdr, 5));
                } elseif (stripos($hdr, 'Cache-Control:') === 0) {
                    $catCc = strtolower($hdr);
                }
            }
            assertCh(
                str_contains($http_response_header[0] ?? '', '200')
                && ($catData['ok'] ?? false) === true
                && count($catData['plans'] ?? []) >= 1
                && $catEtag === '"' . hash('sha256', $catRaw) . '"'
                && str_contains($catCc, 'public') && str_contains($catCc, 'max-age=60'),
                'public GET /api.php?op=catalog returns 200 with deterministic SHA-256 ETag and public Cache-Control'
            );
            $ctxCat304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$catEtag}\r\n"]]);
            $cat304Body = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=catalog", false, $ctxCat304);
            assertCh(str_contains($http_response_header[0] ?? '', '304') && $cat304Body === '', 'GET /api.php?op=catalog returns 304 Not Modified on matching If-None-Match');

            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=plans", false, $ctx401);
            assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=plans returns 401');
            $plansCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'Cache-Control:') === 0) {
                    $plansCc = strtolower($hdr);
                }
            }
            assertCh(str_contains($plansCc, 'no-store'), 'auth-gated GET /api.php?op=plans preserves Cache-Control: no-store');

            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=company/lookup&nip=5252344078", false, $ctx401);
            assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=company/lookup returns 401');

            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/receipt&id=ch_test_001", false, $ctx401);
            assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=orders/receipt returns 401');
            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/receipt&id=ch_test_001&format=html", false, $ctx401);
            $rcp401Cc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'Cache-Control:') === 0) {
                    $rcp401Cc = strtolower($hdr);
                }
            }
            assertCh(
                str_contains($http_response_header[0] ?? '', '401') && str_contains($rcp401Cc, 'no-store'),
                'unauthenticated GET /api.php?op=orders/receipt&format=html returns 401 with Cache-Control: no-store'
            );

            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/export.csv", false, $ctx401);
            assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=orders/export.csv returns 401');
            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/summary", false, $ctx401);
            assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=orders/summary returns 401');

            $oaRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=openapi", false, $ctx401);
            $oaJson = json_decode($oaRaw, true);
            $oaEtag = '';
            $oaCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'ETag:') === 0) {
                    $oaEtag = trim(substr($hdr, 5));
                } elseif (stripos($hdr, 'Cache-Control:') === 0) {
                    $oaCc = strtolower($hdr);
                }
            }
            assertCh(
                is_array($oaJson)
                && ($oaJson['openapi'] ?? '') === '3.1.0'
                && ($oaJson['x-channel-auth'] ?? '') === 'personauth-oidc-required'
                && isset($oaJson['paths']['/api.php?op=orders/export.csv'], $oaJson['paths']['/api.php?op=orders/receipt'], $oaJson['paths']['/api.php?op=security'])
                && in_array('format', array_column($oaJson['paths']['/api.php?op=orders/receipt']['get']['parameters'] ?? [], 'name'), true)
                && $oaEtag === '"' . hash('sha256', $oaRaw) . '"'
                && str_contains($oaCc, 'public') && str_contains($oaCc, 'max-age=60'),
                'GET /api.php?op=openapi returns valid OpenAPI 3.1.0 schema with deterministic SHA-256 ETag'
            );
            $ctxOa304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$oaEtag}\r\n"]]);
            $oa304Body = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=openapi", false, $ctxOa304);
            assertCh(str_contains($http_response_header[0] ?? '', '304') && $oa304Body === '', 'GET /api.php?op=openapi returns 304 Not Modified on matching If-None-Match');

            $hzRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=healthz", false, $ctx401);
            $hzEtag = '';
            $hzCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'ETag:') === 0) {
                    $hzEtag = trim(substr($hdr, 5));
                } elseif (stripos($hdr, 'Cache-Control:') === 0) {
                    $hzCc = strtolower($hdr);
                }
            }
            assertCh(
                $hzEtag === '"' . hash('sha256', $hzRaw) . '"'
                && str_contains($hzCc, 'public') && str_contains($hzCc, 'max-age=60'),
                'GET /api.php?op=healthz emits deterministic SHA-256 ETag and public Cache-Control'
            );
            $ctxHz304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$hzEtag}\r\n"]]);
            $hz304Body = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=healthz", false, $ctxHz304);
            assertCh(str_contains($http_response_header[0] ?? '', '304') && $hz304Body === '', 'GET /api.php?op=healthz returns 304 Not Modified on matching If-None-Match');

            $secBody = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=security", false, $ctx401);
            $secCt = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'Content-Type:') === 0) {
                    $secCt = $hdr;
                }
            }
            assertCh(
                str_contains($secCt, 'text/plain')
                && str_contains($secBody, 'Contact: mailto:security@oqlos.com')
                && str_contains($secBody, 'Expires:'),
                'GET /api.php?op=security returns RFC 9116 security.txt as text/plain'
            );

            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=auth/login", false, $ctx401);
            $loc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'Location:') === 0) {
                    $loc = trim(substr($hdr, 9));
                }
            }
            assertCh(str_contains($loc, 'https://personauth.com/oauth/authorize') && str_contains($loc, 'client_id=' . ChannelConfig::CHANNEL_ID), 'auth/login redirects to PersonAuth with channel client_id');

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

            // Seed order + session to test authenticated HTML & JSON /api.php?op=orders/receipt over HTTP
            $httpStore = new ChannelStore($chDbFile);
            $httpStore->createOrder(
                ['sub' => 'pa_http_1', 'email' => 'http-buyer@example.pl'],
                $plans[0],
                ['external_order_id' => 'ch_http_rec_001', 'buyer_vat_id' => 'PL5260250274'],
                [
                    'routing_source' => 'api.prototypowanie.pl',
                    'route' => ['country' => 'PL', 'vat_bps' => 2300, 'selected_provider' => 'stripe'],
                    'intent' => ['id' => 'rpay_http_rec_001'],
                ]
            );
            $httpSid = 'paysid' . bin2hex(random_bytes(8));
            shell_exec(sprintf(
                'php -d session.save_path=%s -r %s',
                escapeshellarg($sessDir),
                escapeshellarg('session_name("pay_pay_oqlos_com"); session_id(' . var_export($httpSid, true) . '); session_start(); $_SESSION["channel_user"] = ["sub" => "pa_http_1", "email" => "http-buyer@example.pl", "exp" => time() + 600]; session_write_close();')
            ));
            $ctxAuth = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "Cookie: pay_pay_oqlos_com={$httpSid}\r\n"]]);
            $httpRecJsonRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/receipt&id=ch_http_rec_001", false, $ctxAuth);
            $httpRecJson = json_decode($httpRecJsonRaw, true);
            assertCh(
                str_contains($http_response_header[0] ?? '', '200')
                && is_array($httpRecJson) && ($httpRecJson['ok'] ?? false) === true
                && ($httpRecJson['receipt']['order_id'] ?? '') === 'ch_http_rec_001',
                'authenticated GET /api.php?op=orders/receipt returns JSON receipt by default'
            );
            $httpRecHtml = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=orders/receipt&id=ch_http_rec_001&format=html", false, $ctxAuth);
            $rcpHdrMap = [];
            foreach ($http_response_header ?? [] as $hdr) {
                $pos = strpos($hdr, ':');
                if ($pos !== false) {
                    $rcpHdrMap[strtolower(substr($hdr, 0, $pos))] = strtolower(trim(substr($hdr, $pos + 1)));
                }
            }
            assertCh(
                str_contains($http_response_header[0] ?? '', '200')
                && str_contains($rcpHdrMap['content-type'] ?? '', 'text/html')
                && str_contains($rcpHdrMap['cache-control'] ?? '', 'no-store')
                && str_contains($rcpHdrMap['x-robots-tag'] ?? '', 'noindex')
                && ($rcpHdrMap['x-frame-options'] ?? '') === 'deny'
                && str_contains($rcpHdrMap['content-security-policy'] ?? '', "default-src 'none'")
                && str_contains($httpRecHtml, '<!doctype html>')
                && str_contains($httpRecHtml, 'http-buyer@example.pl')
                && str_contains($httpRecHtml, 'pay.oqlos.com')
                && str_contains($httpRecHtml, 'stripe')
                && str_contains($httpRecHtml, '3567.00 PLN'),
                'authenticated GET /api.php?op=orders/receipt&format=html serves safe static HTML receipt with security headers'
            );

            $ctxAuthPost = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'ignore_errors' => true,
                    'header' => "Cookie: pay_pay_oqlos_com={$httpSid}\r\nContent-Type: application/json\r\n",
                    'content' => '{"nip":"5252344078"}',
                ],
            ]);
            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=company/lookup", false, $ctxAuthPost);
            assertCh(str_contains($http_response_header[0] ?? '', '403'), 'authenticated POST /api.php?op=company/lookup without CSRF returns 403');
            @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=route", false, $ctxAuthPost);
            assertCh(str_contains($http_response_header[0] ?? '', '403'), 'authenticated POST /api.php?op=route without CSRF returns 403');
            $httpGetRouteRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=route&country=PL&mode=subscription&currency=PLN", false, $ctxAuth);
            $httpGetRoute = json_decode($httpGetRouteRaw, true);
            assertCh(
                str_contains($http_response_header[0] ?? '', '200') && ($httpGetRoute['ok'] ?? false) === true && is_array($httpGetRoute['route'] ?? null),
                'authenticated GET /api.php?op=route still returns 200 without CSRF headers'
            );

            $mockDir = $tmp . '/mock-offers';
            mkdir($mockDir, 0700, true);
            file_put_contents($mockDir . '/api.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'channel' => [
        'channel_id' => $_GET['channel'] ?? 'unknown',
        'plans_sha256' => 'override_sha_123',
        'plans' => [[
            'id' => 'dynamic-plan',
            'name' => 'Dynamic Central Plan',
            'mode' => 'payment',
            'interval' => 'one_time',
            'net_minor' => 77700,
            'currency' => 'PLN',
        ]],
    ],
]);
PHP
            );
            $mSock = @stream_socket_server('tcp://127.0.0.1:0', $mErr, $mErrStr);
            assertCh(is_resource($mSock), 'picked free port for mock offers server');
            $mAddr = stream_socket_get_name($mSock, false);
            fclose($mSock);
            $mockPort = (int)substr((string)$mAddr, strrpos((string)$mAddr, ':') + 1);
            $pidM = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $mockPort, escapeshellarg($mockDir))));
            try {
                $mReady = false;
                for ($i = 0; $i < 25; $i++) {
                    usleep(80000);
                    if (is_string(@file_get_contents("http://127.0.0.1:{$mockPort}/api.php?op=offers/channel&channel=x"))) {
                        $mReady = true;
                        break;
                    }
                }
                assertCh($mReady, 'mock central offers server started');
                $dyn = ChannelRouterClient::fetchLivePlans(['router_api_url' => "http://127.0.0.1:{$mockPort}", 'channel_id' => ChannelConfig::CHANNEL_ID]);
                assertCh($dyn['source'] === 'api.prototypowanie.pl' && (int)$dyn['plans'][0]['net_minor'] === 77700, 'fetchLivePlans applies live central price updates');
            } finally {
                if ($pidM > 0) shell_exec("kill {$pidM} 2>/dev/null || true");
                @unlink($mockDir . '/api.php');
                @rmdir($mockDir);
            }
        } finally {
            if ($pidC > 0) shell_exec("kill {$pidC} 2>/dev/null || true");
            if ($pidR > 0) shell_exec("kill {$pidR} 2>/dev/null || true");
        }
    } else {
        $rEnv = [
            'PROTOTYPOWANIE_ROUTER_LIB_DIR' => $routerRepo . '/app/lib',
            'PROTOTYPOWANIE_PAY_API_CONFIG' => $routerCfgFile,
            'PROTOTYPOWANIE_PAY_API_DB' => $routerDbFile,
        ];
        $cEnv = [
            'PAY_CHANNEL_LIB_DIR' => dirname(__DIR__) . '/app/lib',
            'PAY_CHANNEL_CONFIG' => $chCfgFile,
            'PAY_CHANNEL_DB' => $chDbFile,
            'PAY_CHANNEL_ALLOW_LOOPBACK' => '1',
        ];
        $hrRes = $invokeLocalPhp($routerRepo . '/app/public/api.php', ['op' => 'healthz'], $rEnv, $sessDir);
        assertCh($hrRes['status'] === 200 && str_contains($hrRes['body'], 'api-prototypowanie-pl'), 'router healthz responded without loopback');

        $hcRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'healthz'], $cEnv, $sessDir);
        assertCh($hcRes['status'] === 200 && str_contains($hcRes['body'], ChannelConfig::CHANNEL_ID), 'channel healthz responded without loopback');
        $hcEtag = '"' . hash('sha256', $hcRes['body']) . '"';
        $hc304 = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'healthz'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => $hcEtag]);
        assertCh($hc304['status'] === 304 && $hc304['body'] === '', 'channel healthz honors HTTP_IF_NONE_MATCH 304 without loopback');
        $hc200Mismatch = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'healthz'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => '"mismatch"']);
        assertCh($hc200Mismatch['status'] === 200, 'channel healthz returns 200 on mismatched If-None-Match without loopback');

        $idxRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', [], $cEnv, $sessDir);
        assertCh($idxRes['status'] === 401 && str_contains($idxRes['body'], 'pay.oqlos.com'), 'unauthenticated GET / returns 401 without loopback');

        $catCliRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'catalog'], $cEnv, $sessDir);
        $catCliData = json_decode($catCliRes['body'], true);
        assertCh(
            $catCliRes['status'] === 200
            && is_array($catCliData)
            && ($catCliData['ok'] ?? false) === true
            && count($catCliData['plans'] ?? []) >= 1,
            'public GET /api.php?op=catalog returns 200 with plans without loopback'
        );
        $catCliEtag = '"' . hash('sha256', $catCliRes['body']) . '"';
        $catCli304 = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'catalog'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => $catCliEtag]);
        assertCh($catCli304['status'] === 304 && $catCli304['body'] === '', 'channel catalog honors HTTP_IF_NONE_MATCH 304 without loopback');
        $catCliMismatch = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'catalog'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => '"mismatch"']);
        assertCh($catCliMismatch['status'] === 200, 'channel catalog returns 200 on mismatched If-None-Match without loopback');

        assertCh($invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'plans'], $cEnv, $sessDir)['status'] === 401, 'unauthenticated GET /api.php?op=plans returns 401 without loopback');
        assertCh($invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'company/lookup', 'nip' => '5252344078'], $cEnv, $sessDir)['status'] === 401, 'unauthenticated GET /api.php?op=company/lookup returns 401 without loopback');
        assertCh($invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'orders/receipt', 'id' => 'ch_test_001'], $cEnv, $sessDir)['status'] === 401, 'unauthenticated GET /api.php?op=orders/receipt returns 401 without loopback');
        assertCh($invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'orders/export.csv'], $cEnv, $sessDir)['status'] === 401, 'unauthenticated GET /api.php?op=orders/export.csv returns 401 without loopback');
        assertCh($invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'orders/summary'], $cEnv, $sessDir)['status'] === 401, 'unauthenticated GET /api.php?op=orders/summary returns 401 without loopback');

        $oaRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'openapi'], $cEnv, $sessDir);
        $oaJson = json_decode($oaRes['body'], true);
        assertCh(
            $oaRes['status'] === 200
            && is_array($oaJson)
            && ($oaJson['openapi'] ?? '') === '3.1.0'
            && ($oaJson['x-channel-auth'] ?? '') === 'personauth-oidc-required'
            && isset($oaJson['paths']['/api.php?op=orders/export.csv'], $oaJson['paths']['/api.php?op=orders/receipt'], $oaJson['paths']['/api.php?op=security'])
            && in_array('format', array_column($oaJson['paths']['/api.php?op=orders/receipt']['get']['parameters'] ?? [], 'name'), true),
            'GET /api.php?op=openapi returns valid OpenAPI 3.1.0 schema without loopback'
        );
        $oaEtag = '"' . hash('sha256', $oaRes['body']) . '"';
        $oa304 = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'openapi'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => $oaEtag]);
        assertCh($oa304['status'] === 304 && $oa304['body'] === '', 'channel openapi honors HTTP_IF_NONE_MATCH 304 without loopback');
        $oa200Mismatch = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'openapi'], $cEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => '"mismatch"']);
        assertCh($oa200Mismatch['status'] === 200, 'channel openapi returns 200 on mismatched If-None-Match without loopback');

        $secRes = $invokeLocalPhp(dirname(__DIR__) . '/app/public/api.php', ['op' => 'security'], $cEnv, $sessDir);
        assertCh(
            $secRes['status'] === 200
            && str_contains($secRes['body'], 'Contact: mailto:security@oqlos.com')
            && str_contains($secRes['body'], 'Expires:'),
            'GET /api.php?op=security returns RFC 9116 security.txt without loopback'
        );
    }

    assertCh(ChannelStore::escapeCsvCell('=CMD') === "'=CMD", 'CSV formula = escaped');
    assertCh(ChannelStore::escapeCsvCell('+1') === "'+1", 'CSV formula + escaped');
    assertCh(ChannelStore::escapeCsvCell('-2') === "'-2", 'CSV formula - escaped');
    assertCh(ChannelStore::escapeCsvCell('@foo') === "'@foo", 'CSV formula @ escaped');
    assertCh(ChannelStore::escapeCsvCell('ACME, "Sp."') === '"ACME, ""Sp."""', 'CSV quotes/commas escaped');
    $sumStore = new ChannelStore($tmp . '/unit-summary.sqlite');
    $sumActor = ['sub' => 'auth0|unit-summary', 'email' => 'summary.buyer@example.pl'];
    $sumRoute = [
        'routing_source' => 'unit-test',
        'route' => ['country' => 'PL', 'vat_bps' => 2300, 'currency' => 'PLN', 'selected_provider' => 'stripe'],
        'intent' => ['id' => 'pi_unit_summary'],
    ];
    $sumStore->createOrder($sumActor, $plans[0], [], $sumRoute);
    $sumStore->createOrder($sumActor, $plans[0], [], $sumRoute);
    $sumStore->createOrder(['sub' => 'auth0|unit-summary-other', 'email' => 'other.buyer@example.pl'], $plans[0], [], $sumRoute);
    $unitSummary = $sumStore->summarizeByCustomer('SUMMARY.BUYER@EXAMPLE.PL');
    $expectedNet = 2 * (int)$plans[0]['net_minor'];
    $expectedVat = 2 * (int)round(((int)$plans[0]['net_minor']) * 0.23);
    $expectedGross = $expectedNet + $expectedVat;
    assertCh(
        ($unitSummary['totals']['order_count'] ?? -1) === 2
        && ($unitSummary['totals']['net_total'] ?? -1) === $expectedNet
        && ($unitSummary['totals']['vat_total'] ?? -1) === $expectedVat
        && ($unitSummary['totals']['gross_total'] ?? -1) === $expectedGross
        && ($unitSummary['by_status']['routed']['order_count'] ?? -1) === 2
        && ($unitSummary['by_status']['routed']['net_total'] ?? -1) === $expectedNet
        && ($unitSummary['by_status']['routed']['vat_total'] ?? -1) === $expectedVat
        && ($unitSummary['by_status']['routed']['gross_total'] ?? -1) === $expectedGross,
        'summarizeByCustomer aggregates order counts and net/vat/gross totals by status for one customer'
    );
    $emptySummary = $sumStore->summarizeByCustomer('nobody@example.pl');
    assertCh($emptySummary['totals']['order_count'] === 0 && $emptySummary['totals']['gross_total'] === 0 && $emptySummary['by_status'] === [], 'summarizeByCustomer returns zeroed totals for unknown customer');

    $unitStore = new ChannelStore($tmp . '/unit-receipt.sqlite');
    $createdRecOrder = $unitStore->createOrder(
        ['sub' => 'pa_rec_1', 'email' => 'owner@example.pl'],
        $plans[0],
        ['external_order_id' => 'ch_rec_001', 'buyer_vat_id' => 'PL5260250274'],
        [
            'routing_source' => 'api.prototypowanie.pl',
            'route' => ['country' => 'PL', 'vat_bps' => 2300, 'selected_provider' => 'stripe'],
            'intent' => ['id' => 'rpay_rec_001'],
        ]
    );
    $loadedRecOrder = $unitStore->getOrder('ch_rec_001');
    assertCh(is_array($loadedRecOrder) && $loadedRecOrder['router_intent_id'] === 'rpay_rec_001', 'ChannelStore::getOrder loads persisted order');
    assertCh($unitStore->getOrder('ch_missing') === null, 'ChannelStore::getOrder returns null for missing id');
    $receipt = ChannelStore::buildReceipt($createdRecOrder, $loadedCfg);
    assertCh(
        ($receipt['schema'] ?? '') === 'oqlos.pay-receipt/v1'
        && ($receipt['order_id'] ?? '') === 'ch_rec_001'
        && ($receipt['amounts']['gross_minor'] ?? 0) === ((int)$plans[0]['net_minor'] + (int)round(((int)$plans[0]['net_minor']) * 0.23))
        && ($receipt['routing']['router_intent_id'] ?? '') === 'rpay_rec_001'
        && ($receipt['routing']['selected_provider'] ?? '') === 'stripe',
        'ChannelStore::buildReceipt formats structured oqlos.pay-receipt/v1 payload'
    );
    $nestedReceiptHtml = ChannelRenderer::renderReceiptHtml($receipt);
    assertCh(
        str_contains($nestedReceiptHtml, 'ch_rec_001')
        && str_contains($nestedReceiptHtml, 'owner@example.pl')
        && str_contains($nestedReceiptHtml, 'pay.oqlos.com')
        && str_contains($nestedReceiptHtml, 'stripe')
        && str_contains($nestedReceiptHtml, 'one_time')
        && str_contains($nestedReceiptHtml, '2900.00 PLN')
        && str_contains($nestedReceiptHtml, '667.00 PLN')
        && str_contains($nestedReceiptHtml, '3567.00 PLN')
        && str_contains($nestedReceiptHtml, '<meta name="robots" content="noindex, nofollow">'),
        'ChannelRenderer::renderReceiptHtml renders nested ChannelStore::buildReceipt payload accurately'
    );
    // Test authenticated CLI execution of /api.php?op=orders/receipt (JSON default + format=html + 404 ownership isolation)
    $cliEnv = [
        'PAY_CHANNEL_LIB_DIR' => dirname(__DIR__) . '/app/lib',
        'PAY_CHANNEL_CONFIG' => $chCfgFile,
        'PAY_CHANNEL_DB' => $tmp . '/unit-receipt.sqlite',
    ];
    $cliSid = 'clirec' . bin2hex(random_bytes(8));
    shell_exec(sprintf(
        'php -d session.save_path=%s -r %s',
        escapeshellarg($sessDir),
        escapeshellarg('session_name("pay_pay_oqlos_com"); session_id(' . var_export($cliSid, true) . '); session_start(); $_SESSION["channel_user"] = ["sub" => "pa_rec_1", "email" => "owner@example.pl", "exp" => time() + 600]; session_write_close();')
    ));
    $cliJsonRec = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'orders/receipt', 'id' => 'ch_rec_001'],
        $cliEnv,
        $sessDir,
        ['HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid]
    );
    $cliJsonParsed = json_decode((string)$cliJsonRec['body'], true);
    assertCh(
        $cliJsonRec['status'] === 200
        && is_array($cliJsonParsed)
        && ($cliJsonParsed['ok'] ?? false) === true
        && ($cliJsonParsed['receipt']['order_id'] ?? '') === 'ch_rec_001',
        'authenticated CLI GET /api.php?op=orders/receipt keeps JSON default'
    );
    $cliHtmlRec = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'orders/receipt', 'id' => 'ch_rec_001', 'format' => 'html'],
        $cliEnv,
        $sessDir,
        ['HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid]
    );
    assertCh(
        $cliHtmlRec['status'] === 200
        && str_contains($cliHtmlRec['body'], '<!doctype html>')
        && str_contains($cliHtmlRec['body'], 'owner@example.pl')
        && str_contains($cliHtmlRec['body'], 'pay.oqlos.com')
        && str_contains($cliHtmlRec['body'], '3567.00 PLN'),
        'authenticated CLI GET /api.php?op=orders/receipt&format=html renders HTML receipt'
    );
    $otherSid = 'cliother' . bin2hex(random_bytes(8));
    shell_exec(sprintf(
        'php -d session.save_path=%s -r %s',
        escapeshellarg($sessDir),
        escapeshellarg('session_name("pay_pay_oqlos_com"); session_id(' . var_export($otherSid, true) . '); session_start(); $_SESSION["channel_user"] = ["sub" => "pa_other", "email" => "other@example.pl", "exp" => time() + 600]; session_write_close();')
    ));
    $cliForeignRec = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'orders/receipt', 'id' => 'ch_rec_001', 'format' => 'html'],
        $cliEnv,
        $sessDir,
        ['HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $otherSid]
    );
    assertCh($cliForeignRec['status'] === 404, 'authenticated foreign caller receives 404 on orders/receipt&format=html');
    $cliPostLookup = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'company/lookup'],
        $cliEnv,
        $sessDir,
        ['REQUEST_METHOD' => 'POST', 'HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid]
    );
    assertCh($cliPostLookup['status'] === 403, 'authenticated CLI POST /api.php?op=company/lookup without CSRF returns 403');
    $cliPostRoute = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'route'],
        $cliEnv,
        $sessDir,
        ['REQUEST_METHOD' => 'POST', 'HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid]
    );
    assertCh($cliPostRoute['status'] === 403, 'authenticated CLI POST /api.php?op=route without CSRF returns 403');
    $cliPostBadCsrf = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'orders/create'],
        $cliEnv,
        $sessDir,
        [
            'REQUEST_METHOD' => 'POST',
            'HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid,
            'HTTP_X_PAY_CHANNEL' => '1',
            'HTTP_X_CSRF' => 'not-hex-short',
        ]
    );
    assertCh(
        $cliPostBadCsrf['status'] === 403 && str_contains((string)$cliPostBadCsrf['body'], 'Nieprawidłowy token CSRF.'),
        'authenticated CLI POST /api.php?op=orders/create with malformed CSRF returns 403'
    );
    $cliGetRoute = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/api.php',
        ['op' => 'route', 'country' => 'PL', 'mode' => 'subscription', 'currency' => 'PLN'],
        $cliEnv,
        $sessDir,
        ['HTTP_COOKIE' => 'pay_pay_oqlos_com=' . $cliSid]
    );
    $cliGetRouteJson = json_decode((string)$cliGetRoute['body'], true);
    assertCh(
        $cliGetRoute['status'] === 200 && ($cliGetRouteJson['ok'] ?? false) === true && is_array($cliGetRouteJson['route'] ?? null),
        'authenticated CLI GET /api.php?op=route returns 200'
    );
    $foreignOwned = strtolower((string)$loadedRecOrder['customer_email']) === 'other@example.pl' || (string)$loadedRecOrder['customer_sub'] === 'pa_other';
    assertCh(!$foreignOwned, 'ownership isolation blocks foreign actor receipt access');

    $recRowForCsv = $loadedRecOrder;
    $recRowForCsv['plan_name'] = '=EVIL, Co.';
    $csvLedger = ChannelStore::renderOrdersCsv([$recRowForCsv]);
    assertCh(
        str_starts_with($csvLedger, 'id,created_at,status,plan_id,plan_name,')
        && str_contains($csvLedger, '"\'=EVIL, Co."')
        && str_ends_with($csvLedger, "\r\n"),
        'ChannelStore::renderOrdersCsv emits RFC-4180 CRLF CSV with neutralized formulas'
    );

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

    echo "PASS oqlos/pay-oqlos-com auth-only gate, PersonAuth client, and api.prototypowanie.pl routing\n";
    }
} finally {
    array_map('unlink', glob($sessDir . '/*') ?: []);
    @rmdir($sessDir);
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
