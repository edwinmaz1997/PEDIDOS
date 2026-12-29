<?php
// ============================================================
// API Bootstrap — NuevaExpress — PHP 7.4 compatible
// ============================================================
header('Content-Type: application/json; charset=UTF-8');
mb_internal_encoding('UTF-8');
mb_http_output('UTF-8');
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers/Security.php';
require_once __DIR__ . '/helpers/Response.php';
require_once __DIR__ . '/helpers/GeoHelper.php';
require_once __DIR__ . '/middleware/AuthMiddleware.php';
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/PasswordResetController.php';
require_once __DIR__ . '/controllers/UserController.php';
require_once __DIR__ . '/controllers/BusinessController.php';
require_once __DIR__ . '/controllers/ProductController.php';
require_once __DIR__ . '/controllers/OrderController.php';
require_once __DIR__ . '/controllers/DeliveryController.php';
require_once __DIR__ . '/controllers/AdminNotificationController.php';
require_once __DIR__ . '/controllers/PhotoController.php';
require_once __DIR__ . '/controllers/OrderMessageController.php';
require_once __DIR__ . '/controllers/PromotionController.php';
require_once __DIR__ . '/helpers/PushNotification.php';
require_once __DIR__ . '/helpers/DeliveryNotice.php';
require_once __DIR__ . '/helpers/Maintenance.php';
require_once __DIR__ . '/helpers/PriceGuard.php';
require_once __DIR__ . '/helpers/AdminNotice.php';
require_once __DIR__ . '/helpers/Mailer.php';
require_once __DIR__ . '/controllers/ProductCategoryController.php';
require_once __DIR__ . '/controllers/DeliveryZoneController.php';
require_once __DIR__ . '/controllers/BusinessServiceController.php';
require_once __DIR__ . '/controllers/CategoryController.php';

// CORS
$allowedOrigins = ['https://nuevaexpress.com', 'https://www.nuevaexpress.com'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins) || APP_ENV === 'development') {
    header('Access-Control-Allow-Origin: ' . (APP_ENV === 'development' ? '*' : $origin));
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
header('Access-Control-Max-Age: 86400');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

Security::setSecurityHeaders();

$ip       = Security::getClientIp();
$endpoint = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Skip rate limiting for chat polling endpoints
$skipRateLimit = (
    strpos($endpoint, '/messages') !== false ||
    strpos($endpoint, '/notifications') !== false
);

if (!$skipRateLimit && !Security::checkRateLimit($ip, $endpoint)) {
    Response::error('Demasiadas solicitudes. Intenta de nuevo en un momento.', 429);
}
// Límite global por IP (todas las rutas juntas) para frenar ráfagas
if (!$skipRateLimit && !Security::checkRateLimit($ip, '*', 1500, 60)) {
    Response::error('Demasiadas solicitudes. Intenta de nuevo en un momento.', 429);
}

// Rechazar cuerpos JSON enormes (las subidas de archivos van aparte)
$ctype = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($ctype, 'multipart/form-data') === false && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 1024 * 1024) {
    Response::error('Solicitud demasiado grande', 413);
}

// Router
$method = $_SERVER['REQUEST_METHOD'];
$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri    = rtrim(preg_replace('/\/+/', '/', $uri), '/');
$base   = '/api';
if (strpos($uri, $base) === 0) $uri = substr($uri, strlen($base));

$parts     = explode('/', ltrim($uri, '/'));
$resource  = $parts[0] ?? '';
$id        = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : null;
$action    = isset($parts[1]) && !is_numeric($parts[1]) ? $parts[1] : null;
$subAction = null;
$subId     = null;
if ($id && isset($parts[2])) {
    $subAction = !is_numeric($parts[2]) ? $parts[2] : null;
    $subId     =  is_numeric($parts[2]) ? (int)$parts[2] : (isset($parts[3]) ? (int)$parts[3] : null);
}
if ($action && isset($parts[2])) {
    $subAction = $parts[2];
}

$body = [];
$raw  = file_get_contents('php://input');
if (!empty($raw)) $body = json_decode($raw, true) ?? [];
$body = Security::sanitize($body);

