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
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, self::FLAGS);
    }

    /** @param array<string, mixed> $extra */
    public static function error(int $status, string $error, ?string $message = null, array $extra = []): void
    {
        $body = ['error' => $error] + ($message !== null ? ['message' => $message] : []) + $extra;
        self::send($body, $status);
    }

    /** İsteğin içerik türü (parametresiz, küçük harf). */
    public static function contentType(): string
    {
        return strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    }

    /** Ham istek gövdesi; boşsa ya da sınırı aşıyorsa null. */
    public static function raw(int $maxBytes): ?string
    {
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        return $raw === false || $raw === '' || strlen($raw) > $maxBytes ? null : $raw;
    }

    /**
     * İstek gövdesini JSON nesnesi olarak okur. Boş, bozuk ya da çok büyük gövdede null döner.
     * Yalnız JSON türleri kabul edilir: bunlar başka bir siteden basit form isteğiyle gönderilemez,
     * tarayıcı önce CORS ön isteği yapar ve sunucu buna izin vermez.
     *
     * @param list<string> $types
     * @return array<string, mixed>|null
     */
    public static function body(int $maxBytes = 1_000_000, array $types = ['application/json'], int $depth = 64): ?array
    {
        if (!in_array(self::contentType(), $types, true)) {
            return null;
        }
        $raw = self::raw($maxBytes);
        if ($raw === null) {
            return null;
        }
        try {
            $data = json_decode($raw, true, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) && !array_is_list($data) ? $data : null;
    }
}
