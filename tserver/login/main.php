<?php

use Shared\Infra\Auth\Jwt;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Gateway\TokenAuth;
use TSF\Http\Middleware\CorsMiddleware;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Kernel\Bootstrap;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * login：HTTP 登录/角色服（:3200）。
 *
 * 职责边界（与游戏服严格分开）：
 *   - 账号鉴权、角色 CRUD、区服、配置快照下发
 *   - 签发 WS 入场票（`TokenAuth::sign`，与 game 共 secret）
 *   - **不持有任何玩法状态**（怪物 / 掉落 / 在场都在 game 进程）
 *
 * 玩家侧接口路径前缀统一 `/api`：客户端 baseUrl 就是这么拼的，
 * 生产由 nginx 按前缀分流，开发直连 3200。
 */
function main(): void
{
    $base = __DIR__;
    Bootstrap::boot($base, "app");
    Bootstrap::ensureDirs([$base . "/var/log"]);

    // ---- CLI 模式（AOT 下没有 argv 便利，用环境变量区分）----
    //   OLUA_MIGRATE=1      ./login   → 跑迁移后退出
    //   OLUA_MIGRATE=status ./login   → 只看迁移状态
    $cli = getenv("OLUA_MIGRATE");
    if ($cli === "1") {
        Bootstrap::exitWith(\Shared\Infra\Db\Migrate::run($base));
        return;
    }
    if ($cli === "status") {
        Bootstrap::exitWith(\Shared\Infra\Db\Migrate::status($base));
        return;
    }

    $secret = Config::getString("login.secret", "");
    $ticketTtl = Config::getInt("login.token_ttl", 30);
    $gateway = Config::getString("login.gateway", "");
    $ticketAuth = new TokenAuth([], $secret);

    $app = new HttpServer(
        Config::getString("login.host", "0.0.0.0"),
        Config::getInt("login.port", 3200)
    );

    // CORS：预检请求不带 Authorization，必须排在鉴权之前
    $cors = new CorsMiddleware("*");
    $app->use($cors);
    $app->after(function (Response $r) use ($cors): Response {
        return $cors->decorate($r);
    });

    // ---- 存活检查 ----
    $app->get("/api/health", function (Request $req): Response {
        return Envelope::ok(["ok" => true, "service" => "login"]);
    });

    // ---- 账号 / 区服 / 角色 / 配置快照（真实库）----
    \App\Handlers\Auth::register($app);
    \App\Handlers\Zone::register($app);
    \App\Handlers\Role::register($app);
    \App\Handlers\GameConfig::register($app);

    // ---- 取 WS 入场票（需玩家 JWT）----
    $app->post("/api/realtime/ticket", function (Request $req) use ($secret, $ticketTtl, $gateway, $ticketAuth): Response {
        // 注意：`Request::bearerToken()` 已经剥过 `Bearer ` 前缀，不要再走 fromBearer
        $claims = Jwt::verify($req->bearerToken(), $secret);
        if ($claims === []) {
            return Envelope::fail(40100, "未登录或登录已过期", 401);
        }
        if (($claims["aud"] ?? "") !== "player") {
            return Envelope::fail(40102, "令牌类型不匹配", 401);
        }
        // 网关身份是 int（`accounts.num_id`），不是账号 UUID —— 见 003 迁移的说明
        $uid = (int) ($claims["num"] ?? 0);
        if ($uid <= 0) {
            return Envelope::fail(40103, "令牌缺少网关身份", 401);
        }
        $ticket = $ticketAuth->sign($uid, $ticketTtl);
        if ($ticket === "") {
            return Envelope::fail(50001, "服务端未配置签名密钥", 500);
        }
        return Envelope::ok([
            "token" => $ticket,
            "expiresIn" => $ticketTtl,
            "gateway" => $gateway,
            "uid" => $uid,
        ]);
    });

    $app->run();
}
