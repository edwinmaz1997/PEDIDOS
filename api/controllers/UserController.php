<?php
// ============================================================
// User Profile Controller
// ============================================================
class UserController {
    private $db;
    public function __construct() { $this->db = Database::connect(); }

    // GET /api/user/profile
    public function profile(): void {
        $user = AuthMiddleware::authenticate();
        $stmt = $this->db->prepare("SELECT u.id, u.name, u.email, u.phone, u.address, u.house_description, u.google_maps_url, u.created_at, u.last_login, r.name as role FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ?");
        $stmt->execute([$user['id']]);
        Response::success($stmt->fetch());
    }

    // PUT /api/user/profile
    public function updateProfile(array $body): void {
        $user   = AuthMiddleware::authenticate();
        $name   = Security::sanitize(trim($body['name'] ?? ''));
        $phone  = Security::sanitize(trim($body['phone'] ?? ''));
        $errors = [];
        if ($name && strlen($name) < 2) $errors['name'] = 'Nombre muy corto';
        if ($phone && !Security::validatePhone($phone)) $errors['phone'] = 'Teléfono inválido';
        if ($errors) Response::error('Datos inválidos', 422, $errors);

        $sets = []; $params = [];
        if ($name)  { $sets[] = 'name = ?';  $params[] = $name; }
        if ($phone) { $sets[] = 'phone = ?'; $params[] = $phone; }
        if (isset($body['address']))       { $sets[] = 'address = ?';        $params[] = Security::sanitize($body['address']); }
        if (isset($body['house_description'])) { $sets[] = 'house_description = ?'; $params[] = Security::sanitize($body['house_description']); }
        if (isset($body['google_maps_url'])){ $sets[] = 'google_maps_url = ?'; $params[] = Security::sanitize($body['google_maps_url']); }
        if (!$sets) Response::error('Sin datos para actualizar', 400);
        $params[] = $user['id'];
        $this->db->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        Response::success(null, 'Perfil actualizado');
    }

