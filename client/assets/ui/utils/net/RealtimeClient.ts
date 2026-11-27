import { networkConfig } from "../../../configs/network";
import { ApiRoutes } from "./ApiRoutes";
import { RealtimeApi } from "./Api";
import ApiError from "./ApiError";
import { REALTIME_CLOSE } from "./ApiCodes";
import { decodeFrame, encodeFrame } from "./Codec";
import CombatChannel from "./CombatChannel";
import { MsgId } from "./MsgId";
import NetDiagnostics from "./NetDiagnostics";
import ServerClock from "./ServerClock";
import Session from "./Session";

/**
 * 实时通道的客户端一半（对端：`tserver/game`，TSF 原生二进制帧）
 *
 * 职责仍是「把管子接上并养活着」：取票 → 建连 → 发 AUTH → **应用层**心跳 → 指数退避重连。
 * 通道上跑什么业务消息由 `CombatChannel` 解释，这里只按 msgId 转发。
 *
 * ## 帧格式（TSF 原生，唯一权威 `tsf/src/Protocol/Frame/HeaderFrame.php`）
 *
 * ```
 * | len(4B 大端, 含 8B 头) | msgId(2B 大端) | flags(1B) | reserved(1B) | body |
 * ```
 * WS 用**二进制**收发（`binaryType = "arraybuffer"`），载荷是 JSON。服务端文本帧不认。
 *
 * ## 握手为什么是「连上之后发 AUTH」而不是 URL 带票
 *
 * TSF 的 `WsServer` 只做纯传输（open 回调拿不到 query），票只能走业务帧。
 * 所以：`POST /realtime/ticket` 取票 → WS 建连 → 发 `AUTH_REQ{token}` → 收 `AUTH_OK`。
 * `AUTH_OK` 就是以前的 `welcome`：带 `heartbeatMs` / `serverTime` / `userId`。
 *
 * ## 两种「连不上」必须分开处理
 * 1. **令牌失效**（`401` / `40100` 系）—— 请求层已经把人送回登录场景了，重连没有意义：停。
 * 2. **票据过期 / 网络抖动** —— 票据只活几十秒，重连失败大多是因为它过期了；
 *    此时**只需重新取一张票**，绝不能把玩家踢回登录页。
 *
 * ## 被顶掉不抢回来
 * 服务端一个账号只留一条连接。被顶掉时对端先发 `KICKED(4)` 帧再关连接
 * （关闭码实测是 1006 —— 框架关连接不带 code），所以判据是**收到过 KICKED**，
 * 不能只靠 close 4000。
 */

/** 实时通道的连接状态 */
export enum RealtimeStatus {
  /** 未启动，或已主动停止 */
  Idle = "idle",
  /** 正在取票据 / 建连 / 退避等待中 */
  Connecting = "connecting",
  /** 已连上（收到过 AUTH_OK） */
  Connected = "connected",
  /** 掉线了 */
  Disconnected = "disconnected",
}

/**
 * 状态变化的说明
 *
 * 三个布尔各管一件事，接线方（ui/Game）据此决定提示哪一句。
 */
export interface RealtimeStatusChange {
  status: RealtimeStatus;
  /** 断开之后是否还会自动重连（false = 已放弃：被别处顶掉 / 令牌失效 / 主动停止） */
  willRetry: boolean;
  /** 进入 `Connected` 时：这次是「断线之后又连回来」（首次连上为 false） */
  reconnected: boolean;
  /** 进入 `Disconnected` 时：这次是「**本来连着**、刚掉」 */
  lost: boolean;
  /** 断开的说明（关闭码），只用于日志与排查 */
  reason?: string;
}

/** `WebSocket.OPEN` 的取值（协议固定为 1） */
const SOCKET_OPEN = 1;

/**
 * 实时通道的路径段
 *
 * 服务端把 WS 挂在取票据接口的同一段路径下（`REALTIME_PATH` 同时给 HTTP 路由与 WS
 * 升级路径用），所以这里从**生成的路由**去掉末段取到 —— 客户端不写第二份路径字面量
 * （`tools/audit-api-hardcode.cjs` 守着「路径只来自生成物」）。
 *
 * 注意：TSF 的 WS 服务不看路径（监听端口即收），保留这段是为了生产 nginx 能按前缀分流。
 */
