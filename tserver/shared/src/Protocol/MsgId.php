<?php

namespace Shared\Protocol;

/**
 * 业务消息号（**唯一来源**）。
 *
 * 区间约定：
 *   1–99     框架系统号（LOGIN / LOGIN_OK / LOGIN_FAIL / KICKED）
 *   400/429  框架错误
 *   1001–1999 会话
 *   2001–2999 世界 / 地图
 *   3001–3999 同步 / AOI
 *   4001–4999 战斗
 *   5001–5999 掉落
 *   6001–6999 社交 / 成长
 *   7001–7999 角色 / 运维
 *
 * 客户端镜像：`client/assets/ui/utils/net/MsgId.ts`，由 `tools/protocol-diff.mjs` 逐值比对。
 *
 * 注意：**帧格式是 TSF 原生 8 字节头 + JSON 载荷**，消息号在头里，
 * 载荷只放业务字段，不再重复带 `type` 字符串。
 */
final class MsgId
{
    // ---- 框架系统号（TSF\Protocol\Msg，勿复用）----
    public const LOGIN = 1;
    public const LOGIN_OK = 2;
    public const LOGIN_FAIL = 3;
    public const KICKED = 4;
    public const ERR = 400;
    public const TOO_FAST = 429;

    // ---- 会话 1001–1999 ----
    /** C→S  {token} 一次性入场票（由 login 服务签发） */
    public const AUTH_REQ = 1001;
    /** S→C  {ok, userId, username, heartbeatMs, serverTime, message} —— 握手成功即原 WELCOME */
    public const AUTH_OK = 1002;
    /** C→S  {t} 客户端毫秒时间戳 */
    public const HEARTBEAT_REQ = 1003;
    /** S→C  {t, serverTime} */
    public const HEARTBEAT_ACK = 1004;
    /** C→S  {text} 开发期连通性自检 */
    public const ECHO_REQ = 1005;
    /** S→C  {uid, text} */
    public const ECHO_RESP = 1006;

    // ---- 世界 / 地图 2001–2999 ----
    public const WORLD_JOIN = 2001;
    public const WORLD = 2002;
    public const MAP_ENTER = 2003;
    public const MAP_ENTER_RESULT = 2004;
    public const CHANGE_CHANNEL = 2005;
    public const CHANGE_CHANNEL_RESULT = 2006;
    public const INSTANCE_ENTER = 2007;
    public const INSTANCE_ENTER_RESULT = 2008;
    public const INSTANCE_CLOSING = 2009;
    public const WORLD_RELOAD = 2010;

    // ---- 同步 / AOI 3001–3999 ----
    public const POS = 3001;
    public const PLAYERS = 3002;
    public const MONSTER_AI = 3003;
    public const ENTITY_ENTER = 3004;
    public const ENTITY_LEAVE = 3005;
    public const POS_CORRECT = 3006;
    public const PATH_FIND = 3007;
    public const PATH = 3008;
    public const STATUSES = 3009;

    // ---- 战斗 4001–4999 ----
    public const CAST = 4001;
    public const SETTLE = 4002;
    public const TARGETS_RESET = 4003;

    // ---- 掉落 5001–5999 ----
    public const PICK = 5001;
    public const PICKED = 5002;
    public const DROP_SPAWN = 5003;
    public const DROP_REMOVE = 5004;
    public const DROP_NOTICE = 5005;

    // ---- 社交 / 成长 6001–6999 ----
    public const CHAT = 6001;
    public const QUEST = 6002;
    public const PARTY = 6003;
    public const PARTY_INVITE = 6004;
    public const EXP_GAIN = 6005;

    // ---- 角色 / 运维 7001–7999 ----
    public const ROLE_UPDATE = 7001;
    public const ZONE_MAINTENANCE = 7002;
    public const ZONE_MERGED = 7003;
}
