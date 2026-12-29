<?php
// ============================================================
// Notificaciones propias (Web Push estándar, sin OneSignal)
// Salen directo del servidor al navegador de cada dispositivo.
// Las tablas webpush_* se crean solas la primera vez.
// Compatible PHP 7.4+ (usa openssl, curl y hash)
// ============================================================
class WebPush {

    private static $keys = null;
    private static $tables = false;

    // ── Tablas y ajustes ─────────────────────────────────────
    private static function db() {
        $db = Database::connect();
        if (!self::$tables) {
            $db->exec("CREATE TABLE IF NOT EXISTS webpush_subs (
                id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, hash CHAR(64) NOT NULL UNIQUE, endpoint TEXT NOT NULL, p256dh VARCHAR(120) NOT NULL, auth VARCHAR(40) NOT NULL,
                user_agent VARCHAR(255) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, seen_at DATETIME NOT NULL, last_ok DATETIME NULL, last_error VARCHAR(255) NOT NULL DEFAULT '', KEY (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec("CREATE TABLE IF NOT EXISTS webpush_config (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            self::$tables = true;
        }
        return $db;
    }
    private static function conf($k) { $s = self::db()->prepare('SELECT v FROM webpush_config WHERE k = ?'); $s->execute([$k]); return $s->fetchColumn(); }

    public static function supported(): bool { return function_exists('openssl_pkey_derive') && function_exists('curl_multi_init') && function_exists('hash_hkdf'); }

    // 'ambos': los dos sistemas. 'propio': el propio, y OneSignal solo para quien no tenga dispositivos en el propio.
    public static function channels(): string { try { return self::conf('canales') === 'propio' ? 'propio' : 'ambos'; } catch (\Throwable $e) { error_log('WebPush: ' . $e->getMessage()); return 'ambos'; } }
    public static function setChannels(string $v): string { $v = $v === 'propio' ? 'propio' : 'ambos'; self::db()->prepare('REPLACE INTO webpush_config (k, v) VALUES (?, ?)')->execute(['canales', $v]); return $v; }

    // Llaves del sitio (VAPID). Se crean una sola vez: si cambian, todos los dispositivos tendrían que volver a suscribirse.
    private static function vapid() {
        if (self::$keys) return self::$keys;
        $s = json_decode((string)self::conf('vapid'), true);
        if (!$s) {
            if (!self::supported() || !($k = @self::newKey()) || !@openssl_pkey_export($k, $pem)) return null;
            self::db()->prepare('INSERT IGNORE INTO webpush_config (k, v) VALUES (?, ?)')->execute(['vapid', json_encode(['pem' => $pem, 'pub' => self::b64(self::rawKey($k))])]);
            $s = json_decode((string)self::conf('vapid'), true);
        }
        return self::$keys = $s;
    }
    public static function publicKey(): string { $v = self::vapid(); return $v['pub'] ?? ''; }

    // ── Dispositivos ─────────────────────────────────────────
    private static function hostOk($e): bool {
        $u = parse_url((string)$e);
        return ($u['scheme'] ?? '') === 'https' && !isset($u['port']) && preg_match('/(^|\.)(fcm\.googleapis\.com|push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com)$/', $u['host'] ?? '');
    }
    private static function valid($s): bool {
        return is_array($s) && is_string($s['endpoint'] ?? null) && strlen($s['endpoint']) <= 2000 && self::hostOk($s['endpoint'])
            && is_string($s['p256dh'] ?? null) && strlen(self::unb64($s['p256dh'])) === 65 && is_string($s['auth'] ?? null) && strlen(self::unb64($s['auth'])) === 16;
    }
    public static function save(int $userId, $s): bool {
        if (!self::valid($s)) return false;
        $now = date('Y-m-d H:i:s'); $db = self::db();
        $db->prepare("INSERT INTO webpush_subs (user_id, hash, endpoint, p256dh, auth, user_agent, created_at, seen_at) VALUES (?,?,?,?,?,?,?,?)
                      ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), p256dh=VALUES(p256dh), auth=VALUES(auth), user_agent=VALUES(user_agent), seen_at=VALUES(seen_at)")
           ->execute([$userId, hash('sha256', $s['endpoint']), $s['endpoint'], $s['p256dh'], $s['auth'], mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $now, $now]);
        // Máximo 10 dispositivos por persona: se quedan los más recientes
        $q = $db->prepare('SELECT id FROM webpush_subs WHERE user_id = ? ORDER BY seen_at DESC, id DESC'); $q->execute([$userId]);
        foreach (array_slice($q->fetchAll(PDO::FETCH_COLUMN), 10) as $id) $db->prepare('DELETE FROM webpush_subs WHERE id = ?')->execute([$id]);
        return true;
    }
    public static function remove($endpoint): void { if (is_string($endpoint) && $endpoint !== '') self::db()->prepare('DELETE FROM webpush_subs WHERE hash = ?')->execute([hash('sha256', $endpoint)]); }
    // El navegador cambió la dirección del dispositivo por su cuenta
    public static function renew($old, $new): bool {
        if (!is_string($old) || $old === '' || !self::valid($new)) return false;
        $q = self::db()->prepare('SELECT user_id FROM webpush_subs WHERE hash = ?'); $q->execute([hash('sha256', $old)]); $uid = (int)$q->fetchColumn();
        if (!$uid) return false; if ($old !== $new['endpoint']) self::remove($old); return self::save($uid, $new);
    }
    public static function usersWithDevice(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids))); $r = [];
        foreach (array_chunk($ids, 500) as $c) { $q = self::db()->prepare('SELECT DISTINCT user_id FROM webpush_subs WHERE user_id IN (' . implode(',', array_fill(0, count($c), '?')) . ')'); $q->execute($c); $r = array_merge($r, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))); }
        return $r;
    }
    // Para la pantalla de diagnóstico: [user_id => [dispositivos, última entrega, último error]]
    public static function stats(): array { $r = []; foreach (self::db()->query("SELECT user_id, COUNT(*) n, MAX(last_ok) ok, MAX(last_error) err FROM webpush_subs GROUP BY user_id")->fetchAll(PDO::FETCH_ASSOC) as $x) $r[(int)$x['user_id']] = $x; return $r; }

    // ── Envío ────────────────────────────────────────────────
    // Devuelve ['devices' => dispositivos, 'ok' => aceptados, 'errors' => [mensajes]]
    public static function send(array $userIds, string $title, string $message, string $url = '/'): array {
        $out = ['devices' => 0, 'ok' => 0, 'errors' => []]; $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds)))); if (!$userIds) return $out;
        if (!self::supported() || !self::vapid()) { $out['errors'][] = 'El servidor no tiene lo necesario (openssl/curl)'; return $out; }
        $db = self::db(); $subs = [];
        foreach (array_chunk($userIds, 500) as $c) { $q = $db->prepare('SELECT * FROM webpush_subs WHERE user_id IN (' . implode(',', array_fill(0, count($c), '?')) . ')'); $q->execute($c); $subs = array_merge($subs, $q->fetchAll(PDO::FETCH_ASSOC)); }
        // Avisos sin atender de cada persona, para el número en el ícono de la app
        $un = [];
        try { foreach (array_chunk(array_values(array_unique(array_column($subs, 'user_id'))), 500) as $c) { $q = $db->prepare('SELECT user_id, COUNT(*) FROM notifications WHERE is_read = 0 AND user_id IN (' . implode(',', array_fill(0, count($c), '?')) . ') GROUP BY user_id'); $q->execute($c); $un += $q->fetchAll(PDO::FETCH_KEY_PAIR); } } catch (\Throwable $e) { error_log('WebPush: ' . $e->getMessage()); }
        $msg = ['title' => mb_substr(self::plain($title), 0, 120), 'body' => mb_substr(self::plain($message), 0, 400), 'url' => $url, 'id' => bin2hex(random_bytes(5))];
        $out['devices'] = count($subs);
        foreach (array_chunk($subs, 40) as $group) {
            $mh = curl_multi_init(); $hs = [];
            foreach ($group as $s) {
                $body = self::hostOk($s['endpoint']) ? self::encrypt(json_encode($msg + ['n' => max(1, (int)($un[$s['user_id']] ?? 0))], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $s['p256dh'], $s['auth']) : null; if ($body === null) { self::remove($s['endpoint']); continue; }
                $c = curl_init($s['endpoint']);
                curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 21600', 'Urgency: high', 'Authorization: ' . self::authHeader($s['endpoint'])]]);
                curl_multi_add_handle($mh, $c); $hs[] = [$c, $s];
            }
            do { $st = curl_multi_exec($mh, $on); if ($on) curl_multi_select($mh, 1); } while ($on && $st === CURLM_OK);
            foreach ($hs as $h) {
                $code = (int)curl_getinfo($h[0], CURLINFO_HTTP_CODE);
                if ($code >= 200 && $code < 300) { $out['ok']++; $db->prepare("UPDATE webpush_subs SET last_ok = ?, last_error = '' WHERE id = ?")->execute([date('Y-m-d H:i:s'), $h[1]['id']]); }
                elseif ($code === 404 || $code === 410) { $db->prepare('DELETE FROM webpush_subs WHERE id = ?')->execute([$h[1]['id']]); $out['errors'][] = 'Un dispositivo ya no existe y se quitó'; }
                else { $e = 'HTTP ' . $code . ' ' . mb_substr(curl_error($h[0]) ?: trim(strip_tags((string)curl_multi_getcontent($h[0]))), 0, 200); $db->prepare('UPDATE webpush_subs SET last_error = ? WHERE id = ?')->execute([mb_scrub($e), $h[1]['id']]); $out['errors'][] = $e; error_log('WebPush user ' . $h[1]['user_id'] . ' ' . $e); }
                curl_multi_remove_handle($mh, $h[0]); curl_close($h[0]);
            }
            curl_multi_close($mh);
        }
        return $out;
    }
    private static function plain($s): string { return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

    // ── Cifrado (RFC 8291) y firma (RFC 8292) ────────────────
    private static function b64($s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64($s): string { return (string)base64_decode(strtr((string)$s, '-_', '+/')); }
    private static function newKey() { return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); }
    private static function rawKey($key): string { $d = openssl_pkey_get_details($key)['ec']; return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT); }
    private static function encrypt($text, $p256, $auth) {
        $ua = self::unb64($p256); $au = self::unb64($auth); if (strlen($ua) !== 65 || strlen($au) !== 16) return null;
        $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $ua), 64, "\n") . "-----END PUBLIC KEY-----\n");
        $k = self::newKey(); if (!$peer || !$k) return null; $me = self::rawKey($k); $z = openssl_pkey_derive($peer, $k, 32); if (!$z) return null; $salt = random_bytes(16);
        $ikm = hash_hkdf('sha256', str_pad($z, 32, "\0", STR_PAD_LEFT), 32, "WebPush: info\0" . $ua . $me, $au);
        $c = openssl_encrypt($text . "\x02", 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), $tag);
        return $salt . pack('N', 4096) . chr(65) . $me . $c . $tag;
    }
    private static function authHeader($endpoint): string {
        static $cache = []; $v = self::vapid(); $aud = 'https://' . parse_url($endpoint, PHP_URL_HOST); if (isset($cache[$aud])) return $cache[$aud];
        $h = self::b64('{"typ":"JWT","alg":"ES256"}') . '.' . self::b64(json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => defined('APP_URL') ? APP_URL : 'https://nuevaexpress.com'], JSON_UNESCAPED_SLASHES));
        openssl_sign($h, $der, $v['pem'], OPENSSL_ALGO_SHA256); $p = 3; $o = ''; if (ord($der[1]) > 128) $p++;
        foreach ([0, 1] as $_) { $n = ord($der[$p]); $o .= str_pad(ltrim(substr($der, $p + 1, $n), "\0"), 32, "\0", STR_PAD_LEFT); $p += $n + 2; }
        return $cache[$aud] = 'vapid t=' . $h . '.' . self::b64($o) . ', k=' . $v['pub'];
    }
}
