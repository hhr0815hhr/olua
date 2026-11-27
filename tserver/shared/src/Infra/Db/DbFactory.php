<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;
use TSF\Kernel\Config;

/**
 * MySQL 连接工厂（三服务共用）。
 *
 * DSN 走配置 `db.dsn`（例：`mysql:host=host.docker.internal;port=3307;dbname=olua_ts;charset=utf8mb4`）。
 * 不做连接池：单 worker + 不开协程时，一个 PDO 连接就够，且事务边界最清楚。
 */
final class DbFactory
{
    private static ?Db $shared = null;

    public static function make(): Db
    {
        $existing = self::$shared;
        if ($existing !== null) {
            return $existing;
        }
        $dsn = Config::getString("db.dsn", "");
        if ($dsn === "") {
            throw new \RuntimeException("缺少 db.dsn 配置（config/tsf.json）");
        }
        $db = new Db($dsn, Config::getString("db.user", ""), Config::getString("db.pass", ""));
        // MySQL 默认的宽松模式会把截断/非法值静默改写；显式要求严格语义
        $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        self::$shared = $db;
        return $db;
    }
}
