<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

use PDO;
use RuntimeException;

/**
 * SQLite store for authenticated customer payment and subscription orders per channel.
 */
final class ChannelStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy kanału.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS channel_orders (
    id TEXT PRIMARY KEY,
    customer_sub TEXT NOT NULL,
    customer_email TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    mode TEXT NOT NULL,
    billing_interval TEXT NOT NULL,
    currency TEXT NOT NULL,
    net_minor INTEGER NOT NULL,
    vat_bps INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    buyer_country TEXT NOT NULL,
    buyer_vat_id TEXT NOT NULL DEFAULT '',
    router_intent_id TEXT NOT NULL DEFAULT '',
    routing_source TEXT NOT NULL DEFAULT '',
    selected_provider TEXT NOT NULL DEFAULT '',
    geo_route_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL,
    created_at TEXT NOT NULL
);
SQL);
    }

    public function createOrder(array $actor, array $plan, array $input, array $routed): array
    {
        $route = (array)($routed['route'] ?? []);
        $intent = is_array($routed['intent'] ?? null) ? $routed['intent'] : [];
        $net = (int)$plan['net_minor'];
        $vatBps = (int)($route['vat_bps'] ?? 2300);
        $vat = (int)round($net * ($vatBps / 10000));
        $gross = $net + $vat;
        $id = trim((string)($input['external_order_id'] ?? ('ch_' . bin2hex(random_bytes(10)))));
        $now = gmdate('c');

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO channel_orders (
    id, customer_sub, customer_email, plan_id, plan_name, mode, billing_interval,
    currency, net_minor, vat_bps, vat_minor, gross_minor, buyer_country, buyer_vat_id,
    router_intent_id, routing_source, selected_provider, geo_route_json, status, created_at
) VALUES (
    :id, :sub, :email, :pid, :pname, :mode, :ival,
    :curr, :net, :vbps, :vat, :gross, :cc, :vatid,
    :riid, :rsrc, :prov, :rjson, 'routed', :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':sub' => (string)$actor['sub'],
            ':email' => (string)$actor['email'],
            ':pid' => (string)$plan['id'],
            ':pname' => (string)$plan['name'],
            ':mode' => (string)$plan['mode'],
            ':ival' => (string)$plan['interval'],
            ':curr' => (string)($plan['currency'] ?? $route['currency'] ?? 'PLN'),
            ':net' => $net,
            ':vbps' => $vatBps,
            ':vat' => $vat,
            ':gross' => $gross,
            ':cc' => (string)($route['country'] ?? 'PL'),
            ':vatid' => trim((string)($input['buyer_vat_id'] ?? '')),
            ':riid' => (string)($intent['id'] ?? ''),
            ':rsrc' => (string)($routed['routing_source'] ?? 'local-geo-fallback'),
            ':prov' => (string)($route['selected_provider'] ?? 'bank_transfer'),
            ':rjson' => json_encode($route, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => $now,
        ]);
        $q = $this->pdo->prepare('SELECT * FROM channel_orders WHERE id = :id LIMIT 1');
        $q->execute([':id' => $id]);
        return $q->fetch() ?: throw new RuntimeException('Błąd zapisu zamówienia kanału.', 500);
    }

    public function listByCustomer(string $email): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE lower(customer_email) = lower(:e) ORDER BY created_at DESC');
        $stmt->execute([':e' => $email]);
        return $stmt->fetchAll() ?: [];
    }
}
