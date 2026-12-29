<?php
// ============================================================
// Order Messages Controller — Chat por pedido
// ============================================================
class OrderMessageController {
    private $db;
    public function __construct() { $this->db = Database::connect(); }

    // GET /api/orders/{id}/messages[?after={id}]
    public function index($orderId) {
        $user  = AuthMiddleware::authenticate();
        $order = $this->getOrder($orderId, $user);
        $after = isset($_GET['after']) ? (int)$_GET['after'] : 0;

        // Mark messages as read
        $seen = $this->db->prepare("UPDATE order_messages SET is_read = 1 WHERE order_id = ? AND sender_id != ? AND is_read = 0");
        $seen->execute([$orderId, $user['id']]);
        if ($after === 0 || $seen->rowCount() > 0) $this->readNotices((int)$user['id'], (int)$orderId); // ya vio el chat

        if ($after > 0) {
            // Only fetch new messages since last known id
            $stmt = $this->db->prepare("
                SELECT m.*, u.name as sender_name
                FROM order_messages m
                JOIN users u ON m.sender_id = u.id
                WHERE m.order_id = ? AND m.id > ?
                ORDER BY m.created_at ASC
            ");
            $stmt->execute([$orderId, $after]);
            $messages = $stmt->fetchAll();

            // Only return data if there are new messages
            if (empty($messages)) {
                Response::success(['messages' => [], 'order' => null, 'unread_count' => 0]);
                return;
            }
        } else {
            // Full load on first request
            $stmt = $this->db->prepare("
                SELECT m.*, u.name as sender_name
                FROM order_messages m
                JOIN users u ON m.sender_id = u.id
                WHERE m.order_id = ?
                ORDER BY m.created_at ASC
            ");
            $stmt->execute([$orderId]);
            $messages = $stmt->fetchAll();
        }

        $unread = $this->db->prepare("SELECT COUNT(*) FROM order_messages WHERE order_id = ? AND sender_id != ? AND is_read = 0");
        $unread->execute([$orderId, $user['id']]);

        Response::success([
            'messages'     => $messages,
            'order'        => $order,
            'unread_count' => (int)$unread->fetchColumn()
        ]);
    }

    // POST /api/orders/{id}/messages
    public function store($orderId, $body) {
        $user    = AuthMiddleware::authenticate();
        $order   = $this->getOrder($orderId, $user);
        $message = trim($body['message'] ?? '');

        if (!$message) Response::error('El mensaje no puede estar vacío', 400);
        if (strlen($message) > 1000) Response::error('Mensaje muy largo (máx 1000 caracteres)', 400);

        $role = $user['role'];
        if (!in_array($role, ['cliente','negocio','admin','repartidor'])) Response::forbidden();

        $this->db->prepare("INSERT INTO order_messages (order_id, sender_id, sender_role, message) VALUES (?,?,?,?)")
                 ->execute([$orderId, $user['id'], $role, $message]);
        $messageId = $this->db->lastInsertId();

        // Notify the other party según rol
        $repStmt = $this->db->prepare("SELECT id, repartidor_id FROM deliveries WHERE order_id = ? AND repartidor_id IS NOT NULL LIMIT 1");
        $repStmt->execute([$orderId]);
        $repRow = $repStmt->fetch();
        $repartidorId = $repRow['repartidor_id'] ?? null;
        $repDeliveryId = $repRow['id'] ?? null;

        // El aviso muestra quién escribió y qué dijo
        $bizStmt = $this->db->prepare("SELECT user_id, name FROM businesses WHERE id = ?");
        $bizStmt->execute([$order['business_id']]);
        $biz = $bizStmt->fetch() ?: ['user_id' => 0, 'name' => 'El negocio'];
        $names = ['cliente' => trim((string)$user['name']) ?: 'El cliente', 'negocio' => trim((string)$biz['name']) ?: 'El negocio', 'repartidor' => (trim((string)$user['name']) ?: 'Tu repartidor') . ' (repartidor)', 'admin' => 'NuevaExpress'];
        $title = '💬 ' . mb_substr($this->plain($names[$role]), 0, 80) . ' escribió';
        $text  = trim(preg_replace('/\s+/u', ' ', $this->plain($message)));
        if (mb_strlen($text) > 180) $text = rtrim(mb_substr($text, 0, 177)) . '…';
        $text  = "{$text}\nPedido #" . preg_replace('/^PED-/', '', $order['order_number']);

        $to = [
            'cliente'    => [(int)$order['client_id'], '/cliente/pedido-detalle.html?id=' . $orderId],
            'negocio'    => [(int)$biz['user_id'], '/negocio/pedido-detalle.html?id=' . $orderId],
            'repartidor' => [(int)$repartidorId, '/repartidor/index.html?delivery_id=' . $repDeliveryId],
        ];
        foreach ($to as $who => $x) {
            if ($who === $role || !$x[0] || $x[0] === (int)$user['id']) continue;
            // Un aviso pendiente por conversación: el nuevo reemplaza al anterior
            $this->readNotices($x[0], (int)$orderId, $role);
            $this->notify($x[0], 'new_message', $title, $text, $x[1], ['order_id' => (int)$orderId, 'from' => $role]);
        }

        Response::success(['id' => $messageId], 'Mensaje enviado', 201);
    }

    // PUT /api/orders/{id}/total — negocio updates total
    public function updateTotal($orderId, $body) {
        $user  = AuthMiddleware::requireRole(['negocio', 'admin']);
        $order = $this->getOrder($orderId, $user);

        $subtotal    = isset($body['subtotal'])    ? (float)$body['subtotal']    : (float)$order['subtotal'];
        $serviceFee  = (float)$order['service_fee'];
        $deliveryFee = (float)$order['delivery_fee'];
        $total       = $subtotal + $serviceFee + $deliveryFee;
        $clientTotal = $subtotal + $deliveryFee; // lo que ve el cliente

        $lines   = $body['lines']   ?? [];
        $detail  = $body['detail']  ?? '';

        $this->db->prepare("UPDATE orders SET subtotal = ?, total = ? WHERE id = ?")
                 ->execute([$subtotal, $total, $orderId]);

        // Actualizar order_items con los precios y productos del negocio
        if (!empty($lines)) {
            // Borrar items actuales y reinsertarlos
            $this->db->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$orderId]);
            foreach ($lines as $line) {
                $lineName  = Security::sanitize($line['name']  ?? '');
                $linePrice = (float)($line['price'] ?? 0);
                $lineQty   = max(1, (int)($line['qty'] ?? 1));
                if (!$lineName) continue;
                $this->db->prepare("INSERT INTO order_items (order_id, product_name, quantity, unit_price) VALUES (?,?,?,?)")
                         ->execute([$orderId, $lineName, $lineQty, $linePrice]);
            }
        }

        // Notify client con total sin service_fee
        $this->notify($order['client_id'], 'total_updated', '💰 Total actualizado',
            "El negocio actualizó el total de tu pedido #{$order['order_number']} a Q" . number_format($clientTotal, 2), '/cliente/pedido-detalle.html?id='.$orderId);

        // Build itemized message
        $msg     = "💰 *Desglose del pedido:*
";
        if (!empty($lines)) {
            foreach ($lines as $line) {
                $lineName  = Security::sanitize($line['name']  ?? '');
                $lineQty   = (int)($line['qty']   ?? 1);
                $linePrice = (float)($line['price'] ?? 0);
                if ($lineName) {
                    $lineTotal = $linePrice * $lineQty;
                    $msg .= "• {$lineName} ×{$lineQty}" . ($linePrice > 0 ? " = Q" . number_format($lineTotal, 2) : "") . "
";
                }
            }
        }
        // service_fee omitido del mensaje visible (ingreso interno NuevaExpress)
        if ($deliveryFee > 0) $msg .= "Delivery: Q" . number_format($deliveryFee, 2) . "
";
        $msg .= "✅ *Total: Q" . number_format($clientTotal, 2) . "*";

        $this->db->prepare("INSERT INTO order_messages (order_id, sender_id, sender_role, message) VALUES (?,?,?,?)")
                 ->execute([$orderId, $user['id'], $user['role'], $msg]);

        Response::success([
            'subtotal'    => $subtotal,
            'service_fee' => $serviceFee,
            'delivery_fee'=> $deliveryFee,
            'total'       => $clientTotal
        ], 'Total actualizado');
    }

