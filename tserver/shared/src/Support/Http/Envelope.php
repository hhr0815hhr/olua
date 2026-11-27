<?php

namespace Shared\Support\Http;

use TSF\Http\Response;

/**
 * HTTP 统一信封：`{code, message, data, timestamp}`。
 *
 * 与 TSF 自带的 `TSF\Http\Response` 的差别：后者发 `{code, msg}`，
 * 而 olua 客户端（`HttpClient` / `ApiError`）读的是 `message` 与 `timestamp`。
 * 客户端不改，所以信封按客户端契约来。
 *
 * 语义：`code === 0` 成功；失败时 `data` **恒为 null**（客户端据此判空）。
 */
final class Envelope
{
    public static function ok(array|string|null $data = null): Response
    {
        return self::json(0, "ok", $data, 200);
    }

    public static function fail(int $code, string $message, int $status = 200): Response
    {
        return self::json($code, $message, null, $status);
    }

    public static function json(int $code, string $message, array|string|null $data, int $status): Response
    {
        $payload = [
            "code" => $code,
            "message" => $message,
            "data" => $data,
            "timestamp" => self::nowMs(),
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return new Response(
            $status,
            ["content-type" => "application/json; charset=utf-8"],
            is_string($body) ? $body : "{}"
        );
    }

    public static function nowMs(): int
    {
        return (int) (microtime(true) * 1000.0);
    }
}
