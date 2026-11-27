/**
 * P0 冒烟：HTTP 取票 → WS 握手 → 心跳 → 回显 → 顶号。
 *
 * 帧格式 = TSF 原生 8 字节头 + JSON body：
 *   | len(4B BE, 含头) | msgId(2B BE) | flags(1B) | reserved(1B) | body |
 *
 * 用法：
 *   node tserver/tools/ws-smoke.mjs [httpBase] [wsBase]
 *   默认 http://127.0.0.1:3200 / ws://127.0.0.1:3201
 */

const HTTP_BASE = process.argv[2] || "http://127.0.0.1:3200";
const WS_BASE = process.argv[3] || "ws://127.0.0.1:3201";

const MsgId = {
  KICKED: 4,
  AUTH_REQ: 1001,
  AUTH_OK: 1002,
  HEARTBEAT_REQ: 1003,
  HEARTBEAT_ACK: 1004,
  ECHO_REQ: 1005,
  ECHO_RESP: 1006,
};

function encodeFrame(msgId, data) {
  const body = Buffer.from(JSON.stringify(data ?? {}), "utf8");
  const len = 8 + body.length;
  const buf = Buffer.alloc(len);
  buf.writeUInt32BE(len, 0);
  buf.writeUInt16BE(msgId, 4);
  buf[6] = 0;
  buf[7] = 0;
  body.copy(buf, 8);
  return buf;
}

function decodeFrame(buf) {
  if (buf.length < 8) return null;
  const len = buf.readUInt32BE(0);
  if (len < 8 || buf.length < len) return null;
  const msgId = buf.readUInt16BE(4);
  const bodyText = buf.subarray(8, len).toString("utf8");
  let data = {};
  if (bodyText.length > 0) {
    try {
      const v = JSON.parse(bodyText);
      data = v === null ? {} : v;
    } catch {
      data = { _raw: bodyText };
    }
  }
  return { msgId, data };
}

async function postJson(path, body, bearer) {
  const headers = { "content-type": "application/json" };
  if (bearer) headers.authorization = `Bearer ${bearer}`;
  const res = await fetch(HTTP_BASE + path, {
    method: "POST",
    headers,
    body: JSON.stringify(body ?? {}),
  });
  const json = await res.json();
  return { status: res.status, json };
}

class Conn {
  constructor(label) {
    this.label = label;
    this.inbox = [];
    this.waiters = [];
    this.closed = false;
    this.closeCode = 0;
  }

  open(url) {
    return new Promise((resolve, reject) => {
      const ws = new WebSocket(url);
      ws.binaryType = "arraybuffer";
      this.ws = ws;
      ws.onopen = () => resolve();
      ws.onerror = (e) => reject(new Error(`${this.label} ws error: ${e.message || e.type}`));
      ws.onclose = (e) => {
        this.closed = true;
        this.closeCode = e.code;
        this.flushWaiters();
      };
      ws.onmessage = (ev) => {
        const frame = decodeFrame(Buffer.from(ev.data));
        if (!frame) return;
        this.inbox.push(frame);
        this.flushWaiters();
      };
    });
  }

  flushWaiters() {
    const pending = this.waiters;
    this.waiters = [];
    for (const w of pending) w();
  }

  send(msgId, data) {
    this.ws.send(encodeFrame(msgId, data));
  }

  /** 等某个 msgId；超时则抛错 */
  async next(msgId, timeoutMs = 3000) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      const hit = this.inbox.findIndex((f) => f.msgId === msgId);
      if (hit >= 0) return this.inbox.splice(hit, 1)[0];
      if (Date.now() > deadline) {
        const got = this.inbox.map((f) => f.msgId).join(",") || "(空)";
        throw new Error(`${this.label} 等 msgId=${msgId} 超时，已收到: ${got}`);
      }
      await new Promise((r) => {
        this.waiters.push(r);
        setTimeout(r, 50);
      });
    }
  }

  close() {
    try {
      this.ws.close();
    } catch {
      /* ignore */
    }
  }
}

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok, detail });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

async function main() {
  // 1) HTTP：注册（已存在则登录）→ JWT
  const username = "smoke_" + process.pid;
  let login = await postJson("/api/auth/register", { username, password: "smoke123" });
  if (login.json.code !== 0) {
    login = await postJson("/api/auth/login", { username, password: "smoke123" });
  }
  if (login.json.code !== 0) throw new Error("注册/登录失败: " + JSON.stringify(login.json));
  const jwt = login.json.data.token;
  check("HTTP /api/auth/register|login 返回 JWT", typeof jwt === "string" && jwt.split(".").length === 3);

  // 1b) 区服列表（公共接口）
  const zones = await fetch(HTTP_BASE + "/api/zones").then((r) => r.json());
  check("HTTP /api/zones 返回活区", zones.code === 0 && Array.isArray(zones.data) && zones.data.length > 0);

  // 1c) /auth/me 能取回账号
  const me = await fetch(HTTP_BASE + "/api/auth/me", { headers: { authorization: `Bearer ${jwt}` } }).then((r) => r.json());
  check("HTTP /api/auth/me 返回账号", me.code === 0 && me.data.username === username);

  // 2) HTTP：JWT → 一次性入场票
  const ticketRes = await postJson("/api/realtime/ticket", {}, jwt);
  if (ticketRes.json.code !== 0) throw new Error("取票失败: " + JSON.stringify(ticketRes.json));
  const ticket = ticketRes.json.data.token;
  const uid = ticketRes.json.data.uid;
  check("HTTP /api/realtime/ticket 返回票", typeof ticket === "string" && ticket.includes("."), `uid=${uid}`);

  // 3) 未带 JWT 取票必须被拒
  const noAuth = await postJson("/api/realtime/ticket", {});
  check("未带 JWT 取票返回 401", noAuth.status === 401 && noAuth.json.code === 40100);

  // 4) WS 握手
  const a = new Conn("A");
  await a.open(WS_BASE + "/");
  a.send(MsgId.AUTH_REQ, { token: ticket });
  const aok = await a.next(MsgId.AUTH_OK);
  check("WS AUTH 返回 AUTH_OK", aok.data.ok === true, `userId=${aok.data.userId}`);
  check("AUTH_OK 带心跳间隔与服务端时间", aok.data.heartbeatMs === 25000 && aok.data.serverTime > 0);

  // 5) 心跳往返
  const t0 = Date.now();
  a.send(MsgId.HEARTBEAT_REQ, { t: t0 });
  const hb = await a.next(MsgId.HEARTBEAT_ACK);
  check("心跳往返", hb.data.t === t0 && hb.data.serverTime > 0);

  // 6) 业务帧回显（带 uid）
  a.send(MsgId.ECHO_REQ, { text: "hello" });
  const echo = await a.next(MsgId.ECHO_RESP);
  check("ECHO 回包带 uid", echo.data.uid === uid && echo.data.text === "hello");

  // 7) 顶号：同账号第二条连接
  const b = new Conn("B");
  await b.open(WS_BASE + "/");
  b.send(MsgId.AUTH_REQ, { token: ticket });
  const bok = await b.next(MsgId.AUTH_OK);
  check("第二条连接 AUTH 成功（顶号）", bok.data.ok === true);

  const kicked = await a.next(MsgId.KICKED).catch(() => null);
  check("旧连接收到 KICKED 帧", kicked !== null);
  await new Promise((r) => setTimeout(r, 300));
  check("旧连接已关闭", a.closed === true, `closeCode=${a.closeCode}`);

  b.close();
  await new Promise((r) => setTimeout(r, 100));

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "SMOKE PASS" : "SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
