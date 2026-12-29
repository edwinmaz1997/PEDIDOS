<?php
// ============================================================
// Auth Controller
// ============================================================

class AuthController {

    private $db;

    public function __construct() {
        $this->db = Database::connect();
    }

    // --------------------------------------------------------
    // POST /api/auth/send-code  — envía código de verificación al correo
    // --------------------------------------------------------
    public function sendCode(array $body): void {
        $ip    = Security::getClientIp();
        if (!Security::checkRateLimit($ip, 'send-code', 5, 3600)) {
            Response::error('Demasiados intentos. Espera un momento e intenta de nuevo.', 429);
        }

        $email = trim($body['email'] ?? '');
        $name  = trim($body['name'] ?? 'Usuario');

        if (!Security::validateEmail($email)) Response::error('Email inválido', 400);
        if (!Security::checkRateLimit('acct:' . md5(strtolower($email)), 'send-code-acct', 4, 3600)) {
            Response::error('Ya enviamos varios códigos a este correo. Espera un momento.', 429);
        }

        // Check no está ya registrado
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) Response::error('El email ya está registrado', 409);

        // Generar código 6 dígitos
        $code      = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = date('Y-m-d H:i:s', time() + 900); // 15 minutos

        // Borrar códigos anteriores para este email
        $this->db->prepare("DELETE FROM email_verifications WHERE email = ?")->execute([$email]);

        // Insertar nuevo código
        $this->db->prepare("INSERT INTO email_verifications (email, code, expires_at) VALUES (?,?,?)")
                 ->execute([$email, $code, $expiresAt]);

        // Enviar correo
        $sent = Mailer::sendVerificationCode($email, $name, $code);
        if (!$sent) Response::error('No se pudo enviar el correo. Verifica tu email e intenta de nuevo.', 500);

