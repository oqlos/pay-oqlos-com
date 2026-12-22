<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Client forwarding geo-routing and payment/subscription intents to api.prototypowanie.pl.
 */
final class ChannelRouterClient
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public static function supportedEuCountries(): array
    {
        $countries = self::EU_COUNTRIES;
        $countries[] = 'PL';
        sort($countries, SORT_STRING);
        return $countries;
    }

    /**
     * Pure count of supported EU countries (EU-27 incl. PL): delegates to
     * count(self::supportedEuCountries()) with zero side effects.
     */
    public static function countSupportedEuCountries(): int
    {
        return count(self::supportedEuCountries());
    }

    /**
     * Pure ISO-4217 currency code normalizer: trims and uppercases valid 3-letter ASCII
     * currency codes and falls back to 'PLN' on empty or malformed inputs.
     */
    public static function normalizeCurrency(string $raw): string
    {
        $clean = strtoupper(trim($raw));
        return preg_match('/^[A-Z]{3}$/', $clean) === 1 ? $clean : 'PLN';
    }

    /**
     * Pure EU country membership check: trims and uppercases the ISO-3166-1 alpha-2
     * country code and matches it strictly against the supported EU country list.
     */
    public static function isEuCountry(string $countryCode): bool
    {
        return in_array(strtoupper(trim($countryCode)), self::supportedEuCountries(), true);
    }

    /**
     * Pure country check for Poland ('PL'), case-insensitive after trim.
     */
    public static function isPolishCountry(string $countryCode): bool
    {
        return strtoupper(trim($countryCode)) === 'PL';
    }

    /**
     * Pure non-EU export country check: accepts valid 2-letter ISO-3166-1 alpha-2 codes outside EU-27.
     */
    public static function isExportCountry(string $countryCode): bool
    {
        $cc = strtoupper(trim($countryCode));
        return preg_match('/^[A-Z]{2}$/', $cc) === 1 && !self::isEuCountry($cc);
    }

    /**
     * Pure channel id syntax gate for central router channels: accepts lowercase
     * slug syntax of alphanumeric segments joined by single hyphens (3..64 chars,
     * no leading/trailing/double hyphen, no side effects).
     */
    public static function isValidChannelId(string $channelId): bool
    {
        $len = strlen($channelId);
        return $len >= 3 && $len <= 64
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $channelId) === 1;
    }

    public static function sign(string $ts, string $raw, string $secret): string
    {
        return hash_hmac('sha256', $ts . '.' . $raw, $secret);
    }

    public static function localGeoFallback(string $country, string $mode, string $currency, string $vatId): array
    {
        $cc = strtoupper(trim($country)) ?: 'PL';
        $normMode = $mode === 'subscription' ? 'subscription' : 'payment';
        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($vatId)));
        if (self::isPolishCountry($cc)) {
            $region = 'PL';
            $vatBps = 2300;
            $vatRule = 'PL VAT 23%';
            $order = $normMode === 'subscription'
                ? ['stripe', 'przelewy24', 'tpay', 'payu', 'bank_transfer', 'sandbox']
                : ['przelewy24', 'tpay', 'payu', 'stripe', 'bank_transfer', 'sandbox'];
        } elseif (self::isEuCountry($cc)) {
            $region = 'EU';
            $hasVat = preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1;
            $vatBps = $hasVat ? 0 : 2300;
            $vatRule = $hasVat ? 'EU Reverse Charge 0% (VAT-UE)' : 'EU bez aktywnego VAT-UE (23%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        } else {
            $region = 'GLOBAL';
            $vatBps = 0;
            $vatRule = 'Eksport usług poza UE (0%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        }
        return [
            'routing_version' => 'prototypowanie.pay-router/local-fallback',
            'routing_source' => 'local-geo-fallback',
            'country' => $cc,
            'region' => $region,
            'mode' => $normMode,
            'billing_entity' => [
                'id' => $region === 'PL' ? 'prototypowanie-pl' : ($region === 'EU' ? 'prototypowanie-pl-eu' : 'prototypowanie-pl-global'),
                'legal_name' => 'prototypowanie.pl',
                'country' => 'PL',
            ],
            'currency' => self::normalizeCurrency($currency),
            'vat_bps' => $vatBps,
            'vat_rule' => $vatRule,
            'provider_order' => $order,
            'selected_provider' => 'bank_transfer',
        ];
    }

    public static function resolveAndCreateIntent(array $cfg, array $payload): array
    {
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        $secret = (string)($cfg['channel_secret'] ?? '');
        $cc = (string)($payload['buyer_country'] ?? 'PL');
        $mode = (string)($payload['mode'] ?? 'payment');
        $curr = (string)($payload['currency'] ?? 'PLN');
        $vatId = (string)($payload['buyer_vat_id'] ?? '');

        if ($routerUrl !== '' && $secret !== '' && extension_loaded('curl')) {
            $url = $routerUrl . '/api.php?op=intents/create';
            $parts = parse_url($url);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            if ($isLoop || ($parts['scheme'] ?? '') === 'https') {
                $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
                $ts = (string)time();
                $sig = self::sign($ts, $raw, $secret);
                $ch = curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $raw,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 6,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/json; charset=utf-8',
                            'X-Channel-Id: ' . (string)$cfg['channel_id'],
                            'X-Router-Timestamp: ' . $ts,
                            'X-Router-Signature: ' . $sig,
                        ],
                    ]);
                    $resp = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = is_string($resp) ? json_decode($resp, true) : null;
                    if (is_array($decoded) && $code >= 200 && $code < 300 && !empty($decoded['ok'])) {
                        return [
                            'routing_source' => 'api.prototypowanie.pl',
                            'route' => (array)$decoded['route'],
                            'intent' => (array)$decoded['intent'],
                        ];
                    }
                }
            }
        }

        $route = self::localGeoFallback($cc, $mode, $curr, $vatId);
        return [
            'routing_source' => 'local-geo-fallback',
            'route' => $route,
            'intent' => null,
        ];
    }

    public static function lookupCompany(array $cfg, string $nip, string $country = 'PL'): array
    {
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        $secret = (string)($cfg['channel_secret'] ?? '');
        if ($routerUrl === '' || $secret === '' || !extension_loaded('curl')) {
            throw new \RuntimeException('Brak skonfigurowanego połączenia z centralnym routerem api.prototypowanie.pl.', 503);
        }
        $url = $routerUrl . '/api.php?op=company/lookup';
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            throw new \RuntimeException('Wymagany adres HTTPS routera firm.', 503);
        }
        $raw = json_encode([
            'nip' => trim($nip),
            'country' => strtoupper(trim($country)) ?: 'PL',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string)time();
        $sig = self::sign($ts, $raw, $secret);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Nie można zainicjalizować zapytania cURL.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Channel-Id: ' . (string)$cfg['channel_id'],
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['ok'])) {
            return $decoded;
        }
        $err = (is_array($decoded) && !empty($decoded['error']))
            ? (string)$decoded['error']
            : ('Błąd wyszukiwania danych firmy (HTTP ' . $code . ').');
        throw new \RuntimeException($err, ($code >= 400 && $code < 600) ? $code : 502);
    }

    public static function fetchLivePlans(array $cfg): array
    {
        $fallback = ChannelConfig::plans();
        $fallbackSha = hash('sha256', json_encode($fallback, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        if ($routerUrl === '' || !extension_loaded('curl')) {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        $url = $routerUrl . '/api.php?op=offers/channel&channel=' . rawurlencode((string)$cfg['channel_id']);
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        $livePlans = is_array($decoded['channel']['plans'] ?? null) ? $decoded['channel']['plans'] : [];
        if ($code === 200 && !empty($decoded['ok']) && $livePlans !== []) {
            $sha = (string)($decoded['channel']['plans_sha256'] ?? hash('sha256', json_encode($livePlans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]'));
            return ['source' => 'api.prototypowanie.pl', 'plans' => $livePlans, 'plans_sha256' => $sha];
        }
        return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
    }
}
