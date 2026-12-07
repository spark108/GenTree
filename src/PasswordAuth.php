<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class PasswordAuth
{
    private const SESSION_LIFETIME = 28800;
    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 30;

    private ?array $loadedAccount = null;
    private bool $accountLoaded = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('GENTREESESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public function isAuthenticated(): bool
    {
        return $this->currentAccount() !== null;
    }

    public function currentAccount(): ?array
    {
        if ($this->accountLoaded) return $this->loadedAccount;
        $this->accountLoaded = true;
        $accountId = (int) ($_SESSION['account_id'] ?? 0);
        $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
        if ($accountId <= 0 || $lastActivity <= 0 || time() - $lastActivity > self::SESSION_LIFETIME) {
            $this->clearAuthentication();
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT id, username, password_hash, role, primary_tree_id,
                    tree_view_mode, show_ghost_cards, tree_line_style, free_layout_enabled
             FROM accounts WHERE id = ?'
        );
        $statement->execute([$accountId]);
        $account = $statement->fetch();
        $fingerprint = (string) ($_SESSION['auth_fingerprint'] ?? '');
        if (!$account || !hash_equals($this->fingerprint($account), $fingerprint)) {
            $this->clearAuthentication();
            return null;
        }
        $_SESSION['last_activity'] = time();
        unset($account['password_hash']);
        $account['id'] = (int) $account['id'];
        $this->loadedAccount = $account;
        return $account;
    }

    public function login(string $username, string $password): bool
    {
        if ($this->secondsUntilRetry() > 0) return false;
        $statement = $this->pdo->prepare(
            'SELECT id, password_hash FROM accounts WHERE username = ?'
        );
        $statement->execute([trim($username)]);
        $account = $statement->fetch();
        if (!$account || !password_verify($password, $account['password_hash'])) {
            $attempts = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
            $_SESSION['login_attempts'] = $attempts;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $_SESSION['login_locked_until'] = time() + self::LOCK_SECONDS;
                $_SESSION['login_attempts'] = 0;
            }
            return false;
        }
        return $this->authenticateAccount($account);
    }

    public function loginAccount(int $accountId): bool
    {
        if ($accountId <= 0) return false;
        $statement = $this->pdo->prepare(
            'SELECT id, password_hash FROM accounts WHERE id = ?'
        );
        $statement->execute([$accountId]);
        $account = $statement->fetch();
        return $account ? $this->authenticateAccount($account) : false;
    }

    public function isAdmin(): bool
    {
        return ($this->currentAccount()['role'] ?? '') === 'admin';
    }

    public function changePassword(string $currentPassword, string $newPassword): bool
    {
        $account = $this->accountWithHash();
        if (!$account || !password_verify($currentPassword, $account['password_hash'])) return false;
        if (strlen($newPassword) < 10) throw new InvalidArgumentException('Новый пароль должен содержать не менее 10 символов.');
        if (strlen($newPassword) > 200) throw new InvalidArgumentException('Новый пароль слишком длинный.');
        if (password_verify($newPassword, $account['password_hash'])) throw new InvalidArgumentException('Новый пароль должен отличаться от текущего.');

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $statement = $this->pdo->prepare(
            'UPDATE accounts SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        if (!$statement->execute([$newHash, $account['id']])) throw new RuntimeException('Не удалось сохранить новый пароль.');
        $account['password_hash'] = $newHash;
        session_regenerate_id(true);
        $_SESSION['auth_fingerprint'] = $this->fingerprint($account);
        $_SESSION['last_activity'] = time();
        unset($_SESSION['csrf_token']);
        $this->accountLoaded = false;
        $this->loadedAccount = null;
        return true;
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Strict',
            ]);
        }
        session_destroy();
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        return (string) $_SESSION['csrf_token'];
    }

    public function verifyCsrf(string $token): bool
    {
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        return $expected !== '' && hash_equals($expected, $token);
    }

    public function secondsUntilRetry(): int
    {
        return max(0, (int) ($_SESSION['login_locked_until'] ?? 0) - time());
    }

    private function accountWithHash(): ?array
    {
        $accountId = (int) ($_SESSION['account_id'] ?? 0);
        if ($accountId <= 0) return null;
        $statement = $this->pdo->prepare('SELECT id, password_hash FROM accounts WHERE id = ?');
        $statement->execute([$accountId]);
        return $statement->fetch() ?: null;
    }

    private function fingerprint(array $account): string
    {
        return hash('sha256', $account['id'] . '|' . $account['password_hash']);
    }

    private function authenticateAccount(array $account): bool
    {
        session_regenerate_id(true);
        $_SESSION['account_id'] = (int) $account['id'];
        $_SESSION['authenticated_at'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['auth_fingerprint'] = $this->fingerprint($account);
        unset($_SESSION['login_attempts'], $_SESSION['login_locked_until'], $_SESSION['csrf_token']);
        $this->accountLoaded = false;
        $this->loadedAccount = null;
        return true;
    }

    private function clearAuthentication(): void
    {
        unset($_SESSION['account_id'], $_SESSION['authenticated_at'], $_SESSION['last_activity'], $_SESSION['auth_fingerprint']);
        $this->loadedAccount = null;
    }
}
