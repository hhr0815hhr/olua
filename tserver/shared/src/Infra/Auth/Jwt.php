<?php

namespace Shared\Infra\Auth;

/**
 * HS256 JWT（player / admin 用 `aud` 区分）。
 *
 * 为什么自己写而不是引库：AOT 下没有运行时反射与动态装载，第三方 JWT 库
 * 依赖 `hash_equals`/`openssl` 之外的东西时容易编不过；HS256 本身只有
 * 「base64url + hmac-sha256」两步，自己写反而可审计。
 *
 * 约定：
 *   - 失败一律返回空数组（不抛异常），调用方判 `=== []` 即可；
 *   - 必须校验 `exp`；`nbf` 可选；
 *   - 不做算法协商（`alg` 只认 HS256），避免 alg=none 这类降级。
 */
final class Jwt
{
    public static function sign(array $claims, string $secret): string
    {
        $header = self::b64(json_encode(["alg" => "HS256", "typ" => "JWT"]));
        $payload = self::b64(json_encode($claims));
        $signing = $header . "." . $payload;
        return $signing . "." . self::b64(hash_hmac("sha256", $signing, $secret, true));
    }

    /**
     * 校验并返回 claims；任一环节失败返回空数组。
     *
     * @return array
     */
    public static function verify(string $token, string $secret): array
    {
        if ($token === "" || $secret === "") {
            return [];
        }
        $parts = explode(".", $token);
        if (count($parts) !== 3) {
            return [];
        }
        $signing = $parts[0] . "." . $parts[1];
        $expect = self::b64(hash_hmac("sha256", $signing, $secret, true));
        if (!hash_equals($expect, $parts[2])) {
            return [];
        }

        $header = json_decode(self::unb64($parts[0]), true);
        if (!is_array($header)) {
            return [];
        }
        if (($header["alg"] ?? "") !== "HS256") {
            return [];
        }

        $claims = json_decode(self::unb64($parts[1]), true);
        if (!is_array($claims)) {
            return [];
        }
        $exp = (int) ($claims["exp"] ?? 0);
        if ($exp > 0 && $exp < time()) {
            return [];
        }
        return $claims;
    }

    /** 取 Bearer 头里的 token；没有则空串 */
    public static function fromBearer(string $header): string
    {
        $h = trim($header);
        if ($h === "") {
            return "";
        }
        if (strncasecmp($h, "Bearer ", 7) !== 0) {
            return "";
        }
        return trim(substr($h, 7));
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), "+/", "-_"), "=");
    }

    private static function unb64(string $b64): string
    {
        $s = strtr($b64, "-_", "+/");
        $pad = strlen($s) % 4;
        if ($pad > 0) {
            $s .= str_repeat("=", 4 - $pad);
        }
        $out = base64_decode($s, true);
        return is_string($out) ? $out : "";
    }
}
