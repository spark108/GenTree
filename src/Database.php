<?php

declare(strict_types=1);

namespace GenTree;

use PDO;
use RuntimeException;

final class Database
{
    private readonly PDO $pdo;

    public function __construct(?string $path = null)
    {
        $path ??= self::path();
        if (!is_file($path)) {
            throw new RuntimeException('Файл базы данных не найден. Выполните composer migrate.');
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
    }

    public static function path(): string
    {
        return getenv('GENTREE_DB_PATH') ?: dirname(__DIR__) . '/var/gentree.sqlite';
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
