/**
 * 怪物 AI 冒烟：追人 → 停下 → 普攻命中 → 玩家掉血。
 *
 * 用法：node tserver/tools/ai-smoke.mjs [httpBase] [wsBase]
 *
 * 只验「服务端真的在动/在打」这一层，不断言具体伤害数值（那是数值配置的事）。
 */
const HTTP = process.argv[2] || "http://127.0.0.1:3200";
const WS = process.argv[3] || "ws://127.0.0.1:3201";

const MsgId = { AUTH_REQ: 1001, AUTH_OK: 1002, WORLD_JOIN: 2001, WORLD: 2002, POS: 3001, PLAYERS: 3002, MONSTER_AI: 3003 };

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

function encodeFrame(msgId, data) {
  const body = Buffer.from(JSON.stringify(data ?? {}), "utf8");
  const buf = Buffer.alloc(8 + body.length);
  buf.writeUInt32BE(8 + body.length, 0);
  buf.writeUInt16BE(msgId, 4);
  body.copy(buf, 8);
  return buf;
}

function decodeFrame(buf) {
  if (buf.length < 8) return null;
  const len = buf.readUInt32BE(0);
  if (len < 8 || buf.length < len) return null;
  const text = buf.subarray(8, len).toString("utf8");
  if (!text) return { msgId: buf.readUInt16BE(4), data: {} };
  try {
    return { msgId: buf.readUInt16BE(4), data: JSON.parse(text) };
  } catch {
    return null;
  }
}

async function post(path, body, token) {
  const headers = { "content-type": "application/json" };
  if (token) headers.authorization = `Bearer ${token}`;
  const res = await fetch(HTTP + path, { method: "POST", headers, body: JSON.stringify(body ?? {}) });
  return res.json();
}

class Conn {
  constructor() {
    this.inbox = [];
    this.waiters = [];
  }
  open(url) {
    return new Promise((resolve, reject) => {
      const ws = new WebSocket(url);
      ws.binaryType = "arraybuffer";
      this.ws = ws;
      ws.onopen = () => resolve();
      ws.onerror = () => reject(new Error("ws error"));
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
  async nextMatching(pred, timeoutMs, label) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      const i = this.inbox.findIndex(pred);
      if (i >= 0) return this.inbox.splice(i, 1)[0];
      if (Date.now() > deadline) throw new Error(`等 ${label} 超时`);
      await new Promise((r) => {
        this.waiters.push(r);
        setTimeout(r, 25);
      });
    }
  }
  close() {
    try {
      this.ws.close();
    } catch {}
  }
}

async function main() {
  const username = "ai_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const reg = await post("/api/auth/register", { username, password: "smoke123" });
  if (reg.code !== 0) throw new Error("注册失败");
  const token = reg.data.token;
  await post("/api/roles", { name: "追", occupation: "1", sex: "1" }, token);
  const ticket = await post("/api/realtime/ticket", {}, token);

  const c = new Conn();
  await c.open(WS + "/realtime");
  c.send(MsgId.AUTH_REQ, { token: ticket.data.token });
  await c.next(MsgId.AUTH_OK);
  c.send(MsgId.WORLD_JOIN, { mapId: "1" });
  const world = await c.next(MsgId.WORLD);
  const monster = world.data.monsters[0];
  if (!monster) throw new Error("没有怪可测");
  check("进图拿到怪物位置", typeof monster.x === "number" && typeof monster.y === "number", `(${monster.x},${monster.y})`);

  // ① 站到侦测圈内、攻击距离外 → 怪应该朝我走过来
  c.send(MsgId.POS, { mapId: "1", x: monster.x + 150, y: monster.y, hp: 999999, moving: false });
  const chase = await c.nextMatching(
    (f) => f.msgId === MsgId.MONSTER_AI && (f.data.monsters || []).some((m) => m.i === monster.instanceId && m.mv === true),
    3000,
    "怪物移动帧"
  );
  const moving = chase.data.monsters.find((m) => m.i === monster.instanceId);
  check("怪会朝玩家移动（mv=true）", !!moving && moving.mv === true, `mv=${moving && moving.mv}`);
  const movedCloser = Math.abs(moving.x - monster.x) > 0 || Math.abs(moving.y - monster.y) > 0;
  check("位置真的变了", movedCloser, `(${moving.x},${moving.y}) vs (${monster.x},${monster.y})`);

  // ② 贴到攻击距离内 → 应该挨打（hits 带我的账号与伤害）
  const player = reg.data.account;
  c.send(MsgId.POS, { mapId: "1", x: monster.x + 20, y: monster.y, hp: 999999, moving: false });
  const hitFrame = await c.nextMatching(
    (f) => f.msgId === MsgId.MONSTER_AI && (f.data.hits || []).some((h) => h.a === player.id),
    6000,
    "命中帧"
  );
  const hit = hitFrame.data.hits.find((h) => h.a === player.id);
  check("怪会普攻命中玩家", !!hit && hit.d > 0, `d=${hit && hit.d}`);
  check("命中帧带结果血量与上限", !!hit && hit.hp < hit.m && hit.m > 0, `hp=${hit && hit.hp}/${hit && hit.m}`);

  // ③ 玩家血量变化要能被同图其他人看到（PLAYERS 帧）
  const playersFrame = await c.nextMatching(
    (f) => f.msgId === MsgId.PLAYERS && (f.data.players || []).some((p) => p.a === player.id && p.hp < p.m),
    4000,
    "血量已下降的 PLAYERS"
  );
  const me = playersFrame.data.players.find((p) => p.a === player.id);
  check("PLAYERS 帧里的血量跟着降", !!me && me.hp < me.m, `hp=${me && me.hp}/${me && me.m}`);

  // ③ 脱战回归：先把怪引开一段（让它离开出生点），再跑到侦测圈外
  c.send(MsgId.POS, { mapId: "1", x: monster.x + 120, y: monster.y + 120, hp: 999999, moving: false });
  await new Promise((r) => setTimeout(r, 2000));
  const farX = monster.x + 900;
  c.send(MsgId.POS, { mapId: "1", x: farX, y: monster.y, hp: 999999, moving: false });
  const samples = [];
  const until = Date.now() + 4000;
  while (Date.now() < until) {
    try {
      const f = await c.nextMatching(
        (fr) => fr.msgId === MsgId.MONSTER_AI && (fr.data.monsters || []).some((m) => m.i === monster.instanceId),
        1200,
        "怪物位置帧"
      );
      const m = f.data.monsters.find((x) => x.i === monster.instanceId);
      if (m) samples.push(Math.hypot(m.x - farX, m.y - monster.y));
    } catch {
      break;
    }
  }
  // 没样本 = 怪已经静止（不是在追人）；有样本则要求距离不缩短
  const notChasing = samples.length < 2 || samples[samples.length - 1] >= samples[0] - 5;
  check("脱战后怪不再靠近玩家", notChasing,
    samples.length >= 2 ? `距离 ${Math.round(samples[0])} → ${Math.round(samples[samples.length - 1])}` : "已静止（无位移帧）");

  c.close();
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "AI SMOKE PASS" : "AI SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
