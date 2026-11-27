<?php

namespace Shared\Infra\Db;

/**
 * 主键生成：UUID v4（与参考端的账号 / 角色 id 同形）。
 *
 * 不用 MySQL 的 `UUID()`：那要多一次往返，而且 id 得在插入前就知道（要给角色行引用）。
 */
final class Ids
{
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant RFC 4122
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . "-" . substr($hex, 8, 4) . "-" . substr($hex, 12, 4)
            . "-" . substr($hex, 16, 4) . "-" . substr($hex, 20, 12);
    }
}
