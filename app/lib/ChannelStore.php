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
    private const MAX_LIST_LIMIT = 100;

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

    public function getOrder(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Read-only lookup of a persisted order by its central router intent ID.
     */
    public function findByIntentId(string $intentId): ?array
    {
        $clean = trim($intentId);
        if ($clean === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE router_intent_id = :riid LIMIT 1');
        $stmt->execute([':riid' => $clean]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Read-only existence check: true when getOrder($orderId) finds a persisted row,
     * false for empty or unknown order IDs.
     */
    public function hasOrder(string $orderId): bool
    {
        if ($orderId === '') {
            return false;
        }
        return $this->getOrder($orderId) !== null;
    }

    /**
     * Read-only count of persisted channel_orders rows matched case-insensitively
     * on customer_email (0 when the customer has no orders).
     */
    public function countCustomerOrders(string $email): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS order_count FROM channel_orders WHERE lower(customer_email) = lower(:e)');
        $stmt->execute([':e' => $email]);
        $row = $stmt->fetch();
        return (int)($row['order_count'] ?? 0);
    }

    /**
     * Read-only existence predicate delegating to countCustomerOrders($email) > 0.
     */
    public function hasCustomerOrders(string $email): bool
    {
        return $this->countCustomerOrders($email) > 0;
    }

    /**
     * Read-only total row count across channel_orders without mutating SQLite rows.
     */
    public function countAllOrders(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM channel_orders');
        return $stmt !== false ? (int)$stmt->fetchColumn() : 0;
    }

    /**
     * Read-only count of channel_orders rows with status='paid' delegating to countStatus('paid').
     */
    public function countPaidOrders(): int
    {
        return $this->countStatus('paid');
    }

    /**
     * Read-only existence predicate delegating to countPaidOrders() > 0.
     */
    public function hasPaidOrders(): bool
    {
        return $this->countPaidOrders() > 0;
    }

    /**
     * Read-only count of channel_orders matching $status (0 on blank or unknown status).
     */
    public function countStatus(string $status): int
    {
        $clean = trim($status);
        if ($clean === '') {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM channel_orders WHERE status = :st');
        $stmt->execute([':st' => $clean]);
        return (int)$stmt->fetchColumn();
    }

    public static function buildReceipt(array $order, array $cfg): array
    {
        $geo = json_decode((string)($order['geo_route_json'] ?? '{}'), true);
        return [
            'schema' => 'oqlos.pay-receipt/v1',
            'channel' => [
                'id' => (string)($cfg['channel_id'] ?? ChannelConfig::CHANNEL_ID),
                'domain' => (string)($cfg['domain'] ?? ChannelConfig::DOMAIN),
            ],
            'order_id' => (string)($order['id'] ?? ''),
            'status' => (string)($order['status'] ?? ''),
            'created_at' => (string)($order['created_at'] ?? ''),
            'plan' => [
                'id' => (string)($order['plan_id'] ?? ''),
                'name' => (string)($order['plan_name'] ?? ''),
                'mode' => (string)($order['mode'] ?? ''),
                'billing_interval' => (string)($order['billing_interval'] ?? ''),
            ],
            'amounts' => [
                'currency' => (string)($order['currency'] ?? 'PLN'),
                'net_minor' => (int)($order['net_minor'] ?? 0),
                'vat_bps' => (int)($order['vat_bps'] ?? 0),
                'vat_minor' => (int)($order['vat_minor'] ?? 0),
                'gross_minor' => (int)($order['gross_minor'] ?? 0),
            ],
            'buyer' => [
                'email' => (string)($order['customer_email'] ?? ''),
                'country' => (string)($order['buyer_country'] ?? 'PL'),
                'vat_id' => (string)($order['buyer_vat_id'] ?? ''),
            ],
            'routing' => [
                'source' => (string)($order['routing_source'] ?? ''),
                'selected_provider' => (string)($order['selected_provider'] ?? ''),
                'router_intent_id' => (string)($order['router_intent_id'] ?? ''),
                'geo_route' => is_array($geo) ? $geo : [],
            ],
        ];
    }

    public static function escapeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }
        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }

    public static function renderOrdersCsv(array $orders): string
    {
        $cols = [
            'id', 'created_at', 'status', 'plan_id', 'plan_name', 'mode',
            'billing_interval', 'currency', 'net_minor', 'vat_bps', 'vat_minor',
            'gross_minor', 'buyer_country', 'buyer_vat_id', 'selected_provider', 'router_intent_id',
        ];
        $lines = [implode(',', $cols)];
        foreach ($orders as $ord) {
            $row = [];
            foreach ($cols as $c) {
                $row[] = self::escapeCsvCell((string)($ord[$c] ?? ''));
            }
            $lines[] = implode(',', $row);
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * List one customer's orders newest-first with a bounded LIMIT (1..self::MAX_LIST_LIMIT).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listByCustomer(string $email, int $limit = self::MAX_LIST_LIMIT): array
    {
        $limit = max(1, min(self::MAX_LIST_LIMIT, $limit));
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE lower(customer_email) = lower(:e) ORDER BY created_at DESC LIMIT :lim');
        $stmt->bindValue(':e', $email, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Read-only lookup returning the newest order row matched case-insensitively on customer_email, or null.
     */
    public function findLatestByCustomer(string $email): ?array
    {
        $clean = trim($email);
        if ($clean === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE lower(customer_email) = lower(:e) ORDER BY created_at DESC, rowid DESC LIMIT 1');
        $stmt->execute([':e' => $clean]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * List the most recent orders across all customers newest-first with a bounded LIMIT (1..self::MAX_LIST_LIMIT).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecentOrders(int $limit = 50): array
    {
        $limit = max(1, min(self::MAX_LIST_LIMIT, $limit));
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders ORDER BY created_at DESC LIMIT :lim');
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * List the most recent orders matching $status newest-first with a bounded LIMIT (1..self::MAX_LIST_LIMIT).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecentByStatus(string $status, int $limit = 50): array
    {
        $clean = trim($status);
        if ($clean === '') {
            return [];
        }
        $limit = max(1, min(self::MAX_LIST_LIMIT, $limit));
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE status = :st ORDER BY created_at DESC, rowid DESC LIMIT :lim');
        $stmt->bindValue(':st', $clean, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Aggregate order counts and net/vat/gross totals per status for one customer email.
     *
     * @return array<string, mixed>
     */
    public function summarizeByCustomer(string $email): array
    {
        $stmt = $this->pdo->prepare(<<<SQL
SELECT status,
    COUNT(*) AS order_count,
    COALESCE(SUM(net_minor), 0) AS net_total,
    COALESCE(SUM(vat_minor), 0) AS vat_total,
    COALESCE(SUM(gross_minor), 0) AS gross_total
FROM channel_orders
WHERE lower(customer_email) = lower(:e)
GROUP BY status
ORDER BY status ASC
SQL);
        $stmt->execute([':e' => $email]);
        $byStatus = [];
        $totals = ['order_count' => 0, 'net_total' => 0, 'vat_total' => 0, 'gross_total' => 0];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $entry = [
                'status' => (string)($row['status'] ?? ''),
                'order_count' => (int)($row['order_count'] ?? 0),
                'net_total' => (int)($row['net_total'] ?? 0),
                'vat_total' => (int)($row['vat_total'] ?? 0),
                'gross_total' => (int)($row['gross_total'] ?? 0),
            ];
            $byStatus[$entry['status']] = $entry;
            $totals['order_count'] += $entry['order_count'];
            $totals['net_total'] += $entry['net_total'];
            $totals['vat_total'] += $entry['vat_total'];
            $totals['gross_total'] += $entry['gross_total'];
        }
        return ['by_status' => $byStatus, 'totals' => $totals];
    }

    /**
     * Count orders per status across the whole channel_orders table (empty array when no rows).
     *
     * @return array<string, int>
     */
    public function countByStatus(): array
    {
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS order_count FROM channel_orders GROUP BY status ORDER BY status ASC');
        $stmt->execute();
        $counts = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $counts[(string)($row['status'] ?? '')] = (int)($row['order_count'] ?? 0);
        }
        return $counts;
    }
}
