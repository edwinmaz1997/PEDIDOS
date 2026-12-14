<?php
// ============================================================
// Cola de entregas del repartidor (sin exponer quién es)
// GET /api/orders/route-queue?ids=1,2,3
// Devuelve, por pedido: cuántos pedidos van antes en la ruta del
// repartidor asignado, km estimados y un rango de tiempo.
// ============================================================
class RouteQueueController {
    private $db;
    private $geoBudget = 4;   // máximo de links cortos a resolver por petición
    const ROAD_FACTOR  = 1.3; // línea recta → recorrido aproximado por calles
    const MIN_PER_KM   = 3;
    const MIN_PER_STOP = 5;

    public function __construct() {
        $this->db = Database::connect();
    }

    public function forOrders(string $idsParam): void {
        $user = AuthMiddleware::authenticate();
        $ids  = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $idsParam))))), 0, 40);
        if (!$ids) Response::success([]);

        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->db->prepare("
            SELECT o.id, o.client_id, o.business_id, o.status, o.delivery_type, b.user_id AS biz_user_id,
                   d.repartidor_id, d.status AS d_status
            FROM orders o
            JOIN businesses b ON b.id = o.business_id
            LEFT JOIN deliveries d ON d.order_id = o.id
            WHERE o.id IN ($in)
        ");
        $st->execute($ids);
        $rows = $st->fetchAll();

        $out = [];
        $queues = [];
        $inRouteTotal = null;
        foreach ($rows as $r) {
            // Permisos: cliente dueño, negocio dueño o admin
            $role = $user['role'];
            $ok = $role === 'admin'
               || ($role === 'cliente' && (int)$r['client_id'] === (int)$user['id'])
               || ($role === 'negocio' && (int)$r['biz_user_id'] === (int)$user['id']);
            if (!$ok || $r['delivery_type'] !== 'delivery') continue;
            if (in_array($r['status'], ['pendiente', 'entregado', 'cancelado'], true)) continue;

            if (!$r['repartidor_id']) {
                if ($inRouteTotal === null) $inRouteTotal = $this->inRouteTotal();
                $out[$r['id']] = ['assigned' => false, 'in_route_total' => $inRouteTotal];
                continue;
            }

            $rid = (int)$r['repartidor_id'];
            if (!isset($queues[$rid])) $queues[$rid] = $this->buildQueue($rid);
            $q = $queues[$rid];

            $pos = null;
            foreach ($q['stops'] as $i => $s) { if ((int)$s['order_id'] === (int)$r['id']) { $pos = $i; break; } }
            if ($pos === null) continue;

            $kmTo   = $q['stops'][$pos]['km_cum'];
            $ahead  = $pos;
            $eta    = $kmTo !== null ? (int)round($kmTo * self::MIN_PER_KM + $ahead * self::MIN_PER_STOP) : null;
            $out[$r['id']] = [
                'assigned'    => true,
                'queue_total' => count($q['stops']),
                'position'    => $pos + 1,
                'ahead'       => $ahead,
                'km_to_this'  => $kmTo !== null ? round($kmTo, 1) : null,
                'km_total'    => $q['km_total'] !== null ? round($q['km_total'], 1) : null,
                'eta_min'     => $eta !== null ? max(5, $eta) : null,
                'eta_max'     => $eta !== null ? max(15, $eta + 10) : null,
            ];
        }
        Response::success($out);
    }

    // GET /api/orders/route-load — carga actual de repartidores (antes de crear un pedido)
    public function load(): void {
        AuthMiddleware::authenticate();
        $AVG_NEW = 15; // minutos promedio por entrega pendiente de asignar

        // Repartidores con pedidos en ruta y cuánto les falta
        $rs = $this->db->query("
            SELECT DISTINCT d.repartidor_id FROM deliveries d JOIN orders o ON o.id = d.order_id
            WHERE d.repartidor_id IS NOT NULL AND d.status IN ('asignado','recogido')
              AND o.status NOT IN ('entregado','cancelado')
        ")->fetchAll(PDO::FETCH_COLUMN);
        $free = []; $inRoute = 0;
        foreach ($rs as $rid) {
            $q = $this->buildQueue((int)$rid);
            $n = count($q['stops']);
            $inRoute += $n;
            $mins = $q['km_total'] !== null ? $q['km_total'] * self::MIN_PER_KM + $n * self::MIN_PER_STOP : $n * $AVG_NEW;
            $free[] = (float)$mins;
        }

        // Pedidos aceptados que todavía nadie ha tomado (van antes que uno nuevo)
        $waiting = (int)$this->db->query("
            SELECT COUNT(*) FROM deliveries d JOIN orders o ON o.id = d.order_id
            WHERE d.status = 'disponible' AND d.repartidor_id IS NULL
              AND o.status NOT IN ('entregado','cancelado')
        ")->fetchColumn();

        // Repartidores trabajando hoy (tomaron algo en las últimas 4 h) que están libres ahora
        $onShift = (int)$this->db->query("
            SELECT COUNT(DISTINCT repartidor_id) FROM deliveries
            WHERE repartidor_id IS NOT NULL AND assigned_at >= NOW() - INTERVAL 4 HOUR
        ")->fetchColumn();
        $idle = max(0, $onShift - count($free));
        for ($i = 0; $i < $idle; $i++) $free[] = 0.0;

        $wait = null;
        if ($free) {
            // Simula: cada pedido en espera lo toma el primer repartidor que se libere
            sort($free);
            for ($i = 0; $i < $waiting; $i++) {
                $free[0] += $AVG_NEW;
                sort($free);
            }
            $wait = (int)round($free[0]);
        }

        Response::success([
            'in_route'      => $inRoute,
            'waiting'       => $waiting,
            'riders_busy'   => count($rs),
            'riders_idle'   => $idle,
            'wait_min'      => $wait,
            'wait_max'      => $wait !== null ? $wait + 10 : null,
        ]);
    }

    private function inRouteTotal(): int {
        return (int)$this->db->query("
            SELECT COUNT(*) FROM deliveries d JOIN orders o ON o.id = d.order_id
            WHERE d.repartidor_id IS NOT NULL AND d.status IN ('asignado','recogido')
              AND o.status NOT IN ('entregado','cancelado')
        ")->fetchColumn();
    }

    // Ruta del repartidor: pedidos asignados sin entregar, en el orden en que los tomó
    private function buildQueue(int $repartidorId): array {
        $st = $this->db->prepare("
            SELECT o.id AS order_id, o.delivery_address, d.status AS d_status,
                   b.latitude AS b_lat, b.longitude AS b_lng
            FROM deliveries d
            JOIN orders o ON o.id = d.order_id
            JOIN businesses b ON b.id = o.business_id
            WHERE d.repartidor_id = ? AND d.status IN ('asignado','recogido')
              AND o.status NOT IN ('entregado','cancelado')
            ORDER BY (d.status = 'recogido') DESC, d.assigned_at ASC, d.id ASC
        ");
        $st->execute([$repartidorId]);
        $stops = $st->fetchAll();

        $prev = null; $cum = 0.0; $broken = false;
        foreach ($stops as $i => $s) {
            $dest = $this->orderCoords((int)$s['order_id'], (string)$s['delivery_address']);
            $biz  = ($s['b_lat'] && $s['b_lng']) ? ['lat' => (float)$s['b_lat'], 'lng' => (float)$s['b_lng']] : null;
            $leg = 0.0;
            if (!$dest) { $broken = true; }
            else {
                // Si aún no lo recoge, pasa primero por el negocio
                $from = $prev;
                if ($s['d_status'] !== 'recogido' && $biz) {
                    if ($from) $leg += GeoHelper::distanceKm($from['lat'], $from['lng'], $biz['lat'], $biz['lng']);
                    $from = $biz;
                }
                if ($from) $leg += GeoHelper::distanceKm($from['lat'], $from['lng'], $dest['lat'], $dest['lng']);
                elseif (!$biz) $broken = true;
                $prev = $dest;
            }
            $cum += $leg * self::ROAD_FACTOR;
            $stops[$i]['km_cum'] = $broken ? null : $cum;
        }
        return ['stops' => $stops, 'km_total' => $broken || !$stops ? null : $cum];
    }

    // Coordenadas de entrega del pedido (se guardan para no resolver el link cada vez)
    private function orderCoords(int $orderId, string $address): ?array {
        try {
            $st = $this->db->prepare("SELECT lat, lng FROM order_geo WHERE order_id = ?");
            $st->execute([$orderId]);
            $row = $st->fetch();
            if ($row) return $row['lat'] === null ? null : ['lat' => (float)$row['lat'], 'lng' => (float)$row['lng']];
        } catch (\Throwable $e) {
            $this->ensureTable();
        }

        $c = GeoHelper::matchCoords($address);
        if (!$c) {
            $isShort = stripos($address, 'goo.gl') !== false || stripos($address, 'maps.app') !== false;
            if ($isShort) {
                if ($this->geoBudget <= 0) return null; // se intentará en la próxima consulta
                $this->geoBudget--;
            }
            if (GeoHelper::isAllowedMapsUrl($address) || !preg_match('#^https?://#i', $address)) {
                $c = GeoHelper::extractCoords($address);
            }
        }
        try {
            $this->db->prepare("REPLACE INTO order_geo (order_id, lat, lng) VALUES (?,?,?)")
                     ->execute([$orderId, $c['lat'] ?? null, $c['lng'] ?? null]);
        } catch (\Throwable $e) {}
        return $c;
    }

    private function ensureTable(): void {
        try {
            $this->db->exec("CREATE TABLE IF NOT EXISTS order_geo (
                order_id INT PRIMARY KEY,
                lat DECIMAL(10,7) NULL,
                lng DECIMAL(10,7) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
        } catch (\Throwable $e) {}
    }
}
