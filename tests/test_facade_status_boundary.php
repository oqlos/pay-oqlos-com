<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/ChannelConfig.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRouterClient.php';

use Onitok\Channel\ChannelRouterClient;

/**
 * Fixture check for INV-08: compare facade boundary vs upstream status source
 * on synthetic data without contacting live payment providers.
 */
function assertInv08(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$ssot = json_decode((string)file_get_contents($root . '/ssot/project.ssot.json'), true, 512, JSON_THROW_ON_ERROR);

assertInv08(($ssot['id'] ?? '') === 'oqlos.pay-oqlos-com', 'SSOT id is oqlos.pay-oqlos-com');
assertInv08(($ssot['placement']['home'] ?? '') === 'subactor', 'HOME placement is subactor');
assertInv08(($ssot['placement']['runtimeOwner'] ?? '') === 'subactor', 'runtimeOwner is subactor');
assertInv08(($ssot['owners'][0]['id'] ?? '') === 'github:oqlos/pay-oqlos-com', 'owner repository is github:oqlos/pay-oqlos-com');
assertInv08(str_contains((string)($ssot['purpose'] ?? ''), 'https://api.prototypowanie.pl'), 'facade routes intents to api.prototypowanie.pl');

// Synthetic status read: facade returns geo fallback routing without claiming live payment settlement
$pl = ChannelRouterClient::localGeoFallback('PL', 'subscription', 'PLN', '5250001009');
$de = ChannelRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
$us = ChannelRouterClient::localGeoFallback('US', 'payment', 'USD', '');

assertInv08(($pl['region'] ?? '') === 'PL' && ($pl['vat_bps'] ?? -1) === 2300, 'PL synthetic routing fixture valid');
assertInv08(($de['region'] ?? '') === 'EU' && ($de['vat_bps'] ?? -1) === 0, 'DE VAT-UE reverse charge fixture valid');
assertInv08(($us['region'] ?? '') === 'GLOBAL' && ($us['vat_bps'] ?? -1) === 0, 'US export fixture valid');
assertInv08(($pl['status'] ?? 'unpaid') !== 'paid', 'facade routing fallback never claims paid status');

echo "PASS oqlos/pay-oqlos-com INV-08 facade & synthetic status boundary verified\n";
