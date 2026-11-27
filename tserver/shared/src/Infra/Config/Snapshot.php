<?php

namespace Shared\Infra\Config;

use Shared\Infra\Db\DbFactory;
use TSF\Db\Db;

/**
 * 玩家侧配置快照（32 段）。
 *
 * ## 为什么不是「逐段手抄 DTO」
 *
 * 参考端 32 个 DTO 的 `from(row)` 绝大多数就是「列名 snake→camel」，少数是布尔化
 * （`bind_on_drop === 1`）与 JSON 反序列化。手抄 32 份映射既慢又会漂。
 * 这里改成：**列类型从 information_schema 读**、名字按 camel 规则转、值按列类型强转，
 * 只有「列名与客户端字段名不同」的段（`audio_key→key`、`drop_params→drop` 等）走显式映射。
 *
 * ## 契约由客户端类型兜底
 *
 * 段名与每段字段集合以 `client/assets/ui/utils/net/ApiModels.ts`（OpenAPI 生成物）为准，
 * 校验脚本 `tserver/tools/verify-snapshot.mjs` 逐段比对字段集合与行数 —— 少一个字段客户端就
 * 读不到，多一个字段说明两侧契约已经漂了。
 */
final class Snapshot
{
    /** 平铺成列的标量属性 → 客户端 `attributes` 里的键 */
    private const ATTR_SCALARS = [
        "max_hp" => "maxHp",
        "hp_recover" => "hpRecover",
    ];

    /** 成对出现的区间属性（列名是 `<base>_min` / `<base>_max`）→ 客户端 `{min,max}` */
    private const ATTR_RANGES = [
        "physical_attack" => "physicalAttack",
        "magic_attack" => "magicAttack",
        "taoist_attack" => "taoistAttack",
        "physical_defense" => "physicalDefense",
        "magic_defense" => "magicDefense",
        "taoist_defense" => "taoistDefense",
    ];

    private Db $db;

    /** @var array<string, array<string, string>> 表 → 列 → column_type（只读一次） */
    private array $columns = [];

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** 配置版本（管理端每写一次 +1；`GET /game-config/version` 与快照缓存都用它） */
    public function version(): int
    {
        $v = $this->db->value("SELECT value FROM config_meta WHERE `key` = 'config_version'", [], "0");
        return (int) $v;
    }

    /**
     * 构造快照（32 段，顺序与客户端契约清单一致）。
     *
     * @return array
     */
    public function build(): array
    {
        return [
            "titles" => $this->attributesRows("titles"),
            "souls" => $this->attributesRows("souls"),
            "ranks" => $this->attributesRows("ranks"),
            "equipments" => $this->equipments(),
            "drugs" => $this->rows("drugs"),
            "moneyItems" => $this->rows("money_items"),
            "levelScrolls" => $this->rows("level_scrolls"),
            "items" => $this->rows("items"),
            "monsters" => $this->attributesRows("monsters", false),
            "monsterPresentations" => $this->monsterPresentations(),
            "npcs" => $this->rows("npcs"),
            "fashions" => $this->attributesRows("fashions"),
            "levelCurves" => $this->rows("role_level_curves"),
            "growthScalars" => $this->rows("growth_scalars"),
            "combatWeights" => $this->combatWeights(),
            "mallCategories" => $this->mallCategories(),
            "mallGoods" => $this->rowsExcept("mall_goods", ["updatedAt"]),
            "dropTables" => $this->rows("drop_tables"),
            "monsterDrops" => $this->rows("monster_drops"),
            "skills" => $this->rows("skills"),
            "statuses" => $this->rows("statuses"),
            "quests" => $this->rows("quests"),
            "achievements" => $this->achievements(),
            "maps" => $this->maps(),
            "mapTypes" => self::mapTypes(),
            "uiEffects" => $this->uiEffects(),
            "equipmentSlots" => $this->renamedRows("equipment_slots", ["sortOrder" => "order"], []),
            "equipmentMeta" => $this->singleObject("equipment_meta", [
                "prefixRates" => "prefix_rates",
                "suffixRates" => "suffix_rates",
                "prefixLabels" => "prefix_labels",
                "suffixLabels" => "suffix_labels",
                "prefixColors" => "prefix_colors",
                "suffixColors" => "suffix_colors",
                "updatedAt" => "updated_at",
            ]),
            "runtimeParams" => $this->singleObject("runtime_params", [
                // 客户端只认这三块 + 更新时间（monster_ai / movement / cast_range / aoi 不下发）
                "drop" => "drop_params",
                "autoBattle" => "auto_battle",
                "guild" => "guild_rules",
                "updatedAt" => "updated_at",
            ]),
            "guideSteps" => $this->guideSteps(),
            "audio" => $this->audio(),
            "equipmentAppearance" => $this->singleObject("equipment_appearance", [
                "borders" => "borders",
                "backgrounds" => "backgrounds",
                "customBorders" => "custom_borders",
                "customBackgrounds" => "custom_backgrounds",
                "updatedAt" => "updated_at",
            ]),
        ];
    }

