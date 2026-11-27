/**
 * 稀有掉落公告冒烟：打死 boss → 全服收到 DROP_NOTICE（即使公告者自己也在收件人里）。
 *
 * 用法：node tserver/tools/notice-smoke.mjs [httpBase] [wsBase]
 *
 * 为什么单独一套：boss 是 10 级怪（防御 15~21），1 级角色打不动（伤害会是 0），
 * 所以这里先把测试角色推到 10 级再打 —— 不这么做就得改怪物数值，那是污染配置。
 */
import { execSync } from "node:child_process";

const HTTP = process.argv[2] || "http://127.0.0.1:3200";
const WS = process.argv[3] || "ws://127.0.0.1:3201";
const BOSS_KEY = "200";
const BOSS_ID = "m1_z1_c0_boss";

const MsgId = { AUTH_REQ: 1001, AUTH_OK: 1002, WORLD_JOIN: 2001, WORLD: 2002, POS: 3001, CAST: 4001, SETTLE: 4002, DROP_NOTICE: 5005 };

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
  return { status: res.status, json: await res.json() };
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
  const username = "notice_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const reg = await call("POST", "/api/auth/register", { username, password: "smoke123" });
  if (reg.json.code !== 0) throw new Error("注册失败 " + JSON.stringify(reg.json));
  const token = reg.json.data.token;
  const role = await call("POST", "/api/roles", { name: "公告", occupation: "1", sex: "1" }, token);
  if (role.json.code !== 0) throw new Error("建角失败 " + JSON.stringify(role.json));
  const roleId = role.json.data.id;

  // 推到 10 级（boss 是 10 级怪，1 级角色的伤害会被防御吃成 0）
  sql(`UPDATE roles SET level = 10, data = JSON_SET(data, '$.level', 10) WHERE id='${roleId}'`);
  const cur = await call("GET", `/api/roles/${roleId}`, undefined, token);
  const put = await call("PUT", `/api/roles/${roleId}`, { data: cur.json.data.data, revision: cur.json.data.revision }, token);
  if (put.json.code !== 0) throw new Error("升级后存档失败 " + JSON.stringify(put.json));
  const after = await call("GET", `/api/roles/${roleId}`, undefined, token);
  check("角色升到 10 级且属性重算", put.json.data.level === 10 && after.json.data.data.maxHp > 118,
    `level=${put.json.data.level} maxHp=${after.json.data.data.maxHp}`);

  // 在 1 图公共线放一只 30 血 boss
  sql(`INSERT INTO world_monsters (instance_id, map_id, zone_id, slot, monster_key, area_id, x, y, hp, max_hp, alive, killed_at, respawn_at, updated_at)
       VALUES ('${BOSS_ID}', '1', 1, '0', '${BOSS_KEY}', 0, 420, 360, 30, 30, 1, NULL, NULL, ${Date.now()})
       ON DUPLICATE KEY UPDATE monster_key='${BOSS_KEY}', hp=30, max_hp=30, alive=1, killed_at=NULL, respawn_at=NULL`);

  const ticket = await call("POST", "/api/realtime/ticket", {}, token);
  const c = new Conn();
  await c.open(WS + "/realtime");
  c.send(MsgId.AUTH_REQ, { token: ticket.json.data.token });
  await c.next(MsgId.AUTH_OK);
  c.send(MsgId.WORLD_JOIN, { mapId: "1" });
  const world = await c.next(MsgId.WORLD);
  const boss = (world.data.monsters || []).find((m) => m.instanceId === BOSS_ID);
  check("进图看到 boss", !!boss && boss.monsterKey === BOSS_KEY, boss && boss.monsterKey);

  c.send(MsgId.POS, { mapId: "1", x: 440, y: 360, hp: 999999, moving: false });
  await new Promise((r) => setTimeout(r, 150));

  let killed = false;
  for (let i = 0; i < 12 && !killed; i += 1) {
    if (i > 0) await new Promise((r) => setTimeout(r, 1100)); // 冷却 1 秒
    c.send(MsgId.POS, { mapId: "1", x: 440, y: 360, hp: 999999, moving: false });
    c.send(MsgId.CAST, { castId: 900 + i, skillId: "1000", targetId: BOSS_ID });
    const settle = (await c.next(MsgId.SETTLE)).data;
    if (settle.ok && settle.killed) killed = true;
    if (!settle.ok && settle.code !== "cooldown") {
      console.log("   [debug] settle:", JSON.stringify(settle));
    }
  }
  check("boss 被打死", killed);

  const notice = await c.next(MsgId.DROP_NOTICE, 4000);
  check("收到全服公告", notice.data.monsterLabel !== undefined && notice.data.killerName === "公告", `${notice.data.killerName} / ${notice.data.monsterLabel}`);
  check("公告里带掉落物（label 不是空）", Array.isArray(notice.data.items) && notice.data.items.length > 0 && !!notice.data.items[0].label,
    JSON.stringify(notice.data.items && notice.data.items[0]));
  check("公告带地图", notice.data.mapId === "1", notice.data.mapId);

  c.close();
  // 清掉测试怪：留着会让 world-smoke 的「3 只怪」断言假红
  sql(`DELETE FROM world_monsters WHERE instance_id='${BOSS_ID}'`);
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "NOTICE SMOKE PASS" : "NOTICE SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
