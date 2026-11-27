<?php

namespace Shared\Domain;

use TSF\Db\Db;

/**
 * 角色战斗属性汇总（服务端唯一算法）。
 *
 * 口径照搬参考端 `modules/combat/role-attributes.ts`：
 *
 * ```
 * 基础   = 等级曲线（hp / attack_max / defense_max）× 四维系数
 *         maxMp = round(hp × 0.5) · hpRecover = round(hp × 0.01)
 *         攻/防下限 = 各自上限 × 0.7（三系同值）
 * 加成   = 已穿戴装备（equipment_variants）+ 战魂 + 称号 + 军衔（各取当前等级那一行）
 * 四维   = 只放大**等级曲线那一份**（不放大装备/阶位），避免"装备越好加点越值"的滚雪球
 *         str→物攻 · vit→生命上限/回血/物防 · spi→法攻/道攻/法力 · agi→只加暴击率
 * 战斗力 = Σ 权重 × 取值（区间属性取**两端之和**，maxHp 取单值）
 * ```
 *
 * 契约：算不出来（等级超出曲线）返回 null，调用方**保留存档里的原值**，不要写 0 ——
 * 写 0 等于把一个能玩的号变成 1 击必死。
 */
final class Attributes
{
    /** 与 `ROLE_LEVEL_RATIOS` 同源 */
    private const MP_OF_HP = 0.5;
    private const HP_RECOVER_OF_HP = 0.01;
    private const FLOOR_OF_MAX = 0.7;

    /** 四维每点的放大比例（`growth_scalars.attrPointRatio`，缺省 0.005 = +0.5%） */
    private const DEFAULT_ATTR_POINT_RATIO = 0.005;

    /** 六项攻防的字段名（顺序稳定，便于排查） */
    private const RANGE_KEYS = [
        "physicalAttack",
        "magicAttack",
        "taoistAttack",
        "physicalDefense",
        "magicDefense",
        "taoistDefense",
    ];

