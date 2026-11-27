/**
 * 寻路冒烟：地图 0 有一道横墙（y ∈ [-1912,-1848]），怪在墙南、人在墙北，
 * 怪**不能穿墙**（位置永远不落进墙带），且确实在动。
 *
 * 用法：node tserver/tools/nav-smoke.mjs [httpBase] [wsBase]
 */
import { execSync } from "node:child_process";

const HTTP = process.argv[2] || "http://127.0.0.1:3200";
const WS = process.argv[3] || "ws://127.0.0.1:3201";
const MON_ID = "m0_z1_c0_nav";
// 地图 0 的横墙之一：y ∈ [-8,56]，横跨整张图（x -64..2368）——绕不过去，只能停/沿墙滑
const WALL_Y_MIN = -8;
const WALL_Y_MAX = 56;

const MsgId = { AUTH_REQ: 1001, AUTH_OK: 1002, WORLD_JOIN: 2001, WORLD: 2002, POS: 3001, MONSTER_AI: 3003 };

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

function sql(query) {
  return execSync(`docker exec -i olua-mysql mysql -uroot -polua -N olua_ts`, {
    input: query,
    encoding: "utf8",
    stdio: ["pipe", "pipe", "pipe"],
  }).trim();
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

async function call(method, path, body, token) {
  const headers = { "content-type": "application/json" };
  if (token) headers.authorization = `Bearer ${token}`;
  const res = await fetch(HTTP + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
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
  const username = "nav_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const reg = await call("POST", "/api/auth/register", { username, password: "smoke123" });
  if (reg.code !== 0) throw new Error("注册失败 " + JSON.stringify(reg));
  const token = reg.data.token;
  const role = await call("POST", "/api/roles", { name: "寻路", occupation: "1", sex: "1" }, token);
  if (role.code !== 0) throw new Error("建角失败 " + JSON.stringify(role));

  // 夹具：地图 0 放一只怪在墙南（y=-1700），玩家站墙北（y=-1980）
  sql(`INSERT INTO world_monsters (instance_id, map_id, zone_id, slot, monster_key, area_id, x, y, hp, max_hp, alive, killed_at, respawn_at, updated_at)
       VALUES ('${MON_ID}', '0', 1, '0', '1', 0, 200, -100, 30, 30, 1, NULL, NULL, ${Date.now()})
       ON DUPLICATE KEY UPDATE x=200, y=-100, hp=30, max_hp=30, alive=1, killed_at=NULL, respawn_at=NULL`);

  const ticket = await call("POST", "/api/realtime/ticket", {}, token);
  const c = new Conn();
  await c.open(WS + "/realtime");
  c.send(MsgId.AUTH_REQ, { token: ticket.data.token });
  await c.nextMatching((f) => f.msgId === MsgId.AUTH_OK, 3000, "AUTH_OK");
  c.send(MsgId.WORLD_JOIN, { mapId: "0" });
  const world = await c.nextMatching((f) => f.msgId === MsgId.WORLD, 3000, "WORLD");
  const mon = (world.data.monsters || []).find((m) => m.instanceId === MON_ID);
  if (!mon) throw new Error("地图 0 里没有找到夹具怪");
  check("夹具怪已就位（墙南）", mon.x === 200 && mon.y === -100, `(${mon.x},${mon.y})`);

  // 玩家站墙北 200px 内：怪会想穿墙过来，但绝不该真的进墙带
  c.send(MsgId.POS, { mapId: "0", x: 200, y: 100, hp: 999999, moving: false });

  // 采样 5 秒：位置不能落进墙带，且必须有位移（真的在动）
  const ys = [];
  let moved = false;
  const until = Date.now() + 5000;
  while (Date.now() < until) {
    let frame;
    try {
      frame = await c.nextMatching(
        (f) => f.msgId === MsgId.MONSTER_AI && (f.data.monsters || []).some((m) => m.i === MON_ID),
        1200,
        "怪物位置帧"
      );
    } catch {
      break;
    }
    const m = frame.data.monsters.find((x) => x.i === MON_ID);
    if (!m) continue;
    ys.push(m.y);
    if (m.mv === true) moved = true;
  }
  check("怪确实在移动（不是卡死）", moved, `样本 ${ys.length} 条`);
  const insideWall = ys.filter((y) => y > WALL_Y_MIN && y < WALL_Y_MAX);
  check("从未落进墙带（不穿墙）", insideWall.length === 0, insideWall.length ? `越界 y=${insideWall.join(",")}` : `y 范围 ${Math.min(...ys)}~${Math.max(...ys)}`);

  c.close();
  sql(`DELETE FROM world_monsters WHERE instance_id='${MON_ID}'`);
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "NAV SMOKE PASS" : "NAV SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  try {
    execSync(`docker exec -i olua-mysql mysql -uroot -polua -N olua_ts`, {
      input: `DELETE FROM world_monsters WHERE instance_id='${MON_ID}'`,
      encoding: "utf8",
      stdio: ["pipe", "pipe", "pipe"],
    });
  } catch {}
  process.exit(2);
});
