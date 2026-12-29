<?php
// ============================================================
// Precios de los pedidos del cliente: los decide el servidor.
// La pantalla envía lo que mostró; si no coincide con el menú, el pedido no se crea
// y la persona ve el precio correcto. Nunca se cobra algo distinto sin avisar.
// ============================================================
class PriceGuard {
    // Texto comparable: igual para lo guardado en la base y lo que envía la pantalla
    private static function norm($s): string {
        $s = (string)$s;
        for ($i = 0; $i < 3; $i++) { $d = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); if ($d === $s) break; $s = $d; }
        $s = str_replace(['<', '>'], ['‹', '›'], strip_tags($s));
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
    }
    private static function rows($db, string $sql, array $p): array {
        try { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { error_log('PriceGuard: ' . $e->getMessage()); return []; }
    }

    // Precio mínimo válido de un producto según la opción y los extras elegidos
    public static function floor($db, array $product, string $name, string $notes): float {
        $pid = (int)$product['id']; $base = (float)$product['price']; $pn = self::norm($product['name']); $n = self::norm($name);
        if (!empty($product['has_variants'])) {
            $vs = self::rows($db, "SELECT name, price FROM product_variants WHERE product_id = ? AND is_available = 1", [$pid]);
            $all = []; $hit = null;
            foreach ($vs as $v) { $all[] = (float)$v['price']; if ($n === $pn . ' (' . self::norm($v['name']) . ')') $hit = $hit === null ? (float)$v['price'] : min($hit, (float)$v['price']); }
            // Sin opción reconocible se usa la más barata, para no rechazar un pedido legítimo
            if ($hit !== null) $base = $hit; elseif ($all) { if ($base > 0) $all[] = $base; $base = min($all); }
        }
        $extras = self::rows($db, "SELECT name, price FROM product_extras WHERE product_id = ? AND is_available = 1", [$pid]);
        usort($extras, function ($a, $b) { return mb_strlen($b['name']) - mb_strlen($a['name']); });
        $txt = self::norm($notes); $label = ''; // en el nombre los extras van al final: "Pizza (Salsa: x | +Queso, Tocino)"
        foreach (['(+', ' | +'] as $m) if (($at = mb_strrpos($n, $m)) !== false) { $label = ', ' . rtrim(mb_substr($n, $at + mb_strlen($m)), ')') . ', '; break; }
        foreach ($extras as $x) {
            $k = self::norm($x['name']); if ($k === '') continue; $found = false;
            $at = mb_strpos($txt, $k . ' +q'); if ($at !== false) { $found = true; $txt = mb_substr($txt, 0, $at) . '#' . mb_substr($txt, $at + mb_strlen($k) + 3); }
            $at = mb_strpos($label, ', ' . $k . ', '); if ($at !== false) { $found = true; $label = mb_substr($label, 0, $at) . ', #' . mb_substr($label, $at + mb_strlen($k) + 2); }
            if ($found) $base += (float)$x['price'];
        }
        return round($base, 2);
    }

    // ¿El precio enviado es el de una promoción vigente de ese producto? (con una hora de gracia al terminar)
    public static function isPromo($db, int $bizId, int $productId, float $sent): bool {
        $now = date('Y-m-d H:i:s'); $grace = date('Y-m-d H:i:s', time() - 3600);
        foreach (self::rows($db, "SELECT i.promo_price FROM promotion_items i JOIN promotions p ON p.id = i.promotion_id WHERE p.business_id = ? AND i.product_id = ? AND p.starts_at <= ? AND p.ends_at >= ? AND (p.is_active = 1 OR p.ends_at < ?)", [$bizId, $productId, $now, $grace, $now]) as $r)
            if (abs((float)$r['promo_price'] - $sent) < 0.01) return true;
        return false;
    }

    // Devuelve [precio, error]
    public static function item($db, int $bizId, array $product, float $sent, string $name, string $notes): array {
        $sent = round($sent, 2); $floor = self::floor($db, $product, $name, $notes);
        if ($sent <= 0) return [$floor, null];
        if ($sent + 0.009 >= $floor || self::isPromo($db, $bizId, (int)$product['id'], $sent)) return [$sent, null];
        return [null, 'El precio de "' . $product['name'] . '" cambió a Q' . number_format($floor, 2) . '. Recarga la página para ver los precios actuales y envía tu pedido de nuevo.'];
    }

    // ── Costo de envío ──────────────────────────────────────
    private static function key(string $url): string { return md5(trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'))); }
    private static function table($db): void {
        $db->exec("CREATE TABLE IF NOT EXISTS delivery_quotes (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, business_id INT NOT NULL, url_hash CHAR(32) NOT NULL, fee DECIMAL(10,2) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX q (user_id, business_id, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    // Se guarda la tarifa que el servidor le calculó a esta persona
    public static function saveQuote($db, int $userId, int $bizId, string $url, float $fee): void {
        $ins = function () use ($db, $userId, $bizId, $url, $fee) { $db->prepare("INSERT INTO delivery_quotes (user_id, business_id, url_hash, fee) VALUES (?,?,?,?)")->execute([$userId, $bizId, self::key($url), $fee]); };
        try { $ins(); } catch (\Throwable $e) { try { self::table($db); $ins(); } catch (\Throwable $e2) { error_log('PriceGuard cotización: ' . $e2->getMessage()); } }
    }
    // Devuelve [tarifa, error]
    public static function delivery($db, int $userId, array $biz, string $address, ?float $sent, bool $package): array {
        $quotes = [];
        try { $st = $db->prepare("SELECT url_hash, fee FROM delivery_quotes WHERE user_id = ? AND business_id = ? AND created_at >= NOW() - INTERVAL 1 DAY ORDER BY id DESC LIMIT 30"); $st->execute([$userId, (int)$biz['id']]); $quotes = $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { /* la tabla se crea con el primer cálculo */ }
        $fee = null; $k = self::key($address);
        foreach ($quotes as $x) if ($x['url_hash'] === $k) { $fee = (float)$x['fee']; break; }
        if ($fee === null && !$package) { // la dirección enviada no es la que se calculó: se calcula aquí
            $to = GeoHelper::matchCoords($address); if (!$to && preg_match('#^https?://#i', $address)) $to = GeoHelper::extractCoords($address);
            $from = $biz['latitude'] && $biz['longitude'] ? ['lat' => (float)$biz['latitude'], 'lng' => (float)$biz['longitude']] : null;
            if ($to && $from) $fee = GeoHelper::feeForDistance(GeoHelper::distanceKm($from['lat'], $from['lng'], $to['lat'], $to['lng']));
        }
        if ($fee === null) {
            if ($quotes) { $fee = (float)$quotes[0]['fee']; foreach ($quotes as $x) if ($sent !== null && abs((float)$x['fee'] - $sent) < 0.01) { $fee = $sent; break; } }
            // Sin cálculo previo (página abierta desde antes): nunca menos que la tarifa mínima
            else return [max(15.0, $sent !== null && $sent > 0 ? $sent : (float)$biz['delivery_fee']), null];
        }
        if ($sent !== null && $sent > 0 && $sent + 0.009 < $fee) return [null, 'El envío a esa dirección cuesta Q' . number_format($fee, 2) . '. Recarga la página y vuelve a calcular el envío.'];
        return [$fee, null];
    }
    public static function purge($db): void { try { $db->exec("DELETE FROM delivery_quotes WHERE created_at < NOW() - INTERVAL 3 DAY LIMIT 20000"); } catch (\Throwable $e) {} }
}
