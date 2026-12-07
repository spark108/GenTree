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

        $result = '';
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($key !== '') {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'GenTree/1.0 (genealogy source lookup; https://github.com/spark108/GenTree)',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$result): int {
                if (strlen($result) + strlen($chunk) > 1024 * 1024) return 0;
                $result .= $chunk;
                return strlen($chunk);
            },
        ];
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($curl, $options);
        $success = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($success === false) {
            if (curl_errno($curl) === CURLE_OPERATION_TIMEDOUT) {
                throw new RuntimeException('Превышено время ожидания ответа внешнего сервиса.');
            }
            throw new RuntimeException('Не удалось получить ответ внешнего сервиса.');
        }

        $data = json_decode($result, true);
        return ['status' => $status, 'data' => is_array($data) ? $data : []];
    }
}
