<?php
// ============================================================
// Push Notification Helper: notificaciones propias (WebPush) + OneSignal
// ============================================================
require_once __DIR__ . '/WebPush.php';

class PushNotification {

    const APP_ID  = '36b01031-83d9-4f66-bad8-3c32478f9fb2';
    // API key defined in config.php as ONESIGNAL_API_KEY // REST API Key

    /**
     * Send push to specific user by their External ID (our user ID)
     */
    public static function send(int $userId, string $title, string $message, string $url = '/'): void {
        if ($userId <= 0) return;
        self::queue([strval($userId)], $title, $message, $url);
    }

    /**
     * Send to multiple users
     */
    public static function sendToMany(array $userIds, string $title, string $message, string $url = '/'): void {
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds), function ($v) { return $v !== '' && $v !== '0'; })));
        if (empty($ids)) return;
        self::queue($ids, $title, $message, $url);
    }

    // Los envíos salen al terminar la respuesta, para que la app no espere. Así, si un sistema tarda o falla, no afecta al otro ni al pedido.
    private static $queue = null;
    private static function queue(array $ids, string $title, string $message, string $url): void {
        if (self::$queue === null) { self::$queue = []; register_shutdown_function([self::class, 'flush']); }
        self::$queue[] = [$ids, $title, $message, $url];
    }
    public static function flush(): void {
        $q = self::$queue ?: []; self::$queue = []; if (!$q) return;
        ignore_user_abort(true); @set_time_limit(120);
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
        foreach ($q as $x) { try { WebPush::send($x[0], $x[1], $x[2], $x[3]); } catch (\Throwable $e) { error_log('WebPush: ' . $e->getMessage()); } }
        $mode = WebPush::channels();
        foreach ($q as $x) {
            $ids = $x[0];
            if ($mode === 'propio') { try { $ids = array_values(array_diff($ids, array_map('strval', WebPush::usersWithDevice($ids)))); } catch (\Throwable $e) {} }
            // OneSignal acepta hasta 2000 alias por envío
            foreach (array_chunk($ids, 2000) as $chunk) { try { self::dispatch($chunk, $x[1], $x[2], $x[3]); } catch (\Throwable $e) { error_log('OneSignal: ' . $e->getMessage()); } }
        }
    }

    private static function dispatch(array $ids, string $title, string $message, string $url): void {
        if (!defined('ONESIGNAL_API_KEY') || !ONESIGNAL_API_KEY) {
            error_log('OneSignal: ONESIGNAL_API_KEY no definida');
            return;
        }
        $link = preg_match('#^https?://#i', $url) ? $url : 'https://nuevaexpress.com' . $url;
        $icon = 'https://nuevaexpress.com/assets/img/icon-192.png';
        $payload = [
            'app_id'          => self::APP_ID,
            'target_channel'  => 'push',
            'include_aliases' => ['external_id' => $ids],
            'headings'        => ['en' => $title, 'es' => $title],
            'contents'        => ['en' => $message, 'es' => $message],
            'url'             => $link,
            // Entrega inmediata aunque el teléfono esté en ahorro de batería
            'priority'        => 10,
            'ttl'             => 6 * 3600,
            // Iconos para notificaciones web (PWA)
            'chrome_web_icon' => $icon,
            'firefox_icon'    => $icon,
            'large_icon'      => $icon,
        ];

        $attempts = 0;
        do {
            $attempts++;
            $ch = curl_init('https://api.onesignal.com/notifications');
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json; charset=utf-8',
                    'Authorization: Key ' . ONESIGNAL_API_KEY,
                    'accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error    = curl_error($ch);
            curl_close($ch);
            // Reintentar una vez solo si falló la conexión o OneSignal respondió 5xx/429
            $retry = ($error || $httpCode >= 500 || $httpCode === 429) && $attempts < 2;
            if ($retry) usleep(400000);
        } while ($retry);

        $resp = json_decode((string)$response, true);
        if ($error || $httpCode >= 300 || !empty($resp['errors'])) {
            error_log('OneSignal push FAIL ids=' . implode(',', $ids) . ' HTTP ' . $httpCode . ' ' . ($error ?: substr((string)$response, 0, 300)));
        } else {
            error_log('OneSignal push ok ids=' . implode(',', $ids) . ' id=' . ($resp['id'] ?? ''));
        }
    }
}
