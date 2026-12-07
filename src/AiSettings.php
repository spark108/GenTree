<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use PDO;
use Throwable;

final class AiSettings
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(): array
    {
        $settings = $this->pdo->query(
            'SELECT ai_endpoint, ai_model, ai_api_key, ai_search_url FROM archive_settings WHERE id = 1'
        )->fetch();
        // Legacy rows store a plain URL and key. The same columns hold both profiles as JSON after ChatGPT is configured.
        $options = self::unpack($settings['ai_search_url']);
        $keys = self::unpack($settings['ai_api_key']);
        $settings['ai_search_url'] = $options['custom'] ?? $settings['ai_search_url'];
        $settings['ai_api_key'] = $keys['custom'] ?? $settings['ai_api_key'];
        $settings['provider'] = ($options['provider'] ?? '') === 'chatgpt' ? 'chatgpt' : 'custom';
        $settings['chatgpt'] = array_replace(ChatGptSettings::DEFAULTS, $options['chatgpt'] ?? [], [
            'api_key' => $keys['chatgpt'] ?? '',
        ]);
        return $settings;
    }

    public static function enabled(array $settings): bool
    {
        if (($settings['provider'] ?? '') === 'chatgpt') {
            return $settings['chatgpt']['api_key'] !== '';
        }
        return $settings['ai_endpoint'] !== '' && $settings['ai_model'] !== '';
    }

    public static function openAiSearch(array $settings): bool
    {
        return ($settings['provider'] ?? '') === 'chatgpt' && $settings['chatgpt']['web_search'];
    }

    public function save(array $input): string
    {
        $provider = $input['ai_provider'] ?? 'custom';
        if (!in_array($provider, ['custom', 'chatgpt'], true)) {
            throw new InvalidArgumentException('Выберите режим ИИ.');
        }
        $this->pdo->beginTransaction();
        try {
            $settings = $this->load();
            if ($provider === 'chatgpt') {
                $settings['chatgpt'] = ChatGptSettings::fromInput($input, $settings['chatgpt']['api_key']);
            } else {
                $settings = $this->updateCustom($settings, $input);
            }
            $chatgpt = $settings['chatgpt'];
            $chatgptKey = $chatgpt['api_key'];
            unset($chatgpt['api_key']);

            $keys = $chatgptKey === '' ? $settings['ai_api_key'] : self::pack([
                'custom' => $settings['ai_api_key'], 'chatgpt' => $chatgptKey,
            ]);
            $options = self::pack([
                'custom' => $settings['ai_search_url'], 'provider' => $provider, 'chatgpt' => $chatgpt,
            ]);
            $update = $this->pdo->prepare(
                'UPDATE archive_settings SET ai_endpoint = ?, ai_model = ?, ai_api_key = ?, ai_search_url = ?,
                 updated_at = CURRENT_TIMESTAMP WHERE id = 1'
            );
            $update->execute([$settings['ai_endpoint'], $settings['ai_model'], $keys, $options]);
            $this->pdo->commit();
            return $provider;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public static function chatUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        if (str_ends_with($path, '/chat/completions')) {
            return $url;
        }
        return $url . ($path === '' ? '/v1/chat/completions' : '/chat/completions');
    }

    private function updateCustom(array $settings, array $input): array
    {
        $endpoint = $this->url($input['ai_endpoint'] ?? null, 'Адрес API');
        $model = $this->text($input['ai_model'] ?? null, 200, 'Название модели');
        $newKey = $this->text($input['ai_api_key'] ?? null, 2048, 'Ключ API');
        if ($endpoint !== '' && $model === '') {
            throw new InvalidArgumentException('Укажите название модели для этого API.');
        }
        $key = '';
        if ($endpoint !== '' && empty($input['ai_remove_key'])) {
            $key = $newKey !== '' || $endpoint !== $settings['ai_endpoint'] ? $newKey : $settings['ai_api_key'];
        }
        $settings['ai_search_url'] = $this->url($input['ai_search_url'] ?? null, 'Адрес SearXNG');
        $settings['ai_endpoint'] = $endpoint;
        $settings['ai_model'] = $model;
        $settings['ai_api_key'] = $key;
        return $settings;
    }

    private static function unpack(string $value): array
    {
        if (!str_starts_with($value, '{')) return [];
        $data = json_decode($value, true);
        return ($data['gentree_ai_version'] ?? null) === 1 && is_string($data['custom'] ?? null) ? $data : [];
    }

    private static function pack(array $value): string
    {
        return json_encode(['gentree_ai_version' => 1] + $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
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
