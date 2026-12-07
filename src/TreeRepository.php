<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;

final class TreeRepository
{
    public const MAIN_ID = 1;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function forAccount(array $account): array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.name, t.owner_id, t.visibility, t.public_access, m.access AS member_access
             FROM trees t LEFT JOIN tree_members m ON m.tree_id = t.id AND m.account_id = ?
             WHERE t.id = 1 OR t.owner_id = ? OR t.visibility = \'public\' OR m.account_id IS NOT NULL
                   OR (t.owner_id IS NULL AND ? = \'admin\')
             ORDER BY t.id <> 1, t.name COLLATE NOCASE, t.id'
        );
        $statement->execute([$account['id'], $account['id'], $account['role']]);
        $trees = [];
        foreach ($statement->fetchAll() as $tree) {
            $id = (int) $tree['id'];
            $isMain = $id === self::MAIN_ID;
            $canManage = !$isMain && (
                (int) $tree['owner_id'] === $account['id']
                || ($tree['owner_id'] === null && $account['role'] === 'admin')
            );
            $canEdit = $isMain
                ? in_array($account['role'], ['admin', 'editor'], true)
                : $canManage || ($tree['member_access'] ?? $tree['public_access']) === 'write';
            $trees[$id] = [
                'id' => $id,
                'name' => $tree['name'],
                'can_edit' => $canEdit,
                'can_manage' => $canManage,
                'can_be_primary' => $isMain || $tree['visibility'] === 'public',
            ];
        }
        return $trees;
    }

    public function formData(int $accountId, ?int $treeId): array
    {
        $tree = null;
        if ($treeId !== null) {
            $find = $this->pdo->prepare('SELECT name, visibility, public_access FROM trees WHERE id = ?');
            $find->execute([$treeId]);
            $tree = $find->fetch();
            $members = $this->pdo->prepare('SELECT account_id, access FROM tree_members WHERE tree_id = ? AND account_id <> ?');
            $members->execute([$treeId, $accountId]);
            $tree['members'] = $members->fetchAll();
        }

        $accounts = $this->pdo->prepare('SELECT id, username FROM accounts WHERE id <> ? ORDER BY username COLLATE NOCASE, id');
        $accounts->execute([$accountId]);
        return ['tree' => $tree, 'accounts' => $accounts->fetchAll()];
    }

    public function save(array $account, ?int $treeId, array $input): int
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $visibility = $input['visibility'] ?? '';
        $publicAccess = $input['public_access'] ?? 'read';
        $members = $input['members'] ?? [];
        if (!preg_match('/^[^\p{C}]{1,100}$/uD', $name)) {
            throw new InvalidArgumentException('Введите название дерева длиной от 1 до 100 символов.');
        }
        if (!in_array($visibility, ['private', 'public'], true) || !in_array($publicAccess, ['read', 'write'], true)) {
            throw new InvalidArgumentException('Выберите допустимый режим доступа к дереву.');
        }
        if (!is_array($members)) {
            throw new InvalidArgumentException('Некорректный список пользователей.');
        }

        $this->pdo->beginTransaction();
        try {
            if ($treeId === null) {
                $insert = $this->pdo->prepare('INSERT INTO trees (name, visibility, public_access, owner_id) VALUES (?, ?, ?, ?)');
                $insert->execute([$name, $visibility, $publicAccess, $account['id']]);
                $treeId = (int) $this->pdo->lastInsertId();
            } else {
                $update = $this->pdo->prepare(
                    'UPDATE trees SET name = ?, visibility = ?, public_access = ?
                     WHERE id = ? AND id <> 1 AND (owner_id = ? OR (owner_id IS NULL AND ? = \'admin\'))'
                );
                $update->execute([$name, $visibility, $publicAccess, $treeId, $account['id'], $account['role']]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('Настройки дерева недоступны.');
                }
                $delete = $this->pdo->prepare('DELETE FROM tree_members WHERE tree_id = ?');
                $delete->execute([$treeId]);
                if ($visibility === 'private') {
                    $reset = $this->pdo->prepare('UPDATE accounts SET primary_tree_id = NULL WHERE primary_tree_id = ?');
                    $reset->execute([$treeId]);
                }
            }

            $find = $this->pdo->prepare('SELECT 1 FROM accounts WHERE id = ?');
            $assign = $this->pdo->prepare('INSERT INTO tree_members (tree_id, account_id, access) VALUES (?, ?, ?)');
            $assigned = [];
            foreach ($members as $member) {
                if (!is_array($member)) {
                    throw new InvalidArgumentException('Проверьте пользователей и их права доступа.');
                }
                $id = filter_var($member['account_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $access = $member['access'] ?? '';
                if ($id === false || $id === $account['id'] || isset($assigned[$id]) || !in_array($access, ['read', 'write'], true)) {
                    throw new InvalidArgumentException('Проверьте пользователей и их права доступа.');
                }
                $find->execute([$id]);
                if (!$find->fetchColumn()) {
                    throw new InvalidArgumentException('Один из пользователей больше не существует.');
                }
                $assign->execute([$treeId, $id, $access]);
                $assigned[$id] = true;
            }
            $this->pdo->commit();
            return $treeId;
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function setPrimary(int $accountId, int $treeId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE accounts SET primary_tree_id = NULLIF(CAST(? AS INTEGER), 1)
             WHERE id = ? AND EXISTS (SELECT 1 FROM trees WHERE id = ? AND (id = 1 OR visibility = \'public\'))'
        );
        $statement->execute([$treeId, $accountId, $treeId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('Основным можно сделать только публичное дерево или дерево архива.');
        }
    }

    /** @return list<string> Photos that are no longer referenced by any tree. */
    public function delete(array $account, int $treeId): array
    {
        $this->pdo->beginTransaction();
        try {
            // The existing persons foreign key requires removing the people before committing the tree deletion.
            $this->pdo->exec('PRAGMA defer_foreign_keys = ON');
            $delete = $this->pdo->prepare(
                'DELETE FROM trees
                 WHERE id = ? AND id <> ? AND (owner_id = ? OR (owner_id IS NULL AND ? = \'admin\'))'
            );
            $delete->execute([$treeId, self::MAIN_ID, $account['id'], $account['role']]);
            if ($delete->rowCount() !== 1) {
                throw new InvalidArgumentException('Дерево недоступно для удаления.');
            }

            $photos = $this->pdo->prepare(
                'SELECT photo_path FROM persons WHERE tree_id = :id AND photo_path <> \'\'
                 UNION
                 SELECT photo_original_path FROM persons WHERE tree_id = :id AND photo_original_path <> \'\'
                 EXCEPT
                 SELECT photo_path FROM persons WHERE tree_id <> :id
                 EXCEPT
                 SELECT photo_original_path FROM persons WHERE tree_id <> :id'
            );
            $photos->execute(['id' => $treeId]);
            $paths = $photos->fetchAll(PDO::FETCH_COLUMN);

            $people = $this->pdo->prepare('DELETE FROM persons WHERE tree_id = ?');
            $people->execute([$treeId]);
            $this->pdo->commit();
            return $paths;
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function mediaIsAccessible(string $path, array $trees): bool
    {
        $statement = $this->pdo->prepare('SELECT tree_id FROM persons WHERE photo_path = ? OR photo_original_path = ?');
        $statement->execute([$path, $path]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $treeId) {
            if (isset($trees[$treeId])) return true;
        }
        return false;
    }
}
