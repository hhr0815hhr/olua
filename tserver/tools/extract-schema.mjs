#!/usr/bin/env node
/**
 * 从参考服务端的 `server/src/database/database.service.ts` 抽出 77 张表的 DDL，
 * 转成 MySQL 8 方言，产出 `tserver/migrations/001_schema.mysql.sql`。
 *
 * 为什么不手抄：77 张表 / 数百列，手抄必错，而且参考端加列后无法重跑。
 * 为什么不直接跑 SQLite DDL：`CREATE INDEX IF NOT EXISTS`、partial index、函数索引、
 * `AUTOINCREMENT`、`TEXT DEFAULT ''` 在 MySQL 8 里都不成立。
 *
 * 用法：
 *   node tserver/tools/extract-schema.mjs            # 写文件
 *   node tserver/tools/extract-schema.mjs --dry      # 只打印统计
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.resolve(HERE, "../..");
const SRC = path.join(REPO, "server/src/database/database.service.ts");
const OUT = path.resolve(HERE, "../migrations/001_schema.mysql.sql");

const dry = process.argv.includes("--dry");
// 源文件是 CRLF：不归一化的话行尾的 `\r` 会让「去掉行尾逗号」整条失效，生成出 `,,`
const src = fs.readFileSync(SRC, "utf8").replace(/\r/g, "");

//#region 抽取

/** 抽出所有 CREATE TABLE 块（按括号配对收尾，不靠缩进） */
function extractTables(text) {
  const out = [];
  const re = /CREATE TABLE IF NOT EXISTS\s+(\w+)\s*\(/g;
  let m;
  while ((m = re.exec(text)) !== null) {
    const name = m[1];
    const start = re.lastIndex - 1;
    let depth = 0;
    let i = start;
    for (; i < text.length; i += 1) {
      if (text[i] === "(") depth += 1;
      else if (text[i] === ")") {
        depth -= 1;
        if (depth === 0) break;
      }
    }
    out.push({ name, body: text.slice(start + 1, i) });
    re.lastIndex = i + 1;
  }
  return out;
}

/** 抽出索引：CREATE [UNIQUE] INDEX IF NOT EXISTS <name> ON <table> (<cols>) [WHERE ...] */
function extractIndexes(text) {
  const out = [];
  const re = /CREATE\s+(UNIQUE\s+)?INDEX\s+IF NOT EXISTS\s+(\w+)\s+ON\s+(\w+)\s*\(/g;
  let m;
  while ((m = re.exec(text)) !== null) {
    const start = re.lastIndex - 1;
    let depth = 0;
    let i = start;
    for (; i < text.length; i += 1) {
      if (text[i] === "(") depth += 1;
      else if (text[i] === ")") {
        depth -= 1;
        if (depth === 0) break;
      }
    }
    const tail = text.slice(i + 1, i + 200);
    const where = /^\s*WHERE\s+([^\n;]+)/i.exec(tail);
    out.push({
      name: m[2],
      table: m[3],
      cols: text.slice(start + 1, i),
      unique: Boolean(m[1]),
      where: where ? where[1].trim() : "",
    });
    re.lastIndex = i + 1;
  }
  return out;
}

//#endregion

//#region 方言转换

/** 含 JSON 的大列（SQLite 里是 TEXT，MySQL 用 LONGTEXT） */
const JSON_COLUMNS = new Set([
  "data",
  "entries",
  "points",
  "payload",
  "content",
  "detail",
  "out_positions",
  "positions",
  "rewards",
  "effects",
]);

/** 布尔语义列（SQLite 存 0/1） */
const BOOL_COLUMNS = new Set([
  "enabled",
  "recommended",
  "is_default",
  "bound",
  "locked",
  "deleted",
  "visible",
  "loop",
  "simulate_when_empty",
]);

/** 单行清洗：去行尾注释 → 去尾空白 → 去行尾逗号。
 *  顺序不能颠倒：`expire_at INTEGER NOT NULL,   -- 毫秒` 这类行先去注释会留下「逗号 + 空格」，
 *  此时 `,$` 匹配不到，最后 trimEnd 之后逗号就留下来了（生成出 `,,`）。 */
function cleanSqlLine(raw) {
  return raw
    .replace(/\s--.*$/, "")
    .trimEnd()
    .replace(/,$/, "")
    .trimEnd();
}

/** 单列定义解析 */
function parseColumn(line) {
  const m = /^(\w+)\s+([A-Za-z]+)(\([^)]*\))?\s*(.*)$/.exec(line);
  if (!m) return null;
  return {
    col: m[1],
    type: m[2].toUpperCase(),
    rest: (m[4] || "").replace(/\s+/g, " ").trim(),
  };
}

/** 索引列的归一化：只接受「列名」与「单参数函数(列名)」，复杂表达式返回 null */
function normalizeIndexCols(raw) {
  const parts = raw.split(",").map((s) => s.trim()).filter((s) => s !== "");
  const out = [];
  for (const p of parts) {
    const simple = /^`?(\w+)`?(?:\s+(?:ASC|DESC))?$/i.exec(p);
    if (simple) {
      out.push(simple[1]);
      continue;
    }
    const fn = /^[A-Za-z_]+\(\s*`?(\w+)`?\s*\)$/.exec(p);
    if (fn) {
      out.push(fn[1]);
      continue;
    }
    return null;
  }
  return out;
}

/**
 * 抽出 `this.ensureColumn("表", "列", "定义")` —— 这些列在 CREATE TABLE 里没有，
 * 是历次升级补上的（106 处）。不合并的话：索引指向的列不存在、或插数据时缺列。
 */
function extractEnsureColumns(text) {
  const out = [];
  const re = /this\.ensureColumn\(\s*"(\w+)"\s*,\s*"(\w+)"\s*,\s*"([^"]*)"\s*\)/g;
  let m;
  while ((m = re.exec(text)) !== null) {
    out.push({ table: m[1], col: m[2], def: m[3] });
  }
  return out;
}

