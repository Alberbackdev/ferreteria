<?php
// src/Services/AuthService.php
declare(strict_types=1);

namespace Franwil\Services;

use PDO;
use RuntimeException;

final class AuthService
{
    private const SESSION_NAME = 'franwil_session';
    private const IDLE_TIMEOUT_SECONDS = 1800;

    /** admin hereda los permisos de cashier. */
    private const ROLE_LEVEL = ['cashier' => 1, 'admin' => 2];

    // Hash falso para igualar el tiempo de respuesta cuando el usuario no existe (evita enumerar usuarios).
    private const DUMMY_HASH = '$2y$10$usesomesillystringforeOZ8DSyJ0iD5dFZ1cC4yQh5xJ8mXe2K1u';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function startSecureSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

        session_name(self::SESSION_NAME);
        // Secure solo con HTTPS: en XAMPP local (http) la cookie seguro nunca se enviaría.
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();

        $this->expireIfIdle();
    }

    /** @return array{id:int,username:string,full_name:string,role:string}|null */
    public function login(string $username, string $password): ?array
    {
        $this->startSecureSession();

        $stmt = $this->pdo->prepare(
            'SELECT id, username, full_name, password_hash, role
               FROM admins WHERE username = :username AND is_active = 1'
        );
        $stmt->execute(['username' => $username]);
        $admin = $stmt->fetch();

        $hash = $admin['password_hash'] ?? self::DUMMY_HASH;
        $passwordMatches = password_verify($password, $hash);

        if ($admin === false || !$passwordMatches) {
            return null;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->updatePasswordHash((int) $admin['id'], $password);
        }

        // Regenerar el id al elevar privilegios previene session fixation.
        session_regenerate_id(true);

        $user = [
            'id'        => (int) $admin['id'],
            'username'  => (string) $admin['username'],
            'full_name' => (string) $admin['full_name'],
            'role'      => (string) $admin['role'],
        ];
        $_SESSION['user'] = $user;
        $_SESSION['last_activity'] = time();

        $this->pdo->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = :id')
            ->execute(['id' => $user['id']]);

        return $user;
    }

    public function logout(): void
    {
        $this->startSecureSession();

        $_SESSION = [];
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $params['path'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
        session_destroy();
    }

    /** @return array{id:int,username:string,full_name:string,role:string}|null */
    public function currentUser(): ?array
    {
        $this->startSecureSession();

        return $_SESSION['user'] ?? null;
    }

    /**
     * @param string ...$allowedRoles Roles mínimos aceptados (admin satisface también a cashier).
     * @return array{id:int,username:string,full_name:string,role:string}
     * @throws RuntimeException código 401 sin sesión, 403 sin permiso.
     */
    public function requireRole(string ...$allowedRoles): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new RuntimeException('Autenticación requerida.', 401);
        }

        $userLevel = self::ROLE_LEVEL[$user['role']] ?? 0;
        $requiredLevel = min(array_map(
            static fn (string $role): int => self::ROLE_LEVEL[$role] ?? PHP_INT_MAX,
            $allowedRoles ?: ['admin']
        ));

        if ($userLevel < $requiredLevel) {
            throw new RuntimeException('No tienes permiso para esta acción.', 403);
        }

        return $user;
    }

    private function expireIfIdle(): void
    {
        $last = $_SESSION['last_activity'] ?? null;

        if (is_int($last) && time() - $last > self::IDLE_TIMEOUT_SECONDS) {
            $_SESSION = [];
            session_regenerate_id(true);
            return;
        }
        if (isset($_SESSION['user'])) {
            $_SESSION['last_activity'] = time();
        }
    }

    private function updatePasswordHash(int $adminId, string $plainPassword): void
    {
        $this->pdo->prepare('UPDATE admins SET password_hash = :hash WHERE id = :id')
            ->execute(['hash' => password_hash($plainPassword, PASSWORD_DEFAULT), 'id' => $adminId]);
    }
}
