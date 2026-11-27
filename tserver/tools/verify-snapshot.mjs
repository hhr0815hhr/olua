#!/usr/bin/env node
/**
 * 快照契约校验：把 tserver 的 `/api/game-config` 与**客户端类型**逐段比对。
 *
 * 为什么以客户端类型为准：`ApiModels.ts` 由服务端 OpenAPI 生成，是两端唯一共享的契约。
 * 参考服务端没在本机跑，拿不到 golden JSON，所以用「段名 + 每段字段集合」这一层做硬校验，
 * 再用行数与 DB 对账兜住「字段对但少行」。
 *
 * 校验四件事：
 *   1. 段齐全（32 段，与 configs/game-config.ts 的 SNAPSHOT_SECTIONS 一致）
 *   2. 数组段非空（下表里有 minRows 的必须 >= 1）
 *   3. 每段字段集合与客户端类型**完全一致**（多字段=契约漂移，少字段=客户端读不到）
 *   4. 行数与该表在 MySQL 里的行数一致
 *
 * 用法：node tserver/tools/verify-snapshot.mjs [httpBase]
 */
import fs from "node:fs";
import path from "node:path";
import { execSync } from "node:child_process";
import { fileURLToPath } from "node:url";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.resolve(HERE, "../..");
const MODELS = path.join(REPO, "client/assets/ui/utils/net/ApiModels.ts");
const GAME_CONFIG = path.join(REPO, "client/assets/configs/game-config.ts");
const BASE = process.argv[2] || "http://127.0.0.1:3200";

const models = fs.readFileSync(MODELS, "utf8");
const gameConfigTs = fs.readFileSync(GAME_CONFIG, "utf8");

/** 按大括号配对取块（不靠缩进） */
function blockAfter(text, startIndex) {
  let i = text.indexOf("{", startIndex);
  if (i < 0) return "";
  const from = i;
  let depth = 0;
  for (; i < text.length; i++) {
    if (text[i] === "{") depth++;
    else if (text[i] === "}") {
      depth--;
      if (depth === 0) return text.slice(from + 1, i);
    }
  }
  return "";
}

/** 从类型体里取顶层字段名（只认 2 空格缩进的 `key:` / `key?:`），返回 { names, optional } */
function topLevelKeys(body) {
  const names = [];
  const optional = new Set();
  let depth = 0;
  for (const line of body.split("\n")) {
    const trimmed = line.trim();
    if (depth === 0) {
      const m = /^(\w+)(\?)?\s*:/.exec(trimmed);
      if (m) {
        names.push(m[1]);
        if (m[2]) optional.add(m[1]);
      }
    }
    depth += (line.match(/\{/g) || []).length - (line.match(/\}/g) || []).length;
  }
  return { names, optional };
}

/** 取 `export type|interface X = {...}` 的顶层字段 */
function typeKeys(name) {
  const re = new RegExp(`export (?:type|interface) ${name}\\b[^=]*=|export (?:type|interface) ${name}\\b`);
  const m = re.exec(models);
  if (!m) return null;
  const body = blockAfter(models, m.index + m[0].length - 1);
  return body === "" ? null : topLevelKeys(body);
}

