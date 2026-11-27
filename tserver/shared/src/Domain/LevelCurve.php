<?php

namespace Shared\Domain;

use TSF\Db\Db;

/**
 * 等级曲线求值（`role_level_curves`）。
 *
 * 公式与参考端 `curveValueAt` 逐字一致：
 *   段 = `from_level <= 目标级` 里 from_level 最大的那一段（配断了也沿用前一段）
 *   值 = start_value + per_level × k + accel × k × (k-1) / 2    （k = 目标级 − from_level）
 *
 * `level > 最后一段 to_level` 用最后一段外推 —— 调高等级上限不需要改曲线。
 * 进程内缓存整条曲线（4 条 × 6 段，条数是个位数，每次扫一遍也不贵，但升级循环里会被问很多次）。
 */
final class LevelCurve
{
    private Db $db;

    /** @var array<string, array<int, array>>|null curve 名 → 段列表 */
    private ?array $curves = null;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** 升到下一级所需经验（`exp` 曲线）；没配返回 0 */
    public function expNeed(int $level): int
    {
        $value = $this->valueAt("exp", $level);
        return $value === null ? 0 : max(0, $value);
    }

    /** 某条曲线在某级的值；没配返回 null */
    public function valueAt(string $curve, int $level): ?int
    {
        $target = $level;
        if ($target < 1) {
            return null;
        }
        $segments = $this->segmentsOf($curve);
        if (count($segments) === 0) {
            return null;
        }
        $picked = null;
        foreach ($segments as $segment) {
            $from = (int) ($segment["from_level"] ?? 0);
            if ($from > $target) {
                continue;
            }
            if ($picked === null || $from > (int) ($picked["from_level"] ?? 0)) {
                $picked = $segment;
            }
        }
        if ($picked === null) {
            return null;
        }
        $k = $target - (int) ($picked["from_level"] ?? 0);
        $start = (int) ($picked["start_value"] ?? 0);
        $perLevel = (int) ($picked["per_level"] ?? 0);
        $accel = (int) ($picked["accel"] ?? 0);
        $value = $start + $perLevel * $k + ($accel * $k * ($k - 1)) / 2;
        return (int) round($value);
    }

    /** @return array<int, array> 按 from_level 升序 */
    private function segmentsOf(string $curve): array
    {
        if ($this->curves === null) {
            $this->curves = [];
            $rows = $this->db->select(
                "SELECT curve, seq, from_level, to_level, start_value, per_level, accel"
                . " FROM role_level_curves ORDER BY curve ASC, from_level ASC"
            );
            foreach ($rows as $row) {
                $name = (string) ($row["curve"] ?? "");
                if ($name === "") {
                    continue;
                }
                $this->curves[$name][] = $row;
            }
        }
        return $this->curves[$curve] ?? [];
    }
}
