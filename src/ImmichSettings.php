<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;
use Throwable;

final class ImmichSettings
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{url: string, key: string} */
    public function load(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT s.immich_url AS url,
                    CASE WHEN a.immich_key_url = s.immich_url THEN a.immich_api_key ELSE '' END AS key
             FROM accounts a CROSS JOIN archive_settings s
             WHERE a.id = ? AND s.id = 1"
        );
        $statement->execute([$accountId]);
        return $statement->fetch() ?: ['url' => '', 'key' => ''];
    }

    public function save(int $accountId, bool $isAdmin, array $input): void
    {
        $url = self::normalizeUrl($input['immich_url'] ?? null);
        $key = $input['immich_api_key'] ?? '';
        if (!is_string($key) || strlen($key) > 512 || preg_match('/[^\x21-\x7E ]/', $key)) {
            throw new InvalidArgumentException('Проверьте ключ API Immich.');
        }
        $key = trim($key);
        if (str_contains($key, ' ')) {
            throw new InvalidArgumentException('Ключ API Immich не должен содержать пробелы.');
        }

        $this->pdo->beginTransaction();
        try {
            $current = $this->load($accountId);
            if (!$isAdmin && $url !== $current['url']) {
                throw new InvalidArgumentException('Адрес Immich изменился. Проверьте адрес и повторите ввод ключа.');
            }
            if ($isAdmin && $url !== $current['url']) {
                $statement = $this->pdo->prepare(
                    'UPDATE archive_settings SET immich_url = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
                );
                $statement->execute([$url]);
            }
            if (!empty($input['immich_remove_key']) || $url === '') {
                $key = '';
            } elseif ($key === '' && $url === $current['url']) {
                $key = $current['key'];
            }
            $statement = $this->pdo->prepare('UPDATE accounts SET immich_key_url = ?, immich_api_key = ? WHERE id = ?');
            $statement->execute([$key === '' ? '' : $url, $key, $accountId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private static function normalizeUrl(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $value)
            || str_contains($value, '\\')) {
            throw new InvalidArgumentException('Проверьте адрес сервера Immich.');
        }
        $url = rtrim(trim($value), '/');
        if ($url === '') return '';
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Укажите адрес Immich в формате HTTP или HTTPS без учётных данных и параметров.');
        }
        return str_ends_with($url, '/api') ? substr($url, 0, -4) : $url;
    }
}
