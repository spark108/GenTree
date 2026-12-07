<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use RuntimeException;

final class ImmichClient
{
    public function __construct(private readonly string $url, private readonly string $key)
    {
    }

    public function people(mixed $name): array
    {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 800 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Введите имя человека для поиска в Immich.');
        }
        $data = $this->json('/search/person?' . http_build_query(['name' => trim($name)]));
        if (!array_is_list($data)) {
            throw new RuntimeException('Immich вернул неожиданный список людей.');
        }
        $people = [];
        foreach ($data as $person) {
            $id = $person['id'] ?? null;
            $label = $person['name'] ?? null;
            if (!self::isId($id) || !is_string($label) || trim($label) === '' || !empty($person['isHidden'])) continue;
            $people[] = ['id' => $id, 'name' => $label, 'birth_date' => self::date($person['birthDate'] ?? null)];
            if (count($people) === 30) break;
        }
        return ['people' => $people];
    }

    public function photos(mixed $personId, mixed $page): array
    {
        $page = filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if (!self::isId($personId) || $page === false) {
            throw new InvalidArgumentException('Проверьте человека и номер страницы Immich.');
        }
        $data = $this->json('/search/metadata', [
            'personIds' => [$personId],
            'type' => 'IMAGE',
            'page' => $page,
            'size' => 24,
        ]);
        $assets = $data['assets'] ?? null;
        if (!is_array($assets['items'] ?? null) || !array_is_list($assets['items'])) {
            throw new RuntimeException('Immich вернул неожиданный список фотографий.');
        }
        $photos = [];
        foreach ($assets['items'] as $photo) {
            $id = $photo['id'] ?? null;
            if (!self::isId($id) || ($photo['type'] ?? null) !== 'IMAGE') continue;
            $photos[] = [
                'id' => $id,
                'date' => self::date($photo['localDateTime'] ?? $photo['fileCreatedAt'] ?? null),
            ];
        }
        $nextPage = filter_var($assets['nextPage'] ?? null, FILTER_VALIDATE_INT);
        return [
            'photos' => $photos,
            'next_page' => $page < 10000 && $nextPage === $page + 1 ? $nextPage : null,
        ];
    }

    /** @return array{type: string, body: string} */
    public function image(string $size, string $id): array
    {
        if (!self::isId($id) || !in_array($size, ['face', 'thumbnail', 'preview'], true)) {
            throw new InvalidArgumentException('Некорректный идентификатор изображения Immich.');
        }
        $path = $size === 'face' ? "/people/{$id}/thumbnail" : "/assets/{$id}/thumbnail?size={$size}";
        $body = $this->request($path, 'image/jpeg, image/webp, image/png', maxBytes: 5 * 1024 * 1024);
        $image = $body !== '' ? @getimagesizefromstring($body) : false;
        $type = $image['mime'] ?? '';
        if (!in_array($type, ['image/jpeg', 'image/webp', 'image/png'], true)) {
            throw new RuntimeException('Immich не вернул изображение в поддерживаемом формате.');
        }
        return ['type' => $type, 'body' => $body];
    }

    private function json(string $path, ?array $input = null): array
    {
        $data = json_decode($this->request($path, 'application/json', $input), true);
        if (!is_array($data)) {
            throw new RuntimeException('Immich вернул некорректный ответ API.');
        }
        return $data;
    }

    private function request(string $path, string $accept, ?array $input = null, int $maxBytes = 1048576): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для подключения к Immich включите расширение PHP cURL.');
        }
        $response = ExternalHttp::request($this->url . '/api' . $path, 15, [
            'Accept: ' . $accept,
            'x-api-key: ' . $this->key,
        ], $input, $maxBytes);
        return match ($response['status']) {
            200 => $response['body'],
            401, 403 => throw new RuntimeException('Immich отказал в доступе. Проверьте ключ API и его права.'),
            404 => throw new RuntimeException('Объект или маршрут API Immich не найден.'),
            default => throw new RuntimeException('Не удалось выполнить запрос к Immich.'),
        };
    }

    private static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    private static function date(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?=$|T)/', $value, $parts) ? $parts[0] : '';
    }
}
