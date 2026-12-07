<?php

declare(strict_types=1);

namespace GenTree;

use RuntimeException;

final class ExternalHttp
{
    /** @return array{status: int, body: string} */
    public static function request(
        string $url,
        int $timeout,
        array $headers,
        ?array $body = null,
        int $maxBytes = 1048576,
    ): array {
        $result = '';
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'GenTree/1.0 (https://github.com/spark108/GenTree)',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$result, $maxBytes): int {
                if (strlen($result) + strlen($chunk) > $maxBytes) return 0;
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
        if (curl_exec($curl) === false) {
            if (curl_errno($curl) === CURLE_OPERATION_TIMEDOUT) {
                throw new RuntimeException('Превышено время ожидания ответа внешнего сервиса.');
            }
            throw new RuntimeException('Не удалось получить ответ внешнего сервиса.');
        }

        return ['status' => (int) curl_getinfo($curl, CURLINFO_HTTP_CODE), 'body' => $result];
    }
}
