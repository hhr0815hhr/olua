<?php

namespace App\Handlers;

use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\ZoneRepo;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Http\Request;
use TSF\Http\Response;

/**
 * 区服路由：列表 + 切换当前浏览区。
 *
 * 口径（沿用参考端 #957/#961）：
 *   - **账号只是身份，角色才属于区**；`accounts.active_zone_id` 只是「当前浏览区」
 *   - 列表是公共接口（登录页没有令牌也要能拉），所以不鉴权
 *   - 切换要鉴权，且不发 `zoneId` 之外的任何东西（区由服务端写回账号）
 */
final class Zone
{
    public static function register(HttpServer $app): void
    {
        $app->get("/api/zones", function (Request $req): Response {
            $db = DbFactory::make();
            $rows = (new ZoneRepo($db))->listAlive();
            $out = [];
            foreach ($rows as $row) {
                $out[] = self::zoneDto($row);
            }
            return Envelope::ok($out);
        });

        $app->post("/api/zones/select", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }

            $body = $req->json();
            $zoneId = (int) ($body["zoneId"] ?? 0);
            if ($zoneId <= 0) {
                return Envelope::fail(40000, "缺少 zoneId", 400);
            }

            $db = DbFactory::make();
            $zones = new ZoneRepo($db);
            $zone = $zones->byId($zoneId);
            if (count($zone) === 0 || ($zone["merged_into"] ?? null) !== null) {
                return Envelope::fail(40400, "区服不存在", 404);
            }
            if ((string) ($zone["status"] ?? "") !== "open") {
                return Envelope::fail(40900, "该区服暂未开放", 409);
            }

            (new AccountRepo($db))->setActiveZone((string) $account["id"], $zoneId);
            return Envelope::ok(["zoneId" => $zoneId]);
        });
    }

    /** 区服对外视图（字段对齐客户端 Zone 类型：id / name / status / recommended / openedAt） */
    private static function zoneDto(array $row): array
    {
        return [
            "id" => (int) ($row["id"] ?? 0),
            "name" => (string) ($row["name"] ?? ""),
            "status" => (string) ($row["status"] ?? "open"),
            "recommended" => (int) ($row["recommended"] ?? 0) === 1,
            "sort" => (int) ($row["sort"] ?? 0),
            "openedAt" => isset($row["opened_at"]) && $row["opened_at"] !== null ? (int) $row["opened_at"] : null,
            "note" => (string) ($row["note"] ?? ""),
        ];
    }
}
