<?php
// ============================================================
// Avisos para los administradores: campanita + notificación.
// Nunca detiene la solicitud que los origina.
// ============================================================
class AdminNotice {
    public static function send($db, string $type, string $title, string $msg, string $url, array $extra = []): void {
        try {
            $ids = $db->query("SELECT id FROM users WHERE role_id = 1 AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN); if (!$ids) return;
            $ins = $db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)");
            foreach ($ids as $id) $ins->execute([$id, $type, $title, $msg, json_encode(['url' => $url] + $extra)]);
            PushNotification::sendToMany($ids, $title, $msg, $url);
        } catch (\Throwable $e) { error_log('AdminNotice: ' . $e->getMessage()); }
    }
    // Un cliente hizo un pedido, todavía sin aceptar
    public static function order($db, int $id, string $num, string $biz, string $client, float $total, string $type): void {
        $t = $type === 'delivery' ? 'Delivery' : ($type === 'dine_in' ? 'Consumo en el negocio' : 'Para recoger');
        self::send($db, 'admin_order', '🛒 Pedido nuevo en ' . $biz, "{$client} pidió Q" . number_format($total, 2) . ". {$t}. Falta que el negocio lo acepte.\nPedido #" . preg_replace('/^PED-/', '', $num), '/admin/pedidos.html?pedido=' . $id, ['order_id' => $id]);
    }
    // El negocio ya respondió: el aviso deja de estar pendiente
    public static function clear($db, int $orderId): void {
        try { $db->prepare("UPDATE notifications SET is_read = 1 WHERE type = 'admin_order' AND is_read = 0 AND CAST(JSON_UNQUOTE(JSON_EXTRACT(data, '$.order_id')) AS UNSIGNED) = ?")->execute([$orderId]); }
        catch (\Throwable $e) { error_log('AdminNotice: ' . $e->getMessage()); }
        // Tampoco queda pendiente para el negocio: así el número del ícono baja solo
        try { $db->prepare("UPDATE notifications n JOIN orders o ON o.id = ? JOIN businesses b ON b.id = o.business_id SET n.is_read = 1
                WHERE n.user_id = b.user_id AND n.is_read = 0 AND ((n.type = 'new_order' AND n.message LIKE CONCAT('%#', o.order_number)) OR (n.type = 'reminder_accept' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(n.data, '$.order_id')) AS UNSIGNED) = o.id))")->execute([$orderId]); }
        catch (\Throwable $e) { error_log('AdminNotice: ' . $e->getMessage()); }
    }
}