//#endregion

const tables = extractTables(src);
const rawIndexes = extractIndexes(src);
const ensureColumns = extractEnsureColumns(src);

// `config_meta` 由自举流程建（config-snapshot.ts 的 MARKER_TABLE，表名是模板字符串，抽不到）
if (!tables.some((t) => t.name === "config_meta")) {
  tables.push({
    name: "config_meta",
    body: `
       key   TEXT PRIMARY KEY,
       value TEXT NOT NULL DEFAULT ''
    `,
  });
}

// 索引：归一化 + 记录被跳过的（复杂表达式）
const skippedIndexes = [];
const indexes = [];
const seenIndex = new Set();
for (const idx of rawIndexes) {
  const cols = normalizeIndexCols(idx.cols);
  if (cols === null) {
    skippedIndexes.push(idx);
    continue;
  }
  // 参考端有同一索引声明两次的（SQLite 里 IF NOT EXISTS 幂等，并进建表语句就成了重名）
  const key = `${idx.table}.${idx.name}`;
  if (seenIndex.has(key)) continue;
  seenIndex.add(key);
  indexes.push({ ...idx, cols });
}

console.log(`表: ${tables.length}  索引: ${indexes.length}（跳过复杂表达式 ${skippedIndexes.length}）`);

const generated = [];
const notes = { defaultStripped: [], indexedLongText: [], downgradedPartial: [] };

