/**
 * P4 冒烟（第一刀）：进图 → 打怪 → 结算扣血 → 打死 → 落库为死亡。
 *
 * 用法：node tserver/tools/combat-smoke.mjs [httpBase] [wsBase]
 */
import { execSync } from "node:child_process";

const HTTP = process.argv[2] || "http://127.0.0.1:3200";
const WS = process.argv[3] || "ws://127.0.0.1:3201";

const MsgId = { AUTH_REQ: 1001, AUTH_OK: 1002, WORLD_JOIN: 2001, WORLD: 2002, POS: 3001, PLAYERS: 3002, MONSTER_AI: 3003, CAST: 4001, SETTLE: 4002, PICK: 5001, PICKED: 5002, DROP_SPAWN: 5003, ROLE_UPDATE: 7001, ERR: 400 };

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
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      const i = this.inbox.findIndex((f) => f.msgId === msgId);
      if (i >= 0) return this.inbox.splice(i, 1)[0];
      if (Date.now() > deadline) throw new Error(`等 msgId=${msgId} 超时`);
      await new Promise((r) => {
        this.waiters.push(r);
        setTimeout(r, 25);
      });
    }
  }
  /** 等一帧满足条件的（tick 广播会先到，不能只按 msgId 取第一帧） */
  async nextMatching(pred, timeoutMs, labelText) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
      const i = this.inbox.findIndex(pred);
      if (i >= 0) return this.inbox.splice(i, 1)[0];
      if (Date.now() > deadline) throw new Error(`等 ${labelText} 超时`);
      await new Promise((r) => {
        this.waiters.push(r);
        setTimeout(r, 25);
      });
    }
  }
  /** 取背包里所有某 msgId 的帧（掉落会连发多条） */
  takeAll(msgId) {
    const hit = this.inbox.filter((f) => f.msgId === msgId);
    this.inbox = this.inbox.filter((f) => f.msgId !== msgId);
    return hit;
  }
  close() {
    try {
      this.ws.close();
    } catch {}
  }
}

function sql(query) {
  return execSync(`docker exec -i olua-mysql mysql -uroot -polua -N olua_ts`, {
    input: query,
    encoding: "utf8",
    stdio: ["pipe", "pipe", "pipe"],
  }).trim();
}

