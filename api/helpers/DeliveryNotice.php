<?php
// ============================================================
// Avisos de entregas disponibles para los repartidores.
// Guarda un aviso por pedido en la campanita de cada uno (para que suene con la app abierta)
// y envía la notificación push (para cuando está cerrada).
// ============================================================
require_once __DIR__ . '/PushNotification.php';

class DeliveryNotice {
    const TYPE = 'new_delivery';

    public static function repartidores(PDO $db): array {
        return array_map('intval', $db->query("SELECT id FROM users WHERE role_id = 4 AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN));
    }
    public static function send(PDO $db, int $orderId, string $title, string $message): void {
        $ids = self::repartidores($db); if (!$ids) return;
        $url = '/repartidor/index.html';
        try {
            // Un solo aviso por pedido: el recordatorio reemplaza al anterior y vuelve a sonar
            $db->prepare("DELETE FROM notifications WHERE type = ? AND CAST(JSON_EXTRACT(data, '$.order_id') AS UNSIGNED) = ?")->execute([self::TYPE, $orderId]);
            $ins = $db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)");
            foreach ($ids as $id) $ins->execute([$id, self::TYPE, $title, $message, json_encode(['url' => $url, 'order_id' => $orderId])]);
        } catch (\Throwable $e) { error_log('DeliveryNotice: ' . $e->getMessage()); }
        PushNotification::sendToMany($ids, $title, $message, $url);
    }
    // Alguien ya lo tomó o se canceló: deja de estar pendiente para todos
    public static function clear(PDO $db, int $orderId): void {
        try { $db->prepare("UPDATE notifications SET is_read = 1 WHERE type = ? AND is_read = 0 AND CAST(JSON_EXTRACT(data, '$.order_id') AS UNSIGNED) = ?")->execute([self::TYPE, $orderId]); }
        catch (\Throwable $e) { error_log('DeliveryNotice: ' . $e->getMessage()); }
    }
}