for (const t of tables) {
  const lines = t.body
    .split("\n")
    .map((l) => l.trim().replace(/,$/, ""))
    .filter((l) => l !== "");
  const tableIdx = indexes.filter((i) => i.table === t.name);

  // 合并 `ensureColumn` 补的列：CREATE TABLE 是初版形状，历次升级的列只在这里
  const existingCols = new Set();
  for (const l of lines) {
    const c = parseColumn(l);
    if (c) existingCols.add(c.col);
  }
  for (const e of ensureColumns) {
    if (e.table !== t.name || existingCols.has(e.col)) continue;
    existingCols.add(e.col);
    lines.push(`${e.col} ${e.def}`);
  }

  // ---- 第一遍：先收集「这张表被索引到的列」----
  // 必须放在列转换之前：约束行（UNIQUE (...)）出现在列定义之后，
  // 边转边收集会让先出现的列按 LONGTEXT 落库，随后建索引直接报
  // `BLOB/TEXT column used in key specification without a key length`。
  const indexedCols = new Set();
  for (const i of tableIdx) for (const c of i.cols) indexedCols.add(c);
  for (const rawLine of lines) {
    if (/^--/.test(rawLine)) continue;
    const l = cleanSqlLine(rawLine);
    if (/^(PRIMARY KEY|UNIQUE)\s*\(/i.test(l)) {
      const inner = /\(([^)]*)\)/.exec(l);
      if (inner) for (const c of inner[1].split(",")) indexedCols.add(c.trim());
      continue;
    }
    const c = parseColumn(l);
    if (c && /\b(PRIMARY\s+KEY|UNIQUE)\b/i.test(c.rest)) indexedCols.add(c.col);
  }

  const colParts = [];
  const constraintParts = [];
  const uniqueKeys = [];

  for (const rawLine of lines) {
    // SQL 注释行（模板字符串里带着建表说明），直接丢弃
    if (/^--/.test(rawLine)) continue;
    // 行尾注释也去掉（`zone_id BIGINT NOT NULL, -- 说明`）
    const line = cleanSqlLine(rawLine);
    if (line === "") continue;

    if (/^(PRIMARY KEY|UNIQUE|FOREIGN KEY|CHECK|CONSTRAINT)\b/i.test(line)) {
      constraintParts.push("  " + line);
      const uniq = /^UNIQUE\s*\(([^)]*)\)/i.exec(line);
      if (uniq) for (const c of uniq[1].split(",")) indexedCols.add(c.trim());
      const pk = /^PRIMARY KEY\s*\(([^)]*)\)/i.exec(line);
      if (pk) for (const c of pk[1].split(",")) indexedCols.add(c.trim());
      continue;
    }

    const col = parseColumn(line);
    if (!col) {
      colParts.push("  " + line);
      continue;
    }

    const isPk = /\bPRIMARY\s+KEY\b/i.test(col.rest);
    const isUnique = /\bUNIQUE\b/i.test(col.rest);
    if (isPk) indexedCols.add(col.col);
    if (isUnique) indexedCols.add(col.col);

    // 去掉内联唯一约束（改成表级 UNIQUE KEY，否则 LONGTEXT 上建索引直接报错）
    let rest = col.rest.replace(/\bUNIQUE\b/gi, "").replace(/\s+/g, " ").trim();
    rest = rest.replace(/\bAUTOINCREMENT\b/gi, "AUTO_INCREMENT");
    // 列级 REFERENCES 在 MySQL 里会被静默忽略（要真外键得写表级 CONSTRAINT）；剥掉免得误导
    rest = rest.replace(/\bREFERENCES\s+\w+\s*\([^)]*\)(\s+ON\s+(DELETE|UPDATE)\s+\w+)*/gi, "").replace(/\s+/g, " ").trim();

    const looksLikeId = /(^|_)(id|key|code|type|status|mode|kind|channel|slot)$/.test(col.col);
    const looksLikeShort =
      /(^|_)(name|label|src|icon|path|file|username|email)$/.test(col.col) ||
      /^(occupation|sex|class|title|desc|description|remark|note|tips)$/.test(col.col);

    let sqlType;
    if (col.type === "TEXT") {
      if (isPk || indexedCols.has(col.col)) sqlType = "VARCHAR(191)";
      else if (JSON_COLUMNS.has(col.col)) sqlType = "LONGTEXT";
      else if (looksLikeId || looksLikeShort) sqlType = "VARCHAR(191)";
      else sqlType = "LONGTEXT";
    } else if (col.type === "INTEGER" || col.type === "INT") {
      if (/_at$/.test(col.col)) sqlType = "BIGINT";
      else if (BOOL_COLUMNS.has(col.col)) sqlType = "TINYINT(1)";
      else sqlType = "BIGINT";
    } else if (col.type === "REAL" || col.type === "DOUBLE" || col.type === "FLOAT") {
      sqlType = "DOUBLE";
    } else if (col.type === "BLOB") {
      sqlType = "LONGBLOB";
    } else {
      sqlType = col.type;
    }

    // MySQL 的 TEXT/BLOB 列不能有 DEFAULT（8.0.13 起只支持表达式形式）—— 剥掉并记账
    if ((sqlType === "LONGTEXT" || sqlType === "LONGBLOB") && /\bDEFAULT\b/i.test(rest)) {
      notes.defaultStripped.push(`${t.name}.${col.col}`);
      rest = rest.replace(/\bDEFAULT\s+(?:'[^']*'|"[^"]*"|[^\s]+)/i, "").replace(/\s+/g, " ").trim();
    }

    if (isUnique) uniqueKeys.push({ col: col.col, sqlType });

    colParts.push(`  \`${col.col}\` ${sqlType}${rest ? " " + rest : ""}`);
  }

  for (const u of uniqueKeys) {
    const part = u.sqlType === "LONGTEXT" ? `\`${u.col}\`(191)` : `\`${u.col}\``;
    uniqueKeys.push;
    constraintParts.push(`  UNIQUE KEY \`uq_${t.name}_${u.col}\` (${part})`);
  }

  const indexParts = [];
  for (const i of tableIdx) {
    const kind = i.unique ? "UNIQUE KEY" : "KEY";
    // 被索引的列若仍是 LONGTEXT，只能前缀索引
    const parts = i.cols.map((c) => {
      const colDef = colParts.find((p) => p.startsWith(`  \`${c}\``));
      if (colDef && /LONGTEXT/.test(colDef)) {
        notes.indexedLongText.push(`${t.name}.${c}`);
        return `\`${c}\`(191)`;
      }
      return `\`${c}\``;
    });
    if (i.where) notes.downgradedPartial.push(`${i.name} ON ${i.table} WHERE ${i.where}`);
    indexParts.push(`  ${kind} \`${i.name}\` (${parts.join(", ")})`);
  }

  const all = [...colParts, ...constraintParts, ...indexParts];
  generated.push(
    [
      `CREATE TABLE IF NOT EXISTS \`${t.name}\` (`,
      all.join(",\n"),
      ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    ].join("\n")
  );
}