    private Db $db;
    private LevelCurve $curves;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->curves = new LevelCurve($db);
    }

    /**
     * 重算并返回**新的**存档数组（不改入参）。
     *
     * 刻意不用引用传参：AOT 编译下 `array &$data` 的写回在部分调用点不生效（实测建号时
     * 算完的属性没进 JSON），改成「传入 → 返回」就没有这个不确定性。
     *
     * @param array $data 角色存档
     * @return array 空数组 = 等级超出曲线，调用方保留原值（不要写 0）
     */
    public function apply(array $data): array
    {
        $level = (int) ($data["level"] ?? 1);
        $summary = $this->compute($level, $data);
        if ($summary === null) {
            return [];
        }
        $data["maxHp"] = $summary["maxHp"];
        $data["hpRecover"] = $summary["hpRecover"];
        $data["maxMp"] = $summary["maxMp"];
        foreach (self::RANGE_KEYS as $key) {
            $data[$key] = $summary[$key];
        }
        $data["combat"] = $summary["combat"];
        // 血蓝：**建号 / 老档没有这两个键时按满值起**（参考端 `initial-role` 同口径），
        // 有值时只做「不越上限」的收边 —— 升级瞬间不自动补满（那是玩法决定）
        $maxHp = (int) $summary["maxHp"];
        $maxMp = (int) $summary["maxMp"];
        $hp = (int) ($data["hp"] ?? 0);
        if ($hp <= 0) {
            $hp = $maxHp;
        } elseif ($hp > $maxHp) {
            $hp = $maxHp;
        }
        $data["hp"] = $hp;
        $mp = (int) ($data["mp"] ?? 0);
        if ($mp <= 0) {
            $mp = $maxMp;
        } elseif ($mp > $maxMp) {
            $mp = $maxMp;
        }
        $data["mp"] = $mp;
        return $data;
    }

    /** @return array|null null = 等级不在曲线内（算不出来） */
    public function compute(int $level, array $data): ?array
    {
        $hp = $this->curves->valueAt("hp", $level);
        $attackMax = $this->curves->valueAt("attack_max", $level);
        $defenseMax = $this->curves->valueAt("defense_max", $level);
        if ($hp === null || $attackMax === null || $defenseMax === null) {
            return null;
        }

        $attrs = is_array($data["attrs"] ?? null) ? $data["attrs"] : [];
        $str = (int) ($attrs["str"] ?? 0);
        $agi = (int) ($attrs["agi"] ?? 0);
        $vit = (int) ($attrs["vit"] ?? 0);
        $spi = (int) ($attrs["spi"] ?? 0);
        $ratio = $this->attrPointRatio();
        $strFactor = 1.0 + $ratio * $str;
        $vitFactor = 1.0 + $ratio * $vit;
        $spiFactor = 1.0 + $ratio * $spi;

        $maxHp = (int) round($hp * $vitFactor);
        $hpRecover = (int) round($hp * self::HP_RECOVER_OF_HP * $vitFactor);
        $maxMp = (int) round($hp * self::MP_OF_HP * $spiFactor);

        $attackMin = (int) round($attackMax * self::FLOOR_OF_MAX);
        $defenseMin = (int) round($defenseMax * self::FLOOR_OF_MAX);
        $ranges = [
            "physicalAttack" => [(int) round($attackMin * $strFactor), (int) round($attackMax * $strFactor)],
            "magicAttack" => [(int) round($attackMin * $spiFactor), (int) round($attackMax * $spiFactor)],
            "taoistAttack" => [(int) round($attackMin * $spiFactor), (int) round($attackMax * $spiFactor)],
            "physicalDefense" => [(int) round($defenseMin * $vitFactor), (int) round($defenseMax * $vitFactor)],
            "magicDefense" => [$defenseMin, $defenseMax],
            "taoistDefense" => [$defenseMin, $defenseMax],
        ];

        // 装备 / 战魂 / 称号 / 军衔：逐项加绝对量（不吃四维系数）
        $bundles = [];
        foreach ($this->equipmentRows($data["equipments"] ?? null) as $row) {
            $bundles[] = $row;
        }
        foreach ($this->growthRows($data) as $row) {
            $bundles[] = $row;
        }
        foreach ($bundles as $row) {
            $maxHp += (int) ($row["max_hp"] ?? 0);
            $hpRecover += (int) ($row["hp_recover"] ?? 0);
            foreach ($this->rangeMap() as $key => $columns) {
                $ranges[$key][0] += (int) ($row[$columns[0]] ?? 0);
                $ranges[$key][1] += (int) ($row[$columns[1]] ?? 0);
            }
        }

        return [
            "maxHp" => $maxHp,
            "hpRecover" => $hpRecover,
            "maxMp" => $maxMp,
            "physicalAttack" => $ranges["physicalAttack"],
            "magicAttack" => $ranges["magicAttack"],
            "taoistAttack" => $ranges["taoistAttack"],
            "physicalDefense" => $ranges["physicalDefense"],
            "magicDefense" => $ranges["magicDefense"],
            "taoistDefense" => $ranges["taoistDefense"],
            "combat" => $this->combatOf($maxHp, $ranges),
            "critRate" => min(1.0, max(0.0, $this->scalar("critRate", 0) + $ratio * $agi)),
        ];
    }

    /** 战斗力 = Σ 权重 × 取值（区间取两端之和） */
    private function combatOf(int $maxHp, array $ranges): int
    {
        $rows = $this->db->select("SELECT `key`, weight FROM combat_weights");
        $total = 0.0;
        foreach ($rows as $row) {
            $key = (string) ($row["key"] ?? "");
            $weight = (float) ($row["weight"] ?? 0);
            if ($key === "maxHp") {
                $total += $maxHp * $weight;
                continue;
            }
            if (isset($ranges[$key]) && is_array($ranges[$key])) {
                $total += ((int) $ranges[$key][0] + (int) $ranges[$key][1]) * $weight;
            }
        }
        return (int) round($total);
    }

    /** @return array<string, array{0: string, 1: string}> 客户端字段 → [下限列, 上限列] */
    private function rangeMap(): array
    {
        return [
            "physicalAttack" => ["physical_attack_min", "physical_attack_max"],
            "magicAttack" => ["magic_attack_min", "magic_attack_max"],
            "taoistAttack" => ["taoist_attack_min", "taoist_attack_max"],
            "physicalDefense" => ["physical_defense_min", "physical_defense_max"],
            "magicDefense" => ["magic_defense_min", "magic_defense_max"],
            "taoistDefense" => ["taoist_defense_min", "taoist_defense_max"],
        ];
    }

    /**
     * 已穿戴装备的属性行。
     *
     * 存档里 `equipments` 是 `槽位 → {id}` 或 `槽位 → "id"`（两代形状都认），
     * 查不到的 id 直接跳过 —— 一件脏装备不该让整份面板算不出来。
     *
     * @return array<int, array>
     */
    private function equipmentRows($equipments): array
    {
        if (!is_array($equipments)) {
            return [];
        }
        $rows = [];
        foreach ($equipments as $slot => $worn) {
            $id = "";
            if (is_array($worn)) {
                $id = (string) ($worn["id"] ?? "");
            } elseif (is_string($worn)) {
                $id = $worn;
            }
            if ($id === "") {
                continue;
            }
            $row = $this->db->first(
                "SELECT max_hp, hp_recover, physical_attack_min, physical_attack_max,"
                . " magic_attack_min, magic_attack_max, taoist_attack_min, taoist_attack_max,"
                . " physical_defense_min, physical_defense_max, magic_defense_min, magic_defense_max,"
                . " taoist_defense_min, taoist_defense_max FROM equipment_variants WHERE id = ?",
                [$id]
            );
            if (count($row) > 0) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** 战魂 / 称号 / 军衔（各自按当前等级取整行；0 = 未激活，不加成） */
    private function growthRows(array $data): array
    {
        $rows = [];
        $pairs = [
            "souls" => (int) ($data["soulOfWar"] ?? 0),
            "titles" => (int) ($data["title"] ?? 0),
            "ranks" => (int) ($data["rank"] ?? 0),
        ];
        foreach ($pairs as $table => $level) {
            if ($level < 1) {
                continue;
            }
            $row = $this->db->first(
                "SELECT max_hp, hp_recover, physical_attack_min, physical_attack_max,"
                . " magic_attack_min, magic_attack_max, taoist_attack_min, taoist_attack_max,"
                . " physical_defense_min, physical_defense_max, magic_defense_min, magic_defense_max,"
                . " taoist_defense_min, taoist_defense_max FROM `" . $table . "` WHERE level = ?",
                [$level]
            );
            if (count($row) > 0) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private function attrPointRatio(): float
    {
        $value = $this->db->first("SELECT value FROM growth_scalars WHERE `key` = 'attrPointRatio'");
        if (count($value) === 0) {
            return self::DEFAULT_ATTR_POINT_RATIO;
        }
        $raw = $value["value"] ?? null;
        if ($raw === null || $raw === "") {
            return self::DEFAULT_ATTR_POINT_RATIO;
        }
        $ratio = (float) $raw;
        return $ratio >= 0.0 ? $ratio : self::DEFAULT_ATTR_POINT_RATIO;
    }

    /** 标量（注意 `Db::value()` 不支持 float 列，见 ExpSettlement 的同类注释） */
    private function scalar(string $key, int $fallback): float
    {
        $row = $this->db->first("SELECT value FROM growth_scalars WHERE `key` = ?", [$key]);
        if (count($row) === 0) {
            return (float) $fallback;
        }
        $raw = $row["value"] ?? null;
        if ($raw === null || $raw === "") {
            return (float) $fallback;
        }
        return (float) $raw;
    }
}
