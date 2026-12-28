<?php
declare(strict_types=1);

/** Format respons JSON konsisten: {success, message, data} atau {success:false, message, errors:{messages:[...]}}. */
final class ApiResponse
{
    public static function send(int $status, array $body, array $headers = []): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            foreach ($headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    public static function ok(string $message, $data = null, int $status = 200): void
    {
        self::send($status, ['success' => true, 'message' => $message, 'data' => ($data === null || $data === []) ? new stdClass() : $data]);
    }

    public static function error(string $message, int $status, array $messages = [], array $headers = []): void
    {
        self::send($status, ['success' => false, 'message' => $message, 'errors' => ['messages' => $messages ?: [$message]]], $headers);
    }
}
