/**
 * P3 冒烟：两个客户端进同一张图 → 世界快照 → 互见 → 位置广播 → 离开通知。
 *
 * 用法：node tserver/tools/world-smoke.mjs [httpBase] [wsBase]
 */
const HTTP = process.argv[2] || "http://127.0.0.1:3200";
const WS = process.argv[3] || "ws://127.0.0.1:3201";

const MsgId = {
  KICKED: 4,
  ERR: 400,
  AUTH_REQ: 1001,
  AUTH_OK: 1002,
  HEARTBEAT_REQ: 1003,
  WORLD_JOIN: 2001,
  WORLD: 2002,
  POS: 3001,
  PLAYERS: 3002,
};

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

function encodeFrame(msgId, data) {
  const body = Buffer.from(JSON.stringify(data ?? {}), "utf8");
  const len = 8 + body.length;
  const buf = Buffer.alloc(len);
  buf.writeUInt32BE(len, 0);
  buf.writeUInt16BE(msgId, 4);
  body.copy(buf, 8);
  return buf;
}

function decodeFrame(buf) {
  if (buf.length < 8) return null;
  const len = buf.readUInt32BE(0);
  if (len < 8 || buf.length < len) return null;
  const text = buf.subarray(8, len).toString("utf8");
  let data = {};
  if (text) {
    try {
      const v = JSON.parse(text);
      data = v && typeof v === "object" ? v : {};
    } catch {
      return null;
    }
  }
  return { msgId: buf.readUInt16BE(4), data };
}

async function post(path, body, token) {
  const headers = { "content-type": "application/json" };
  if (token) headers.authorization = `Bearer ${token}`;
  const res = await fetch(HTTP + path, { method: "POST", headers, body: JSON.stringify(body ?? {}) });
  return res.json();
}

class Conn {
  constructor(label) {
    this.label = label;
    this.inbox = [];
    this.waiters = [];
    this.closed = false;
  }
  open(url) {
    return new Promise((resolve, reject) => {
      const ws = new WebSocket(url);
      ws.binaryType = "arraybuffer";
      this.ws = ws;
      ws.onopen = () => resolve();
      ws.onerror = (e) => reject(new Error(this.label + " ws error"));
      ws.onclose = () => {
        this.closed = true;
        this.wake();
      };
      ws.onmessage = (ev) => {
        const f = decodeFrame(Buffer.from(ev.data));
        if (f) {
          this.inbox.push(f);
          this.wake();
        }
      };
    });
  }
  wake() {
    const w = this.waiters;
    this.waiters = [];
    for (const fn of w) fn();
  }
  send(msgId, data) {
    this.ws.send(encodeFrame(msgId, data));
  }
  async next(msgId, timeoutMs = 3000) {
    return this.nextMatching((f) => f.msgId === msgId, timeoutMs, `msgId=${msgId}`);
  }
  /** 等一帧满足条件的（普通 tick 广播会先到，所以不能只按 msgId 取第一帧） */
  async nextMatching(pred, timeoutMs, labelText) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      const i = this.inbox.findIndex(pred);
      if (i >= 0) return this.inbox.splice(i, 1)[0];
      if (Date.now() > deadline) throw new Error(`${this.label} 等 ${labelText} 超时`);
      await new Promise((r) => {
        this.waiters.push(r);
        setTimeout(r, 30);
      });
    }
  }
  /** 清空某类帧（避免命中上一条） */
  drain(msgId) {
    this.inbox = this.inbox.filter((f) => f.msgId !== msgId);
  }
  close() {
    try {
      this.ws.close();
    } catch {}
  }
}

async function setupPlayer(label) {
  const username = `${label}_${process.pid}_${Date.now() % 100000}`;
  const reg = await post("/api/auth/register", { username, password: "smoke123" });
  if (reg.code !== 0) throw new Error("注册失败 " + JSON.stringify(reg));
  const token = reg.data.token;
  const accountId = reg.data.account.id;
  const role = await post("/api/roles", { name: label, occupation: "1", sex: "1" }, token);
  if (role.code !== 0) throw new Error("建角失败 " + JSON.stringify(role));
  const ticket = await post("/api/realtime/ticket", {}, token);
  if (ticket.code !== 0) throw new Error("取票失败 " + JSON.stringify(ticket));
  return { accountId, roleId: role.data.id, ticket: ticket.data.token, token };
}

