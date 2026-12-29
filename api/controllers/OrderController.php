<?php
// ============================================================
// Order Controller
// ============================================================
require_once __DIR__ . '/../helpers/Mailer.php';

class OrderController {

    private $db;

    public function __construct() {
        $this->db = Database::connect();
    }

    // GET /api/orders  (filtered by role)
    public function index(): void {
        $user  = AuthMiddleware::authenticate();
        $page  = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(50, max(1, (int)($_GET['limit'] ?? 15)));
        $offset = ($page - 1) * $limit;

        // Para reportes — traer todos sin paginación
        $fetchAll = isset($_GET['all']) && $_GET['all'] === '1';
        $status = Security::sanitize($_GET['status'] ?? '');

        $sql    = "SELECT o.*, b.name as business_name, b.logo as business_logo,
                          u.name as client_name, u.phone as client_phone,
                          UNIX_TIMESTAMP(o.preparation_started_at) as prep_ts
                   FROM orders o
                   JOIN businesses b ON o.business_id = b.id
                   JOIN users u ON o.client_id = u.id
                   WHERE 1=1";
        $params = [];

        switch ($user['role']) {
            case 'cliente':
                $sql .= " AND o.client_id = ?"; $params[] = $user['id']; break;
            case 'negocio':
                $biz = $this->getUserBusiness($user['id']);
                $sql .= " AND o.business_id = ?"; $params[] = $biz['id']; break;
            case 'admin':
                break; // sees all
            default:
                Response::forbidden();
        }

        if ($status) { $sql .= " AND o.status = ?"; $params[] = $status; }
        // Panel del negocio: solo lo reciente y lo que sigue abierto
        $days = max(0, min(3650, (int)($_GET['days'] ?? 0)));
        if ($days) { $sql .= " AND (o.created_at >= NOW() - INTERVAL $days DAY OR o.status NOT IN ('entregado','cancelado'))"; }
        // Si nada cambió desde la última consulta, no se arma ni se descarga la lista
        $version = '';
        if ($fetchAll && isset($_GET['v'])) {
            $version = $this->listVersion(substr($sql, strpos($sql, 'FROM orders o')), $params);
            if ($version !== '' && hash_equals($version, (string)$_GET['v'])) Response::success(['orders' => null, 'unchanged' => true, 'version' => $version]);
        }
        $sql .= " ORDER BY o.created_at DESC";
        if (!$fetchAll) {
            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        $items = $this->itemsFor(array_column($orders, 'id'));
        foreach ($orders as &$order) {
            $order['items'] = $items[$order['id']] ?? [];
            // client_total = lo que paga el cliente (sin service_fee)
            $order['client_total'] = (float)$order['subtotal'] + (float)$order['delivery_fee'];
            if ($user['role'] === 'negocio') {
                // negocio ve: total que pagó el cliente, y su ingreso neto (subtotal - service_fee)
                $order['total']      = $order['client_total'];
                $order['net_income'] = (float)$order['subtotal'] - (float)$order['service_fee'];
            } elseif (in_array($user['role'], ['cliente', 'repartidor'])) {
                $order['total']       = $order['client_total'];
                $order['service_fee'] = null;
            }
        }

        Response::success(['orders' => $orders, 'version' => $version]);
    }

    // GET /api/orders/{id}
    public function show(int $id): void {
        $user  = AuthMiddleware::authenticate();
        $order = $this->findOrder($id);
        $this->authorizeOrder($order, $user);

        $order['items']      = $this->getItems($id);
        $order['status_log'] = $this->getStatusLog($id);

        $order['client_total'] = (float)$order['subtotal'] + (float)$order['delivery_fee'];

        // Admin: contacto del negocio y del repartidor
        if ($user['role'] === 'admin') {
            try {
                $c = $this->db->prepare("SELECT b.phone AS business_phone, b.whatsapp AS business_whatsapp, u.name AS owner_name, u.phone AS owner_phone FROM businesses b JOIN users u ON u.id = b.user_id WHERE b.id = ?");
                $c->execute([$order['business_id']]); $order += $c->fetch() ?: [];
                $c = $this->db->prepare("SELECT d.status AS delivery_status, u.name AS repartidor_name, u.phone AS repartidor_phone FROM deliveries d LEFT JOIN users u ON u.id = d.repartidor_id WHERE d.order_id = ? ORDER BY d.id DESC LIMIT 1");
                $c->execute([$id]); $order += $c->fetch() ?: [];
            } catch (\Throwable $e) { error_log('contacto pedido: ' . $e->getMessage()); }
        }

        // Admin: deliverys del cliente en el mes del pedido
        if ($user['role'] === 'admin' && !empty($order['client_id'])) {
            try {
                $ts    = strtotime($order['created_at'] ?? 'now') ?: time();
                $month = date('Y-m', $ts);
                $from  = date('Y-m-01 00:00:00', $ts);
                $to    = date('Y-m-01 00:00:00', strtotime('+1 month', strtotime($from)));
                $st = $this->db->prepare("SELECT
                        SUM(status = 'entregado') AS entregados,
                        SUM(status NOT IN ('cancelado','rechazado')) AS total
                    FROM orders
                    WHERE client_id = ? AND delivery_type = 'delivery' AND created_at >= ? AND created_at < ?");
                $st->execute([$order['client_id'], $from, $to]);
                $c = $st->fetch() ?: [];
                $rw = $this->db->prepare("SELECT delivery_count, reward_used FROM delivery_rewards WHERE client_id=? AND month=?");
                $rw->execute([$order['client_id'], $month]);
                $r = $rw->fetch() ?: [];
                $order['client_month_deliveries'] = [
                    'month'        => $month,
                    'delivered'    => (int)($c['entregados'] ?? 0),
                    'total'        => (int)($c['total'] ?? 0),
                    'reward_count' => isset($r['delivery_count']) ? (int)$r['delivery_count'] : null,
                    'reward_used'  => !empty($r['reward_used']),
                ];
            } catch (\Throwable $e) {}
        }

        if ($user['role'] === 'negocio') {
            $order['total']      = $order['client_total'];
            $order['net_income'] = (float)$order['subtotal'] - (float)$order['service_fee'];
        } elseif (in_array($user['role'], ['cliente', 'repartidor'])) {
            $order['total']       = $order['client_total'];
            $order['service_fee'] = null;
        }

        Response::success($order);
    }

    // POST /api/orders  (cliente creates order)
    public function store(array $body): void {
        $user = AuthMiddleware::requireRole('cliente');

        $businessId    = (int)($body['business_id'] ?? 0);
        $deliveryType  = in_array($body['delivery_type'] ?? '', ['pickup','delivery','dine_in']) ? $body['delivery_type'] : 'pickup';
        $notes         = $body['notes'] ?? '';
        $items         = $body['items'] ?? [];

        if (!$businessId) Response::error('Negocio requerido', 400);
        if (empty($items)) Response::error('El pedido debe tener al menos un producto', 400);
        if ($deliveryType === 'delivery' && empty($body['delivery_address'])) {
            Response::error('Dirección de entrega requerida', 400);
        }

        // Verify business exists
        $stmt = $this->db->prepare("SELECT * FROM businesses WHERE id = ? AND is_active = 1");
        $stmt->execute([$businessId]);
        $business = $stmt->fetch();
        if (!$business) Response::notFound('Negocio no encontrado');

        // Calculate fees
        $serviceFee  = SERVICE_FEE;
        if ($deliveryType === 'delivery' && $business['accepts_delivery']) {
            // Check free delivery reward
            $month = date('Y-m');
            $rewStmt = $this->db->prepare("SELECT delivery_count, reward_used FROM delivery_rewards WHERE client_id=? AND month=?");
            $rewStmt->execute([$user['id'], $month]);
            $rew = $rewStmt->fetch();
            $useReward = $rew && (int)$rew['delivery_count'] >= 15 && !(int)$rew['reward_used'];
            if ($useReward) {
                $deliveryFee = 0; // se marca como usado cuando el pedido ya existe
            } else {
                $sentFee = isset($body['delivery_fee']) ? (float)$body['delivery_fee'] : null;
                [$deliveryFee, $feeError] = PriceGuard::delivery($this->db, (int)$user['id'], $business, (string)$body['delivery_address'], $sentFee, strpos((string)$notes, 'ENVÍO DE PAQUETE') !== false);
                if ($feeError) Response::error($feeError, 409);
            }
        } else {
            $deliveryFee = 0;
        }

        // Subtotal from known products
        $subtotal = 0;
        $orderItems = [];
        foreach ($items as $item) {
            $productId   = isset($item['product_id']) ? (int)$item['product_id'] : null;
            $productName = Security::sanitize($item['name'] ?? '');
            $quantity    = max(1, (int)($item['quantity'] ?? 1));
            $unitPrice   = null;

            if ($productId) {
                $pStmt = $this->db->prepare("SELECT * FROM products_services WHERE id = ? AND business_id = ? AND is_available = 1");
                $pStmt->execute([$productId, $businessId]);
                $product = $pStmt->fetch();
                if ($product) {
                    // Preservar nombre del frontend si incluye variante (ej. "Café (Grande)")
                    $frontendName = Security::sanitize($item['name'] ?? '');
                    $productName = (strpos($frontendName, $product['name']) === 0 && $frontendName !== $product['name'])
                        ? $frontendName  // contiene variante
                        : $product['name'];
                    // El precio sale del menú (opción y extras) o de una promoción vigente, nunca de lo que envíe el cliente
                    [$unitPrice, $priceError] = PriceGuard::item($this->db, $businessId, $product, (float)($item['price'] ?? 0), (string)($item['name'] ?? ''), (string)($item['notes'] ?? ''));
                    if ($priceError) Response::error($priceError, 409);
                    $subtotal += $unitPrice * $quantity;
                } elseif (!empty($item['price']) && PriceGuard::isPromo($this->db, $businessId, $productId, (float)$item['price'])) {
                    $unitPrice = (float)$item['price']; $subtotal += $unitPrice * $quantity; // promoción de un producto que no está en el menú
                } else {
                    Response::error('"' . ($productName ?: 'Un producto') . '" ya no está disponible. Quítalo de tu pedido e intenta de nuevo.', 409);
                }
            }
            // Productos escritos a mano por el cliente: van sin precio y el negocio lo indica
            $orderItems[] = [
                'product_id'   => $productId,
                'product_name' => $productName ?: 'Producto personalizado',
                'quantity'     => $quantity,
                'unit_price'   => $unitPrice,
                'notes'        => Security::sanitize($item['notes'] ?? ''),
            ];
        }

        $total = $subtotal + $serviceFee + $deliveryFee;

        // Create order
        $orderNumber = 'PED-' . strtoupper(substr(uniqid(), -8));
        $stmt = $this->db->prepare("
            INSERT INTO orders
                (order_number, client_id, business_id, delivery_type, delivery_address, notes,
                 subtotal, service_fee, delivery_fee, total, from_promo, boleta_url, dine_in_persons, dine_in_time)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([
            $orderNumber, $user['id'], $businessId, $deliveryType,
            $body['delivery_address'] ?? null, $notes,
            $subtotal, $serviceFee, $deliveryFee, $total,
            isset($body['from_promo']) ? (int)$body['from_promo'] : 0,
            $body['boleta_url'] ?? null,
            isset($body['dine_in_persons']) ? (int)$body['dine_in_persons'] : null,
            $body['dine_in_time'] ?? null
        ]);
        $orderId = $this->db->lastInsertId();

        // Insert items
        foreach ($orderItems as $item) {
            $this->db->prepare("
                INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, notes)
                VALUES (?,?,?,?,?,?)
            ")->execute([$orderId, $item['product_id'], $item['product_name'], $item['quantity'], $item['unit_price'], $item['notes']]);
        }

        // Log status
        $this->logStatus($orderId, 'pendiente', 'Pedido recibido', $user['id']);
        if (!empty($useReward)) $this->db->prepare("UPDATE delivery_rewards SET reward_used=1 WHERE client_id=? AND month=?")->execute([$user['id'], $month]);

        // Notify business
        $this->notify($business['user_id'], 'new_order', '🛒 Nuevo pedido', "Tienes un nuevo pedido #{$orderNumber}", '/negocio/index.html');

        // Al administrador, para que pueda apurar al negocio si no responde
        AdminNotice::order($this->db, (int)$orderId, $orderNumber, (string)$business['name'], (string)$user['name'], (float)($subtotal + $deliveryFee), $deliveryType);

        // Email al negocio
        try {
            $bizUserStmt = $this->db->prepare("SELECT email, name FROM users WHERE id = ? LIMIT 1");
            $bizUserStmt->execute([$business['user_id']]);
            $bizUser = $bizUserStmt->fetch();
            if ($bizUser && !empty($bizUser['email'])) {
                Mailer::sendGeneric(
                    $bizUser['email'],
                    $bizUser['name'],
                    "🛒 Nuevo pedido #{$orderNumber} — NuevaExpress",
                    "<p>Hola <strong>{$bizUser['name']}</strong>,</p>
                     <p>Tienes un nuevo pedido <strong>#{$orderNumber}</strong> esperando tu confirmación.</p>
                     <p>Ingresa a tu panel para verlo y aceptarlo: <a href='https://nuevaexpress.com/negocio/index.html'>Ver pedido</a></p>
                     <p>— NuevaExpress</p>"
                );
            }
        } catch (\Exception $e) {
            error_log('Email negocio nuevo pedido: ' . $e->getMessage());
        }



        Response::success([
            'order_id'     => $orderId,
            'order_number' => $orderNumber,
            'subtotal'     => $subtotal,
            'delivery_fee' => $deliveryFee,
            'total'        => $subtotal + $deliveryFee, // service_fee es ingreso interno, no visible al cliente
        ], 'Pedido creado exitosamente', 201);
    }

    // POST /api/orders/by-negocio  (negocio creates order on behalf of client)
    public function storeByNegocio(array $body): void {
        $user = AuthMiddleware::requireRole('negocio');

        // Modo mantenimiento: no se permiten pedidos delivery creados por el negocio
        try {
            $mm = $this->db->query("SELECT value FROM app_settings WHERE `key`='maintenance_mode' LIMIT 1")->fetch();
            if ($mm && (int)$mm['value'] === 1) Response::error('La plataforma está en mantenimiento. Los deliverys están pausados por ahora.', 403);
            $ah = $this->db->query("SELECT value FROM app_settings WHERE `key`='after_hours_mode' LIMIT 1")->fetch();
            if ($ah && (int)$ah['value'] === 1) Response::error('Estamos fuera de horario. Los deliverys están pausados por ahora.', 403);
        } catch (\Throwable $e) {}

        // Get business
        $bizStmt = $this->db->prepare("SELECT * FROM businesses WHERE user_id = ? AND is_active = 1 LIMIT 1");
        $bizStmt->execute([$user['id']]);
        $business = $bizStmt->fetch();
        if (!$business) Response::error('Negocio no encontrado', 404);

        $clientId     = (int)($body['client_id'] ?? 0);
        $clientName   = Security::sanitize($body['client_name'] ?? '');
        $deliveryType = 'delivery';
        $notes        = Security::sanitize($body['notes'] ?? '');
        $clientPhone  = Security::sanitize($body['phone'] ?? '');
        if ($clientPhone) $notes = ($notes ? $notes . ' | ' : '') . 'Tel: ' . $clientPhone;
        $items        = $body['items'] ?? [];
        $deliveryFee  = isset($body['delivery_fee']) ? (float)$body['delivery_fee'] : (float)$business['delivery_fee'];
        $deliveryAddr = Security::sanitize($body['delivery_address'] ?? '');
        $deliveryLat  = $body['delivery_lat'] ?? null;
        $deliveryLng  = $body['delivery_lng'] ?? null;

        if (empty($items)) Response::error('Agrega al menos un producto', 400);
        if (!$deliveryAddr) Response::error('Dirección de entrega requerida', 400);

        // Si no se pasa client_id, usar el user_id del negocio y guardar nombre en notes
        if (!$clientId) {
            if (!$clientName) Response::error('Nombre del cliente requerido', 400);
            $clientId = $user['id'];
            $notes = 'Cliente: ' . $clientName . ($notes ? ' | ' . $notes : '');
        } else {
            // Verify client exists
            $cStmt = $this->db->prepare("SELECT id, name FROM users WHERE id = ? AND role_id = 3 AND is_active = 1 LIMIT 1");
            $cStmt->execute([$clientId]);
            if (!$cStmt->fetch()) Response::error('Cliente no encontrado', 404);
        }

        // Build items & subtotal
        $serviceFee = SERVICE_FEE;
        $subtotal   = 0;
        $orderItems = [];
        foreach ($items as $item) {
            $productId = isset($item['product_id']) ? (int)$item['product_id'] : null;
            $quantity  = max(1, (int)($item['quantity'] ?? 1));
            $unitPrice = null;
            $productName = Security::sanitize($item['name'] ?? '');
            if ($productId) {
                $pStmt = $this->db->prepare("SELECT * FROM products_services WHERE id = ? AND business_id = ? AND is_available = 1");
                $pStmt->execute([$productId, $business['id']]);
                $product = $pStmt->fetch();
                if ($product) {
                    $productName = $product['name'];
                    // Use frontend price if it includes extras (higher than base)
                    $basePrice   = (float)$product['price'];
                    $frontPrice  = isset($item['price']) ? (float)$item['price'] : 0;
                    $unitPrice   = $frontPrice > $basePrice ? $frontPrice : $basePrice;
                }
            }
            if ($unitPrice === null && isset($item['price'])) $unitPrice = (float)$item['price'];
            if (!$unitPrice) continue;
            $subtotal += $unitPrice * $quantity;
            $orderItems[] = ['product_id'=>$productId,'product_name'=>$productName,'quantity'=>$quantity,'unit_price'=>$unitPrice,'notes'=>Security::sanitize($item['notes']??'')];
        }
        if (empty($orderItems)) Response::error('No se pudieron calcular los productos', 400);

        $total = $subtotal + $serviceFee + $deliveryFee;
        $orderNumber = 'PED-' . strtoupper(substr(uniqid(), -8));

        $stmt = $this->db->prepare("
            INSERT INTO orders
                (order_number, client_id, business_id, delivery_type, delivery_address, notes,
                 subtotal, service_fee, delivery_fee, total, status)
            VALUES (?,?,?,?,?,?,?,?,?,?,'pendiente')
        ");
        $stmt->execute([
            $orderNumber, $clientId, $business['id'], $deliveryType,
            $deliveryAddr, $notes,
            $subtotal, $serviceFee, $deliveryFee, $total
        ]);
        $orderId = $this->db->lastInsertId();

        foreach ($orderItems as $item) {
            $this->db->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, notes) VALUES (?,?,?,?,?,?)")
                ->execute([$orderId, $item['product_id'], $item['product_name'], $item['quantity'], $item['unit_price'], $item['notes']]);
        }

        $this->logStatus($orderId, 'pendiente', 'Pedido creado por el negocio', $user['id']);

        // Notificar al cliente (antes de responder: en este servidor nada corre después de la respuesta)
        try {
            $this->notify($clientId, 'order_update', '🛒 Nuevo pedido', "Tu pedido #{$orderNumber} ha sido registrado por el negocio.", '/cliente/pedido-detalle.html?id='.$orderId);
        } catch (\Exception $e) {
            error_log('notify client error: ' . $e->getMessage());
        }

        Response::success([
            'order_id'     => $orderId,
            'order_number' => $orderNumber,
            'subtotal'     => $subtotal,
            'delivery_fee' => $deliveryFee,
            'total'        => $subtotal + $deliveryFee,
        ], 'Pedido creado exitosamente', 201);
    }

    // PUT /api/orders/{id}/respond  (negocio responds)
    public function businessRespond(int $id, array $body): void {
        $user  = AuthMiddleware::requireRole('negocio');
        $order = $this->findOrder($id);
        $biz   = $this->getUserBusiness($user['id']);

        if ($order['business_id'] !== $biz['id']) Response::forbidden();
        if ($order['status'] !== 'pendiente') Response::error('El pedido ya fue procesado', 400);

        $action   = $body['action'] ?? '';
        $response = Security::sanitize($body['response'] ?? '');
        $estTime  = isset($body['estimated_time']) ? (int)$body['estimated_time'] : null;

        if (!in_array($action, ['aceptar', 'rechazar'])) Response::error('Acción inválida', 400);
        if ($action === 'aceptar' && (!$estTime || $estTime < 1)) {
            Response::error('Debes indicar el tiempo estimado de preparación', 400);
        }

        $newStatus = $action === 'aceptar' ? 'aceptado' : 'cancelado';
        if ($action === 'aceptar') {
            $this->db->prepare("UPDATE orders SET status=?, business_response=?, estimated_time=?, accepted_at=NOW() WHERE id=?")
                     ->execute([$newStatus, $response, $estTime, $id]);
        } else {
            $this->db->prepare("UPDATE orders SET status=?, business_response=? WHERE id=?")
                     ->execute([$newStatus, $response, $id]);
        }

        $this->logStatus($id, $newStatus, $response, $user['id']);
        AdminNotice::clear($this->db, $id);

        // If accepted and delivery type, create delivery record + notify repartidores
        if ($newStatus === 'aceptado' && $order['delivery_type'] === 'delivery') {
            try {
                $this->db->prepare("INSERT INTO deliveries (order_id) VALUES (?)")->execute([$id]);
            } catch (\Exception $e) {
                error_log("deliveries insert error order $id: " . $e->getMessage());
            }
            try {
                $this->notifyRepartidores($id, "🛵 Nuevo delivery en preparación",
                    "Pedido #{$order['order_number']} de {$order['business_name']}. Estará listo en unos {$estTime} min y ahí podrás tomarlo.");
            } catch (\Exception $e) {
                error_log("notifyRepartidores error: " . $e->getMessage());
            }
        }

        // Notify client
        try {
            $msg = $action === 'aceptar'
                ? "Tu pedido #{$order['order_number']} fue aceptado. Tiempo estimado: {$estTime} min."
                : "Tu pedido #{$order['order_number']} fue rechazado. {$response}";
            $this->notify($order['client_id'], 'order_update', '📦 Actualización de pedido', $msg, '/cliente/pedido-detalle.html?id='.$id);

            // Email al cliente cuando es aceptado
            if ($action === 'aceptar' && !empty($order['client_email'])) {
                try {
                    Mailer::orderAccepted(
                        $order['client_email'],
                        $order['client_name'],
                        $order['order_number'],
                        $order['business_name'],
                        (int)$estTime
                    );
                } catch (\Exception $e) {
                    error_log('Client email error: ' . $e->getMessage());
                }
            }
        } catch (\Exception $e) {
            error_log("notify client error: " . $e->getMessage());
        }

        // Email y WhatsApp al admin
        if ($action === 'aceptar' && $order['delivery_type'] === 'delivery') {
            $total = number_format((float)($order['total'] ?? 0), 2);
            try {
                $sent = Mailer::sendGeneric(
                    'edwinmmazariegos@gmail.com',
                    'Edwin',
                    '🛵 Nuevo delivery aceptado — #' . $order['order_number'],
                    Mailer::buildAdminDeliveryAlert($order['order_number'], $order['business_name'], $order['client_name'], $total)
                );
                error_log('Admin delivery email ' . ($sent ? 'SENT' : 'FAILED') . ' for ' . $order['order_number']);
            } catch (\Exception $e) {
                error_log('Admin delivery email ERROR for ' . $order['order_number'] . ': ' . $e->getMessage());
            }
        }

        Response::success(null, 'Respuesta enviada');
    }

    // PUT /api/orders/{id}/status  (negocio or repartidor updates status)
    public function cancelByClient(int $id, array $body): void {
        $user  = AuthMiddleware::requireRole('cliente');
        $reason = trim($body['reason'] ?? '');
        if (!$reason) Response::error('Debes indicar el motivo de cancelación', 422);

        $stmt = $this->db->prepare("SELECT * FROM orders WHERE id = ? AND client_id = ?");
        $stmt->execute([$id, $user['id']]);
        $order = $stmt->fetch();
        if (!$order) Response::notFound('Pedido no encontrado');
        if ($order['status'] !== 'pendiente') Response::error('Solo puedes cancelar pedidos que están pendientes de aceptación', 400);

        $this->db->prepare("UPDATE orders SET status='cancelado', cancel_reason=? WHERE id=?")
                 ->execute([$reason, $id]);
        $this->logStatus($id, 'cancelado', 'Cancelado por el cliente: ' . $reason, $user['id']);
        AdminNotice::clear($this->db, $id);

        // Notificar al negocio
        $bizStmt = $this->db->prepare("SELECT b.user_id, b.name, u.email, u.name AS owner_name FROM businesses b LEFT JOIN users u ON u.id = b.user_id WHERE b.id = ?");
        $bizStmt->execute([$order['business_id']]);
        $biz = $bizStmt->fetch();
        if ($biz) {
            try {
                $this->notify($biz['user_id'], 'order_cancelled', '❌ Pedido cancelado', "El pedido #{$order['order_number']} fue cancelado por el cliente. Motivo: {$reason}", '/negocio/index.html');
            } catch (\Exception $e) { error_log('notify cancel: ' . $e->getMessage()); }
            if (!empty($biz['email'])) {
                try {
                    Mailer::sendGeneric($biz['email'], $biz['owner_name'] ?: $biz['name'],
                        "Pedido #{$order['order_number']} cancelado — NuevaExpress",
                        '<p>Hola <strong>' . htmlspecialchars($biz['owner_name'] ?: $biz['name']) . '</strong>,</p>' .
                        '<p>El cliente canceló el pedido <strong>#' . htmlspecialchars($order['order_number']) . '</strong>.</p>' .
                        '<p>Motivo: ' . htmlspecialchars($reason) . '</p><p>— NuevaExpress</p>');
                } catch (\Exception $e) { error_log('Email cancel negocio: ' . $e->getMessage()); }
            }
        }

        Response::success(null, 'Pedido cancelado');
    }

    public function updateStatus(int $id, array $body): void {
        $user   = AuthMiddleware::requireRole(['negocio', 'repartidor', 'admin']);
        $order  = $this->findOrder($id);
        $status = Security::sanitize($body['status'] ?? '');

        // Permisos: el negocio solo toca sus pedidos; el repartidor solo los que tiene asignados
        if ($user['role'] === 'negocio') {
            $biz = $this->getUserBusiness($user['id']);
            if ((int)$order['business_id'] !== (int)$biz['id']) Response::forbidden();
        } elseif ($user['role'] === 'repartidor') {
            $ds = $this->db->prepare("SELECT id FROM deliveries WHERE order_id = ? AND repartidor_id = ? LIMIT 1");
            $ds->execute([$id, $user['id']]);
            if (!$ds->fetch()) Response::forbidden();
        }

        $validStatuses = ['en_preparacion', 'listo', 'en_camino', 'entregado', 'cancelado'];
        if (!in_array($status, $validStatuses)) Response::error('Estado inválido', 400);

        // Solo el repartidor puede marcar entregado en pedidos delivery
        if ($status === 'entregado' && $order['delivery_type'] === 'delivery' && $user['role'] === 'negocio') {
            Response::error('En pedidos de delivery, solo el repartidor puede marcar como entregado', 403);
        }

        if ($status === 'en_preparacion') {
            // Usar timestamp enviado por el cliente para evitar latencia de red
            $clientTs = isset($body['client_ts']) ? (int)$body['client_ts'] : time();
            $prepStarted = date('Y-m-d H:i:s', $clientTs);
            $this->db->prepare("UPDATE orders SET status=?, preparation_started_at=? WHERE id=?")->execute([$status, $prepStarted, $id]);
        } else {
            if ($status === 'cancelado' && !empty($body['cancel_reason'])) {
                $this->db->prepare("UPDATE orders SET status=?, cancel_reason=? WHERE id=?")->execute([$status, $body['cancel_reason'], $id]);
            } else {
                $this->db->prepare("UPDATE orders SET status=? WHERE id=?")->execute([$status, $id]);
            }
        }
        $this->logStatus($id, $status, $body['message'] ?? null, $user['id']);

        // Track delivery reward when order is delivered
        if ($status === 'entregado' && $order['delivery_type'] === 'delivery') {
            $month = date('Y-m');
            $this->db->prepare("
                INSERT INTO delivery_rewards (client_id, month, delivery_count, reward_used)
                VALUES (?, ?, 1, 0)
                ON DUPLICATE KEY UPDATE delivery_count = delivery_count + 1
            ")->execute([$order['client_id'], $month]);
        }

        // Notify client
        $statusLabels = [
            'en_preparacion' => 'en preparación',
            'listo'          => 'listo para recoger',
            'en_camino'      => 'en camino',
            'entregado'      => 'entregado',
            'cancelado'      => 'cancelado',
        ];
        $this->notify($order['client_id'], 'order_update', '📦 Actualización de pedido',
            "Tu pedido #{$order['order_number']} está {$statusLabels[$status]}.",
            '/cliente/pedido-detalle.html?id='.$id);

        if ($status === 'cancelado') AdminNotice::clear($this->db, $id);
        // Pedido cancelado: deja de estar disponible, y se avisa al repartidor que ya lo había tomado
        if ($status === 'cancelado' && $order['delivery_type'] === 'delivery') {
            DeliveryNotice::clear($this->db, $id);
            $cStmt = $this->db->prepare("SELECT repartidor_id FROM deliveries WHERE order_id = ? AND repartidor_id IS NOT NULL AND status <> 'entregado' LIMIT 1");
            $cStmt->execute([$id]);
            $cRep = (int)$cStmt->fetchColumn();
            if ($cRep && $cRep !== (int)$user['id']) {
                $this->notify($cRep, 'order_cancelled', '❌ Entrega cancelada', "El pedido #{$order['order_number']} fue cancelado. Ya no tienes que recogerlo ni entregarlo.", '/repartidor/index.html');
            }
        }

        // Notificar al repartidor asignado si el pedido ya está listo para recoger
        if ($status === 'listo' && $order['delivery_type'] === 'delivery') {
            $repStmt = $this->db->prepare("SELECT id, repartidor_id FROM deliveries WHERE order_id = ? AND repartidor_id IS NOT NULL LIMIT 1");
            $repStmt->execute([$id]);
            $repRow = $repStmt->fetch();
            if ($repRow && $repRow['repartidor_id']) {
                $this->notify((int)$repRow['repartidor_id'], 'order_update', '✅ Pedido listo para recoger',
                    "El pedido #{$order['order_number']} ya está listo — puedes pasar a recogerlo.",
                    '/repartidor/index.html?delivery_id='.$repRow['id']);
            } else {
                // Nadie lo ha tomado: avisar a todos que ya se puede tomar
                DeliveryNotice::send($this->db, $id, '🛵 Pedido listo para tomar', "El pedido #{$order['order_number']} de {$order['business_name']} ya está listo. ¡Tómalo antes que otro!");
            }
        }

        // Email al cliente según estado
        if (!empty($order['client_email'])) {
            try {
                if ($status === 'listo') {
                    Mailer::orderReady($order['client_email'], $order['client_name'], $order['order_number'], $order['business_name']);
                }
            } catch (\Exception $e) {
                error_log('Mailer error: ' . $e->getMessage());
            }
        }

        Response::success(null, 'Estado actualizado');
    }

    // PUT /api/orders/{id}
    public function update(int $id, array $body): void {
        $this->updateStatus($id, $body);
    }

    // --------------------------------------------------------
    // Private helpers
    // --------------------------------------------------------
    private function findOrder(int $id): array {
        $stmt = $this->db->prepare("
            SELECT o.*, u.name as client_name, u.email as client_email, u.phone as client_phone,
                   b.name as business_name
            FROM orders o
            JOIN users u ON o.client_id = u.id
            JOIN businesses b ON o.business_id = b.id
            WHERE o.id = ?
        ");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) Response::notFound('Pedido no encontrado');
        return $order;
    }

    private function authorizeOrder(array $order, array $user): void {
        if ($user['role'] === 'admin') return;
        if ($user['role'] === 'cliente' && $order['client_id'] === $user['id']) return;
        if ($user['role'] === 'negocio') {
            $biz = $this->getUserBusiness($user['id']);
            if ($order['business_id'] === $biz['id']) return;
        }
        Response::forbidden();
    }

    private function getUserBusiness(int $userId): array {
        $stmt = $this->db->prepare("SELECT * FROM businesses WHERE user_id = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$userId]);
        $biz = $stmt->fetch();
        if (!$biz) Response::error('No tienes un negocio registrado', 403);
        return $biz;
    }

    // Productos de muchos pedidos en una sola consulta
    private function itemsFor(array $ids): array {
        $r = [];
        foreach (array_chunk($ids, 1000) as $c) {
            $st = $this->db->prepare('SELECT * FROM order_items WHERE order_id IN (' . implode(',', array_fill(0, count($c), '?')) . ') ORDER BY id');
            $st->execute($c);
            foreach ($st->fetchAll() as $i) $r[$i['order_id']][] = $i;
        }
        return $r;
    }

    // Huella de la lista: cambia si entra un pedido o cambia su estado, montos, tiempos o productos
    private function listVersion(string $from, array $params): string {
        try {
            $a = $this->db->prepare("SELECT COUNT(*) n, MAX(o.id) m, SUM(CRC32(CONCAT_WS('|', o.id, o.status, o.subtotal, o.delivery_fee, o.total, o.estimated_time, o.preparation_started_at, o.notes, o.business_response, o.delivery_address))) h $from");
            $a->execute($params); $x = $a->fetch(PDO::FETCH_NUM);
            $b = $this->db->prepare("SELECT MAX(i.id), COUNT(i.id) FROM order_items i WHERE i.order_id IN (SELECT o.id $from)");
            $b->execute($params);
            return md5(implode(',', $x) . '/' . implode(',', $b->fetch(PDO::FETCH_NUM)));
        } catch (\Throwable $e) { error_log('listVersion: ' . $e->getMessage()); return ''; }
    }

    private function getItems(int $orderId): array {
        $stmt = $this->db->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    private function getStatusLog(int $orderId): array {
        $stmt = $this->db->prepare("
            SELECT sl.*, u.name as changed_by_name
            FROM order_status_log sl
            LEFT JOIN users u ON sl.changed_by = u.id
            WHERE sl.order_id = ?
            ORDER BY sl.created_at ASC
        ");
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    private function logStatus(int $orderId, string $status, ?string $message, ?int $userId): void {
        $this->db->prepare("INSERT INTO order_status_log (order_id, status, message, changed_by) VALUES (?,?,?,?)")
                 ->execute([$orderId, $status, $message, $userId]);
    }

    private function notify(int $userId, string $type, string $title, string $message, string $url = '/'): void {
        $data = json_encode(['url' => $url]);
        $this->db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)")
                 ->execute([$userId, $type, $title, $message, $data]);
        // Send real push via OneSignal
        PushNotification::send($userId, $title, $message, $url);
    }

    private function notifyRepartidores(int $orderId, string $title, string $message): void {
        $stmt = $this->db->prepare("SELECT id, email, name FROM users WHERE role_id = 4 AND is_active = 1");
        $stmt->execute();
        $repartidores = $stmt->fetchAll(PDO::FETCH_ASSOC);
        error_log('notifyRepartidores — encontrados: ' . count($repartidores));
        if (empty($repartidores)) return;
        DeliveryNotice::send($this->db, $orderId, $title, $message); // campanita + push
        foreach ($repartidores as $rep) {
            if (empty($rep['email'])) continue;
            try {
                Mailer::sendGeneric(
                    $rep['email'],
                    $rep['name'],
                    '🛵 Nuevo pedido disponible — NuevaExpress',
                    Mailer::buildRepartidorAlert($rep['name'], $message)
                );
            } catch (\Exception $e) {
                error_log('Email repartidor error: ' . $e->getMessage());
            }
        }
    }
}