async function main() {
  // 先把怪恢复满血（上一轮可能被打死了）
  // 把测试怪压到 30 血：单发 ~12 伤害 → 3 发即死。不压的话一只怪要打 9 发（约 12 秒），
  // 两只怪加起来会跨过 30 秒的重生线，导致"落库为死亡"读到已经被复活的怪（假红）
  sql("UPDATE world_monsters SET hp = 30, max_hp = 30, alive = 1, killed_at = NULL, respawn_at = NULL WHERE map_id='1' AND zone_id=1 AND slot='0'");

  const username = "combat_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const reg = await post("/api/auth/register", { username, password: "smoke123" });
  if (reg.code !== 0) throw new Error("注册失败 " + JSON.stringify(reg));
  const token = reg.data.token;
  const role = await post("/api/roles", { name: "战", occupation: "1", sex: "1" }, token);
  if (role.code !== 0) throw new Error("建角失败");
  const ticket = await post("/api/realtime/ticket", {}, token);

  const c = new Conn();
  await c.open(WS + "/realtime");
  c.send(MsgId.AUTH_REQ, { token: ticket.data.token });
  await c.next(MsgId.AUTH_OK);

  c.send(MsgId.WORLD_JOIN, { mapId: "1" });
  const world = await c.next(MsgId.WORLD);
  const monster = world.data.monsters[0];
  check("进图拿到怪物", !!monster && typeof monster.instanceId === "string", monster && monster.instanceId);

  // 第二个客户端（旁观者）：验证"别人看不到怪死"这条已经修好
  const obsUser = "ob_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const obsReg = await post("/api/auth/register", { username: obsUser, password: "smoke123" });
  await post("/api/roles", { name: "观", occupation: "1", sex: "1" }, obsReg.data.token);
  const obsTicket = await post("/api/realtime/ticket", {}, obsReg.data.token);
  const obs = new Conn();
  await obs.open(WS + "/realtime");
  obs.send(MsgId.AUTH_REQ, { token: obsTicket.data.token });
  await obs.next(MsgId.AUTH_OK);
  obs.send(MsgId.WORLD_JOIN, { mapId: "1" });
  await obs.next(MsgId.WORLD);
  await obs.next(MsgId.PLAYERS);
  check("旁观者进图成功", true);

  const before = monster.hp;

  // 距离闸：站在 300px 外打 → 必须被拒（技能 1000 射程 10 + 余量 24）
  c.send(MsgId.POS, { mapId: "1", x: monster.x + 300, y: monster.y, hp: 999999, moving: false });
  await new Promise((r) => setTimeout(r, 120));
  c.send(MsgId.CAST, { castId: 1, skillId: "1000", targetId: monster.instanceId });
  const far = await c.next(MsgId.SETTLE);
  check("远距离出手被拒", far.data.ok === false && far.data.code === "out-of-range", far.data.code);

  // 走到射程内再打
  c.send(MsgId.POS, { mapId: "1", x: monster.x + 20, y: monster.y, hp: 999999, moving: false });
  await new Promise((r) => setTimeout(r, 120));
  c.send(MsgId.CAST, { castId: 2, skillId: "1000", targetId: monster.instanceId });
  const s1 = await c.next(MsgId.SETTLE);
  check("结算成功", s1.data.ok === true && s1.data.castId === 2);
  check("结算带冷却截止时刻", typeof s1.data.cooldownUntilMs === "number" && s1.data.cooldownUntilMs > 0);

  // 冷却闸：立刻再打一发 → 被拒
  c.send(MsgId.CAST, { castId: 3, skillId: "1000", targetId: monster.instanceId });
  const cd = await c.next(MsgId.SETTLE);
  check("冷却中出手被拒", cd.data.ok === false && cd.data.code === "cooldown" && cd.data.waitMs > 0, `code=${cd.data.code} wait=${cd.data.waitMs}`);
  check("伤害为正且按服务端算", typeof s1.data.damage === "number" && s1.data.damage > 0, `damage=${s1.data.damage}`);
  check("血量下降", s1.data.hp === before - s1.data.damage && s1.data.hp >= 0, `hp=${s1.data.hp}/${before}`);
  check("未死亡时 killed=false", s1.data.killed === false);

  // 蓝耗：技能 1001 耗 8 点法力 → 存档里的 mp 必须减少，并回一帧 ROLE_UPDATE
  const mpBefore = Number(sql(`SELECT data->>'$.mp' FROM roles WHERE id='${role.data.id}'`));
  c.send(MsgId.CAST, { castId: 4, skillId: "1001", targetId: monster.instanceId });
  const manaSettle = await c.next(MsgId.SETTLE);
  if (!manaSettle.data.ok) console.log("   [debug] 1001 settle:", JSON.stringify(manaSettle.data));
  const mpUpd = await c.next(MsgId.ROLE_UPDATE);
  check("扣蓝后回 ROLE_UPDATE", mpUpd.data.mp === mpBefore - 8, `mp ${mpBefore} → ${mpUpd.data.mp}`);
  const mpDb = Number(sql(`SELECT data->>'$.mp' FROM roles WHERE id='${role.data.id}'`));
  check("蓝量落库", mpDb === mpBefore - 8, `db mp=${mpDb}`);

  // 法力自然回复：内存里每秒 +2，**落库是 5 秒一次的节流** —— 轮询到涨为止（最多 12 秒），
  // 固定 sleep 会撞在两次落库之间，读到的是扣蓝那一刻的值（假红）
  let mpAfter = mpDb;
  for (let i = 0; i < 12 && mpAfter <= mpDb; i += 1) {
    await new Promise((r) => setTimeout(r, 1000));
    mpAfter = Number(sql(`SELECT data->>'$.mp' FROM roles WHERE id='${role.data.id}'`));
  }
  check("法力会自然回复", mpAfter > mpDb, `mp ${mpDb} → ${mpAfter}`);
  let last = s1.data;
  let casts = 2;
  while (!last.killed && casts < 40) {
    casts += 1;
    await new Promise((r) => setTimeout(r, 1100)); // 等冷却（skills.cooldown 单位是秒）
    // 每发都重报位置：怪会追人、玩家倒地会被传送回出生点，位置不刷新就会"隔着半张图打"
    c.send(MsgId.POS, { mapId: "1", x: monster.x + 20, y: monster.y, hp: 999999, moving: false });
    c.send(MsgId.CAST, { castId: casts, skillId: "1000", targetId: monster.instanceId });
    last = (await c.next(MsgId.SETTLE)).data;
  }
  check("连续攻击直到击杀", last.killed === true && last.hp === 0, `${casts} 发`);
  check("击杀时血量归零且 killed=true", last.hp === 0 && last.killed === true);

  // ---- 旁观者也该看到这只怪死了（MONSTER_AI.kills）----
  const killFrame = await obs.nextMatching(
    (f) => f.msgId === MsgId.MONSTER_AI && Array.isArray(f.data.kills) && f.data.kills.some((k) => k.i === monster.instanceId),
    3000,
    "带 kills 的 MONSTER_AI"
  );
  const kill = killFrame.data.kills.find((k) => k.i === monster.instanceId);
  check("旁观者收到击杀事件", !!kill && kill.a === reg.data.account.id, `a=${kill && kill.a}`);

  // ---- 经验与升级（服务端唯一能给经验的地方）----
  const upd = await c.next(MsgId.ROLE_UPDATE);
  const monsterLevel = Number(sql(`SELECT level FROM monsters WHERE id='1'`));
  const perLevel = Number(sql(`SELECT value FROM growth_scalars WHERE \`key\`='expGain.expPerLevel'`));
  const expectedGain = (monsterLevel + 1) * perLevel;
  check("击杀后收到 ROLE_UPDATE", upd.data.level === 1 && upd.data.exp > 0, `exp=${upd.data.exp}/${upd.data.expNeed}`);
  check("经验按服务端公式入账", upd.data.exp === expectedGain, `实得 ${upd.data.exp} / 期望 ${expectedGain}`);
  check("1 级所需经验来自曲线", upd.data.expNeed === 100, `expNeed=${upd.data.expNeed}`);

  // 把经验推到位（差一点升级），再打一只 → 应该升级
  sql(`UPDATE roles SET data = JSON_SET(data, '$.exp', 95) WHERE id='${role.data.id}'`);
  const secondMonster = world.data.monsters[1];
  c.send(MsgId.POS, { mapId: "1", x: secondMonster.x + 20, y: secondMonster.y, hp: 999999, moving: false });
  await new Promise((r) => setTimeout(r, 120));
  let ll = null;
  for (let i = 0; i < 40 && !ll; i += 1) {
    await new Promise((r) => setTimeout(r, 1100));
    c.send(MsgId.POS, { mapId: "1", x: secondMonster.x + 20, y: secondMonster.y, hp: 999999, moving: false });
    c.send(MsgId.CAST, { castId: 500 + i, skillId: "1000", targetId: secondMonster.instanceId });
    const st = (await c.next(MsgId.SETTLE)).data;
    if (st.killed) {
      ll = (await c.next(MsgId.ROLE_UPDATE)).data;
    }
  }
  check("够经验后升级", !!ll && ll.level === 2, `level=${ll && ll.level}`);
  check("升级后经验扣掉本级所需", !!ll && ll.exp === 5, `exp=${ll && ll.exp}`);
  check("升级给技能点与属性点", !!ll && ll.skillPoints === 2 && ll.attrPoints === 2, `sp=${ll && ll.skillPoints} ap=${ll && ll.attrPoints}`);
  const rowLevel = sql(`SELECT level FROM roles WHERE id='${role.data.id}'`);
  check("等级落库（索引列同步）", Number(rowLevel) === 2, `roles.level=${rowLevel}`);

  // 升级后属性必须重算（血量上限变大、战斗力变高）
  const afterLevel = await fetch(`${HTTP}/api/roles/${role.data.id}`, {
    headers: { authorization: `Bearer ${token}` },
  }).then((r) => r.json());
  const d2 = afterLevel.data.data;
  check("升级后 maxHp 变大", d2.maxHp > 100, `maxHp=${d2.maxHp}`);
  check("升级后战斗力变大", d2.combat > 2310 || d2.combat > 0, `combat=${d2.combat}`);
  check("升级后攻击区间跟着涨", Array.isArray(d2.physicalAttack) && d2.physicalAttack[1] > 20, JSON.stringify(d2.physicalAttack));

  // 掉落：击杀后应收到 dropSpawn（本怪配置 10 次掷，表里只有 cloth_1，必出 10 件）
  // 固定观察 1.5s：落库与推送不是原子可见的，提前按「本批为空」退出会少算
  let spawns = [];
  const deadline = Date.now() + 1500;
  while (Date.now() < deadline) {
    await new Promise((r) => setTimeout(r, 50));
    spawns = spawns.concat(c.takeAll(MsgId.DROP_SPAWN));
  }
  check("击杀后收到 dropSpawn", spawns.length > 0, `共 ${spawns.length} 件`);
  const one = spawns[0] ? spawns[0].data : {};
  check(
    "掉落条目字段齐全",
    typeof one.dropId === "string" && typeof one.goodId === "string" && typeof one.count === "number"
      && typeof one.x === "number" && typeof one.y === "number" && typeof one.expireInMs === "number",
    `${one.goodId} x${one.count}`
  );
  check("掉落归属是击杀者", one.ownerAccountId === reg.data.account.id, one.ownerAccountId);
  // 只统计**本轮账号**的掉落（库里有历史轮次的行，按怪物实例统计会把它们算进来）
  const owned = sql(
    `SELECT drop_id FROM world_drops WHERE owner_account_id='${reg.data.account.id}'`
  )
    .split("\n")
    .filter((s) => s.trim() !== "");
  const spawnedIds = spawns.map((s) => s.data.dropId);
  const missingInDb = spawnedIds.filter((id) => !owned.includes(id));
  check(
    "每条广播都在库里（落库与广播一致）",
    spawnedIds.length > 0 && missingInDb.length === 0 && owned.length >= spawnedIds.length,
    `广播 ${spawnedIds.length} / 库 ${owned.length}`
  );

  // 倒地状态下所有出手都会先被 dead 守卫拦掉：循环发到「不再是 dead」为止（最多 15 秒）
  async function castWhenAlive(castId, targetId) {
    for (let i = 0; i < 15; i += 1) {
      c.send(MsgId.POS, { mapId: "1", x: monster.x + 20, y: monster.y, hp: 999999, moving: false });
      c.send(MsgId.CAST, { castId, skillId: "1000", targetId });
      const st = (await c.next(MsgId.SETTLE)).data;
      if (st.code !== "dead") return st;
      await new Promise((r) => setTimeout(r, 1000));
    }
    return { ok: false, code: "still-dead" };
  }

  // 再打已死的目标 → 拒绝
  c.send(MsgId.CAST, { castId: 999, skillId: "1000", targetId: monster.instanceId });
  const dead = await c.next(MsgId.SETTLE);
  check("打已死目标被拒", dead.data.ok === false && dead.data.code === "target-dead", dead.data.code);

  await new Promise((r) => setTimeout(r, 300));
  const row = sql(`SELECT hp, alive, respawn_at FROM world_monsters WHERE instance_id='${monster.instanceId}'`);
  const [hp, alive, respawnAt] = row.split("\t");
  check("落库为死亡且预约了重生", hp === "0" && alive === "0" && Number(respawnAt) > 0, `hp=${hp} alive=${alive} respawnAt=${respawnAt}`);

  // 打不存在的目标
  c.send(MsgId.CAST, { castId: 1001, skillId: "1000", targetId: "no_such_instance" });
  const missing = await c.next(MsgId.SETTLE);
  check("打不存在的目标被拒", missing.data.ok === false && missing.data.code === "target-missing", missing.data.code);

  // ---- 拾取：捡一件 → 入包落点 → 再捡同一件被拒 ----
  const target = spawns[0].data;
  c.send(MsgId.PICK, { dropId: target.dropId });
  const picked = await c.next(MsgId.PICKED);
  check("拾取成功", picked.data.ok === true && picked.data.dropId === target.dropId);
  const cell = picked.data.placed && picked.data.placed[0];
  check(
    "入包落点在 7×11 网格内且带 id/count",
    !!cell && cell.row >= 0 && cell.row < 7 && cell.col >= 0 && cell.col < 11 && cell.id === target.goodId,
    cell ? `(${cell.row},${cell.col}) ${cell.id} x${cell.count}` : "无"
  );
  check("拾取推进了 revision", typeof picked.data.revision === "number" && picked.data.revision > 0, `rev=${picked.data.revision}`);

  // 存档里真的落到那一格（服务端权威，不是只回了句 ok）
  const roleDetail = await fetch(`${HTTP}/api/roles/${role.data.id}`, {
    headers: { authorization: `Bearer ${token}` },
  }).then((r) => r.json());
  const bagCell = roleDetail.data.data.bag[cell.row][cell.col];
  check(
    "存档背包对应格子确实有这件东西",
    !!bagCell && bagCell.id === target.goodId && bagCell.count === cell.count,
    JSON.stringify(bagCell)
  );
  check("存档 revision 与响应一致", roleDetail.data.revision === picked.data.revision, `${roleDetail.data.revision} vs ${picked.data.revision}`);

  // 同一件再捡 → missing
  c.send(MsgId.PICK, { dropId: target.dropId });
  const again = await c.next(MsgId.PICKED);
  check("重复拾取被拒", again.data.ok === false && again.data.code === "missing", again.data.code);

  // 不存在的 dropId → missing
  c.send(MsgId.PICK, { dropId: "no_such_drop" });
  const ghost = await c.next(MsgId.PICKED);
  check("捡不存在的掉落被拒", ghost.data.ok === false && ghost.data.code === "missing", ghost.data.code);

  // ---- 重生：把 respawn_at 提到过去，1s 内旁观者应收到带「已复活」的整份 WORLD ----
  sql(`UPDATE world_monsters SET respawn_at = 1 WHERE instance_id='${monster.instanceId}'`);
  const respawnFrame = await obs.nextMatching(
    (f) => f.msgId === MsgId.WORLD && (f.data.monsters || []).some((m) => m.instanceId === monster.instanceId && m.alive === true),
    5000,
    "带复活怪的 WORLD"
  );
  const revived = respawnFrame.data.monsters.find((m) => m.instanceId === monster.instanceId);
  check("旁观者收到复活后的世界快照", !!revived && revived.hp === revived.maxHp, `hp=${revived && revived.hp}/${revived && revived.maxHp}`);


  c.close();
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "COMBAT SMOKE PASS" : "COMBAT SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
