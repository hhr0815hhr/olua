<?php

namespace App\Handlers;

use Shared\Infra\Auth\Jwt;
use Shared\Infra\Auth\Password;
use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\ZoneRepo;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * 账号路由：注册 / 登录 / 我 / 登出。
 *
 * 业务码沿用参考端口径（`biz-code.ts`），客户端按码分支、按 message 展示：
 *   10001 账号已存在 / 10003 账号或密码错误 / 10004 账号已封禁
 *   40000 参数不合法 / 40100 未登录 / 40103 令牌已作废
 *
 * 令牌是 HS256 JWT，载荷带 `tv`（token_version）：登出后旧令牌立即失效，
 * 每次请求回查库比对（与参考端 AuthGuard 同一做法）。
 */
final class Auth
{
    public static function register(HttpServer $app): void
    {
        $app->post("/api/auth/register", function (Request $req): Response {
            $body = $req->json();
            $username = trim((string) ($body["username"] ?? ""));
            $password = (string) ($body["password"] ?? "");

            if (preg_match('/^[A-Za-z0-9_]{3,20}$/', $username) !== 1) {
                return Envelope::fail(40000, "账号需为 3~20 位字母、数字或下划线", 400);
            }
            if (strlen($password) < 6 || strlen($password) > 32) {
                return Envelope::fail(40000, "密码长度需为 6~32 位", 400);
            }

            $db = DbFactory::make();
            $accounts = new AccountRepo($db);
            if ($accounts->existsUsername($username)) {
                return Envelope::fail(10001, "该账号已被注册", 409);
            }

            // 注册不选服（#957）：落在第一个 open 区，玩家真正选服走 POST /zones/select
            $zoneId = (new ZoneRepo($db))->defaultZoneId();
            $id = $accounts->create($username, Password::hash($password), $zoneId);
            $row = $accounts->byId($id);
            Logger::info("register", ["id" => $id, "username" => $username]);
            return Envelope::ok(self::tokenPayload($row));
        });

        $app->post("/api/auth/login", function (Request $req): Response {
            $body = $req->json();
            $username = trim((string) ($body["username"] ?? ""));
            $password = (string) ($body["password"] ?? "");
            if ($username === "" || $password === "") {
                // 格式不对也统一回「账号或密码错误」：不暴露账号是否存在
                return Envelope::fail(10003, "账号或密码错误", 401);
            }

            $db = DbFactory::make();
            $accounts = new AccountRepo($db);
            $row = $accounts->byUsername($username);
            if (count($row) === 0 || !Password::verify($password, (string) $row["password"])) {
                return Envelope::fail(10003, "账号或密码错误", 401);
            }

            $status = (string) $row["status"];
            $banUntil = (int) ($row["ban_until"] ?? 0);
            if ($status === "disabled") {
                // 临时封禁到期：扫回 active 再放行（不依赖定时任务）
                if ($banUntil > 0 && $banUntil <= time() * 1000) {
                    $accounts->reviveIfBanExpired((string) $row["id"], $banUntil);
                    $row = $accounts->byId((string) $row["id"]);
                } else {
                    $reason = (string) ($row["ban_reason"] ?? "");
                    return Envelope::fail(10004, $reason !== "" ? "账号已被封禁：" . $reason : "账号已被封禁", 403);
                }
            }

            $accounts->touchLogin((string) $row["id"]);
            $fresh = $accounts->byId((string) $row["id"]);
            Logger::info("login", ["id" => $fresh["id"] ?? "", "username" => $username]);
            return Envelope::ok(self::tokenPayload($fresh));
        });

        $app->get("/api/auth/me", function (Request $req): Response {
            $account = self::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            return Envelope::ok(self::accountDto($account));
        });

        $app->post("/api/auth/logout", function (Request $req): Response {
            $account = self::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            (new AccountRepo(DbFactory::make()))->bumpTokenVersion((string) $account["id"]);
            return Envelope::ok(["ok" => true]);
        });
    }

    /**
     * 校验 Bearer 令牌并回查 token_version。
     *
     * @return array 账号行；任何一步不过都返回空数组（调用方统一回 40100/40103）
     */
    public static function authedAccount(Request $req): array
    {
        $secret = Config::getString("login.secret", "");
        $claims = Jwt::verify($req->bearerToken(), $secret);
        if (count($claims) === 0) {
            return [];
        }
        if (($claims["aud"] ?? "") !== "player") {
            return [];
        }
        $uid = (string) ($claims["sub"] ?? "");
        if ($uid === "") {
            return [];
        }
        $db = DbFactory::make();
        $row = (new AccountRepo($db))->byId($uid);
        if (count($row) === 0) {
            return [];
        }
        // token_version 不一致 = 已被登出/重置，旧令牌作废
        if ((int) ($claims["tv"] ?? 0) !== (int) ($row["token_version"] ?? 0)) {
            return [];
        }
        return $row;
    }

    /** @return array{token: string, expiresIn: string, account: array} */
    private static function tokenPayload(array $row): array
    {
        $secret = Config::getString("login.secret", "");
        $ttl = Config::getInt("login.jwt_ttl", 7200);
        $now = time();
        $token = Jwt::sign([
            "sub" => (string) ($row["id"] ?? ""),
            // 网关身份（int）：WS 的会话/踢号只认整数，见 003_accounts_num_id 迁移
            "num" => (int) ($row["num_id"] ?? 0),
            "name" => (string) ($row["username"] ?? ""),
            "aud" => "player",
            "tv" => (int) ($row["token_version"] ?? 0),
            "iat" => $now,
            "exp" => $now + $ttl,
        ], $secret);
        return [
            "token" => $token,
            "expiresIn" => Config::getString("login.jwt_expires_label", "7200s"),
            "account" => self::accountDto($row),
        ];
    }

    /** 对外账号视图（**不含**口令摘要），字段对齐参考端 AccountDto */
    public static function accountDto(array $row): array
    {
        return [
            "id" => (string) ($row["id"] ?? ""),
            "username" => (string) ($row["username"] ?? ""),
            "status" => (string) ($row["status"] ?? "active"),
            "banReason" => self::nullableString($row["ban_reason"] ?? null),
            "banUntil" => self::nullableInt($row["ban_until"] ?? null),
            "bannedBy" => self::nullableString($row["banned_by"] ?? null),
            "bannedAt" => self::nullableInt($row["banned_at"] ?? null),
            "onlineRoleId" => self::nullableString($row["online_role_id"] ?? null),
            "createdAt" => (int) ($row["created_at"] ?? 0),
            "updatedAt" => (int) ($row["updated_at"] ?? 0),
            "lastLoginAt" => self::nullableInt($row["last_login_at"] ?? null),
        ];
    }

    private static function nullableString($v): ?string
    {
        if ($v === null || $v === "") {
            return $v === "" ? "" : null;
        }
        return (string) $v;
    }

    private static function nullableInt($v): ?int
    {
        if ($v === null || $v === "") {
            return null;
        }
        return (int) $v;
    }
}