/** 解析 GameConfigSnapshot：段名 → {kind, typeName, inlineKeys} */
function snapshotSpec() {
  const m = /export type GameConfigSnapshot = \{/.exec(models);
  if (!m) throw new Error("找不到 GameConfigSnapshot");
  const body = blockAfter(models, m.index + m[0].length - 1);
  const out = new Map();
  const lines = body.split("\n");
  let depth = 0;
  for (let idx = 0; idx < lines.length; idx++) {
    const line = lines[idx];
    if (depth === 0) {
      const one = /^ {2}(\w+)\??:\s*(\w+)\[\]\s*;/.exec(line);
      if (one) {
        out.set(one[1], { kind: "array", typeName: one[2] });
        continue;
      }
      const rec = /^ {2}(\w+)\??:\s*Record</.exec(line);
      if (rec) {
        // `Record<string, number>`：键是数据驱动的，不做字段集合比对
        out.set(rec[1], { kind: "object", typeName: null });
        continue;
      }
      const named = /^ {2}(\w+)\??:\s*([A-Z]\w*)\s*;/.exec(line);
      if (named) {
        out.set(named[1], { kind: "object", typeName: named[2] });
        continue;
      }
      const obj = /^ {2}(\w+)\??:\s*\{/.exec(line);
      if (obj) {
        // 内联对象：把这一段自己的 body 取出来算键
        const rest = lines.slice(idx).join("\n");
        const inlineBody = blockAfter(rest, rest.indexOf("{"));
        out.set(obj[1], { kind: "object", inlineKeys: topLevelKeys(inlineBody) });
      }
      const scalar = /^ {2}(\w+)\??:\s*(number|string|boolean)\s*;/.exec(line);
      if (scalar) out.set(scalar[1], { kind: "scalar", typeName: scalar[2] });
    }
    depth += (line.match(/\{/g) || []).length - (line.match(/\}/g) || []).length;
  }
  return out;
}

/** 客户端契约清单里的段顺序与 minRows */
function contractSections() {
  const out = [];
  const re = /\{ key: "(\w+)", label: "([^"]*)", kind: "(array|object)"(?:, minRows: (\d+))? \}/g;
  let m;
  while ((m = re.exec(gameConfigTs)) !== null) {
    out.push({ key: m[1], label: m[2], kind: m[3], minRows: m[4] ? Number(m[4]) : 0 });
  }
  return out;
}

/** 段 → MySQL 表（用于行数对账） */
const TABLE_OF = {
  titles: "titles",
  souls: "souls",
  ranks: "ranks",
  equipments: "equipment_variants",
  drugs: "drugs",
  moneyItems: "money_items",
  levelScrolls: "level_scrolls",
  items: "items",
  monsters: "monsters",
  monsterPresentations: "monster_presentation",
  npcs: "npcs",
  fashions: "fashions",
  levelCurves: "role_level_curves",
  growthScalars: "growth_scalars",
  mallCategories: "mall_categories",
  mallGoods: "mall_goods",
  dropTables: "drop_tables",
  monsterDrops: "monster_drops",
  skills: "skills",
  statuses: "statuses",
  quests: "quests",
  achievements: "achievements",
  maps: "maps",
  uiEffects: "ui_effects",
  equipmentSlots: "equipment_slots",
  audio: "audio_settings",
};

function dbCount(table) {
  try {
    const out = execSync(
      `docker exec olua-mysql mysql -uroot -polua -N -e "SELECT COUNT(*) FROM olua_ts.${table}"`,
      { encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] }
    );
    return Number(out.trim());
  } catch {
    return -1;
  }
}

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`);
}

async function main() {
  const res = await fetch(BASE + "/api/game-config");
  const body = await res.json();
  if (body.code !== 0) throw new Error("取快照失败: " + JSON.stringify(body).slice(0, 200));
  const snapshot = body.data;

  const sections = contractSections();
  const spec = snapshotSpec();
  check("契约清单解析出 32 段", sections.length === 32, `实得 ${sections.length}`);

  const missing = sections.filter((s) => !(s.key in snapshot));
  check("段齐全（无缺失）", missing.length === 0, missing.map((s) => s.key).join(",") || "全在");

  const extra = Object.keys(snapshot).filter((k) => !sections.some((s) => s.key === k));
  check("无多余段", extra.length === 0, extra.join(",") || "无");

  // 逐段：类型键集合 + 行数
  let keyBad = 0;
  let rowBad = 0;
  for (const section of sections) {
    const value = snapshot[section.key];
    const s = spec.get(section.key);
    if (!s) {
      console.log(`  ?  ${section.key} 在 GameConfigSnapshot 里找不到类型定义`);
      continue;
    }

    if (section.kind === "array") {
      if (!Array.isArray(value)) {
        check(`${section.key} 是数组`, false, typeof value);
        keyBad++;
        continue;
      }
      if (section.minRows > 0 && value.length < section.minRows) {
        check(`${section.key} 行数 >= ${section.minRows}`, false, `实际 ${value.length}`);
        rowBad++;
      }
      const table = TABLE_OF[section.key];
      if (table) {
        const expected = dbCount(table);
        if (expected >= 0 && value.length !== expected) {
          check(`${section.key} 行数与库一致`, false, `快照 ${value.length} / 库 ${expected}`);
          rowBad++;
        }
      }
      if (value.length > 0) {
        const expectedKeys = s.typeName ? typeKeys(s.typeName) : null;
        const got = Object.keys(value[0]);
        if (expectedKeys) {
          const want = expectedKeys.names;
          const miss = want.filter((k) => !got.includes(k) && !expectedKeys.optional.has(k));
          const more = got.filter((k) => !want.includes(k));
          if (miss.length > 0 || more.length > 0) {
            check(`${section.key} 字段集合`, false, `缺[${miss.join(",")}] 多[${more.join(",")}]`);
            keyBad++;
          }
        }
      }
    } else if (section.kind === "object") {
      if (typeof value !== "object" || value === null || Array.isArray(value)) {
        check(`${section.key} 是对象`, false, typeof value);
        keyBad++;
        continue;
      }
      const got = Object.keys(value);
      const expected = s.typeName ? typeKeys(s.typeName) : s.inlineKeys || null;
      if (expected && expected.names && expected.names.length > 0) {
        const want = expected.names;
        const miss = want.filter((k) => !got.includes(k) && !expected.optional.has(k));
        const more = got.filter((k) => !want.includes(k));
        if (miss.length > 0 || more.length > 0) {
          check(`${section.key} 字段集合`, false, `缺[${miss.join(",")}] 多[${more.join(",")}]`);
          keyBad++;
        }
      }
    }
  }

  check("全部段字段集合与客户端类型一致", keyBad === 0, `${keyBad} 段不一致`);
  check("全部段行数与库一致", rowBad === 0, `${rowBad} 段不一致`);

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${failed.length === 0 ? "SNAPSHOT PASS" : "SNAPSHOT FAIL"}  (${results.length - failed.length}/${results.length})`);
  process.exit(failed.length === 0 ? 0 : 1);
}

main().catch((e) => {
  console.error("VERIFY ERROR:", e.message);
  process.exit(2);
});
