#!/usr/bin/env node
/**
 * 开发种子：在「1 图 · 1 区 · 公共线」放 3 只怪，够跑通「进图 → 看到怪 → 打 → 掉」。
 *
 * 为什么必须手工种：`config-sync.sql` 里 **`map_spawn_areas` 是 0 行**（已核对），
 * 空库没有任何刷怪区，`world_monsters` 也就是空的 —— 不补这几行，进图后一只怪都没有。
 *
 * 幂等：`INSERT ... ON DUPLICATE KEY UPDATE` 只刷新血量与存活，不会重复插。
 * 用法：node tserver/tools/seed-dev.mjs
 */
import { execSync } from "node:child_process";

const MAP_ID = "1";
const ZONE_ID = 1;
const SLOT = "0";

function sql(query) {
  const out = execSync(
    `docker exec -i olua-mysql mysql -uroot -polua -N olua_ts`,
    { input: query, encoding: "utf8", stdio: ["pipe", "pipe", "pipe"] }
  );
  return out.trim();
}

// 挑一个真实存在的怪物 key（没有就报错，别静默种出一只不存在的怪）
const key = sql("SELECT id FROM monsters ORDER BY id ASC LIMIT 1");
if (!key) {
  console.error("monsters 表是空的，先把配置导进去（make config-import 或 tools/prepare-config-import.mjs）");
  process.exit(1);
}

const lines = [];
for (let i = 1; i <= 3; i += 1) {
  const instanceId = `m${MAP_ID}_z${ZONE_ID}_c${SLOT}_${i}`;
  const x = 240 + i * 120;
  const y = 360;
  lines.push(
    `INSERT INTO world_monsters (instance_id, map_id, zone_id, slot, monster_key, area_id, x, y, hp, max_hp, alive, killed_at, respawn_at, updated_at)
     VALUES ('${instanceId}', '${MAP_ID}', ${ZONE_ID}, '${SLOT}', '${key}', 0, ${x}, ${y}, 100, 100, 1, NULL, NULL, ${Date.now()})
     ON DUPLICATE KEY UPDATE hp = 100, max_hp = 100, alive = 1, killed_at = NULL, respawn_at = NULL, updated_at = VALUES(updated_at);`
  );
}

sql(lines.join("\n"));
const rows = sql(`SELECT COUNT(*) FROM world_monsters WHERE map_id='${MAP_ID}' AND zone_id=${ZONE_ID} AND slot='${SLOT}'`);
console.log(`已种入 ${rows} 只怪（map=${MAP_ID} zone=${ZONE_ID} slot=${SLOT} monsterKey=${key}）`);
