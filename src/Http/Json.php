<?php

declare(strict_types=1);

namespace Pafta\Http;

final class Json
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public static function send(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, self::FLAGS);
    }

    /** @param array<string, mixed> $extra */
    public static function error(int $status, string $error, ?string $message = null, array $extra = []): void
    {
        $body = ['error' => $error] + ($message !== null ? ['message' => $message] : []) + $extra;
        self::send($body, $status);
    }

    /**
     * İstek gövdesini JSON nesnesi olarak okur. Boş, bozuk ya da çok büyük gövdede null döner.
     *
     * @return array<string, mixed>|null
     */
    public static function body(int $maxBytes = 1_000_000): ?array
    {
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($type !== 'application/json') {
            return null; // yalnız JSON kabul edilir; başka türler basit form istekleriyle gönderilebilir
        }
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if ($raw === false || $raw === '' || strlen($raw) > $maxBytes) {
            return null;
        }
        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) && !array_is_list($data) ? $data : null;
    }
}
