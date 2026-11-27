<?php

namespace App\Handlers;

use Shared\Infra\Config\Snapshot;
use Shared\Infra\Db\DbFactory;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Kernel\Logger;

/**
 * 玩家侧配置路由：32 段快照 + 版本 + 音效 + 3 个几何接口。
 *
 * 快照**按 config_version 缓存**：客户端进游戏只拉一次，但同一进程里可能连着几个人；
 * 版本没变就复用同一份数组，避免每次都把 1 万行 equipment_variants 重新拼一遍。
 * （缓存的是数组而不是 JSON 字符串 —— `Envelope` 还要再包一层信封，存字符串会被二次编码。）
 */
final class GameConfig
{
    /** @var array{version: int, data: array}|null */
    private static ?array $cache = null;

    public static function register(HttpServer $app): void
    {
        $app->get("/api/game-config/version", function (Request $req): Response {
            // 只读一个 meta 值，别顺手 build 整份快照（客户端会轮询这个接口）
            return Envelope::ok(["version" => self::version()]);
        });

        $app->get("/api/game-config", function (Request $req): Response {
            return Envelope::ok(self::snapshot());
        });

        // 音效：公开接口（登录场景要播背景音，那时还没有令牌）
        $app->get("/api/game-config/audio", function (Request $req): Response {
            $data = self::snapshot();
            return Envelope::ok($data["audio"]);
        });

        $app->get("/api/game-config/equip-align", function (Request $req): Response {
            $db = DbFactory::make();
            return Envelope::ok(self::rowsAsCamel($db->select("SELECT * FROM equip_aligns")));
        });

        $app->get("/api/game-config/equip-in-align", function (Request $req): Response {
            $db = DbFactory::make();
            return Envelope::ok(self::rowsAsCamel($db->select("SELECT * FROM equip_in_aligns")));
        });

        $app->get("/api/game-config/equipment-appearance", function (Request $req): Response {
            $data = self::snapshot();
            return Envelope::ok($data["equipmentAppearance"]);
        });
    }

    /** 当前配置版本（管理端每写一次 +1；0 = 从没改过） */
    public static function version(): int
    {
        return self::builder()->version();
    }

    /** @return array 32 段快照（按版本缓存） */
    private static function snapshot(): array
    {
        $version = self::version();
        $hit = self::$cache;
        if ($hit !== null && $hit["version"] === $version) {
            return $hit["data"];
        }
        $started = microtime(true);
        $data = self::builder()->build();
        $ms = (int) ((microtime(true) - $started) * 1000.0);
        Logger::info("snapshot built", ["version" => $version, "ms" => $ms, "sections" => count($data)]);
        self::$cache = ["version" => $version, "data" => $data];
        return $data;
    }

    private static function builder(): Snapshot
    {
        return new Snapshot(DbFactory::make());
    }

    /** 几何表：通用 camel 化（这些表的列名与客户端字段名一一对应） */
    private static function rowsAsCamel(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $item = [];
            foreach ($row as $col => $value) {
                $item[Snapshot::camel((string) $col)] = $value;
            }
            $out[] = $item;
        }
        return $out;
    }
}