    // PUT /api/user/password
    public function changePassword(array $body): void {
        $user        = AuthMiddleware::authenticate();
        $current     = $body['current_password'] ?? '';
        $newPassword = $body['new_password'] ?? '';
        $confirm     = $body['confirm_password'] ?? '';

        if (!$current || !$newPassword) Response::error('Todos los campos son requeridos', 400);
        if ($newPassword !== $confirm) Response::error('Las contraseñas no coinciden', 400);
        if (strlen($newPassword) < 8) Response::error('Mínimo 8 caracteres', 400);
        if (!preg_match('/[A-Z]/', $newPassword)) Response::error('Debe incluir una mayúscula', 400);
        if (!preg_match('/[0-9]/', $newPassword)) Response::error('Debe incluir un número', 400);

        $stmt = $this->db->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $row = $stmt->fetch();
        if (!Security::verifyPassword($current, $row['password_hash'])) {
            Response::error('Contraseña actual incorrecta', 401);
        }
        $hash = Security::hashPassword($newPassword);
        $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$hash, $user['id']]);
        Response::success(null, 'Contraseña actualizada');
    }

    // PUT /api/admin/users/{id}/toggle  (admin only)
    public function adminToggle(int $id): void {
        AuthMiddleware::requireRole('admin');
        $stmt = $this->db->prepare("SELECT id, is_active FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $u = $stmt->fetch();
        if (!$u) Response::notFound('Usuario no encontrado');
        $newStatus = $u['is_active'] ? 0 : 1;
        $this->db->prepare("UPDATE users SET is_active = ?" . ($newStatus ? '' : ', last_login = COALESCE(last_login, NOW())') . " WHERE id = ?")->execute([$newStatus, $id]);
        if (!$newStatus) $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$id]);
        Response::success(['is_active' => $newStatus], $newStatus ? 'Usuario activado' : 'Usuario desactivado');
    }

    // PUT /api/admin/users/{id}
    public function adminUpdate($id, $body) {
        AuthMiddleware::requireRole('admin');
        $stmt = $this->db->prepare("SELECT id, name, email, role_id, is_active, last_login FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $before = $stmt->fetch();
        if (!$before) Response::notFound('Usuario no encontrado');

        $sets = []; $params = [];

        if (!empty($body['name']))    { $sets[] = 'name = ?';     $params[] = Security::sanitize($body['name']); }
        if (isset($body['phone']))    { $sets[] = 'phone = ?';    $params[] = Security::sanitize($body['phone']); }
        if (isset($body['role_id']))  { $sets[] = 'role_id = ?';  $params[] = (int)$body['role_id']; }
        if (isset($body['is_active'])){ $sets[] = 'is_active = ?'; $params[] = (int)$body['is_active'];
            // Desactivar a alguien que ya estaba aprobado no lo regresa a la lista de solicitudes
            if (!$body['is_active'] && (int)$before['is_active']) $sets[] = 'last_login = COALESCE(last_login, NOW())'; }
        if (!empty($body['password'])) {
            $sets[]   = 'password_hash = ?';
            $params[] = Security::hashPassword($body['password']);
        }

        if (!$sets) Response::error('Sin datos para actualizar', 400);
        $params[] = $id;
        $this->db->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);

        // If deactivated, kill sessions
        if (isset($body['is_active']) && !$body['is_active']) {
            $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$id]);
        }

        // Repartidor recién aprobado: se le avisa por correo, porque todavía no ha podido entrar
        if (!empty($body['is_active']) && !(int)$before['is_active'] && (int)$before['role_id'] === 4 && empty($before['last_login']) && !empty($before['email'])) {
            Mailer::sendGeneric($before['email'], $before['name'], '✅ Ya puedes repartir con NuevaExpress', '<p>Hola <strong>' . htmlspecialchars($before['name']) . '</strong>,</p><p>Tu cuenta de repartidor fue aprobada. Entra con tu correo y contraseña, y activa las notificaciones para enterarte de cada pedido.</p><p><a href="https://nuevaexpress.com/cliente/login.html">Entrar</a></p>');
        }

        Response::success(null, 'Usuario actualizado');
    }

    // DELETE /api/admin/users/{id}
    public function adminDelete($id) {
        AuthMiddleware::requireRole('admin');
        $me = AuthMiddleware::authenticate();
        if ($me['id'] == $id) Response::error('No puedes eliminar tu propia cuenta', 400);

        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) Response::notFound('Usuario no encontrado');

        // Con historial no se borra: se perderían pedidos y reportes
        foreach (["SELECT 1 FROM orders WHERE client_id = ? LIMIT 1" => 'tiene pedidos', "SELECT 1 FROM businesses WHERE user_id = ? LIMIT 1" => 'es dueño de un negocio', "SELECT 1 FROM deliveries WHERE repartidor_id = ? LIMIT 1" => 'tiene entregas'] as $sql => $why) {
            $st = $this->db->prepare($sql); $st->execute([$id]);
            if ($st->fetchColumn()) Response::error("No se puede eliminar porque {$why}. Puedes desactivarlo para que ya no pueda entrar.", 409);
        }
        try {
            $this->db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        } catch (\Throwable $e) {
            error_log('eliminar usuario: ' . $e->getMessage());
            Response::error('No se puede eliminar porque tiene información relacionada. Puedes desactivarlo.', 409);
        }
        $this->db->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$id]);
        Response::success(null, 'Usuario eliminado');
    }

    // GET /api/admin/users — sin contraseñas cifradas ni datos internos
    public function adminList(): void {
        AuthMiddleware::requireRole('admin');
        $rows = $this->db->query("SELECT u.*, r.name AS role FROM users u JOIN roles r ON u.role_id = r.id ORDER BY u.created_at DESC")->fetchAll();
        foreach ($rows as &$u) unset($u['password_hash']);
        Response::success($rows);
    }

    // POST /api/admin/users — el administrador crea la cuenta del dueño de un negocio, sin código por correo
    public function adminCreate(array $body): void {
        AuthMiddleware::requireRole('admin');
        $name = trim($body['name'] ?? ''); $email = trim($body['email'] ?? ''); $phone = trim($body['phone'] ?? ''); $pass = (string)($body['password'] ?? '');
        $role = in_array($body['role'] ?? '', ['cliente', 'negocio', 'repartidor'], true) ? $body['role'] : 'negocio';
        if (mb_strlen($name) < 2) Response::error('El nombre es requerido', 422);
        if (!Security::validateEmail($email)) Response::error('El correo no es válido', 422);
        if ($phone !== '' && !Security::validatePhone($phone)) Response::error('El teléfono no es válido', 422);
        if (strlen($pass) < 8 || !preg_match('/[A-Z]/', $pass) || !preg_match('/[0-9]/', $pass)) Response::error('La contraseña debe tener al menos 8 caracteres, una mayúscula y un número', 422);
        $st = $this->db->prepare("SELECT id FROM users WHERE email = ?"); $st->execute([$email]);
        if ($st->fetch()) Response::error('Ya existe una cuenta con ese correo', 409);
        $this->db->prepare("INSERT INTO users (role_id, name, email, phone, password_hash, is_active) SELECT id, ?, ?, ?, ?, 1 FROM roles WHERE name = ?")->execute([$name, $email, $phone ?: null, Security::hashPassword($pass), $role]);
        Response::success(['id' => (int)$this->db->lastInsertId()], 'Usuario creado', 201);
    }

    public function searchClients(): void {
        try {
            AuthMiddleware::requireRole(['negocio','admin']);
            $q = trim($_GET['q'] ?? '');
            if (mb_strlen($q) < 3) { Response::success([]); return; }
            $like = '%' . $q . '%';
            $stmt = $this->db->prepare("
                SELECT id, name, phone, email, google_maps_url
                FROM users
                WHERE role_id = 3 AND is_active = 1
                  AND (name LIKE ? OR phone LIKE ? OR email LIKE ?)
                ORDER BY name LIMIT 8
            ");
            $stmt->execute([$like, $like, $like]);
            Response::success($stmt->fetchAll());
        } catch (\Throwable $e) {
            error_log('searchClients: ' . $e->getMessage());
            Response::error('Error al buscar clientes', 500);
        }
    }

}
