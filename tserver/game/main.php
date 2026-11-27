<?php

use App\World;
use Shared\Protocol\MsgId;
use TSF\Gateway\Gateway;
use TSF\Gateway\RateLimiter;
use TSF\Gateway\SessionManager;
use TSF\Gateway\TokenAuth;
use TSF\Kernel\AppConfig;
use TSF\Kernel\Bootstrap;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;
use TSF\Protocol\Msg;
use TSF\Protocol\ProtocolStack;
use TSF\Transport\Server;
use TSF\Transport\ServerFactory;

/**
 * game：WS 游戏服（:3201）。
 *
 * 传输 = TSF 原生 WS + 8 字节帧头 + JSON 载荷（没有自研编解码层）。
 * 鉴权 = login 服务用 `TokenAuth::sign()` 签的 HMAC 票，本进程 `resolve()` 验签。
 *
 * ## 为什么不用框架内置的 LOGIN 帧
 *
 * `Gateway::handleLogin()` 是 private，且成功只回 `LOGIN_OK(2)`（body 是 uid），
 * 没有钩子能紧跟着发客户端要的 welcome 载荷（心跳间隔 / 服务端时间）。
 * 所以这里自己实现 AUTH：`server.auth.require = false`，由 `AUTH_REQ` 完成
 * 「验票 → 绑会话 → 顶号 → 回 AUTH_OK」。
 *
 * **代价**：业务 handler 必须自己判 `$uid > 0`。新增业务帧时第一条语句就是
 * `if ($uid <= 0) { $gw->send($fd, Msg::ERR, ["message" => "未登录"]); return; }`
 */
function main(): void
{
    $base = __DIR__;
    Bootstrap::boot($base, "app");
    Bootstrap::ensureDirs([$base . "/var/log"]);

    $cfg = AppConfig::load();
    $proto = buildProtocol($cfg);
    $server = buildServer($cfg, $proto);

    $sessions = new SessionManager($cfg->heartbeatSec);
    $auth = new TokenAuth($cfg->authTokens, $cfg->authSecret);
    $limiter = new RateLimiter($cfg->ratePerSec, $cfg->rateBurst);

    $codec = null;
    if ($proto->payloadName() !== "raw") {
        $codec = $proto->payload();
    }

    $gw = new Gateway(
        $server,
        $sessions,
        $auth,
        $limiter,
        $cfg->heartbeatSec,
        1000,
        $cfg->requireAuth,
        $codec
    );
    $gw->setSendFailLimit($cfg->sendFailLimit);

    registerHandlers($gw, $server, $sessions, $auth);
    World::setGateway($gw);
    $gw->onDisconnect(function (int $fd, int $uid): void {
        World::disconnect($fd);
        Logger::info("conn closed", ["fd" => $fd, "uid" => $uid]);
    });

    $gw->boot();

    // 世界节拍：100ms 一拍（在场广播）。放在 workerStart 里 —— Service/定时器要在 worker 内才跑得起来。
    $server->onWorkerStart(function (int $workerId): void {
        \Swoole\Timer::tick(100, function (int $timerId): void {
            World::tick();
        });
        Logger::info("game worker started", ["worker" => $workerId]);
    });
    Logger::info("game ready", [
        "host" => $cfg->host,
        "port" => $cfg->port,
        "transport" => $cfg->transport,
        "frame" => $proto->frameName(),
        "payload" => $proto->payloadName(),
        "heartbeat_sec" => $cfg->heartbeatSec,
    ]);
    $server->start();
}

function buildProtocol(AppConfig $cfg): ProtocolStack
{
    return ProtocolStack::fromConfig($cfg->frameName, $cfg->payloadName);
}

function buildServer(AppConfig $cfg, ProtocolStack $proto): Server
{
    $opts = $cfg->serverOpts();
    // WS 单条消息上限：world 帧会带 monsters[] / drops[]，默认 1MB 不够
    $opts["max_frame"] = Config::getInt("server.max_frame", 4194304);
    return ServerFactory::make($cfg->transport, $cfg->host, $cfg->port, $proto->frame(), $opts);
}

