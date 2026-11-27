/**
 * HTTP 链路冒烟：注册 → 建角 → 详情 → 存档 → 版本冲突 → 选中 → 列表 → 删除。
 *
 * 用法：node tserver/tools/http-smoke.mjs [httpBase]
 *   默认 http://127.0.0.1:3200
 *
 * 只看**契约与状态机**（业务码 / revision 推进 / online 标记），不看具体数值。
 */

import { execSync } from "node:child_process";

const BASE = process.argv[2] || "http://127.0.0.1:3200";
const results = [];

function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

async function call(method, path, body, token) {
  const headers = { "content-type": "application/json" };
  if (token) headers.authorization = `Bearer ${token}`;
  const res = await fetch(BASE + path, {
    method,
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  let json = null;
  try {
    json = await res.json();
  } catch {
    json = { code: -1, message: "非 JSON 响应" };
  }
  return { status: res.status, json };
}

function sql(query) {
  return execSync(`docker exec -i olua-mysql mysql -uroot -polua -N olua_ts`, {
    input: query,
    encoding: "utf8",
    stdio: ["pipe", "pipe", "pipe"],
  }).trim();
}

async function main() {
  const username = "hsmoke_" + process.pid + "_" + Math.floor(Date.now() % 100000);
  const password = "smoke123";

  // 1) 注册
  const reg = await call("POST", "/api/auth/register", { username, password });
  if (reg.json.code !== 0) throw new Error("注册失败: " + JSON.stringify(reg.json));
  const token = reg.json.data.token;
  const accountId = reg.json.data.account.id;
  check("注册返回令牌与账号", typeof token === "string" && typeof accountId === "string" && accountId.length > 10);

  // 2) 重复注册 → 10001
  const dup = await call("POST", "/api/auth/register", { username, password });
  check("重复注册回 10001", dup.json.code === 10001, `code=${dup.json.code}`);

  // 3) 建角
  const created = await call("POST", "/api/roles", { name: "冒烟角色", occupation: "1", sex: "1" }, token);
  if (created.json.code !== 0) throw new Error("建角失败: " + JSON.stringify(created.json));
  const role = created.json.data;
  check("建角返回完整存档", role.id.length > 10 && role.revision === 1 && role.data && role.data.schemaVersion === 3);
  check("初始存档：等级 1 / 背包空 / 货币 0 / 技能点 1", role.data.level === 1 && Array.isArray(role.data.bag) && role.data.bag.length === 0 && role.data.bindGold === 0 && role.data.skillPoints === 1);
  check("第一个角色自动在线", role.online === true);

  // 4) 同名再建 → 20005
  const sameName = await call("POST", "/api/roles", { name: "冒烟角色", occupation: "1", sex: "1" }, token);
  check("同区重名回 20005", sameName.json.code === 20005, `code=${sameName.json.code}`);

  // 5) 详情
  const detail = await call("GET", `/api/roles/${role.id}`, undefined, token);
  check("详情带 data 且 revision 一致", detail.json.code === 0 && detail.json.data.revision === role.revision);

  // 6) 存档推进 revision
  const dataV2 = { ...role.data, level: 2, exp: 50 };
  const saved = await call("PUT", `/api/roles/${role.id}`, { data: dataV2, revision: role.revision }, token);
  check("存档成功并推进 revision", saved.json.code === 0 && saved.json.data.revision === role.revision + 1, `revision=${saved.json.data && saved.json.data.revision}`);

  // 7) 用旧 revision 再存 → 20006
  const stale = await call("PUT", `/api/roles/${role.id}`, { data: dataV2, revision: role.revision }, token);
  check("旧 revision 回 20006", stale.json.code === 20006, `code=${stale.json.code}`);

  // 8) 列表
  const list = await call("GET", "/api/roles", undefined, token);
  const online = Array.isArray(list.json.data) ? list.json.data.filter((r) => r.online) : [];
  check("列表按当前区返回且只有一个在线角色", list.json.code === 0 && list.json.data.length === 1 && online.length === 1);

  // 9) 越权：别的账号查这个角色 → 403
  const other = await call("POST", "/api/auth/register", { username: username + "b", password });
  const forbidden = await call("GET", `/api/roles/${role.id}`, undefined, other.json.data.token);
  check("跨账号读角色被拒", forbidden.status === 403, `status=${forbidden.status} code=${forbidden.json.code}`);

  // 6b) 权威边界：客户端改不动的字段必须被回填（不是拒收，是覆盖后继续落库）
  const tampered = {
    ...role.data,
    bindGold: 999999,
    level: 99,
    exp: 123456,
    title: 7,
    soulOfWar: 5,
    rank: 9,
    skillPoints: 999,
    attrPoints: 999,
    skills: { cheat: 99 },
    equipments: { weapon: "super_sword" },
    fashionCloth: "cheat_cloth",
    fashionsOwned: ["cheat_cloth"],
    mapAt: "999",
    gold: 777,
    // 网格尺寸取客户端的：7×11
    bag: Array.from({ length: 7 }, () => Array.from({ length: 11 }, () => null)),
    hp: 5000, // 血蓝归服务端：这个值必须被回填成库里的
    mp: 5000,
    onMap: "3", // 客户端全权字段，必须保留
  };
  const hacked = await call("PUT", `/api/roles/${role.id}`, { data: tampered, revision: saved.json.data.revision }, token);
  check("带篡改字段的存档仍被接受（回填而非拒收）", hacked.json.code === 0, `code=${hacked.json.code}`);

  const afterHack = await call("GET", `/api/roles/${role.id}`, undefined, token);
  const d = afterHack.json.data.data;
  check("账本以库里为准（bindGold 未被改）", d.bindGold === 0, `bindGold=${d.bindGold}`);
  check("进度以库里为准（level/exp 未被改）", d.level === 1 && d.exp === 0, `level=${d.level} exp=${d.exp}`);
  check("阶位以库里为准（title/soulOfWar/rank）", d.title === 0 && d.soulOfWar === 0 && d.rank === 0);
  check(
    "技能/装备未被塞入（保留库里的值）",
    d.skills && d.skills.cheat === undefined && Object.keys(d.skills).length === 12 && d.equipments.weapon === undefined,
    `skills=${Object.keys(d.skills || {}).length} 项 / equipments=${JSON.stringify(d.equipments)}`
  );
  check("时装穿着与拥有清单未被改", d.fashionCloth === null && d.fashionsOwned === undefined, `cloth=${JSON.stringify(d.fashionCloth)}`);
  check("独占字段 mapAt 未被客户端写入", d.mapAt === undefined, `mapAt=${JSON.stringify(d.mapAt)}`);
  check("历史币种键被剥掉", d.gold === undefined && d.silver === undefined);
  check("客户端全权字段保留（onMap）", d.onMap === "3", `onMap=${d.onMap}`);
  check("背包尺寸按客户端网格采纳（7×11）", Array.isArray(d.bag) && d.bag.length === 7 && d.bag[0].length === 11, `${d.bag.length}×${d.bag[0] ? d.bag[0].length : 0}`);

  // 派生值：战斗属性由服务端按等级曲线 + 装备 + 四维重算，不是客户端报什么就是什么
  check("maxHp 由服务端算出", typeof d.maxHp === "number" && d.maxHp > 0, `maxHp=${d.maxHp}`);
  check("六项攻防是区间数组", Array.isArray(d.physicalAttack) && d.physicalAttack.length === 2 && Array.isArray(d.taoistDefense), JSON.stringify(d.physicalAttack));
  check("战斗力由权重算出", typeof d.combat === "number" && d.combat > 0, `combat=${d.combat}`);
  check("当前血量不超上限", typeof d.hp !== "number" || d.hp <= d.maxHp, `hp=${d.hp} maxHp=${d.maxHp}`);
  check("客户端上报的 hp/mp 被回填（不能自愈）", d.hp !== 5000 && d.mp !== 5000, `hp=${d.hp} mp=${d.mp}`);

  // ---- 药品使用：回复量、扣格子、修订号推进（三项都在服务端）----
  const roleId = role.id;
  sql(`UPDATE roles SET data = JSON_SET(data, '$.hp', 10, '$.bag[0][0]', JSON_OBJECT('id', 'drug_hp_1', 'count', 2)) WHERE id='${roleId}'`);
  const revBefore = Number(sql(`SELECT revision FROM roles WHERE id='${roleId}'`));
  const used = await call("POST", `/api/roles/${roleId}/drug-use`, { row: 0, col: 0, revision: revBefore }, token);
  check("用药成功且回复 60 点", used.json.code === 0 && used.json.data.hp === 70, `hp=${used.json.code === 0 ? used.json.data.hp : used.json.code}`);
  check("用药扣了格子数量", used.json.code === 0 && used.json.data.bag[0][0].count === 1);
  check("用药推进了 revision", used.json.code === 0 && used.json.data.revision === revBefore + 1);
  const blocked = await call("POST", `/api/roles/${roleId}/drug-use`, { row: 0, col: 0, revision: revBefore + 1 }, token);
  check("药品冷却中再吃被拒", blocked.json.code === 40003, `code=${blocked.json.code} msg=${blocked.json.message}`);

  await new Promise((r) => setTimeout(r, 1100)); // drugs.cooldown = 1 秒
  const used2 = await call("POST", `/api/roles/${roleId}/drug-use`, { row: 0, col: 0, revision: revBefore + 1 }, token);
  check("第二次用药封顶在 maxHp", used2.json.code === 0 && used2.json.data.hp === 100, `hp=${used2.json.code === 0 ? used2.json.data.hp : used2.json.code}`);
  check("用完后格子清空", used2.json.code === 0 && used2.json.data.bag[0][0] === null);
  const used3 = await call("POST", `/api/roles/${roleId}/drug-use`, { row: 0, col: 0, revision: revBefore + 2 }, token);
  check("空格子用药被拒", used3.json.code === 40400, `code=${used3.json.code}`);

  // ---- 技能升级：1 点 = 1 级，上限取 damage_coefficients 的档数 ----
  sql(`UPDATE roles SET data = JSON_SET(data, '$.skillPoints', 5, '$.attrPoints', 3) WHERE id='${roleId}'`);
  let rev = Number(sql(`SELECT revision FROM roles WHERE id='${roleId}'`));
  const up = await call("POST", `/api/roles/${roleId}/skill-upgrade`, { skillId: "1000", revision: rev }, token);
  check("技能升级成功", up.json.code === 0 && up.json.data.data.skills["1000"] === 2, `lv=${up.json.code === 0 ? up.json.data.data.skills["1000"] : up.json.code}`);
  check("技能升级扣了技能点", up.json.code === 0 && up.json.data.data.skillPoints === 4, `sp=${up.json.data && up.json.data.data.skillPoints}`);

  // ---- 四维加点：点数只能从升级来 ----
  rev = Number(sql(`SELECT revision FROM roles WHERE id='${roleId}'`));
  const alloc = await call("POST", `/api/roles/${roleId}/attrs/allocate`, { vit: 2, revision: rev }, token);
  check("加点成功", alloc.json.code === 0 && alloc.json.data.attrs.vit === 2 && alloc.json.data.attrPoints === 1,
    `vit=${alloc.json.data && alloc.json.data.attrs && alloc.json.data.attrs.vit} left=${alloc.json.data && alloc.json.data.attrPoints}`);
  // 体质放大生命上限：每点 +0.5%，100 血 +2 点 → 101（用血量而不是物攻验证，1% 的物攻放大在整数上会被抹掉）
  check("加点后面板重算（生命上限变大）", alloc.json.code === 0 && alloc.json.data.data.maxHp > 100,
    `maxHp=${alloc.json.data && alloc.json.data.data && alloc.json.data.data.maxHp}`);

  rev = Number(sql(`SELECT revision FROM roles WHERE id='${roleId}'`));
  const over = await call("POST", `/api/roles/${roleId}/attrs/allocate`, { vit: 99, revision: rev }, token);
  check("点数不足被拒", over.json.code === 40003, `code=${over.json.code}`);

  // ---- 背包操作：穿 / 脱 / 搬 / 丢（守恒校验）----
  sql(`UPDATE roles SET data = JSON_SET(data, '$.bag[0][0]', JSON_OBJECT('id', 'belt_1', 'count', 1)) WHERE id='${roleId}'`);
  let brev = Number(sql(`SELECT revision FROM roles WHERE id='${roleId}'`));
  const unequippedBaseHp = Number(sql(`SELECT data->>'$.maxHp' FROM roles WHERE id='${roleId}'`));
  const equipped = await call("POST", `/api/roles/${roleId}/bag-op`, { action: "equip", row: 0, col: 0, revision: brev }, token);
  check("穿上装备", equipped.json.code === 0 && equipped.json.data.slot === "belt" && equipped.json.data.data.equipments.belt.id === "belt_1",
    `slot=${equipped.json.data && equipped.json.data.slot}`);
  check("穿戴后格子清空", equipped.json.code === 0 && equipped.json.data.data.bag[0][0] === null);
  const baseHp = unequippedBaseHp; // 由下方先读一次得到
  check("穿戴后属性生效（生命上限 +34）", equipped.json.code === 0 && equipped.json.data.data.maxHp === baseHp + 34,
    `maxHp=${equipped.json.data && equipped.json.data.data.maxHp} 基线=${baseHp}`);

  const unequipped = await call("POST", `/api/roles/${roleId}/bag-op`, { action: "unequip", slot: "belt", revision: brev + 1 }, token);
  check("脱下装备回到背包", unequipped.json.code === 0 && unequipped.json.data.data.bag[0][0] && unequipped.json.data.data.bag[0][0].id === "belt_1");
  check("脱下后属性回退", unequipped.json.code === 0 && unequipped.json.data.data.maxHp === baseHp, `maxHp=${unequipped.json.data && unequipped.json.data.data.maxHp}`);

  const moved = await call("POST", `/api/roles/${roleId}/bag-op`, { action: "move", cells: [{ row: 1, col: 1, id: "belt_1", count: 1 }], revision: brev + 2 }, token);
  check("搬运成功且位置变了", moved.json.code === 0 && moved.json.data.data.bag[1][1] && moved.json.data.data.bag[0][0] === null,
    `code=${moved.json.code} msg=${moved.json.message}`);

  const forged = await call("POST", `/api/roles/${roleId}/bag-op`, { action: "move", cells: [{ row: 1, col: 1, id: "belt_1", count: 1 }, { row: 2, col: 2, id: "weapon_1", count: 1 }], revision: brev + 3 }, token);
  check("凭空多出的物品被拒（守恒）", forged.json.code === 40003, `code=${forged.json.code}`);

  const discarded = await call("POST", `/api/roles/${roleId}/bag-op`, { action: "discard", row: 1, col: 1, revision: brev + 3 }, token);
  check("丢弃清空格子", discarded.json.code === 0 && discarded.json.data.data.bag[1][1] === null,
    `code=${discarded.json.code} msg=${discarded.json.message}`);

  // 10) 选中（幂等）
  const sel = await call("POST", `/api/roles/${role.id}/select`, {}, token);
  check("选中角色成功", sel.json.code === 0 && sel.json.data.online === true);

  // 11) 删除后列表为空、在线标记清掉
  const del = await call("DELETE", `/api/roles/${role.id}`, undefined, token);
  const after = await call("GET", "/api/roles", undefined, token);
  check("删除角色成功且列表清空", del.json.code === 0 && Array.isArray(after.json.data) && after.json.data.length === 0);

  const me = await call("GET", "/api/auth/me", undefined, token);
  check("删掉在线角色后账号在线标记清空", me.json.code === 0 && me.json.data.onlineRoleId === null);

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "HTTP SMOKE PASS" : "HTTP SMOKE FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("SMOKE ERROR:", e.message);
  process.exit(2);
});
