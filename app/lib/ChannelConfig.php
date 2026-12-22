<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Configuration loader for payment channel pay.oqlos.com.
 */
final class ChannelConfig
{
    public const CHANNEL_ID = 'pay-oqlos-com';
    public const DOMAIN = 'pay.oqlos.com';
    public const PARENT_DOMAIN = 'oqlos.com';
    public const BRAND = 'OqlOS';
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/oqlos.com/pay-oqlos-com-private/channel.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/oqlos.com/pay-oqlos-com-private/channel.sqlite';

    public static function load(): array
    {
        $envCfg = getenv('PAY_CHANNEL_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $envDb = getenv('PAY_CHANNEL_DB');
        $dbPath = (is_string($envDb) && $envDb !== '') ? $envDb : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);
        $envRouter = getenv('PAY_ROUTER_API_URL');
        $routerUrl = (is_string($envRouter) && $envRouter !== '')
            ? $envRouter
            : (string)($loaded['router_api_url'] ?? 'https://api.prototypowanie.pl');

        return [
            'channel_id' => self::CHANNEL_ID,
            'domain' => self::DOMAIN,
            'parent_domain' => self::PARENT_DOMAIN,
            'brand' => self::BRAND,
            'base_url' => rtrim((string)($loaded['base_url'] ?? ('https://' . self::DOMAIN)), '/'),
            'router_api_url' => rtrim($routerUrl, '/'),
            'channel_secret' => (string)($loaded['channel_secret'] ?? (string)(getenv('PAY_CHANNEL_SECRET') ?: '')),
            'db_path' => $dbPath,
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? 'https://personauth.com'), '/'),
            'personauth_client_id' => (string)($loaded['personauth_client_id'] ?? 'pay-oqlos-com'),
            'personauth_redirect_uri' => (string)($loaded['personauth_redirect_uri'] ?? ('https://' . self::DOMAIN . '/auth-callback.php')),
            'allow_loopback' => (bool)($loaded['allow_loopback'] ?? (getenv('PAY_CHANNEL_ALLOW_LOOPBACK') === '1')),
        ];
    }

    public static function plans(): array
    {
        $json = <<<'JSON'
[
  {
    "id": "dsllm-lab",
    "name": "OqlOS / DSLLM Lab License",
    "mode": "payment",
    "interval": "one_time",
    "net_minor": 290000,
    "currency": "PLN"
  },
  {
    "id": "dsllm-sub",
    "name": "OqlOS Cloud Scenario Support",
    "mode": "subscription",
    "interval": "month",
    "net_minor": 29900,
    "currency": "PLN"
  }
]
JSON;
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function findPlan(string $planId): ?array
    {
        foreach (self::plans() as $plan) {
            if (is_array($plan) && ($plan['id'] ?? null) === $planId) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Pure exact-match predicate checking whether $planId is a configured plan.
     */
    public static function isKnownPlan(string $planId): bool
    {
        return self::findPlan($planId) !== null;
    }

    /**
     * Pure formatter for minor currency units: 290000 => "2900.00 PLN".
     * Always exactly two decimal places, no thousands separators, integer math only.
     */
    public static function formatMinorAmount(int $minor, string $currency = 'PLN'): string
    {
        $abs = abs($minor);
        $amount = sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv($abs, 100), $abs % 100);
        $currency = trim(strtoupper($currency));

        return $currency === '' ? $amount : $amount . ' ' . $currency;
    }

    /**
     * Ordered list of configured checkout plan identifiers matching plans().
     *
     * @return array<int, string>
     */
    public static function planIds(): array
    {
        $ids = [];
        foreach (self::plans() as $plan) {
            if (is_array($plan) && isset($plan['id']) && is_string($plan['id']) && $plan['id'] !== '') {
                $ids[] = $plan['id'];
            }
        }

        return $ids;
    }

    /**
     * Pure count of configured checkout plans.
     */
    public static function countPlans(): int
    {
        return count(self::plans());
    }

    /**
     * Pure predicate: true when at least one checkout plan is configured.
     */
    public static function hasPlans(): bool
    {
        return self::countPlans() > 0;
    }

    /**
     * Pure accessor returning the first configured checkout plan, or null when plans() is empty.
     */
    public static function defaultPlan(): ?array
    {
        $plans = self::plans();
        return isset($plans[0]) && is_array($plans[0]) ? $plans[0] : null;
    }

    /**
     * Pure supported currency predicate: accepts PLN, EUR, USD case-insensitively after trim.
     */
    public static function isSupportedCurrency(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), ['PLN', 'EUR', 'USD'], true);
    }
}