try {
    switch ($resource) {

        // ── RAIN MODE (público) ───────────────────────────────
        case 'rain-mode':
            $db = Database::connect();
            $row = $db->query("SELECT value FROM app_settings WHERE `key`='rain_mode' LIMIT 1")->fetch();
            Response::success(['rain_mode' => $row ? (bool)(int)$row['value'] : false]);
            break;

        // ── FUERA DE HORARIO (público) ────────────────────────
        case 'after-hours-mode':
            $db = Database::connect();
            $row = $db->query("SELECT value FROM app_settings WHERE `key`='after_hours_mode' LIMIT 1")->fetch();
            Response::success(['after_hours_mode' => $row ? (bool)(int)$row['value'] : false]);
            break;

        // ── NOTIFICACIONES PROPIAS ────────────────────────────
        // Se usa $raw: $body viene escapado para HTML y dañaría las direcciones
        case 'push':
            $in = json_decode((string)$raw, true); if (!is_array($in)) $in = [];
            if ($action === 'key' && $method === 'GET') Response::success(['key' => WebPush::publicKey()]);
            if ($method !== 'POST') Response::error('Método no permitido', 405);
            if ($action === 'subscribe') {
                $user = AuthMiddleware::authenticate();
                if (!WebPush::save((int)$user['id'], $in)) Response::error('Este navegador no es compatible con las notificaciones', 422);
                Response::success(null, 'Dispositivo registrado');
            }
            // La persona se envía una prueba a sus propios dispositivos
            if ($action === 'test') {
                $user = AuthMiddleware::authenticate();
                $r = WebPush::send([(int)$user['id']], 'NuevaExpress', 'Así te llegarán los avisos en este dispositivo.', in_array($user['role'], ['admin', 'negocio', 'repartidor', 'cliente'], true) ? '/' . $user['role'] . '/index.html' : '/');
                if (!$r['devices']) Response::error('Este dispositivo todavía no está registrado. Apaga y enciende Notificaciones.', 409);
                if (!$r['ok']) Response::error('No se pudo enviar. Apaga y enciende Notificaciones.', 502);
                Response::success(null, 'Enviada');
            }
            if ($action === 'unsubscribe') { WebPush::remove($in['endpoint'] ?? ''); Response::success(null); }
            if ($action === 'renew') { WebPush::renew($in['old'] ?? '', $in); Response::success(null); }
            Response::notFound();
            break;

        // ── MAINTENANCE MODE (público) ────────────────────────
        case 'maintenance-mode':
            $db = Database::connect();
            $row = $db->query("SELECT value FROM app_settings WHERE `key`='maintenance_mode' LIMIT 1")->fetch();
            Response::success(['maintenance_mode' => $row ? (bool)(int)$row['value'] : false]);
            break;

        // ── PROMOTIONS ────────────────────────────────────────
        case 'expand-url':
            if ($method !== 'POST') Response::error('Método no permitido', 405);
            AuthMiddleware::authenticate();
            $shortUrl = $body['url'] ?? '';
            if (!filter_var($shortUrl, FILTER_VALIDATE_URL)) Response::error('URL inválida', 422);
            if (!GeoHelper::isAllowedMapsUrl($shortUrl)) Response::error('Solo se aceptan links de Google Maps o Waze', 422);
            $ch = curl_init($shortUrl);
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($ch, CURLOPT_NOBODY, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 6);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Linux; Android 12; Pixel 6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/115 Mobile Safari/537.36');
            curl_exec($ch);
            $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            curl_close($ch);
            Response::success(['url' => $finalUrl ?: $shortUrl]);
            break;

        case 'anuncios':
            require_once __DIR__ . '/controllers/AnuncioController.php';
            $ac = new AnuncioController();
            $anuncioId = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : null;
            $subAction = $parts[1] ?? null;
            if ($subAction === 'mine' && $method === 'GET')                   { $ac->mine(); break; }
            if (!$anuncioId && $method === 'GET')                             { $ac->index(); break; }
            if (!$anuncioId && $method === 'POST')                            { $ac->store($body); break; }
            if ($anuncioId && $method === 'PUT')                              { $ac->update($anuncioId, $body); break; }
            if ($anuncioId && $method === 'DELETE')                           { $ac->destroy($anuncioId); break; }
            if ($anuncioId && $parts[2] === 'imagen' && $method === 'POST')  { $ac->uploadImage($anuncioId);  break; }
            if ($anuncioId && $parts[2] === 'video'  && $method === 'POST')  { $ac->uploadVideo($anuncioId);  break; }
            break;

        case 'promotions':
            $pc = new PromotionController();
            $promoId = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : null;
            $subAction = $parts[1] ?? null;
            if ($subAction === 'mine' && $method === 'GET')                  { $pc->mine(); break; }
            if (!$promoId && $method === 'GET')                              { $pc->index(); break; }
            if ($promoId  && $method === 'GET')                              { $pc->show($promoId); break; }
            if (!$promoId && $method === 'POST')                             { $pc->store($body); break; }
            if ($promoId  && $method === 'PUT')                              { $pc->update($promoId, $body); break; }
            if ($promoId  && $method === 'DELETE')                           { $pc->destroy($promoId); break; }
            Response::notFound();
            break;
        case 'auth':
            $ctrl   = new AuthController();
            $pwCtrl = new PasswordResetController();
            switch ($action) {
                case 'login':              $ctrl->login($body);         break;
                case 'register':           $ctrl->register($body);      break;
                case 'logout':             $ctrl->logout();              break;
                case 'send-code':          $ctrl->sendCode($body);      break;
                case 'verify-code':        $ctrl->verifyCode($body);    break;
                case 'me':                 $ctrl->me();                  break;
                case 'forgot-password':    $pwCtrl->forgot($body);      break;
                case 'reset-password':     $pwCtrl->reset($body);       break;
                case 'verify-reset-token': $pwCtrl->verifyToken($body); break;
                default: Response::notFound();
            }
            break;

        // ── USER PROFILE ─────────────────────────────────────
        case 'user':
            $ctrl = new UserController();
            if ($action === 'profile' && $method === 'GET')         $ctrl->profile();
            elseif ($action === 'profile' && $method === 'PUT')     $ctrl->updateProfile($body);
            elseif ($action === 'password' && $method === 'PUT')    $ctrl->changePassword($body);
            else Response::notFound();
            break;

        // ── BUSINESSES ───────────────────────────────────────
        case 'businesses':
            $ctrl      = new BusinessController();
            $photoCtrl = new PhotoController();

            // /businesses/{id}/services
            if ($id && $subAction === 'services') {
                $svcCtrl = new BusinessServiceController();
                if ($method === 'GET')                        $svcCtrl->index($id);
                elseif ($method === 'POST')                   $svcCtrl->store($id, $body);
                elseif ($method === 'PUT'    && $subId)       $svcCtrl->update($id, $subId, $body);
                elseif ($method === 'DELETE' && $subId)       $svcCtrl->destroy($id, $subId);
                else Response::notFound();
                break;
            }

            // /businesses/{id}/zones — business zone coverage
            if ($id && $subAction === 'zones') {
                $zoneCtrl = new DeliveryZoneController();
                if ($method === 'GET')  $zoneCtrl->bizZones($id);
                elseif ($method === 'POST') $zoneCtrl->bizUpdateZones($id, $body);
                else Response::notFound();
                break;
            }

            // /businesses/{id}/calculate-delivery — calcular tarifa por distancia
            if ($id && $subAction === 'calculate-delivery') {
                $ctrl = new BusinessController();
                if ($method === 'POST') $ctrl->calculateDelivery($id, $body);
                else Response::notFound();
                break;
            }
            if ($id && $subAction === 'photos') {
                $user = AuthMiddleware::authenticate();
                if ($method === 'POST')                    $photoCtrl->store($id, $body);
                elseif ($method === 'DELETE' && $subId)    $photoCtrl->destroy($id, $subId, $user);
                else Response::notFound();
                break;
            }
            if ($action === 'search')       { $ctrl->search();                          break; }
            if ($action === 'by-category')  { $ctrl->byCategory((int)($parts[2]??0));   break; }
            if ($action === 'mine' && isset($parts[2]) && $parts[2] === 'products' && $method === 'GET') { $ctrl->mineProducts(); break; }
            if ($action === 'mine')         { $ctrl->mine();                             break; }
            if ($method === 'GET'    && !$id)    $ctrl->index();
            elseif ($method === 'GET'    && $id) $ctrl->show($id);
            elseif ($method === 'POST'   && !$id)$ctrl->store($body);
            elseif ($method === 'PUT'    && $id) $ctrl->update($id, $body);
            elseif ($method === 'DELETE' && $id) $ctrl->destroy($id);
            else Response::notFound();
            break;

        // ── PRODUCTS ─────────────────────────────────────────
        case 'product-categories':
            $catCtrl = new ProductCategoryController();
            if ($method === 'GET')                        { $catCtrl->index(); break; }
            if ($method === 'POST')                       { $catCtrl->store($body); break; }
            if ($id && $method === 'PUT')                 { $catCtrl->update($id, $body); break; }
            if ($id && $method === 'DELETE')              { $catCtrl->destroy($id); break; }
            Response::notFound();
            break;

        case 'products':
            $ctrl = new ProductController();
            if ($method === 'POST'   && $action === 'bulk') $ctrl->bulkImport($body);
            elseif ($method === 'GET'    && !$id)           $ctrl->index();
            elseif ($method === 'GET'    && $id)            $ctrl->show($id);
            elseif ($method === 'POST')                     $ctrl->store($body);
            elseif ($method === 'PUT'    && $id)            $ctrl->update($id, $body);
            elseif ($method === 'DELETE' && $id)            $ctrl->destroy($id);
            else Response::notFound();
            break;

        // ── ORDERS ───────────────────────────────────────────
        case 'orders':
            $ctrl    = new OrderController();
            $msgCtrl = new OrderMessageController();

            // Re-parse URI directly to avoid any variable conflicts
            $uriParts   = explode('/', ltrim(str_replace('/api', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), '/'));
            $rawId2     = isset($uriParts[1]) ? explode('?', $uriParts[1])[0] : null;
            $orderId2   = $rawId2 && is_numeric($rawId2) ? (int)$rawId2 : null;
            $orderSub   = isset($uriParts[2]) ? trim(explode('?', $uriParts[2])[0]) : null;

            // /orders/unread
            if ($parts[1] === 'unread') { $msgCtrl->unreadCounts(); break; }

            // /orders/route-load (carga actual de repartidores)
            if ($parts[1] === 'route-load' && $method === 'GET') {
                require_once __DIR__ . '/controllers/RouteQueueController.php';
                (new RouteQueueController())->load();
                break;
            }
            // /orders/route-queue?ids=1,2 (cola del repartidor, sin datos personales)
            if ($parts[1] === 'route-queue' && $method === 'GET') {
                require_once __DIR__ . '/controllers/RouteQueueController.php';
                (new RouteQueueController())->forOrders((string)($_GET['ids'] ?? ''));
                break;
            }

            // /orders/{id}/messages
            if ($orderId2 && $orderSub === 'messages' && $method === 'GET')  { $msgCtrl->index($orderId2);        break; }
            if ($orderId2 && $orderSub === 'messages' && $method === 'POST') { $msgCtrl->store($orderId2, $body); break; }

            // /orders/{id}/total
            if ($orderId2 && $orderSub === 'total' && $method === 'PUT') { $msgCtrl->updateTotal($orderId2, $body); break; }

            // /orders/by-negocio
            if ($parts[1] === 'by-negocio' && $method === 'POST') { $ctrl->storeByNegocio($body); break; }

            // /orders/{id}/respond
            if ($orderId2 && $orderSub === 'respond') { $ctrl->businessRespond($orderId2, $body); break; }

            // /orders/{id}/cancel (cliente cancela pedido pendiente)
            if ($orderId2 && $orderSub === 'cancel' && $method === 'POST') { $ctrl->cancelByClient($orderId2, $body); break; }

            // /orders/{id}/status
            if ($orderId2 && $orderSub === 'status') { $ctrl->updateStatus($orderId2, $body); break; }

            // Standard CRUD
            if ($method === 'GET'  && !$orderId2)   $ctrl->index();
            elseif ($method === 'GET'  && $orderId2) $ctrl->show($orderId2);
            elseif ($method === 'POST' && !$orderId2)$ctrl->store($body);
            elseif ($method === 'PUT'  && $orderId2) $ctrl->updateStatus($orderId2, $body);
            else Response::notFound();
            break;

        // ── DELIVERIES ───────────────────────────────────────
        case 'geo':
            AuthMiddleware::authenticate();
            if ($action === 'resolve-url' && $method === 'GET') {
                $url = trim($_GET['url'] ?? '');
                if (!$url) Response::error('url requerida', 400);
                require_once __DIR__ . '/helpers/GeoHelper.php';
                $resolved = GeoHelper::resolveShortUrlPublic($url);
                Response::success(['resolved_url' => $resolved ?: $url]);
            }
            Response::notFound();
            break;

        case 'deliveries':
            $ctrl = new DeliveryController();
            if ($method === 'GET'  && $action === 'stats')                  { $ctrl->stats(); break; }
            if ($method === 'GET'  && !$id && !$action)                     { $ctrl->index(); break; }
            if ($id && $subAction === 'claim'   && $method === 'POST')      { $ctrl->claim($id); break; }
            if ($id && $subAction === 'release' && $method === 'POST')      { $ctrl->release($id); break; }
            if ($id && $subAction === 'status'  && $method === 'PUT')       { $ctrl->updateStatus($id, $body); break; }
            if ($id && $method === 'PUT')                                    { $ctrl->updateStatus($id, $body); break; }
            Response::notFound();
            break;

        // ── ADMIN ────────────────────────────────────────────
        case 'impersonate':
            if ($method !== 'POST') Response::error('Método no permitido', 405);
            AuthMiddleware::requireRole('admin');
            $targetId = (int)($body['user_id'] ?? 0);
            if (!$targetId) Response::error('user_id requerido', 400);
            $db = Database::connect();
            $stmt = $db->prepare("SELECT u.*, r.name as role FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? AND u.is_active = 1 LIMIT 1");
            $stmt->execute([$targetId]);
            $user = $stmt->fetch();
            if (!$user) Response::error('Usuario no encontrado', 404);
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + 28800);
            $db->prepare("INSERT INTO user_sessions (user_id, token, ip_address, user_agent, expires_at) VALUES (?,?,?,?,?)")
               ->execute([$user['id'], $token, $_SERVER['REMOTE_ADDR'] ?? '', 'Admin-Impersonate', $expires]);
            $userPayload = ['id' => $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role'], 'role_id' => $user['role_id'], 'phone' => $user['phone'] ?? ''];
            Response::success(['token' => $token, 'user' => $userPayload]);
            break;

        case 'admin':
            $ctrl     = new AdminController();
            $userCtrl = new UserController();
            // /admin/assign-business
            if ($action === 'assign-business' && $method === 'POST') {
                $ctrl->assignBusiness($body['business_id'] ?? 0, $body['user_id'] ?? 0);
                break;
            }
            // /api/admin/users/search-clients — negocio busca clientes
            if ($action === 'users' && isset($parts[2]) && $parts[2] === 'search-clients' && $method === 'GET') { $userCtrl->searchClients(); break; }

            // /api/admin/users/{id} — subAction holds the id when action is a word
            $adminUserId = null;
            if ($action === 'users' && isset($parts[2]) && is_numeric($parts[2])) {
                $adminUserId = (int)$parts[2];
            }
            $adminUserAction = isset($parts[3]) ? $parts[3] : null;

            if ($action === 'users' && $adminUserId && $adminUserAction === 'toggle') {
                $userCtrl->adminToggle($adminUserId);
                break;
            }
            if ($action === 'users' && $adminUserId && $method === 'PUT') {
                $userCtrl->adminUpdate($adminUserId, $body);
                break;
            }
            if ($action === 'users' && !$adminUserId && $method === 'GET')  { $userCtrl->adminList(); break; }
            if ($action === 'users' && !$adminUserId && $method === 'POST') { $userCtrl->adminCreate($body); break; }
            if ($action === 'users' && $adminUserId && $method === 'DELETE') {
                $userCtrl->adminDelete($adminUserId);
                break;
            }
            // Admin delivery zones CRUD
            $zoneCtrl2 = new DeliveryZoneController();
            if ($action === 'delivery-zones' && !$id && $method === 'GET')  { $zoneCtrl2->adminIndex(); break; }
            if ($action === 'delivery-zones' && !$id && $method === 'POST') { $zoneCtrl2->store($body); break; }
            $zoneAdminId = isset($parts[2]) && is_numeric($parts[2]) ? (int)$parts[2] : null;
            if ($action === 'delivery-zones' && $zoneAdminId && $method === 'PUT')    { $zoneCtrl2->update($zoneAdminId, $body); break; }
            if ($action === 'delivery-zones' && $zoneAdminId && $method === 'DELETE') { $zoneCtrl2->destroy($zoneAdminId); break; }

            // Admin categories CRUD
            $catCtrl = new CategoryController();
            if ($action === 'categories' && !$id && $method === 'GET')  { $catCtrl->index();  break; }
            if ($action === 'categories' && !$id && $method === 'POST') { $catCtrl->store($body); break; }
            $catId = isset($parts[2]) && is_numeric($parts[2]) ? (int)$parts[2] : null;
            if ($action === 'categories' && $catId && $method === 'PUT')    { $catCtrl->update($catId, $body); break; }
            if ($action === 'categories' && $catId && $method === 'DELETE') { $catCtrl->destroy($catId); break; }

            // GET /api/admin/businesses/{id}
            if ($action === 'businesses' && isset($parts[2]) && is_numeric($parts[2]) && $method === 'GET') { (new BusinessController())->adminShow((int)$parts[2]); break; }

            $adminOrderId = isset($parts[2]) && is_numeric($parts[2]) ? (int)$parts[2] : null;

            // GET /api/admin/orders?desde=AAAA-MM-DD — lista ligera y sin tope, para reportes y buscador
            if ($action === 'orders' && !$adminOrderId && $method === 'GET' && isset($_GET['desde'])) {
                AuthMiddleware::requireRole('admin');
                $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde']) ? $_GET['desde'] : '2000-01-01';
                $st = Database::connect()->prepare("SELECT o.id, o.order_number, o.client_id, o.business_id, o.delivery_type, o.status, o.subtotal, o.service_fee, o.delivery_fee, o.total, o.cancel_reason, o.business_response, o.created_at, o.updated_at, b.name AS business_name, u.name AS client_name,
                    IF(o.status = 'cancelado', EXISTS(SELECT 1 FROM order_status_log l WHERE l.order_id = o.id AND l.status = 'cancelado' AND l.message LIKE 'Cancelado por el cliente%'), 0) AS by_client
                    FROM orders o JOIN businesses b ON o.business_id = b.id JOIN users u ON o.client_id = u.id WHERE o.created_at >= ? OR o.updated_at >= ? ORDER BY o.created_at DESC");
                $st->execute([$desde, $desde]);
                Response::success($st->fetchAll());
            }

            // POST /api/admin/orders/{id}/avisar — recordarle al negocio que acepte el pedido
            if ($action === 'orders' && $adminOrderId && ($parts[3] ?? '') === 'avisar' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $st = $db->prepare("SELECT o.status, o.order_number, o.created_at, b.user_id, b.name FROM orders o JOIN businesses b ON b.id = o.business_id WHERE o.id = ?");
                $st->execute([$adminOrderId]); $o = $st->fetch();
                if (!$o) Response::notFound('Pedido no encontrado');
                if ($o['status'] !== 'pendiente') Response::error('El negocio ya respondió este pedido', 409);
                if (!Security::checkRateLimit('pedido:' . $adminOrderId, 'admin-avisar', 1, 45)) Response::error('Ya le avisaste hace un momento. Espera un minuto para avisar de nuevo.', 429);
                $mins = max(0, (int)round((time() - strtotime($o['created_at'])) / 60)); $num = preg_replace('/^PED-/', '', $o['order_number']);
                $title = '⏰ Tienes un pedido sin responder';
                $msg = "El pedido #{$num} " . ($mins < 1 ? 'acaba de llegar' : ($mins < 120 ? "lleva {$mins} min esperando" : 'lleva mucho tiempo esperando')) . '. El cliente está pendiente, por favor respóndelo.';
                $db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)")->execute([$o['user_id'], 'reminder_accept', $title, $msg, json_encode(['url' => '/negocio/index.html', 'order_id' => $adminOrderId])]);
                PushNotification::send((int)$o['user_id'], $title, $msg, '/negocio/index.html');
                Response::success(null, 'Aviso enviado a ' . $o['name']);
            }

            // POST /api/admin/orders/{id}/liberar — quitar el repartidor y dejar la entrega disponible
            if ($action === 'orders' && $adminOrderId && ($parts[3] ?? '') === 'liberar' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $st = Database::connect()->prepare("SELECT id FROM deliveries WHERE order_id = ? AND status IN ('asignado','recogido') ORDER BY id DESC LIMIT 1");
                $st->execute([$adminOrderId]); $did = (int)$st->fetchColumn();
                if (!$did) Response::error('Este pedido no tiene un repartidor asignado', 409);
                (new DeliveryController())->release($did);
                break;
            }

            // DELETE /api/admin/orders/{id}
            if ($action === 'orders' && $adminOrderId && $method === 'DELETE') { $ctrl->deleteOrder($adminOrderId); break; }

            // Avisos a negocios
            if ($action === 'avisos' && $method === 'POST') {
                try {
                    $avisoUser = AuthMiddleware::requireRole('admin');
                    $avisoDb = Database::connect();
                    $title = trim($body['title'] ?? '');
                    $desc  = trim($body['description'] ?? '');
                    if (!$title || !$desc) { Response::error('Título y descripción son requeridos', 400); break; }

                    $stmt = $avisoDb->prepare("SELECT u.id FROM users u JOIN roles r ON u.role_id = r.id WHERE r.name = 'negocio' AND u.is_active = 1");
                    $stmt->execute();
                    $userIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

                    $notifTitle = "📢 {$title}";
                    $insertStmt = $avisoDb->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)");
                    foreach ($userIds as $uid) {
                        $insertStmt->execute([$uid, 'admin_aviso', $notifTitle, $desc, json_encode(['url' => '/negocio/index.html'])]);
                    }
                    if (!empty($userIds)) {
                        PushNotification::sendToMany($userIds, $notifTitle, $desc, '/negocio/index.html');
                    }
                    $avisoDb->prepare("INSERT INTO admin_avisos (title, description, recipient_count, created_by) VALUES (?,?,?,?)")
                            ->execute([$title, $desc, count($userIds), $avisoUser['id']]);

                    Response::success(['count' => count($userIds)], 'Aviso enviado');
                } catch (\Throwable $e) {
                    Response::error('Error: ' . $e->getMessage(), 500);
                }
                break;
            }
            if ($action === 'avisos' && $method === 'GET') {
                try {
                    AuthMiddleware::requireRole('admin');
                    $avisoDb = Database::connect();
                    $stmt = $avisoDb->query("SELECT * FROM admin_avisos ORDER BY created_at DESC LIMIT 30");
                    Response::success($stmt->fetchAll());
                } catch (\Throwable $e) {
                    Response::error('Error: ' . $e->getMessage(), 500);
                }
                break;
            }

            if ($action === 'deliveries' && $method === 'GET') { $ctrl->deliveries(); break; }
            // GET /api/admin/rain-mode
            if ($action === 'rain-mode' && $method === 'GET') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $row = $db->query("SELECT value FROM app_settings WHERE `key`='rain_mode' LIMIT 1")->fetch();
                Response::success(['rain_mode' => $row ? (bool)(int)$row['value'] : false]);
                break;
            }
            // POST /api/admin/rain-mode
            if ($action === 'rain-mode' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $enabled = isset($body['enabled']) ? (int)(bool)$body['enabled'] : 0;
                $db = Database::connect();
                $db->prepare("INSERT INTO app_settings (`key`,`value`) VALUES ('rain_mode',?) ON DUPLICATE KEY UPDATE `value`=?")->execute([$enabled, $enabled]);
                Response::success(['rain_mode' => (bool)$enabled]);
                break;
            }
            // GET /api/admin/after-hours-mode
            if ($action === 'after-hours-mode' && $method === 'GET') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $row = $db->query("SELECT value FROM app_settings WHERE `key`='after_hours_mode' LIMIT 1")->fetch();
                Response::success(['after_hours_mode' => $row ? (bool)(int)$row['value'] : false]);
                break;
            }
            // POST /api/admin/after-hours-mode
            if ($action === 'after-hours-mode' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $enabled = isset($body['enabled']) ? (int)(bool)$body['enabled'] : 0;
                $db = Database::connect();
                $db->prepare("INSERT INTO app_settings (`key`,`value`) VALUES ('after_hours_mode',?) ON DUPLICATE KEY UPDATE `value`=?")->execute([$enabled, $enabled]);
                Response::success(['after_hours_mode' => (bool)$enabled]);
                break;
            }
            // GET /api/admin/maintenance-mode
            if ($action === 'maintenance-mode' && $method === 'GET') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $row = $db->query("SELECT value FROM app_settings WHERE `key`='maintenance_mode' LIMIT 1")->fetch();
                Response::success(['maintenance_mode' => $row ? (bool)(int)$row['value'] : false]);
                break;
            }
            // POST /api/admin/maintenance-mode
            if ($action === 'maintenance-mode' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $enabled = isset($body['enabled']) ? (int)(bool)$body['enabled'] : 0;
                $db = Database::connect();
                $db->prepare("INSERT INTO app_settings (`key`,`value`) VALUES ('maintenance_mode',?) ON DUPLICATE KEY UPDATE `value`=?")->execute([$enabled, $enabled]);
                Response::success(['maintenance_mode' => (bool)$enabled]);
                break;
            }

            // ── DIAGNÓSTICO DE NOTIFICACIONES ────────────────────
            // GET /api/admin/diag-notif
            if ($action === 'diag-notif' && $method === 'GET') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $out = [];
                $out['onesignal_key'] = defined('ONESIGNAL_API_KEY') && ONESIGNAL_API_KEY ? ('definida (' . strlen(ONESIGNAL_API_KEY) . ' caracteres)') : 'NO DEFINIDA';
                $out['smtp'] = Mailer::testConnection();
                $out['propio'] = WebPush::supported() && WebPush::publicKey() !== ''; $out['canales'] = WebPush::channels(); $own = WebPush::stats();
                $owners = $db->query("SELECT b.id AS business_id, b.name AS business_name, b.is_active AS biz_active, u.id AS user_id, u.name AS owner_name, u.email, u.is_active AS user_active,
                                        (SELECT MAX(created_at) FROM notifications n WHERE n.user_id = u.id) AS last_notif,
                                        (SELECT COUNT(*) FROM notifications n WHERE n.user_id = u.id AND n.is_read = 0) AS unread
                                      FROM businesses b JOIN users u ON u.id = b.user_id ORDER BY b.is_active DESC, b.name")->fetchAll(PDO::FETCH_ASSOC);
                // Consultar suscripciones push en OneSignal (en paralelo)
                $mh = curl_multi_init(); $handles = [];
                if (defined('ONESIGNAL_API_KEY')) {
                    foreach ($owners as $i => $o) {
                        $ch = curl_init('https://api.onesignal.com/apps/' . PushNotification::APP_ID . '/users/by/external_id/' . urlencode((string)$o['user_id']));
                        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => false,
                            CURLOPT_HTTPHEADER => ['Authorization: Key ' . ONESIGNAL_API_KEY, 'accept: application/json']]);
                        curl_multi_add_handle($mh, $ch); $handles[$i] = $ch;
                    }
                    do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1); } while ($running && $st == CURLM_OK);
                }
                foreach ($owners as $i => &$o) {
                    $w = $own[(int)$o['user_id']] ?? null; $o['propio'] = $w ? (int)$w['n'] : 0; $o['propio_ok'] = $w['ok'] ?? null; $o['propio_error'] = $w['err'] ?? '';
                    $o['push_total'] = 0; $o['push_activas'] = 0; $o['push_error'] = '';
                    if (!isset($handles[$i])) { $o['push_error'] = 'sin API key'; continue; }
                    $code = curl_getinfo($handles[$i], CURLINFO_HTTP_CODE);
                    $resp = json_decode(curl_multi_getcontent($handles[$i]), true);
                    curl_multi_remove_handle($mh, $handles[$i]); curl_close($handles[$i]);
                    if ($code === 404) { $o['push_error'] = 'nunca activó notificaciones'; continue; }
                    if ($code !== 200) { $o['push_error'] = 'HTTP ' . $code . ' ' . substr(json_encode($resp['errors'] ?? $resp), 0, 120); continue; }
                    foreach (($resp['subscriptions'] ?? []) as $sub) {
                        if (stripos($sub['type'] ?? '', 'push') === false) continue;
                        $o['push_total']++;
                        if (!empty($sub['enabled']) && !empty($sub['token'])) $o['push_activas']++;
                    }
                }
                unset($o);
                curl_multi_close($mh);
                $out['owners'] = $owners;
                Response::success($out);
                break;
            }
            // POST /api/admin/push-canales  { canales: ambos|propio }
            if ($action === 'push-canales' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                Response::success(['canales' => WebPush::setChannels((string)($body['canales'] ?? ''))], 'Guardado');
                break;
            }
            // POST /api/admin/diag-notif  { user_id }  → envía prueba (campanita + push + correo)
            if ($action === 'diag-notif' && $method === 'POST') {
                AuthMiddleware::requireRole('admin');
                $db = Database::connect();
                $uid = (int)($body['user_id'] ?? 0);
                $u = $db->prepare("SELECT id, name, email FROM users WHERE id = ? LIMIT 1"); $u->execute([$uid]); $u = $u->fetch(PDO::FETCH_ASSOC);
                if (!$u) Response::error('Usuario no encontrado', 404);
                $res = [];
                try {
                    $db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)")
                       ->execute([$uid, 'test', '🔔 Prueba de notificación', 'Si ves esto, las notificaciones funcionan.', json_encode(['url' => '/'])]);
                    $res['campanita'] = 'ok';
                } catch (\Throwable $e) { $res['campanita'] = 'error: ' . $e->getMessage(); }
                try { $res['propio'] = WebPush::send([$uid], '🔔 Prueba NuevaExpress', 'Si ves esto, las notificaciones propias funcionan.', '/'); } catch (\Throwable $e) { $res['propio'] = ['devices' => 0, 'ok' => 0, 'errors' => [$e->getMessage()]]; }
                $payload = ['app_id' => PushNotification::APP_ID, 'target_channel' => 'push', 'include_aliases' => ['external_id' => [strval($uid)]],
                            'headings' => ['en' => '🔔 Prueba OneSignal'], 'contents' => ['en' => 'Si ves esto, las notificaciones push funcionan.'], 'url' => 'https://nuevaexpress.com/'];
                $ch = curl_init('https://api.onesignal.com/notifications');
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Authorization: Key ' . (defined('ONESIGNAL_API_KEY') ? ONESIGNAL_API_KEY : ''), 'accept: application/json']]);
                $r = curl_exec($ch); $res['push_http'] = curl_getinfo($ch, CURLINFO_HTTP_CODE); $res['push_resp'] = $r ?: curl_error($ch); curl_close($ch);
                if (!empty($u['email'])) {
                    Mailer::$now = true;
                    $ok = Mailer::sendGeneric($u['email'], $u['name'], '🔔 Prueba de correo — NuevaExpress', '<p>Hola <strong>' . htmlspecialchars($u['name']) . '</strong>, este es un correo de prueba de NuevaExpress. Si lo recibiste, los correos funcionan.</p>');
                    $res['email'] = $ok ? 'enviado a ' . $u['email'] : 'error: ' . Mailer::$lastError;
                } else { $res['email'] = 'el usuario no tiene correo'; }
                Response::success($res);
                break;
            }

            // Rutas admin generales
            switch ($action) {
                case 'dashboard':  $ctrl->dashboard();  break;
                case 'users':      $ctrl->users();       break;
                case 'businesses': $ctrl->businesses();  break;
                case 'orders':     $ctrl->orders();      break;
                default: Response::notFound();
            }
            break;

        // ── NOTIFICATIONS ────────────────────────────────────
        case 'notifications':
            $user = AuthMiddleware::authenticate();
            $db   = Database::connect();
            Maintenance::maybe();
            $notifId = $id; // /api/notifications/{id}

            if ($method === 'GET') {
                // Traer últimas 30 notificaciones
                $stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 30");
                $stmt->execute([$user['id']]);
                $notifs = $stmt->fetchAll();
                // Contar no leídas
                $countStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
                $countStmt->execute([$user['id']]);
                $unread = (int)$countStmt->fetchColumn();
                Response::success(['notifications' => $notifs, 'unread' => $unread]);
            } elseif ($method === 'PUT' && $notifId) {
                // Marcar una como leída
                $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$notifId, $user['id']]);
                Response::success(null);
            } elseif ($method === 'PUT') {
                // Marcar todas como leídas
                $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$user['id']]);
                Response::success(null);
            } elseif ($method === 'DELETE' && $action === 'leidas') {
                // Borrar solo las ya atendidas
                $db->prepare("DELETE FROM notifications WHERE user_id = ? AND is_read = 1")->execute([$user['id']]);
                Response::success(null);
            } elseif ($method === 'DELETE') {
                // Borrar todas
                $db->prepare("DELETE FROM notifications WHERE user_id = ?")->execute([$user['id']]);
                Response::success(null);
            }
            break;
        case 'categories':
            $db = Database::connect();
            Response::success($db->query("SELECT * FROM business_categories WHERE is_active=1 ORDER BY sort_order ASC, name ASC")->fetchAll());
            break;

        // ── UPLOAD ───────────────────────────────────────────
        case 'upload':
            if ($method !== 'POST') Response::error('Método no permitido', 405);
            AuthMiddleware::authenticate();
            $folder = Security::sanitize($_POST['folder'] ?? 'general');
            // Video upload
            if (!empty($_FILES['video'])) {
                $url = Security::saveVideo($_FILES['video'], $folder);
                if (!$url) Response::error('Error al guardar el video (max 10MB, MP4/MOV/WEBM)');
                Response::success(['url' => $url]);
            }
            // Image upload
            $file = $_FILES['image'] ?? null;
            if (!$file) Response::error('No se recibió ningún archivo');
            $url = Security::saveImage($file, $folder);
            if (!$url) Response::error('Error al guardar la imagen');
            Response::success(['url' => $url]);
            break;

        // ── HEALTH ───────────────────────────────────────────
        case 'delivery-reward':
            $db = Database::connect();
            $user = AuthMiddleware::authenticate();
            $month = date('Y-m');
            $stmt = $db->prepare("SELECT delivery_count, reward_used FROM delivery_rewards WHERE client_id=? AND month=?");
            $stmt->execute([$user['id'], $month]);
            $reward = $stmt->fetch() ?: ['delivery_count'=>0,'reward_used'=>0];
            $eligible = (int)$reward['delivery_count'] >= 15 && !(int)$reward['reward_used'];
            Response::success([
                'delivery_count' => (int)$reward['delivery_count'],
                'reward_used'    => (bool)$reward['reward_used'],
                'eligible'       => $eligible,
                'remaining'      => max(0, 15 - (int)$reward['delivery_count']),
                'month'          => $month,
            ]);
            break;

        case 'health':
            Response::success(['status' => 'ok']);
            break;

        default:
            Response::notFound('Endpoint no encontrado');
    }
} catch (Throwable $e) {
    error_log('[NuevaExpress] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Response::serverError(APP_ENV === 'development' ? $e->getMessage() : 'Error interno del servidor');
}
