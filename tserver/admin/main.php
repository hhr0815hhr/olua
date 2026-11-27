<?php

use Shared\Infra\Auth\Jwt;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Http\Middleware\CorsMiddleware;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Kernel\Bootstrap;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * admin：HTTP 管理端（:3202）。
 *
 * 第一阶段只提供：健康检查 + 管理员令牌签发（`aud = admin`）。
 * 配置 CRUD / 账号角色 / 区服在 P6 接入（届时补 `X-Zone-Id` 中间件）。
 *
 * 与 login 分开的理由：管理端是低频但**写配置**的面，改一行配置会触发
 * `config_version` 自增、让 game 在 10s 内重装内存镜像；把它和玩家登录
 * 混在一个进程里，一条慢查询会连带玩家登不上。
 */
function main(): void
{
    $base = __DIR__;
    Bootstrap::boot($base, "app");
    Bootstrap::ensureDirs([$base . "/var/log"]);

    $secret = Config::getString("login.secret", "");
    $jwtTtl = Config::getInt("login.jwt_ttl", 7200);
    $devMode = Config::getBool("login.dev_mode", false);

    $app = new HttpServer(
        Config::getString("login.host", "0.0.0.0"),
        Config::getInt("login.port", 3202)
    );

    $cors = new CorsMiddleware("*");
    $app->use($cors);
    $app->after(function (Response $r) use ($cors): Response {
        return $cors->decorate($r);
    });

    $app->get("/api/admin/health", function (Request $req): Response {
        return Envelope::ok(["ok" => true, "service" => "admin"]);
    });

    // 开发期签发管理员令牌；接真库后改成 admins 表 + 权限点
    $app->post("/api/admin/auth/login", function (Request $req) use ($devMode, $secret, $jwtTtl): Response {
        if (!$devMode) {
            return Envelope::fail(30001, "开发登录未开启", 404);
        }
        $body = $req->json();
        $name = (string) ($body["username"] ?? "");
        if ($name === "") {
            return Envelope::fail(30002, "缺少 username", 400);
        }
        $now = time();
        $token = Jwt::sign([
            "sub" => 1,
            "name" => $name,
            "aud" => "admin",
            "role" => "SUPER",
            "iat" => $now,
            "exp" => $now + $jwtTtl,
        ], $secret);
        Logger::info("admin dev login", ["name" => $name]);
        return Envelope::ok([
            "token" => $token,
            "admin" => ["id" => 1, "username" => $name, "role" => "SUPER"],
        ]);
    });

    $app->run();
}