        Response::success(null, 'Código enviado a tu correo');
    }

    // --------------------------------------------------------
    // POST /api/auth/verify-code  — verifica el código
    // --------------------------------------------------------
    public function verifyCode(array $body): void {
        $email = trim($body['email'] ?? '');
        $code  = trim($body['code'] ?? '');

        if (!$email || !$code) Response::error('Email y código requeridos', 400);
        if (!Security::checkRateLimit('acct:' . md5(strtolower($email)), 'verify-code', 6, 900)) {
            Response::error('Demasiados intentos. Solicita un código nuevo en unos minutos.', 429);
        }

        $stmt = $this->db->prepare("SELECT * FROM email_verifications WHERE email = ? AND used = 0 ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        if (!$row) Response::error('Código no encontrado. Solicita uno nuevo.', 400);
        if (strtotime($row['expires_at']) < time()) Response::error('El código ha expirado. Solicita uno nuevo.', 400);
        if ($row['code'] !== $code) Response::error('Código incorrecto', 400);

        // Marcar como usado
        $this->db->prepare("UPDATE email_verifications SET used = 1 WHERE id = ?")->execute([$row['id']]);

        Response::success(null, 'Correo verificado correctamente');
    }

    // --------------------------------------------------------
    // POST /api/auth/register
    // --------------------------------------------------------
    public function register(array $body): void {
        $ip = Security::getClientIp();
        if (!Security::checkRateLimit($ip, 'register', 5, 3600)) {
            Response::error('Demasiados intentos de registro. Espera una hora.', 429);
        }

        $name     = trim($body['name'] ?? '');
        $email    = trim($body['email'] ?? '');
        $phone    = trim($body['phone'] ?? '');
        $password = $body['password'] ?? '';
        $role     = $body['role'] ?? 'cliente';
        $address  = trim($body['address'] ?? '');
        $mapsUrl  = trim($body['google_maps_url'] ?? '');

        // Validate
        $errors = [];
        if (strlen($name) < 2) $errors['name'] = 'El nombre debe tener al menos 2 caracteres';
        if (!Security::validateEmail($email)) $errors['email'] = 'Email inválido';
        if (strlen($password) < 8) $errors['password'] = 'La contraseña debe tener al menos 8 caracteres';
        if (!preg_match('/[A-Z]/', $password)) $errors['password'] = 'La contraseña debe tener al menos una mayúscula';
        if (!preg_match('/[0-9]/', $password)) $errors['password'] = 'La contraseña debe contener al menos un número';
        if ($phone && !Security::validatePhone($phone)) $errors['phone'] = 'Número de teléfono inválido';
        if (!in_array($role, ['cliente', 'negocio', 'repartidor'])) $errors['role'] = 'Rol inválido';
        if ($errors) Response::error('Datos inválidos', 422, $errors);

        // Validar que el email fue verificado
        $vStmt = $this->db->prepare("SELECT id FROM email_verifications WHERE email = ? AND used = 1 ORDER BY created_at DESC LIMIT 1");
        $vStmt->execute([$email]);
        if (!$vStmt->fetch()) Response::error('Debes verificar tu correo electrónico antes de registrarte', 403);

        // Check email unique
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) Response::error('El email ya está registrado', 409);

        // Get role_id
        $stmt = $this->db->prepare("SELECT id FROM roles WHERE name = ?");
        $stmt->execute([$role]);
        $roleRow = $stmt->fetch();
        if (!$roleRow) Response::error('Rol no encontrado', 400);

        // Insert user
        $hash = Security::hashPassword($password);
        $stmt = $this->db->prepare("INSERT INTO users (role_id, name, email, phone, address, google_maps_url, password_hash, is_active) VALUES (?,?,?,?,?,?,?,?)");
        $pending = $role === 'repartidor'; // el administrador debe aprobarlo antes de que pueda entrar
        $stmt->execute([$roleRow['id'], $name, $email, $phone ?: null, $address, $mapsUrl ?: null, $hash, $pending ? 0 : 1]);
        $userId = $this->db->lastInsertId();
        if ($pending) {
            $this->notifyNewRider($name, $phone, $email);
            Response::success(['pending' => true], 'Solicitud enviada. Te avisaremos por correo cuando sea aprobada.', 201);
        }

        // Create session
        $token = $this->createSession($userId);

        Response::success([
            'token' => $token,
            'user'  => ['id' => $userId, 'name' => $name, 'email' => $email, 'role' => $role, 'phone' => $phone ?: null]
        ], 'Registro exitoso', 201);
    }

    // --------------------------------------------------------
    // POST /api/auth/login
    // --------------------------------------------------------
    public function login(array $body): void {
        $ip = Security::getClientIp();
        // Solo cuentan los intentos FALLIDOS. Límite alto por IP porque en Guatemala muchos
        // celulares comparten la misma IP (Tigo/Claro); el límite fuerte es por cuenta.
        if (Security::isRateBlocked($ip, 'login-fail', 40, 900)) {
            Response::error('Demasiados intentos fallidos desde esta red. Espera 15 minutos.', 429);
        }

        $email    = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';

        if (!$email || !$password) Response::error('Email y contraseña requeridos', 400);
        // Límite por cuenta (no depende de la IP, que se puede falsificar)
        $acctKey = 'acct:' . md5(strtolower($email));
        if (Security::isRateBlocked($acctKey, 'login-acct', 8, 900)) {
            Response::error('Demasiados intentos fallidos para esta cuenta. Espera 15 minutos o restablece tu contraseña.', 429);
        }

        $stmt = $this->db->prepare("
            SELECT u.*, r.name as role
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.email = ?
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Timing-safe: always run verify even if user not found
        $hash = $user['password_hash'] ?? '$2y$12$invalidhashtopreventtiming';
        if (!$user || !Security::verifyPassword($password, $hash)) {
            Security::recordFailure($ip, 'login-fail', 900);
            Security::recordFailure($acctKey, 'login-acct', 900);
            Response::error('Credenciales incorrectas', 401);
        }
        Security::clearRate($acctKey, 'login-acct');
        if (!$user['is_active'] && $user['role'] === 'repartidor' && empty($user['last_login'])) Response::forbidden('Tu solicitud de repartidor está en revisión. Te avisaremos por correo cuando sea aprobada.');
        if (!$user['is_active']) Response::forbidden('Cuenta desactivada. Contacta soporte.');

        // Update last login
        $this->db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);

        // Create session
        $token = $this->createSession($user['id']);

        Response::success([
            'token' => $token,
            'user'  => [
                'id'    => $user['id'],
                'name'  => $user['name'],
                'email' => $user['email'],
                'phone' => $user['phone'],
                'role'  => $user['role'],
            ]
        ], 'Inicio de sesión exitoso');
    }

    // --------------------------------------------------------
    // POST /api/auth/logout
    // --------------------------------------------------------
    public function logout(): void {
        $user = AuthMiddleware::authenticate();
        $token = $this->extractToken();
        $this->db->prepare("DELETE FROM user_sessions WHERE token = ?")->execute([$token]);
        Response::success(null, 'Sesión cerrada correctamente');
    }

    // --------------------------------------------------------
    // GET /api/auth/me
    // --------------------------------------------------------
    public function me(): void {
        $user = AuthMiddleware::authenticate();
        unset($user['password_hash']);
        Response::success($user);
    }

    // Avisa a los administradores: campanita, notificación y correo
    private function notifyNewRider(string $name, string $phone, string $email): void {
        try {
            $url = '/admin/usuarios.html?pendientes=1'; $title = '🛵 Repartidor por aprobar'; $msg = $name . ($phone !== '' ? ", {$phone}" : '') . ' quiere ser repartidor. Revísalo y apruébalo.';
            $admins = $this->db->query("SELECT id, name, email FROM users WHERE role_id = 1 AND is_active = 1")->fetchAll();
            $ins = $this->db->prepare("INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)");
            foreach ($admins as $a) $ins->execute([$a['id'], 'new_rider', $title, $msg, json_encode(['url' => $url])]);
            PushNotification::sendToMany(array_column($admins, 'id'), $title, $msg, $url);
            foreach ($admins as $a) if (!empty($a['email'])) Mailer::sendGeneric($a['email'], $a['name'], '🛵 Repartidor por aprobar — NuevaExpress', '<p><strong>' . htmlspecialchars($name) . '</strong> se registró como repartidor.</p><p>Teléfono: ' . htmlspecialchars($phone ?: 'no indicó') . '<br>Correo: ' . htmlspecialchars($email) . '</p><p><a href="https://nuevaexpress.com' . $url . '">Revisar solicitud</a></p>');
        } catch (\Throwable $e) { error_log('notifyNewRider: ' . $e->getMessage()); }
    }

    // --------------------------------------------------------
    // Private: create session token
    // --------------------------------------------------------
    private function createSession(int $userId): string {
        $token     = Security::generateToken(64);
        $expiresAt = date('Y-m-d H:i:s', time() + max((int)SESSION_LIFETIME, 60 * 86400));
        $ip        = Security::getClientIp();
        $ua        = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        $this->db->prepare("
            INSERT INTO user_sessions (user_id, token, ip_address, user_agent, expires_at)
            VALUES (?,?,?,?,?)
        ")->execute([$userId, $token, $ip, $ua, $expiresAt]);

        return $token;
    }

    private function extractToken(): ?string {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) return trim($m[1]);
        return null;
    }
}
