<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;
use PDOException;

final class AccountRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function all(?int $treeId = TreeRepository::MAIN_ID): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.id, a.username, a.role, l.person_id, a.alathea_subject
             FROM accounts a
             LEFT JOIN account_tree_people l ON l.account_id = a.id AND l.tree_id = ?
             ORDER BY CASE a.role WHEN \'admin\' THEN 0 WHEN \'editor\' THEN 1 ELSE 2 END, a.username'
        );
        $statement->execute([$treeId]);
        return $statement->fetchAll();
    }

    public function linkedPersonId(int $accountId, int $treeId): ?int
    {
        $statement = $this->pdo->prepare('SELECT person_id FROM account_tree_people WHERE account_id = ? AND tree_id = ?');
        $statement->execute([$accountId, $treeId]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function alatheaCredentials(): array
    {
        $settings = $this->pdo->query(
            'SELECT alathea_client_id, alathea_client_secret FROM archive_settings WHERE id = 1'
        )->fetch() ?: ['alathea_client_id' => '', 'alathea_client_secret' => ''];
        return [
            'client_id' => (string) $settings['alathea_client_id'],
            'client_secret' => (string) $settings['alathea_client_secret'],
        ];
    }

    public function alatheaSettings(): array
    {
        $credentials = $this->alatheaCredentials();
        return [
            'client_id' => $credentials['client_id'],
            'secret_configured' => $credentials['client_secret'] !== '',
            'enabled' => $credentials['client_id'] !== '' && $credentials['client_secret'] !== '',
        ];
    }

    public function updateAlatheaSettings(array $input): array
    {
        $clientId = trim((string) ($input['alathea_client_id'] ?? ''));
        if (strlen($clientId) > 255) throw new InvalidArgumentException('ClientID слишком длинный.');
        $secret = trim((string) ($input['alathea_client_secret'] ?? ''));
        if (strlen($secret) > 1000) throw new InvalidArgumentException('ClientSecret слишком длинный.');
        $current = $this->alatheaCredentials();
        if ($clientId === '') {
            $secret = '';
        } elseif ($secret === '') {
            $secret = $current['client_secret'];
        }
        $statement = $this->pdo->prepare(
            'UPDATE archive_settings SET alathea_client_id = ?, alathea_client_secret = ?,
             updated_at = CURRENT_TIMESTAMP WHERE id = 1'
        );
        $statement->execute([$clientId, $secret]);
        return $this->alatheaSettings();
    }

    public function findOrCreateAlatheaAccount(array $profile): int
    {
        $subject = trim((string) ($profile['sub'] ?? ''));
        if ($subject === '' || strlen($subject) > 255) {
            throw new InvalidArgumentException('Сервис авторизации не вернул корректный идентификатор пользователя.');
        }
        $email = trim((string) ($profile['email'] ?? ''));
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) $email = '';
        $name = $this->cleanProfileText((string) ($profile['name'] ?? ''), 200);
        $nickname = $this->cleanProfileText((string) ($profile['nickname'] ?? ''), 80);

        $existing = $this->pdo->prepare('SELECT id FROM accounts WHERE alathea_subject = ?');
        $existing->execute([$subject]);
        $accountId = (int) $existing->fetchColumn();
        if ($accountId > 0) {
            $update = $this->pdo->prepare(
                'UPDATE accounts SET alathea_email = ?, alathea_name = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            );
            $update->execute([$email, $name, $accountId]);
            return $accountId;
        }

        $username = $this->availableAlatheaUsername($nickname, $email, $name, $subject);
        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO accounts
                 (username, password_hash, role, alathea_subject, alathea_email, alathea_name)
                 VALUES (?, ?, 'reader', ?, ?, ?)"
            );
            $insert->execute([
                $username,
                password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                $subject,
                $email,
                $name,
            ]);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $exception) {
            $existing->execute([$subject]);
            $accountId = (int) $existing->fetchColumn();
            if ($accountId > 0) return $accountId;
            throw $exception;
        }
    }

    public function create(array $input, ?int $treeId = TreeRepository::MAIN_ID): void
    {
        $username = $this->validateUsername((string) ($input['username'] ?? ''));
        $role = $this->validateRole((string) ($input['role'] ?? 'reader'));
        $password = $this->validatePassword((string) ($input['password'] ?? ''));
        $personId = $this->normalizePersonId($input['person_id'] ?? null);
        $this->assertUsernameAvailable($username);

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('INSERT INTO accounts (username, password_hash, role) VALUES (?, ?, ?)');
            $statement->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
            if ($treeId !== null && $personId !== null) {
                $this->setLinkedPerson((int) $this->pdo->lastInsertId(), $treeId, $personId);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function update(int $id, array $input, ?int $treeId = TreeRepository::MAIN_ID): void
    {
        $current = $this->find($id);
        $username = $this->validateUsername((string) ($input['username'] ?? ''));
        $role = $this->validateRole((string) ($input['role'] ?? 'reader'));
        $personId = $this->normalizePersonId($input['person_id'] ?? null);
        $password = (string) ($input['password'] ?? '');
        if ($current['role'] === 'admin' && $role !== 'admin' && $this->adminCount() <= 1) {
            throw new InvalidArgumentException('Нельзя изменить роль последнего администратора.');
        }
        $this->assertUsernameAvailable($username, $id);

        $fields = ['username = ?', 'role = ?', 'updated_at = CURRENT_TIMESTAMP'];
        $values = [$username, $role];
        if ($password !== '') {
            $fields[] = 'password_hash = ?';
            $values[] = password_hash($this->validatePassword($password), PASSWORD_DEFAULT);
        }
        $values[] = $id;

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('UPDATE accounts SET ' . implode(', ', $fields) . ' WHERE id = ?');
            $statement->execute($values);
            if ($treeId !== null && array_key_exists('person_id', $input)) {
                $this->setLinkedPerson($id, $treeId, $personId);
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function delete(int $id, int $currentAccountId): void
    {
        if ($id === $currentAccountId) {
            throw new InvalidArgumentException('Нельзя удалить собственную учётную запись.');
        }
        $account = $this->find($id);
        if ($account['role'] === 'admin' && $this->adminCount() <= 1) {
            throw new InvalidArgumentException('Нельзя удалить последнего администратора.');
        }
        $statement = $this->pdo->prepare('DELETE FROM accounts WHERE id = ?');
        $statement->execute([$id]);
    }

    public function updateTreePreferences(int $id, array $input): array
    {
        $mode = (string) ($input['tree_view_mode'] ?? '');
        if (!in_array($mode, ['compact', 'unions', 'free'], true)) {
            throw new InvalidArgumentException('Некорректный режим дерева.');
        }
        $showGhostCards = filter_var($input['show_ghost_cards'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $lineStyle = (string) ($input['tree_line_style'] ?? '');
        if (!in_array($lineStyle, ['orthogonal', 'straight'], true)) {
            throw new InvalidArgumentException('Некорректный тип линий.');
        }
        $statement = $this->pdo->prepare(
            'UPDATE accounts SET tree_view_mode = ?, show_ghost_cards = ?, tree_line_style = ?, free_layout_enabled = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        $statement->execute([$mode === 'free' ? 'compact' : $mode, $showGhostCards, $lineStyle, $mode === 'free' ? 1 : 0, $id]);
        if ($statement->rowCount() === 0) $this->find($id);
        return ['tree_view_mode' => $mode, 'show_ghost_cards' => $showGhostCards, 'tree_line_style' => $lineStyle];
    }

    private function find(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT id, username, role FROM accounts WHERE id = ?');
        $statement->execute([$id]);
        $account = $statement->fetch();
        if (!$account) {
            throw new InvalidArgumentException('Учётная запись не найдена.');
        }
        return $account;
    }

    private function assertUsernameAvailable(string $username, int $exceptId = 0): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM accounts WHERE username = ? AND id <> ?');
        $statement->execute([$username, $exceptId]);
        if ($statement->fetchColumn()) {
            throw new InvalidArgumentException('Такое имя пользователя уже занято.');
        }
    }

    private function setLinkedPerson(int $accountId, int $treeId, ?int $personId): void
    {
        if ($personId === null) {
            $statement = $this->pdo->prepare('DELETE FROM account_tree_people WHERE account_id = ? AND tree_id = ?');
            $statement->execute([$accountId, $treeId]);
            return;
        }
        $person = $this->pdo->prepare('SELECT id FROM persons WHERE id = ? AND tree_id = ?');
        $person->execute([$personId, $treeId]);
        if (!$person->fetchColumn()) {
            throw new InvalidArgumentException('Выбранный человек не найден.');
        }
        $linked = $this->pdo->prepare('SELECT account_id FROM account_tree_people WHERE person_id = ? AND account_id <> ?');
        $linked->execute([$personId, $accountId]);
        if ($linked->fetchColumn()) {
            throw new InvalidArgumentException('Этот человек уже привязан к другой учётной записи.');
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO account_tree_people (tree_id, account_id, person_id) VALUES (?, ?, ?)
             ON CONFLICT(tree_id, account_id) DO UPDATE SET person_id = excluded.person_id'
        );
        $statement->execute([$treeId, $accountId, $personId]);
    }

    private function validateUsername(string $username): string
    {
        $username = trim($username);
        if (strlen($username) < 3 || strlen($username) > 50 || !preg_match('/^[\p{L}\p{N}_.-]+$/u', $username)) {
            throw new InvalidArgumentException('Имя пользователя: 3–50 букв, цифр, точек, дефисов или подчёркиваний.');
        }
        return $username;
    }

    private function availableAlatheaUsername(string $nickname, string $email, string $name, string $subject): string
    {
        $emailName = $email !== '' ? strstr($email, '@', true) : '';
        $base = $nickname !== '' ? $nickname : ($emailName !== '' ? $emailName : $name);
        $base = trim((string) preg_replace('/[^\p{L}\p{N}_.-]+/u', '_', $base), '._-');
        if (strlen($base) < 3 || strlen($base) > 38) {
            $base = 'alathea_' . substr(hash('sha256', $subject), 0, 12);
        }
        $candidate = $base;
        $suffix = 1;
        $find = $this->pdo->prepare('SELECT 1 FROM accounts WHERE username = ?');
        while (true) {
            $find->execute([$candidate]);
            if (!$find->fetchColumn()) return $candidate;
            $suffix++;
            $candidate = $base . '_' . $suffix;
            if (strlen($candidate) > 50) {
                $candidate = 'alathea_' . substr(hash('sha256', $subject . '|' . $suffix), 0, 16);
            }
        }
    }

    private function cleanProfileText(string $value, int $maxLength): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        return strlen($value) <= $maxLength ? $value : '';
    }

    private function validateRole(string $role): string
    {
        if (!in_array($role, ['admin', 'editor', 'reader'], true)) {
            throw new InvalidArgumentException('Некорректная роль доступа.');
        }
        return $role;
    }

    private function validatePassword(string $password): string
    {
        if (strlen($password) < 10 || strlen($password) > 200) {
            throw new InvalidArgumentException('Пароль должен содержать от 10 до 200 символов.');
        }
        return $password;
    }

    private function normalizePersonId(mixed $value): ?int
    {
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    private function adminCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM accounts WHERE role = 'admin'")->fetchColumn();
    }
}
