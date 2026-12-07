<?php

declare(strict_types=1);

namespace GenTree;

use RuntimeException;

final class AiHttp
{
    /** @return array{status: int, data: array} */
    public static function request(string $url, int $timeout, ?array $body = null, string $key = ''): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Для запросов ИИ нужно включить расширение PHP cURL.');
        }

        $headers = ['Accept: application/json'];
        if ($key !== '') {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        $response = ExternalHttp::request($url, $timeout, $headers, $body);
        $data = json_decode($response['body'], true);
        return ['status' => $response['status'], 'data' => is_array($data) ? $data : []];
    }
}
