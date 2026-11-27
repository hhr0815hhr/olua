<?php

namespace Shared\Infra\Auth;

/**
 * 口令摘要：PBKDF2-HMAC-SHA256。
 *
 * 为什么不沿用参考端的 `scrypt$salt$hash`：PHP 没有内置 scrypt，AOT 下也没法引
 * 第三方实现。而 tserver 是**独立库**（账号不互通），不需要兼容旧摘要格式，
 * 所以选一个 PHP 内核就有的算法：`hash_pbkdf2`（已在目标运行时确认存在）。
 *
 * 存储格式：`pbkdf2$<迭代次数>$<saltHex>$<hashHex>`
 * 迭代次数写在串里 —— 将来调强度时旧账号仍能验通（按各自的轮数验）。
 */
final class Password
{
    private const ALGORITHM = "pbkdf2";
    private const ITERATIONS = 100000;
    private const SALT_BYTES = 16;
    private const KEY_BYTES = 32;

    public static function hash(string $plain): string
    {
        $salt = bin2hex(random_bytes(self::SALT_BYTES));
        $digest = hash_pbkdf2("sha256", $plain, $salt, self::ITERATIONS, self::KEY_BYTES, false);
        return self::ALGORITHM . "$" . self::ITERATIONS . "$" . $salt . "$" . $digest;
    }

    /** 校验失败一律 false（不抛异常，也不区分「格式错」与「密码错」） */
    public static function verify(string $plain, string $stored): bool
    {
        $parts = explode("$", $stored);
        if (count($parts) !== 4 || $parts[0] !== self::ALGORITHM) {
            return false;
        }
        $iterations = (int) $parts[1];
        if ($iterations <= 0 || $parts[2] === "" || $parts[3] === "") {
            return false;
        }
        $digest = hash_pbkdf2("sha256", $plain, $parts[2], $iterations, self::KEY_BYTES, false);
        return hash_equals($parts[3], $digest);
    }
}