async function connect(label, ticket) {
  const c = new Conn(label);
  await c.open(WS + "/realtime");
  c.send(MsgId.AUTH_REQ, { token: ticket });
  const ok = await c.next(MsgId.AUTH_OK);
  if (!ok.data.ok) throw new Error(label + " AUTH 失败");
  return c;
}

async function main() {
  const a = await setupPlayer("wa");
  const b = await setupPlayer("wb");

  const ca = await connect("A", a.ticket);
  ca.send(MsgId.WORLD_JOIN, { mapId: "1" });
  const worldA = await ca.next(MsgId.WORLD);
  check("进图收到 WORLD 帧", worldA.data.mapId === "1" && Array.isArray(worldA.data.monsters));
  check("WORLD 带房间与线号", worldA.data.roomId === "1:1:0" && worldA.data.channel === 0, worldA.data.roomId);
  check("WORLD 里有种下的 3 只怪", worldA.data.monsters.length === 3, `monsters=${worldA.data.monsters.length}`);
  const first = worldA.data.monsters[0] || {};
  check("怪物条目字段齐全", typeof first.instanceId === "string" && typeof first.monsterKey === "string" && typeof first.hp === "number" && typeof first.alive === "boolean");
  const fullA = await ca.next(MsgId.PLAYERS);
  check("进图收到全量 PLAYERS", fullA.data.full === true && Array.isArray(fullA.data.players));

  // 服务端承认的位置（mapAt）：进图时由服务端写，客户端无权书写
  const detail = await fetch(`${HTTP}/api/roles/${a.roleId}`, {
    headers: { authorization: `Bearer ${a.token}` },
  }).then((r) => r.json());
  check("进图后 mapAt 被服务端写成当前图", detail.code === 0 && detail.data.data.mapAt === "1", `mapAt=${JSON.stringify(detail.data.data.mapAt)}`);

  const cb = await connect("B", b.ticket);
  cb.send(MsgId.WORLD_JOIN, { mapId: "1" });
  await cb.next(MsgId.WORLD);
  const fullB = await cb.next(MsgId.PLAYERS);
  check("B 进图看到 A（全量互见）", fullB.data.players.some((p) => p.a === a.accountId), `players=${fullB.data.players.length}`);

  // A 动一下 → B 应收到含 A 新坐标的增量
  cb.drain(MsgId.PLAYERS);
  ca.send(MsgId.POS, { mapId: "1", x: 777, y: 888, hp: 90, moving: true });
  const inc = await cb.nextMatching(
    (f) =>
      f.msgId === MsgId.PLAYERS &&
      Array.isArray(f.data.players) &&
      f.data.players.some((p) => p.a === a.accountId && p.x === 777 && p.y === 888),
    3000,
    "含 A 新坐标的增量"
  );
  const seen = inc.data.players.find((p) => p.a === a.accountId);
  check("B 收到 A 的位置增量", inc.data.full === false && !!seen && seen.x === 777 && seen.y === 888, seen ? `x=${seen.x} y=${seen.y}` : "无");
  check("增量帧带同一拍时间基准 t", typeof inc.data.t === "number" && inc.data.t > 0);

  // B 断开 → A 收到 left
  ca.drain(MsgId.PLAYERS);
  cb.close();
  const leftFrame = await ca.nextMatching(
    (f) => f.msgId === MsgId.PLAYERS && Array.isArray(f.data.left) && f.data.left.length > 0,
    3000,
    "带 left 的 PLAYERS"
  );
  check("B 掉线后 A 收到 left", Array.isArray(leftFrame.data.left) && leftFrame.data.left.includes(b.accountId), JSON.stringify(leftFrame.data.left));

  ca.close();
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "WORLD SMOKE PASS" : "WORLD SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