    //#region 段构造

    /** 通用数组段：列名 camel 化 + 按列类型强转 */
    private function rows(string $table): array
    {
        $raw = $this->db->select("SELECT * FROM `" . $table . "`");
        $meta = $this->columnTypes($table);
        $out = [];
        foreach ($raw as $row) {
            $item = [];
            foreach ($row as $col => $value) {
                $item[self::camel((string) $col)] = self::coerce($value, $meta[(string) $col] ?? "");
            }
            $out[] = $item;
        }
        return $out;
    }

    /** 单行对象段：按显式字段映射取（列名与客户端字段名不同的段只走这里） */
    private function singleObject(string $table, array $fieldMap): array
    {
        $row = $this->db->first("SELECT * FROM `" . $table . "` LIMIT 1");
        $out = [];
        foreach ($fieldMap as $clientKey => $column) {
            if (!array_key_exists($column, $row)) {
                $out[$clientKey] = null;
                continue;
            }
            $out[$clientKey] = self::jsonish($row[$column]);
        }
        return $out;
    }

    /** 从一行里抽 `attributes`（装备行、称号行、怪物行共用同一套列名） */
    private static function attributesOf(array $row): array
    {
        $attributes = [];
        foreach (self::ATTR_SCALARS as $column => $clientKey) {
            if (array_key_exists($column, $row)) {
                $attributes[$clientKey] = (int) $row[$column];
            }
        }
        foreach (self::ATTR_RANGES as $base => $clientKey) {
            $minCol = $base . "_min";
            $maxCol = $base . "_max";
            if (array_key_exists($minCol, $row) && array_key_exists($maxCol, $row)) {
                $attributes[$clientKey] = ["min" => (int) $row[$minCol], "max" => (int) $row[$maxCol]];
            }
        }
        return $attributes;
    }

    /**
     * 带 `attributes` 聚合的段（titles / souls / ranks / fashions / monsters）。
     *
     * 这些表把战斗属性**平铺成列**（`physical_attack_min` / `..._max` …），
     * 而客户端要的是嵌套的 `attributes` 对象。平铺列从顶层移除，只保留聚合结果 ——
     * 留着会让契约多出一堆字段（校验脚本会当场报）。
     */
    private function attributesRows(string $table, bool $withScalars = true): array
    {
        $raw = $this->db->select("SELECT * FROM `" . $table . "`");
        $meta = $this->columnTypes($table);
        $out = [];
        foreach ($raw as $row) {
            $attributes = [];
            $consumed = [];
            if ($withScalars) {
                foreach (self::ATTR_SCALARS as $column => $clientKey) {
                    if (array_key_exists($column, $row)) {
                        $attributes[$clientKey] = (int) $row[$column];
                        $consumed[$column] = true;
                    }
                }
            }
            foreach (self::ATTR_RANGES as $base => $clientKey) {
                $minCol = $base . "_min";
                $maxCol = $base . "_max";
                if (array_key_exists($minCol, $row) && array_key_exists($maxCol, $row)) {
                    $attributes[$clientKey] = ["min" => (int) $row[$minCol], "max" => (int) $row[$maxCol]];
                    $consumed[$minCol] = true;
                    $consumed[$maxCol] = true;
                }
            }
            $item = [];
            foreach ($row as $col => $value) {
                if (isset($consumed[(string) $col])) {
                    continue;
                }
                $item[self::camel((string) $col)] = self::coerce($value, $meta[(string) $col] ?? "");
            }
            if (count($attributes) > 0) {
                $item["attributes"] = $attributes;
            }
            $out[] = $item;
        }
        return $out;
    }

    /** 通用段，但去掉若干客户端不消费的字段（如 `updatedAt`） */
    private function rowsExcept(string $table, array $dropKeys): array
    {
        return $this->renamedRows($table, [], $dropKeys);
    }

