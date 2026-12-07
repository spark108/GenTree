<?php

declare(strict_types=1);

namespace GenTree;

use InvalidArgumentException;
use RuntimeException;

final class AiSources
{
    public static function find(string $name, string $keywords, string $link, string $searchUrl): array
    {
        if ($link !== '') {
            $parts = parse_url($link);
            $host = strtolower($parts['host'] ?? '');
            $path = $parts['path'] ?? '';
            if (($parts['scheme'] ?? '') !== 'https' || !preg_match('/^[a-z][a-z0-9-]{0,19}\.wikipedia\.org$/D', $host)
                || !str_starts_with($path, '/wiki/') || strlen($path) <= 6
                || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('Укажите HTTPS-ссылку на статью Википедии.');
            }
            return self::wikipedia($host, ['titles' => rawurldecode(substr($path, 6))]);
        }

        if ($searchUrl !== '') {
            try {
                $sources = self::searx($searchUrl, trim($name . ' ' . $keywords));
                if ($sources) return $sources;
            } catch (RuntimeException) {
                // Wikipedia remains available when the configured index fails.
            }
        }

        $language = preg_match('/\p{Cyrillic}/u', $name) ? 'ru' : 'en';
        return self::wikipedia($language . '.wikipedia.org', [
            'generator' => 'search', 'gsrsearch' => $name, 'gsrnamespace' => 0, 'gsrlimit' => 1,
        ]);
    }

    private static function wikipedia(string $host, array $selection): array
    {
        $url = 'https://' . $host . '/w/api.php?' . http_build_query($selection + [
            'action' => 'query', 'prop' => 'extracts|info', 'explaintext' => 1, 'exlimit' => 1,
            'inprop' => 'url', 'redirects' => 1, 'format' => 'json', 'formatversion' => 2,
        ], '', '&', PHP_QUERY_RFC3986);
        $response = AiHttp::request($url, 12);
        if ($response['status'] !== 200 || isset($response['data']['error'])) {
            throw new RuntimeException('Не удалось получить открытый источник из Википедии.');
        }
        $sources = [];
        foreach ($response['data']['query']['pages'] ?? [] as $page) {
            $source = self::source($page['title'] ?? null, $page['fullurl'] ?? null, $page['extract'] ?? null, 16000);
            if ($source !== null) $sources[] = $source;
        }
        return $sources;
    }

    private static function searx(string $url, string $query): array
    {
        if (!str_ends_with(parse_url($url, PHP_URL_PATH) ?: '', '/search')) {
            $url .= '/search';
        }
        $response = AiHttp::request($url . '?' . http_build_query([
            'q' => $query, 'format' => 'json',
        ], '', '&', PHP_QUERY_RFC3986), 12);
        if ($response['status'] !== 200 || !is_array($response['data']['results'] ?? null)) {
            throw new RuntimeException('Поисковый сервис SearXNG не вернул результаты.');
        }

        $sources = [];
        foreach ($response['data']['results'] as $result) {
            $source = self::source($result['title'] ?? null, $result['url'] ?? null, $result['content'] ?? null, 1200);
            if ($source !== null) $sources[$source['url']] = $source;
            if (count($sources) >= 5) break;
        }
        return array_values($sources);
    }

    private static function source(mixed $title, mixed $url, mixed $content, int $limit): ?array
    {
        if (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
            || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || !is_string($content) || !preg_match('/\A.{1,' . $limit . '}/us', trim($content), $text)) {
            return null;
        }
        $label = is_string($title) ? self::shortTitle($title) : '';
        return ['title' => $label ?: $url, 'url' => $url, 'text' => $text[0]];
    }

    private static function shortTitle(string $title): string
    {
        preg_match('/\A.{1,180}/us', trim($title), $match);
        return $match[0] ?? '';
    }
}
