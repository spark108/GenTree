<?php

declare(strict_types=1);

namespace Alathea\Client;

use RuntimeException;

final class AlatheaAuthClient
{
    private const AUTH_BASE_URL = 'https://auth.godish.ru';

    public function __construct(
        private string $clientId,
        private string $redirectUri,
        private ?string $clientSecret = null
    ) {
    }

    public function authorizationUrl(?string $state = null, string $scope = 'openid profile email', bool $popup = false): string
    {
        $params = [
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => $scope,
            'state' => $state ?? self::generateState(),
        ];

        if ($popup) {
            $params['popup'] = '1';
        }

        return self::AUTH_BASE_URL . '/authorize?' . http_build_query($params);
    }

    public static function generateState(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function exchangeCode(string $code): array
    {
        if ($this->clientSecret === null || $this->clientSecret === '') {
            throw new RuntimeException('Client secret is required to exchange authorization code.');
        }

        return $this->request('POST', self::AUTH_BASE_URL . '/token', [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
        ]));
    }

    public function userinfo(string $accessToken): array
    {
        return $this->request('GET', self::AUTH_BASE_URL . '/userinfo', [
            'Authorization: Bearer ' . $accessToken,
        ]);
    }

    public static function rememberState(string $state, string $sessionKey = 'alathea_oauth_state'): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $_SESSION[$sessionKey] = $state;
    }

    public static function validateState(?string $state, string $sessionKey = 'alathea_oauth_state'): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $expected = $_SESSION[$sessionKey] ?? null;
        unset($_SESSION[$sessionKey]);

        return is_string($state) && is_string($expected) && hash_equals($expected, $state);
    }

    private function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (function_exists('curl_init')) {
            $response = $this->curlRequest($method, $url, $headers, $body);
        } else {
            $response = $this->streamRequest($method, $url, $headers, $body);
        }

        $payload = json_decode($response['body'], true);
        if (!is_array($payload)) {
            throw new RuntimeException('Invalid JSON response from auth server.');
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $message = $payload['error_description'] ?? $payload['error'] ?? 'Auth server request failed.';
            throw new RuntimeException((string) $message, $response['status']);
        }

        return $payload;
    }

    private function curlRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize cURL.');
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
        ]);

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $bodyText = curl_exec($handle);
        if ($bodyText === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException($error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return ['status' => $status, 'body' => $bodyText];
    }

    private function streamRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);

        $bodyText = file_get_contents($url, false, $context);
        if ($bodyText === false) {
            throw new RuntimeException('Unable to connect to auth server.');
        }

        $status = 0;
        foreach (($http_response_header ?? []) as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $matches)) {
                $status = (int) $matches[1];
                break;
            }
        }

        return ['status' => $status, 'body' => $bodyText];
    }
}