    /** 通用段 + 键改名 + 去字段 */
    private function renamedRows(string $table, array $rename, array $dropKeys): array
    {
        $raw = $this->db->select("SELECT * FROM `" . $table . "`");
        $meta = $this->columnTypes($table);
        $drop = [];
        foreach ($dropKeys as $key) {
            $drop[$key] = true;
        }
        $out = [];
        foreach ($raw as $row) {
            $item = [];
            foreach ($row as $col => $value) {
                $camel = self::camel((string) $col);
                $key = $rename[$camel] ?? $camel;
                $item[$key] = self::coerce($value, $meta[(string) $col] ?? "");
            }
            foreach ($drop as $key => $_) {
                unset($item[$key]);
            }
            $out[] = $item;
        }
        return $out;
    }

    /** 怪物表现段：`content_width/height` → `contentSize`，`out_offset_x/y` → `outOffset` */
    private function monsterPresentations(): array
    {
        $raw = $this->db->select("SELECT * FROM monster_presentation");
        $out = [];
        foreach ($raw as $row) {
            $speedRate = self::jsonish($row["speed_rate"] ?? null);
            $out[] = [
                "id" => (string) ($row["id"] ?? ""),
                "icon" => (string) ($row["icon"] ?? ""),
                "out" => (string) ($row["out"] ?? ""),
                "outOffset" => [
                    "x" => (int) ($row["out_offset_x"] ?? 0),
                    "y" => (int) ($row["out_offset_y"] ?? 0),
                ],
                "contentSize" => [
                    "width" => (int) ($row["content_width"] ?? 0),
                    "height" => (int) ($row["content_height"] ?? 0),
                ],
                "moveSpeed" => (int) ($row["move_speed"] ?? 0),
                "aggressive" => ((int) ($row["aggressive"] ?? 0)) === 1,
                "detectRange" => (int) ($row["detect_range"] ?? 0),
                "speedRate" => is_array($speedRate) ? $speedRate : null,
            ];
        }
        return $out;
    }

    /** 商城分类：`goodCount` 是算出来的（该分类下的商品数） */
    private function mallCategories(): array
    {
        $raw = $this->db->select("SELECT * FROM mall_categories");
        $counts = [];
        $rows = $this->db->select("SELECT category_id, COUNT(1) AS n FROM mall_goods GROUP BY category_id");
        foreach ($rows as $row) {
            $counts[(string) ($row["category_id"] ?? "")] = (int) ($row["n"] ?? 0);
        }
        $out = [];
        foreach ($raw as $row) {
            $id = (string) ($row["id"] ?? "");
            $out[] = [
                "id" => $id,
                "label" => (string) ($row["label"] ?? ""),
                "sortOrder" => (int) ($row["sort_order"] ?? 0),
                "goodCount" => $counts[$id] ?? 0,
                "updatedAt" => (int) ($row["updated_at"] ?? 0),
            ];
        }
        return $out;
    }

    /** 成就：平铺的 condition_* / reward_* 收敛成两个嵌套对象 */
    private function achievements(): array
    {
        $raw = $this->db->select("SELECT * FROM achievements");
        $out = [];
        foreach ($raw as $row) {
            $items = self::jsonish($row["reward_items"] ?? null);
            $out[] = [
                "id" => (string) ($row["id"] ?? ""),
                "category" => (string) ($row["category"] ?? ""),
                "label" => (string) ($row["label"] ?? ""),
                "description" => (string) ($row["description"] ?? ""),
                "condition" => [
                    "type" => (string) ($row["condition_type"] ?? ""),
                    "target" => (string) ($row["condition_target"] ?? ""),
                    "count" => (int) ($row["condition_count"] ?? 0),
                ],
                "rewards" => [
                    "bindGold" => (int) ($row["reward_bind_gold"] ?? 0),
                    "exp" => (int) ($row["reward_exp"] ?? 0),
                    "items" => is_array($items) ? $items : [],
                ],
                "sortOrder" => (int) ($row["sort_order"] ?? 0),
                "hidden" => ((int) ($row["hidden"] ?? 0)) === 1,
                "updatedAt" => (int) ($row["updated_at"] ?? 0),
            ];
        }
        return $out;
    }

    /** 界面特效：`effect_key` 在客户端叫 `key`，且不下发审计列 */
    private function uiEffects(): array
    {
        return $this->renamedRows("ui_effects", ["effectKey" => "key"], ["updatedAt", "updatedBy"]);
    }