    // GET /api/orders/unread — unread message counts per order
    public function unreadCounts() {
        $user = AuthMiddleware::authenticate();
        $stmt = $this->db->prepare("
            SELECT order_id, COUNT(*) as unread
            FROM order_messages
            WHERE sender_id != ? AND is_read = 0
            AND order_id IN (
                SELECT id FROM orders WHERE client_id = ? OR business_id IN (
                    SELECT id FROM businesses WHERE user_id = ?
                )
            )
            GROUP BY order_id
        ");
        $stmt->execute([$user['id'], $user['id'], $user['id']]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[$row['order_id']] = (int)$row['unread'];
        }
        Response::success($counts);
    }

    private function getOrder($orderId, $user) {
        $stmt = $this->db->prepare("SELECT * FROM orders WHERE id = ?");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) Response::notFound('Pedido no encontrado');

        // Verify access
        if ($user['role'] === 'admin') return $order;
        if ($user['role'] === 'cliente' && $order['client_id'] == $user['id']) return $order;
        if ($user['role'] === 'negocio') {
            $biz = $this->db->prepare("SELECT id FROM businesses WHERE user_id = ? AND id = ?");
            $biz->execute([$user['id'], $order['business_id']]);
            if ($biz->fetch()) return $order;
        }
        if ($user['role'] === 'repartidor') {
            $del = $this->db->prepare("SELECT id FROM deliveries WHERE order_id = ? AND repartidor_id = ?");
            $del->execute([$orderId, $user['id']]);
            if ($del->fetch()) return $order;
            // También puede ver si el pedido está disponible (aún no tomado)
            $avail = $this->db->prepare("SELECT id FROM deliveries WHERE order_id = ? AND status = 'disponible'");
            $avail->execute([$orderId]);
            if ($avail->fetch()) return $order;
        }
        Response::forbidden();
    }

    private function plain($s) { return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

    // Quita de pendientes los avisos de mensajes de este pedido (de todos, o solo de quien escribe)
    private function readNotices(int $userId, int $orderId, string $from = ''): void {
        try {
            $this->db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = 'new_message' AND is_read = 0 AND CAST(JSON_EXTRACT(data, '$.order_id') AS UNSIGNED) = ?" . ($from !== '' ? " AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.from')) = ?" : ''))
                     ->execute($from !== '' ? [$userId, $orderId, $from] : [$userId, $orderId]);
        } catch (\Throwable $e) { error_log('readNotices: ' . $e->getMessage()); }
    }

    private function notify($userId, $type, $title, $message, $url = '/', $extra = []) {
        $this->db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)")
                 ->execute([$userId, $type, $title, $message, json_encode(['url' => $url] + $extra)]);
        PushNotification::send($userId, $title, $message, $url);
    }
}
