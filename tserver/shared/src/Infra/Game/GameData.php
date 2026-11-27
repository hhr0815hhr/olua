<?php

namespace Shared\Infra\Game;

use Shared\Domain\LevelCurve;
use Shared\Domain\StatSource;
use TSF\Db\Db;

/**
 * 玩法配置的**唯一读取口**（曲线 / 标量 / 战斗权重 / 装备数值 / 碰撞 / 经验倍率）。
 *
 * Domain 层只吃数组，读库全在这里：这样公式可以单测，配置来源也只此一处。
 * 进程内缓存：这些表是"改了要重载"的运维数据，不是每帧都会变的东西。
 */
final class GameData implements StatSource
{
    private Db $db;

    /** @var array<int, array>|null */
    private ?array $curveRows = null;

    private ?LevelCurve $curves = null;

    /** @var array<string, float>|null */
    private ?array $scalars = null;

    /** @var array<int, array>|null key → weight */
    private ?array $weights = null;

    /** @var array<string, array>|null 装备 id → 数值行 */
    private ?array $equipment = null;

    /** @var array<string, int> mapId → exp_rate */
    private array $expRates = [];

    /** @var array<string, array>|null mapId → 多边形列表 */
    private ?array $collisions = null;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** 等级曲线（Domain 对象，纯计算） */
    public function levelCurve(): LevelCurve
    {
        if ($this->curves === null) {
            $this->curves = new LevelCurve($this->curveRows());
        }
        return $this->curves;
    }

    /** 属性计算器（曲线 + 数据端口都指向这份配置） */
    public function attributes(): \Shared\Domain\Attributes
    {
        return new \Shared\Domain\Attributes($this->levelCurve(), $this);
    }

    /** @return array<int, array> */
    public function curveRows(): array
    {
        if ($this->curveRows === null) {
            $this->curveRows = $this->db->select(
                "SELECT curve, seq, from_level, to_level, start_value, per_level, accel"
                . " FROM role_level_curves ORDER BY curve ASC, from_level ASC"
            );
        }
        return $this->curveRows;
    }

    /** 某个成长标量（`growth_scalars`）；缺行返回默认值 */
    public function scalar(string $key, float $default = 0.0): float
    {
        $all = $this->scalars();
        if (!array_key_exists($key, $all)) {
            return $default;
        }
        return $all[$key];
    }

    /** @return array<string, float> */
    public function scalars(): array
    {
        if ($this->scalars === null) {
            $this->scalars = [];
            foreach ($this->db->select("SELECT `key`, value FROM growth_scalars") as $row) {
                $key = (string) ($row["key"] ?? "");
                if ($key === "") {
                    continue;
                }
                $this->scalars[$key] = (float) ($row["value"] ?? 0.0);
            }
        }
        return $this->scalars;
    }

    /** 单件装备的数值行（变体解析成基础装备；不是装备返回空） */
    public function equipmentRow(string $goodId): array
    {
        $all = $this->equipmentTable();
        if (isset($all[$goodId])) {
            return $all[$goodId];
        }
        $variant = $this->db->first("SELECT base_id FROM equipment_variants WHERE id = ?", [$goodId]);
        $baseId = (string) ($variant["base_id"] ?? "");
        return $baseId !== "" && isset($all[$baseId]) ? $all[$baseId] : [];
    }

    /** 战魂 / 称号 / 军衔按等级取整行 */
    public function growthRow(string $table, int $level): array
    {
        if ($level < 1) {
            return [];
        }
        return $this->db->first(
            "SELECT max_hp, hp_recover, physical_attack_min, physical_attack_max,"
            . " magic_attack_min, magic_attack_max, taoist_attack_min, taoist_attack_max,"
            . " physical_defense_min, physical_defense_max, magic_defense_min, magic_defense_max,"
            . " taoist_defense_min, taoist_defense_max FROM `" . $table . "` WHERE level = ?",
            [$level]
        );
    }

    /** StatSource 端口方法：战斗力权重 */
    public function weights(): array
    {
        return $this->combatWeights();
    }

    /** @return array<int, array> 战斗力权重（key → weight） */
    public function combatWeights(): array
    {
        if ($this->weights === null) {
            $this->weights = $this->db->select("SELECT `key`, weight FROM combat_weights");
        }
        return $this->weights;
    }

    /**
     * 角色身上每件装备的数值行（已把变体解析成基础装备）。
     *
     * @param array $equipments 存档里的 `equipments`（slot → {id}）
     * @return array<string, array> 装备 id → 数值行
     */
    public function equipmentStats(array $equipments): array
    {
        $all = $this->equipmentTable();
        $out = [];
        foreach ($equipments as $slot => $worn) {
            if (!is_array($worn)) {
                continue;
            }
            $id = (string) ($worn["id"] ?? "");
            if ($id === "") {
                continue;
            }
            if (isset($all[$id])) {
                $out[$id] = $all[$id];
                continue;
            }
            // 变体 id（weapon_1_p2s0）不在基表里：走 equipment_variants.base_id
            $variant = $this->db->first("SELECT base_id FROM equipment_variants WHERE id = ?", [$id]);
            $baseId = (string) ($variant["base_id"] ?? "");
            if ($baseId !== "" && isset($all[$baseId])) {
                $out[$id] = $all[$baseId];
            }
        }
        return $out;
    }

    /** 地图经验倍率（`map_rules.exp_rate`，缺行按 100 = 不打折） */
    public function mapExpRate(string $mapId): int
    {
        if (!array_key_exists($mapId, $this->expRates)) {
            $row = $this->db->first("SELECT exp_rate FROM map_rules WHERE map_id = ?", [$mapId]);
            $this->expRates[$mapId] = count($row) === 0 ? 100 : (int) ($row["exp_rate"] ?? 100);
        }
        return $this->expRates[$mapId];
    }

    /**
     * 全部碰撞多边形（mapId → 多边形列表）。
     *
     * 一次全读：配了碰撞的图只有个位数，比按图懒加载省事，也能让 `NavGrid` 保持纯函数。
     *
     * @return array<string, array>
     */
    public function allCollisions(): array
    {
        if ($this->collisions === null) {
            $this->collisions = [];
            foreach ($this->db->select("SELECT map_id, points FROM map_collisions") as $row) {
                $mapId = (string) ($row["map_id"] ?? "");
                $polygon = json_decode((string) ($row["points"] ?? ""), true);
                if ($mapId === "" || !is_array($polygon) || count($polygon) < 3) {
                    continue;
                }
                $this->collisions[$mapId][] = $polygon;
            }
        }
        return $this->collisions;
    }

    /** @return array<string, array> 装备基表（id → 数值行），进程内读一次 */
    private function equipmentTable(): array
    {
        if ($this->equipment === null) {
            $this->equipment = [];
            $rows = $this->db->select(
                "SELECT id, max_hp, hp_recover, physical_attack_min, physical_attack_max,"
                . " magic_attack_min, magic_attack_max, taoist_attack_min, taoist_attack_max,"
                . " physical_defense_min, physical_defense_max, magic_defense_min, magic_defense_max,"
                . " taoist_defense_min, taoist_defense_max FROM equipments"
            );
            foreach ($rows as $row) {
                $id = (string) ($row["id"] ?? "");
                if ($id !== "") {
                    $this->equipment[$id] = $row;
                }
            }
        }
        return $this->equipment;
    }
}