    /**
     * 装备段：**变体行 × 基础件** 的联接。
     *
     * `equipment_variants` 每行是「基础件 + 前缀 + 后缀」的**最终值**（#655 起不再由客户端乘倍率），
     * 但外观/职业/槽位这些只在 `equipments` 上，所以必须 join。属性取**变体行**的列（已是最终值）。
     */
    private function equipments(): array
    {
        $bases = [];
        foreach ($this->db->select("SELECT * FROM equipments") as $row) {
            $bases[(string) ($row["id"] ?? "")] = $row;
        }
        $meta = $this->columnTypes("equipment_variants");
        $out = [];
        foreach ($this->db->select("SELECT * FROM equipment_variants") as $variant) {
            $base = $bases[(string) ($variant["base_id"] ?? "")] ?? [];
            $tags = self::jsonish($base["tags"] ?? null);
            $outPositions = self::jsonish($base["out_positions"] ?? null);
            $out[] = [
                "id" => (string) ($variant["id"] ?? ""),
                "baseId" => (string) ($variant["base_id"] ?? ""),
                "prefix" => (int) ($variant["prefix"] ?? 0),
                "suffix" => (int) ($variant["suffix"] ?? 0),
                "slot" => (string) ($base["slot"] ?? ""),
                "level" => (int) ($variant["level"] ?? 0),
                "sellPrice" => (int) ($variant["sell_price"] ?? 0),
                "label" => (string) ($variant["label"] ?? ""),
                "description" => (string) ($base["description"] ?? ""),
                "occupation" => (string) ($base["occupation"] ?? ""),
                "sex" => (string) ($base["sex"] ?? ""),
                "icon" => (string) ($base["icon"] ?? ""),
                "inAtlas" => (string) ($base["in_atlas"] ?? ""),
                "outAtlas" => (string) ($base["out_atlas"] ?? ""),
                "tags" => is_array($tags) ? $tags : [],
                "outScale" => (float) ($base["out_scale"] ?? 0),
                "inScaleX" => (float) ($base["in_scale_x"] ?? 0),
                "inScaleY" => (float) ($base["in_scale_y"] ?? 0),
                "inRotate" => (float) ($base["in_rotate"] ?? 0),
                "inPosX" => (float) ($base["in_pos_x"] ?? 0),
                "inPosY" => (float) ($base["in_pos_y"] ?? 0),
                "outPositions" => is_array($outPositions) ? $outPositions : [],
                "attributes" => self::attributesOf($variant),
                "bindOnDrop" => ((int) ($base["bind_on_drop"] ?? 0)) === 1,
                "updatedAt" => (int) ($variant["updated_at"] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * 地图段：`maps`（几何/名称/类型）+ `map_rules`（房间与传送）+ 三张「按图分表」的子表拼装。
     *
     * 客户端要的是「一张图一行、子数据内嵌」，所以这里按 map_id 分组后一次组装，
     * 不是把每张子表单独下发（那会让客户端自己在运行时 join）。
     */
    private function maps(): array
    {
        $rules = [];
        foreach ($this->db->select("SELECT * FROM map_rules") as $row) {
            $rules[(string) ($row["map_id"] ?? "")] = $row;
        }
        $npcs = [];
        foreach ($this->db->select("SELECT * FROM map_npcs") as $row) {
            $mid = (string) ($row["map_id"] ?? "");
            $npcs[$mid][] = [
                "npcId" => (string) ($row["npc_id"] ?? ""),
                "x" => (int) ($row["cx"] ?? 0),
                "y" => (int) ($row["cy"] ?? 0),
            ];
        }
        $spawns = [];
        foreach ($this->db->select("SELECT * FROM map_spawn_areas") as $row) {
            $mid = (string) ($row["map_id"] ?? "");
            $spawns[$mid][] = [
                "monsterKey" => (string) ($row["monster_key"] ?? ""),
                "cx" => (int) ($row["cx"] ?? 0),
                "cy" => (int) ($row["cy"] ?? 0),
            ];
        }
        $collisions = [];
        foreach ($this->db->select("SELECT * FROM map_collisions") as $row) {
            $mid = (string) ($row["map_id"] ?? "");
            $points = self::jsonish($row["points"] ?? null);
            $collisions[$mid][] = ["points" => is_array($points) ? $points : []];
        }

        $out = [];
        foreach ($this->db->select("SELECT * FROM maps") as $row) {
            $mid = (string) ($row["map_id"] ?? "");
            $rule = $rules[$mid] ?? [];
            $reviveX = (int) ($row["revive_cx"] ?? 0);
            $reviveY = (int) ($row["revive_cy"] ?? 0);
            $type = (string) ($row["type"] ?? "0");
            $out[] = [
                "id" => $mid,
                "label" => (string) ($row["label"] ?? ""),
                "type" => $type,
                "typeLabel" => $type === "1" ? "野外地图" : "安全地图",
                "level" => (int) ($row["level"] ?? 1),
                "npcs" => $npcs[$mid] ?? [],
                "revive" => ($reviveX === 0 && $reviveY === 0) ? null : ["x" => $reviveX, "y" => $reviveY],
                "spawnAreas" => $spawns[$mid] ?? [],
                "collisions" => $collisions[$mid] ?? [],
                "maxPlayersPerRoom" => (int) ($rule["max_players_per_room"] ?? 30),
                "maxChannels" => (int) ($rule["max_channels"] ?? 1),
                "transferCostMoney" => (int) ($rule["transfer_cost_money"] ?? 0),
            ];
        }
        return $out;
    }

    /** 战斗力权重：`combat_weights(key, weight)` → `{ key: weight }` */
    private function combatWeights(): array
    {
        $rows = $this->db->select("SELECT `key`, weight FROM combat_weights");
        $out = [];
        foreach ($rows as $row) {
            $out[(string) ($row["key"] ?? "")] = (float) ($row["weight"] ?? 0);
        }
        return $out;
    }

    /** 新手引导步骤：`guide_settings.steps` 是一段 JSON 数组 */
    private function guideSteps(): array
    {
        $row = $this->db->first("SELECT steps FROM guide_settings LIMIT 1");
        $decoded = self::jsonish($row["steps"] ?? null);
        return is_array($decoded) ? $decoded : [];
    }

    /** 音效：列名 `audio_key` 在客户端叫 `key` */
    private function audio(): array
    {
        $rows = $this->db->select("SELECT * FROM audio_settings");
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                "key" => (string) ($row["audio_key"] ?? ""),
                "filePath" => (string) ($row["file_path"] ?? ""),
                "volume" => (int) ($row["volume"] ?? 0),
                "loop" => ((int) ($row["loop"] ?? 0)) === 1,
                "enabled" => ((int) ($row["enabled"] ?? 0)) === 1,
            ];
        }
        return $out;
    }

    /** 地图类型分组（常量，不是表；与参考端 MAP_TYPE_VALUES / MAP_TYPE_LABELS 同源） */
    private static function mapTypes(): array
    {
        return [
            ["type" => "0", "label" => "安全地图"],
            ["type" => "1", "label" => "野外地图"],
        ];
    }

    //#endregion

    //#region 类型转换

    /** @return array<string, string> 列 → column_type（如 bigint / tinyint(1) / varchar(191)），读一次缓存 */
    private function columnTypes(string $table): array
    {
        $hit = $this->columns[$table] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        $rows = $this->db->select(
            "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type FROM information_schema.columns"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            [$table]
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) ($row["name"] ?? "")] = strtolower((string) ($row["type"] ?? ""));
        }
        $this->columns[$table] = $map;
        return $map;
    }

