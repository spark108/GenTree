<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;

final class AiSettings
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(): array
    {
        return $this->pdo->query(
            'SELECT ai_endpoint, ai_model, ai_api_key, ai_search_url FROM archive_settings WHERE id = 1'
        )->fetch();
    }

    public static function enabled(array $settings): bool
    {
        return $settings['ai_endpoint'] !== '' && $settings['ai_model'] !== '';
    }

    public function save(array $input): void
    {
        $endpoint = $this->url($input['ai_endpoint'] ?? null, 'Адрес API');
        $searchUrl = $this->url($input['ai_search_url'] ?? null, 'Адрес SearXNG');
        $model = $this->text($input['ai_model'] ?? null, 200, 'Название модели');
        $newKey = $this->text($input['ai_api_key'] ?? null, 2048, 'Ключ API');
        if ($endpoint !== '' && $model === '') {
            throw new InvalidArgumentException('Укажите название модели для этого API.');
        }

        $current = $this->load();
        $key = '';
        if ($endpoint !== '' && empty($input['ai_remove_key'])) {
            $key = $newKey;
            if ($key === '' && $endpoint === $current['ai_endpoint']) {
                $key = $current['ai_api_key'];
            }
        }
        $update = $this->pdo->prepare(
            'UPDATE archive_settings SET ai_endpoint = ?, ai_model = ?, ai_api_key = ?, ai_search_url = ?,
             updated_at = CURRENT_TIMESTAMP WHERE id = 1'
        );
        $update->execute([$endpoint, $model, $key, $searchUrl]);
    }

    public static function chatUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        if (str_ends_with($path, '/chat/completions')) {
            return $url;
        }
        return $url . ($path === '' ? '/v1/chat/completions' : '/chat/completions');
    }

    private function text(mixed $value, int $limit, string $label): string
    {
        if ($value === null) return '';
        if (!is_string($value) || strlen($value) > $limit || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException("Проверьте поле «{$label}».");
        }
        return trim($value);
    }

    private function url(mixed $value, string $label): string
    {
        $url = rtrim($this->text($value, 2048, $label), '/');
        if ($url === '') return $url;
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException("«{$label}» должен быть адресом HTTP или HTTPS без учётных данных и параметров.");
        }
        return $url;
    }
}