export function realtimePath(): string {
  const ticketRoute = ApiRoutes.realtime.ticket;
  const cut = ticketRoute.lastIndexOf("/");
  return cut > 0 ? ticketRoute.slice(0, cut) : ticketRoute;
}

/**
 * 把 `configs/network.baseUrl` 换成 ws 形态的根地址
 *
 * `http→ws` / `https→wss`（换成 wss 是硬要求：https 页面里连 ws 会被浏览器直接拦掉）。
 * 线上 baseUrl 是**同源相对地址**（`/api`），这种形态没有协议与主机，得借当前页面的补上。
 */
function wsOriginOf(baseUrl: string): string {
  if (/^https:\/\//.test(baseUrl)) return baseUrl.replace(/^https:\/\//, "wss://");
  if (/^http:\/\//.test(baseUrl)) return baseUrl.replace(/^http:\/\//, "ws://");
  const scope = globalThis as unknown as { location?: { protocol?: string; host?: string } };
  const scheme = scope.location?.protocol === "https:" ? "wss:" : "ws:";
  return `${scheme}//${scope.location?.host ?? ""}${baseUrl}`;
}

/**
 * 拼一条完整的实时连接地址
 *
 * `realtimeBaseUrl` 非空（开发期）时直接用它：game 与 login 是不同端口/进程。
 * 为空（生产）时由 baseUrl 推导，走 nginx 同源分流。
 *
 * `shard`（按区分片）：非 0 时拼进路径（`s<号>`），nginx 按这段前缀分流到对应进程。
 * **0 不拼** —— 单进程部署少一个分支。
 */
export function buildRealtimeUrl(shard = 0): string {
  const base = networkConfig.baseUrl.replace(/\/+$/, "");
  const explicit = (networkConfig.realtimeBaseUrl ?? "").replace(/\/+$/, "");
  const origin = explicit !== "" ? explicit : wsOriginOf(base);
  const path = shard > 0 ? `${realtimePath()}/s${shard}` : realtimePath();
  return `${origin}${path}`;
}

export default class RealtimeClient {
  private static socket: WebSocket | null = null;
  private static currentStatus: RealtimeStatus = RealtimeStatus.Idle;
  /** true = 已停（不在跑）。初始为 true，start() 才置 false */
  private static stopped = true;
  /** 本次会话有没有连上过（用于区分「首次连上」与「断线后连回来」） */
  private static everConnected = false;
  /** 连续失败次数（退避用；连上即清零） */
  private static attempts = 0;
  /**
   * 连续「连错分片」的次数
   *
   * 4003 是**确定性的**失败（票里的区与进程对不上），重取票重连一次就好，所以不退避。
   * 但服务端两侧口径对不上时不退避就成了热循环，连着几次之后按普通掉线走退避。连上即清零。
   */
  private static wrongShardRetries = 0;
  private static userId: string | null = null;
  /** 本次建连要用的票（AUTH 帧里发出去，过期就得重取） */
  private static pendingTicket = "";
  /** 对端已把我顶掉：onClose 时据此判「不重连」 */
  private static kicked = false;
  private static handshakeTimer: ReturnType<typeof setTimeout> | null = null;
  private static pingTimer: ReturnType<typeof setInterval> | null = null;
  private static pongTimer: ReturnType<typeof setTimeout> | null = null;
  /** 最近一次心跳的发出时刻（RTT 采样用；null = 不采样） */
  private static pingSentAt: number | null = null;
  private static retryTimer: ReturnType<typeof setTimeout> | null = null;

  /** 状态变化出口（接线方在这里提示玩家；不接也能跑） */
  static onStatusChange: ((change: RealtimeStatusChange) => void) | null = null;

  /** 当前状态 */
  static get status(): RealtimeStatus {
    return this.currentStatus;
  }

  /** 当前连接代表的账号 id（没连上为 null） */
  static get onlineUserId(): string | null {
    return this.userId;
  }

  /**
   * 开始连接（幂等：已经在跑就直接返回）
   *
   * 调用时机：进入游戏场景（`ui/Game.start`）。**没登录就别连**。
   */
  static start(): void {
    if (!this.stopped) return;
    if (!Session.isLoggedIn) {
      console.info("[realtime] 未登录，不建立实时连接");
      return;
    }
    this.stopped = false;
    this.attempts = 0;
    this.wrongShardRetries = 0;
    this.kicked = false;
    void this.open();
  }

  /** 停止连接并收尾（幂等） */
  static stop(): void {
    this.stopped = true;
    this.clearTimers();
    const socket = this.socket;
    this.socket = null;
    this.userId = null;
    this.pendingTicket = "";
    this.everConnected = false;
    this.attempts = 0;
    this.wrongShardRetries = 0;
    this.kicked = false;
    if (socket) {
      socket.onopen = null;
      socket.onmessage = null;
      socket.onerror = null;
      socket.onclose = null;
      try {
        socket.close(1000);
      } catch {
        // 已经关了 / 还没连上：没有需要收尾的东西
      }
    }
    this.emit(RealtimeStatus.Idle, {});
  }

  //#region 建连

  /** 取一张票据，然后建连；失败按退避重试 */
  private static async open(): Promise<void> {
    if (this.stopped) return;
    this.emit(RealtimeStatus.Connecting, {});
    let ticket: string;
    let shard: number;
    try {
      // 静默：重连是后台自己跑的，失败提示由 onStatusChange 统一发一条
      const result = await RealtimeApi.ticket({ silent: true });
      ticket = result.ticket;
      shard = result.shard ?? 0;
    } catch (error) {
      console.warn(`[realtime] 取连接票据失败：${error instanceof ApiError ? error.describe() : String(error)}`);
      if (error instanceof ApiError && error.needRelogin) {
        this.stop();
        return;
      }
      this.scheduleRetry();
      return;
    }
    if (this.stopped) return;
    this.connect(ticket, shard);
  }

  /** 拿票据去建连（地址由 configs/network 推出来，客户端不写第二份地址） */
  private static connect(ticket: string, shard = 0): void {
    let socket: WebSocket;
    try {
      socket = new WebSocket(buildRealtimeUrl(shard));
    } catch (error) {
      console.warn(`[realtime] 建立连接失败：${String(error)}`);
      this.scheduleRetry();
      return;
    }
    this.pendingTicket = ticket;
    this.kicked = false;
    this.socket = socket;
    // TSF 的 WS 只认二进制帧
    socket.binaryType = "arraybuffer";
    socket.onopen = () => this.onOpen();
    socket.onmessage = (event: MessageEvent) => this.onFrame(event.data);
    socket.onerror = () => console.warn("[realtime] 连接出错");
    socket.onclose = (event: CloseEvent) => this.onClose(event.code, event.reason);
  }

  /**
   * 连上了：先发 AUTH，再挂握手超时
   *
   * 顺序不能反：超时是给「AUTH 迟迟没有 AUTH_OK」兜底的（半开的连接、卡在中途的代理）。
   */
  private static onOpen(): void {
    this.armHandshakeTimeout();
    this.sendRaw(MsgId.AUTH_REQ, { token: this.pendingTicket });
  }

  /** 握手超时兜底：连上了却没等到 AUTH_OK，收掉重来 */
  private static armHandshakeTimeout(): void {
    this.clearHandshakeTimer();
    this.handshakeTimer = setTimeout(() => {
      this.handshakeTimer = null;
      console.warn("[realtime] 握手超时（没等到 AUTH_OK），重建连接");
      this.closeSocket();
    }, networkConfig.realtime.handshakeTimeout);
  }

  //#endregion

  //#region 收帧与心跳

  private static onFrame(raw: unknown): void {
    // 二进制帧：ArrayBuffer（也可能被包成 Blob，取决于平台；Blob 需要异步读，这里只处理 ArrayBuffer）
    if (raw instanceof ArrayBuffer) {
      const frame = decodeFrame(raw);
      if (!frame) {
        console.warn("[realtime] 收到无法解析的帧");
        return;
      }
      this.dispatch(frame.msgId, frame.data);
      return;
    }
    console.warn("[realtime] 收到非二进制帧（服务端只发二进制），已忽略");
  }

  private static dispatch(msgId: number, data: Record<string, unknown>): void {
    if (msgId === MsgId.AUTH_OK) {
      this.onAuthOk(data);
      return;
    }
    if (msgId === MsgId.KICKED) {
      // 对端把我顶掉了。onClose 紧跟其后（关闭码 1006），这里先立标记，
      // 保证 onClose 不做重连 —— 抢回来只会互相踢。
      this.kicked = true;
      console.warn("[realtime] 本连接已被顶掉（账号已在别处连接），不再重连");
      return;
    }
    if (msgId === MsgId.HEARTBEAT_ACK) {
      if (this.pingSentAt !== null) {
        NetDiagnostics.noteRtt(Date.now() - this.pingSentAt);
        const serverTime = data.serverTime;
        if (typeof serverTime === "number") ServerClock.sync(serverTime, this.pingSentAt);
        this.pingSentAt = null;
      }
      this.clearPongTimer();
      return;
    }
    if (msgId === MsgId.ERR || msgId === MsgId.TOO_FAST) {
      CombatChannel.dispatchServerError(data);
      this.clearPongTimer(); // 对端还在说话，算连接活着
      return;
    }

    // ---- 业务帧：形状的解释全在 CombatChannel ----
    switch (msgId) {
      case MsgId.SETTLE:
        CombatChannel.dispatchSettle(data);
        return;
      case MsgId.WORLD:
        CombatChannel.dispatchWorld(data);
        return;
      case MsgId.MAP_ENTER_RESULT:
        CombatChannel.dispatchMapEnterResult(data);
        return;
      case MsgId.CHANGE_CHANNEL_RESULT:
        CombatChannel.dispatchChangeChannelResult(data);
        return;
      case MsgId.MONSTER_AI:
        CombatChannel.dispatchMonsterAi(data);
        return;
      case MsgId.PLAYERS:
        CombatChannel.dispatchPlayers(data);
        return;
      case MsgId.ENTITY_ENTER:
        CombatChannel.dispatchEntityEnter(data);
        return;
      case MsgId.ENTITY_LEAVE:
        CombatChannel.dispatchEntityLeave(data);
        return;
      case MsgId.STATUSES:
        CombatChannel.dispatchStatuses(data);
        return;
      case MsgId.PICKED:
        CombatChannel.dispatchPicked(data);
        return;
      case MsgId.DROP_SPAWN:
        CombatChannel.dispatchDropSpawn(data);
        return;
      case MsgId.DROP_REMOVE:
        CombatChannel.dispatchDropRemove(data);
        return;
      case MsgId.DROP_NOTICE:
        CombatChannel.dispatchDropNotice(data);
        return;
      case MsgId.CHAT:
        CombatChannel.dispatchChat(data);
        return;
      case MsgId.QUEST:
        CombatChannel.dispatchQuest(data);
        return;
      case MsgId.PARTY:
        CombatChannel.dispatchParty(data);
        return;
      case MsgId.PARTY_INVITE:
        CombatChannel.dispatchPartyInvite(data);
        return;
      case MsgId.EXP_GAIN:
        CombatChannel.dispatchExpGain(data);
        return;
      case MsgId.ROLE_UPDATE:
        CombatChannel.dispatchRoleUpdate(data);
        return;
      case MsgId.POS_CORRECT:
        CombatChannel.dispatchPosCorrect(data);
        return;
      case MsgId.PATH:
        CombatChannel.dispatchPath(data);
        return;
      default:
        // 不认识的消息不该让连接断掉（协议口径：只回 error、不断开）
        console.warn(`[realtime] 未知 msgId=${msgId}，已忽略`);
        return;
    }
  }

  /** AUTH_OK：就是以前的 welcome（首次连上 / 断线回来都在这里收尾） */
  private static onAuthOk(data: Record<string, unknown>): void {
    if (data.ok !== true) {
      // 票过期或无效：重新取票即可，不能把人踢回登录页
      console.warn(`[realtime] 握手被拒：${String(data.message ?? "未知原因")}`);
      this.closeSocket();
      return;
    }
    const reconnected = this.everConnected;
    this.everConnected = true;
    this.attempts = 0;
    this.wrongShardRetries = 0;
    this.kicked = false;

    const heartbeatMs = this.heartbeatMsOf(data.heartbeatMs);
    const rawId = data.userId;
    this.userId =
      typeof rawId === "string" ? rawId : typeof rawId === "number" ? String(rawId) : null;
    // 时钟粗校准：AUTH_OK 自带服务端时刻（无 RTT 补偿，误差 ≤ 半个 RTT，
    // 第一次心跳应答会用「发出时刻 + 半程」细校准）
    if (typeof data.serverTime === "number") ServerClock.sync(data.serverTime);

    this.clearHandshakeTimer();
    this.clearPongTimer();
    this.armPing(heartbeatMs);
    console.info(`[realtime] 已连接（账号 ${this.userId ?? "?"}，心跳 ${heartbeatMs}ms）`);
    // 补发最近一次进图登记：断线回来服务端不记得这个观看者了；
    // 首次连接也要发 —— 建图常比连接快，那时 spawnAll 只记了 lastJoin 没有通道可发。
    CombatChannel.resendWorldJoin();
    this.emit(RealtimeStatus.Connected, { reconnected });
  }

  /**
   * 发送一条客户端消息
   *
   * 连接不在 OPEN 态时静默丢弃并返回 false —— 调用方（CombatChannel）的 active 判据
   * 以连接状态为准；真到了这里（状态刚翻转）丢一条无妨，出手结果本来就以结算为准。
   */
  static send(msgId: number, data?: object): boolean {
    return this.sendRaw(msgId, data);
  }

  private static sendRaw(msgId: number, data?: object): boolean {
    const socket = this.socket;
    if (!socket || socket.readyState !== SOCKET_OPEN) return false;
    socket.send(encodeFrame(msgId, data));
    return true;
  }

  /** 起心跳定时器（间隔取服务端 AUTH_OK 给的值，兜底见 configs/network.realtime） */
  private static armPing(interval: number): void {
    this.clearPingTimer();
    this.pingTimer = setInterval(() => this.ping(), interval);
  }

  /**
   * 发一次心跳
   *
   * **上一发还没回音时不发第二发**，也不重置判据 —— 否则心跳间隔比应答超时短时，
   * 每发一次都把判据往后推，「一直没人应」就永远等不到触发。
   */
  private static ping(): void {
    const socket = this.socket;
    if (!socket || socket.readyState !== SOCKET_OPEN) return;
    if (this.pongTimer) return;
    this.pingSentAt = Date.now();
    this.sendRaw(MsgId.HEARTBEAT_REQ, { t: this.pingSentAt });
    this.pongTimer = setTimeout(() => {
      this.pongTimer = null;
      console.warn("[realtime] 心跳无应答，判为掉线");
      this.closeSocket();
    }, networkConfig.realtime.pongTimeout);
  }

  private static heartbeatMsOf(fromServer: unknown): number {
    if (typeof fromServer === "number" && fromServer > 0) return fromServer;
    return networkConfig.realtime.pingInterval;
  }

  //#endregion

  //#region 掉线与重连

  private static onClose(code: number, reason: string): void {
    const wasConnected = this.currentStatus === RealtimeStatus.Connected;
    const wasKicked = this.kicked;
    this.clearTimers();
    this.socket = null;
    this.userId = null;
    this.pendingTicket = "";
    this.kicked = false;
    // 自己停的（stop）已经在 stop() 里收过尾，onClose 不会被走到；这里兜一层
    if (this.stopped) return;

    // 被顶掉：对端先发 KICKED 再关连接，关闭码实测是 1006（框架关连接不带 code）。
    // 4000 保留兼容（旧服务端用它表达同一件事）。
    if (wasKicked || code === REALTIME_CLOSE.REPLACED) {
      this.stopped = true;
      console.warn("[realtime] 本连接已被顶掉，不再重连");
      this.emit(RealtimeStatus.Disconnected, { lost: wasConnected, willRetry: false, reason: reason || `close=${code}` });
      return;
    }

    // 区维护 / 区被合并：重连也会被同样理由拒掉，只会变成空转风暴
    if (code === REALTIME_CLOSE.MAINTENANCE || code === REALTIME_CLOSE.ZONE_MERGED) {
      this.stopped = true;
      console.warn(`[realtime] 本区暂不可进（${reason || `close=${code}`}），不再重连`);
      this.emit(RealtimeStatus.Disconnected, { lost: wasConnected, willRetry: false, reason: reason || `close=${code}` });
      return;
    }

    // 连错分片：重新取票就能拿到正确的 shard，不退避、立刻重开一次
    if (code === REALTIME_CLOSE.WRONG_SHARD && this.wrongShardRetries < 2) {
      this.wrongShardRetries += 1;
      console.info(`[realtime] 连接落在错误的分片上（第 ${this.wrongShardRetries} 次），重新取票后立即重连`);
      this.attempts = 0;
      void this.open();
      return;
    }

    console.warn(`[realtime] 连接断开（${reason || `close=${code}`}），退避后重连`);
    this.emit(RealtimeStatus.Disconnected, { lost: wasConnected, willRetry: true, reason: reason || `close=${code}` });
    this.scheduleRetry();
  }

  /**
   * 安排一次重连：指数退避（首个间隔取自配置，此后每失败一次翻倍，封顶见配置）
   *
   * 不打退避的重连会变成每秒几十次的空转，客户端自己就成了把服务端拖住的那只手。
   */
  private static scheduleRetry(): void {
    if (this.stopped) return;
    this.clearRetryTimer();
    const { reconnectBaseDelay, reconnectMaxDelay } = networkConfig.realtime;
    const delay = Math.min(reconnectBaseDelay * Math.pow(2, this.attempts), reconnectMaxDelay);
    this.attempts += 1;
    this.retryTimer = setTimeout(() => {
      this.retryTimer = null;
      void this.open();
    }, delay);
  }

  /** 主动收掉当前连接（之后的 onClose 会统一安排重连） */
  private static closeSocket(): void {
    const socket = this.socket;
    if (!socket) return;
    try {
      socket.close();
    } catch {
      // 已经关了：close 事件的回调仍会到
    }
  }

  //#endregion

  //#region 工具

  private static emit(status: RealtimeStatus, extra: { reconnected?: boolean; lost?: boolean; willRetry?: boolean; reason?: string }): void {
    this.currentStatus = status;
    this.onStatusChange?.({
      status,
      willRetry: extra.willRetry ?? false,
      reconnected: extra.reconnected ?? false,
      lost: extra.lost ?? false,
      reason: extra.reason,
    });
  }

  private static clearHandshakeTimer(): void {
    if (!this.handshakeTimer) return;
    clearTimeout(this.handshakeTimer);
    this.handshakeTimer = null;
  }

  private static clearPingTimer(): void {
    if (!this.pingTimer) return;
    clearInterval(this.pingTimer);
    this.pingTimer = null;
  }

  private static clearPongTimer(): void {
    if (!this.pongTimer) return;
    clearTimeout(this.pongTimer);
    this.pongTimer = null;
  }

  private static clearRetryTimer(): void {
    if (!this.retryTimer) return;
    clearTimeout(this.retryTimer);
    this.retryTimer = null;
  }

  private static clearTimers(): void {
    this.clearHandshakeTimer();
    this.clearPingTimer();
    this.clearPongTimer();
    this.clearRetryTimer();
  }

  //#endregion
}