    /** 按 MySQL 列类型强转（PDO 取回来全是字符串，客户端要的是 number / boolean） */
    private static function coerce($value, string $columnType)
    {
        if ($value === null) {
            return null;
        }
        if ($columnType === "") {
            return $value;
        }
        if (strpos($columnType, "tinyint(1)") === 0) {
            return ((int) $value) === 1;
        }
        if (strpos($columnType, "int") !== false) {
            return (int) $value;
        }
        if (strpos($columnType, "double") === 0 || strpos($columnType, "float") === 0 || strpos($columnType, "decimal") === 0) {
            return (float) $value;
        }
        // 文本类：能解析成对象/数组的就是 JSON 列（自描述，不必维护列名白名单）
        return self::jsonish($value);
    }

    /** 字符串里装着 JSON 就解出来，否则原样返回 */
    private static function jsonish($value)
    {
        if (!is_string($value)) {
            return $value;
        }
        $trimmed = trim($value);
        if ($trimmed === "") {
            return $value;
        }
        $first = $trimmed[0];
        if ($first !== "{" && $first !== "[") {
            return $value;
        }
        $decoded = json_decode($trimmed, true);
        return is_array($decoded) ? $decoded : $value;
    }

    /** snake_case → camelCase（列名映射的唯一规则） */
    public static function camel(string $snake): string
    {
        if (strpos($snake, "_") === false) {
            return $snake;
        }
        $parts = explode("_", $snake);
        $out = (string) array_shift($parts);
        foreach ($parts as $part) {
            if ($part === "") {
                continue;
            }
            $out .= ucfirst($part);
        }
        return $out;
    }

    //#endregion
}
