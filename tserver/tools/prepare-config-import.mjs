#!/usr/bin/env node
/**
 * 把参考端的 `server/data/config-sync.sql`（SQLite dump）转成 MySQL 可导入的 SQL。
 *
 * 只做三件事：
 *   1. 丢掉 SQLite 专属的 `PRAGMA ...`；
 *   2. 会话级加 `ANSI_QUOTES`（dump 里表名/列名是双引号，MySQL 默认把双引号当字符串）；
 *   3. 关掉外键检查（39 张配置表之间没有真外键，但导入顺序不保证）。
 *
 * **不做**内容改写：数值/字符串一个字都不动，避免"导入脚本自己引入偏差"。
 *
 * 用法：
 *   node tserver/tools/prepare-config-import.mjs
 *   docker exec -i olua-mysql mysql -uroot -polua olua_ts < tserver/var/config-import.mysql.sql
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.resolve(HERE, "../..");
const SRC = path.join(REPO, "server/data/config-sync.sql");
const OUT = path.resolve(HERE, "../var/config-import.mysql.sql");

if (!fs.existsSync(SRC)) {
  console.error(`找不到配置快照: ${SRC}`);
  process.exit(1);
}

const raw = fs.readFileSync(SRC, "utf8");

/** 从文件头 `-- counts: a=1,b=2` 解出期望行数，导入后用它核对 */
const countsLine = /^-- counts:\s*(.+)$/m.exec(raw);
const expected = new Map();
if (countsLine) {
  for (const part of countsLine[1].split(",")) {
    const [name, n] = part.split("=");
    if (name && n !== undefined) expected.set(name.trim(), Number(n));
  }
}

const kept = [];
let droppedPragma = 0;
for (const line of raw.split(/\r?\n/)) {
  if (/^\s*PRAGMA\b/i.test(line)) {
    droppedPragma += 1;
    continue;
  }
  kept.push(line);
}

const header = [
  "-- 由 tserver/tools/prepare-config-import.mjs 生成，**不要手改**",
  `-- 来源: server/data/config-sync.sql`,
  "-- 转换: 去 PRAGMA / 加 ANSI_QUOTES / 关外键检查（内容未改）",
  "SET NAMES utf8mb4;",
  "SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES');",
  "SET FOREIGN_KEY_CHECKS = 0;",
  "",
];

fs.mkdirSync(path.dirname(OUT), { recursive: true });
fs.writeFileSync(OUT, header.join("\n") + kept.join("\n") + "\n", "utf8");

const meta = path.resolve(HERE, "../var/config-counts.json");
fs.writeFileSync(meta, JSON.stringify(Object.fromEntries(expected), null, 2) + "\n", "utf8");

console.log(`已写入 ${OUT}（丢弃 PRAGMA ${droppedPragma} 行，期望 ${expected.size} 张表有数据）`);
console.log(`期望行数清单: ${meta}`);