function registerHandlers(Gateway $gw, Server $server, SessionManager $sessions, TokenAuth $auth): void
{
    // ---- 握手：验票 → 绑会话 → 顶号 → 回 AUTH_OK ----
    $gw->on(MsgId::AUTH_REQ, function (int $fd, int $uid, string|array|object $data) use ($gw, $server, $sessions, $auth): void {
        $token = "";
        if (is_array($data)) {
            $token = (string) ($data["token"] ?? "");
        }
        if ($token === "") {
            $gw->send($fd, MsgId::AUTH_OK, ["ok" => false, "message" => "缺少入场凭据"]);
            return;
        }
        $resolved = $auth->resolve($token);
        if ($resolved === 0) {
            $gw->send($fd, MsgId::AUTH_OK, ["ok" => false, "message" => "凭据无效或已过期"]);
            return;
        }

        $oldFd = $sessions->bind($fd, $resolved, $token, time());
        if ($oldFd !== 0 && $oldFd !== $fd) {
            $gw->send($oldFd, Msg::KICKED, ["message" => "账号在别处登录"]);
            $server->close($oldFd);
            Logger::info("kick old session", ["uid" => $resolved, "oldFd" => $oldFd, "newFd" => $fd]);
        }

        $gw->send($fd, MsgId::AUTH_OK, [
            "ok" => true,
            "userId" => $resolved,
            "username" => "",
            "heartbeatMs" => 25000,
            "serverTime" => nowMs(),
        ]);
        Logger::info("auth ok", ["uid" => $resolved, "fd" => $fd]);
    });

    // ---- 心跳：客户端带自己的时间戳，回包带服务端时间（保留 RTT 与时钟校准）----
    $gw->on(MsgId::HEARTBEAT_REQ, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        $t = 0;
        if (is_array($data)) {
            $t = (int) ($data["t"] ?? 0);
        }
        $gw->send($fd, MsgId::HEARTBEAT_ACK, ["t" => $t, "serverTime" => nowMs()]);
    });

    // ---- 世界与在场（P3）----
    $gw->on(MsgId::WORLD_JOIN, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        if ($uid <= 0) {
            $gw->send($fd, Msg::ERR, ["message" => "未登录"]);
            return;
        }
        $mapId = "";
        if (is_array($data)) {
            $mapId = (string) ($data["mapId"] ?? "");
        }
        if ($mapId === "") {
            $gw->send($fd, Msg::ERR, ["message" => "缺少 mapId"]);
            return;
        }
        World::join($fd, $uid, $mapId);
    });

    // 位置上报（4Hz）：只更新状态，广播交给 100ms tick
    $gw->on(MsgId::POS, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        if ($uid <= 0 || !is_array($data)) {
            return;
        }
        World::move(
            $fd,
            (string) ($data["mapId"] ?? ""),
            (int) ($data["x"] ?? 0),
            (int) ($data["y"] ?? 0),
            (bool) ($data["moving"] ?? false)
        );
    });

    // ---- 战斗（P4 第一刀）：CAST → 服务端结算 → SETTLE ----
    $gw->on(MsgId::CAST, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        if (!is_array($data)) {
            return;
        }
        \App\Combat::cast($fd, $uid, $data);
    });

    // ---- 拾取：PICK → 入包（服务端算落点）→ PICKED + DROP_REMOVE ----
    $gw->on(MsgId::PICK, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        if (!is_array($data)) {
            return;
        }
        \App\Drop::pick($fd, $uid, (string) ($data["dropId"] ?? ""));
    });

    // ---- 连通性自检（开发期用）----
    $gw->on(MsgId::ECHO_REQ, function (int $fd, int $uid, string|array|object $data) use ($gw): void {
        if ($uid <= 0) {
            $gw->send($fd, Msg::ERR, ["message" => "未登录"]);
            return;
        }
        $text = "";
        if (is_array($data)) {
            $text = (string) ($data["text"] ?? "");
        }
        $gw->send($fd, MsgId::ECHO_RESP, ["uid" => $uid, "text" => $text]);
    });
}

function nowMs(): int
{
    return (int) (microtime(true) * 1000.0);
}
