/**
 * 业务消息号（**唯一来源：tserver/shared/src/Protocol/MsgId.php**）。
 *
 * 与 PHP 侧逐值镜像，由 `tserver/tools/protocol-diff.mjs` 比对；改这里必须同时改 PHP。
 *
 * 帧格式是 TSF 原生 8 字节头 + JSON 载荷，消息号在头里，
 * 载荷只放业务字段 —— 不再有 `{type, data}` 这种字符串信封。
 */
export const MsgId = {
  // 框架系统号
  LOGIN: 1,
  LOGIN_OK: 2,
  LOGIN_FAIL: 3,
  KICKED: 4,
  ERR: 400,
  TOO_FAST: 429,

  // 会话
  AUTH_REQ: 1001,
  AUTH_OK: 1002,
  HEARTBEAT_REQ: 1003,
  HEARTBEAT_ACK: 1004,
  ECHO_REQ: 1005,
  ECHO_RESP: 1006,

  // 世界 / 地图
  WORLD_JOIN: 2001,
  WORLD: 2002,
  MAP_ENTER: 2003,
  MAP_ENTER_RESULT: 2004,
  CHANGE_CHANNEL: 2005,
  CHANGE_CHANNEL_RESULT: 2006,
  INSTANCE_ENTER: 2007,
  INSTANCE_ENTER_RESULT: 2008,
  INSTANCE_CLOSING: 2009,
  WORLD_RELOAD: 2010,

  // 同步 / AOI
  POS: 3001,
  PLAYERS: 3002,
  MONSTER_AI: 3003,
  ENTITY_ENTER: 3004,
  ENTITY_LEAVE: 3005,
  POS_CORRECT: 3006,
  PATH_FIND: 3007,
  PATH: 3008,
  STATUSES: 3009,

  // 战斗
  CAST: 4001,
  SETTLE: 4002,
  TARGETS_RESET: 4003,

  // 掉落
  PICK: 5001,
  PICKED: 5002,
  DROP_SPAWN: 5003,
  DROP_REMOVE: 5004,
  DROP_NOTICE: 5005,

  // 社交 / 成长
  CHAT: 6001,
  QUEST: 6002,
  PARTY: 6003,
  PARTY_INVITE: 6004,
  EXP_GAIN: 6005,

  // 角色 / 运维
  ROLE_UPDATE: 7001,
  ZONE_MAINTENANCE: 7002,
  ZONE_MERGED: 7003,
} as const;

export type MsgIdValue = (typeof MsgId)[keyof typeof MsgId];
