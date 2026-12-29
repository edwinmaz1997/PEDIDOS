<?php
// ============================================================
// Mantenimiento automático, una vez al día y después de responder:
// índices que faltan y limpieza de avisos viejos. Nunca detiene una solicitud.
// ============================================================
class Maintenance {
    public static function maybe(): void {
        if (mt_rand(1, 60) !== 1) return; // se consulta de vez en cuando, no en cada solicitud
        register_shutdown_function([self::class, 'run']);
    }
    public static function run(): void {
        try {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
            ignore_user_abort(true); @set_time_limit(120); $db = Database::connect();
            $db->exec("CREATE TABLE IF NOT EXISTS webpush_config (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec("INSERT IGNORE INTO webpush_config (k, v) VALUES ('mantenimiento', '')");
            // Solo una solicitud al día lo hace, aunque lleguen varias a la vez
            $u = $db->prepare("UPDATE webpush_config SET v = ? WHERE k = 'mantenimiento' AND v <> ?"); $u->execute([date('Y-m-d'), date('Y-m-d')]); if ($u->rowCount() !== 1) return;
            self::index($db, 'notifications', 'nx_tipo', '(type, is_read)'); self::index($db, 'notifications', 'nx_usuario_fecha', '(user_id, created_at)');
            // Avisos ya leídos de más de 30 días, y cualquiera de más de 90
            foreach (["is_read = 1 AND created_at < NOW() - INTERVAL 30 DAY", "created_at < NOW() - INTERVAL 90 DAY"] as $w) for ($i = 0; $i < 40; $i++) if ((int)$db->exec("DELETE FROM notifications WHERE $w LIMIT 2000") < 2000) break;
            PriceGuard::purge($db);
            $db->exec("DELETE FROM rate_limits WHERE window_start < NOW() - INTERVAL 1 DAY LIMIT 20000");
        } catch (\Throwable $e) { error_log('Mantenimiento: ' . $e->getMessage()); }
    }
    private static function index($db, string $t, string $n, string $cols): void {
        try { if (!$db->query("SHOW INDEX FROM `$t` WHERE Key_name = '$n'")->fetch()) $db->exec("ALTER TABLE `$t` ADD INDEX `$n` $cols"); }
        catch (\Throwable $e) { error_log("Mantenimiento índice $n: " . $e->getMessage()); }
    }
}