console.log(
  `TEXT 默认值被剥掉: ${notes.defaultStripped.length} 列；前缀索引: ${notes.indexedLongText.length} 列；partial index 降级: ${notes.downgradedPartial.length} 个`
);

if (dry) process.exit(0);

const head = [
  "-- 由 tserver/tools/extract-schema.mjs 生成，**不要手改**",
  `-- 来源: server/src/database/database.service.ts（${tables.length} 张表）`,
  "-- 方言: MySQL 8 / utf8mb4",
  "--",
  "-- 与 SQLite 原库的刻意差异（都是方言必需，不是业务选择）：",
  "--   1. TEXT PRIMARY KEY → VARCHAR(191)（MySQL 索引长度）；",
  "--   2. 被索引的 TEXT → VARCHAR(191)；JSON 大列 → LONGTEXT；",
  "--   3. TEXT/BLOB 的 DEFAULT 被剥掉（MySQL 8 不允许），写入方必须显式赋值；",
  "--   4. CREATE INDEX IF NOT EXISTS 并入建表语句；partial index 降级为普通索引；",
  "--   5. 函数索引（如 LOWER(email)）退化为列索引。",
  "",
  "SET NAMES utf8mb4;",
  "SET FOREIGN_KEY_CHECKS = 0;",
  "",
];

const tail = ["", "SET FOREIGN_KEY_CHECKS = 1;"];

const detail = [];
if (notes.defaultStripped.length > 0) {
  detail.push("-- 剥掉默认值的列：");
  detail.push("--   " + notes.defaultStripped.join(", "));
}
if (notes.indexedLongText.length > 0) {
  detail.push("-- 使用前缀索引的列：");
  detail.push("--   " + notes.indexedLongText.join(", "));
}
if (notes.downgradedPartial.length > 0) {
  detail.push("-- partial index 降级为普通索引：");
  for (const d of notes.downgradedPartial) detail.push("--   " + d);
}
if (skippedIndexes.length > 0) {
  detail.push("-- 无法表达的复杂表达式索引（已跳过）：");
  for (const s of skippedIndexes) detail.push(`--   ${s.name} ON ${s.table} (${s.cols.replace(/\s+/g, " ")})`);
}

fs.mkdirSync(path.dirname(OUT), { recursive: true });
fs.writeFileSync(OUT, [...head, ...generated, ...(detail.length ? [""] : []), ...detail, ...tail].join("\n") + "\n", "utf8");
console.log(`已写入 ${OUT}`);
