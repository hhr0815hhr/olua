<?php

namespace Shared\Domain;

/**
 * 等级曲线求值（`role_level_curves`）。
 *
 * 公式与参考端 `curveValueAt` 逐字一致：
 *   段 = `from_level <= 目标级` 里 from_level 最大的那一段（配断了也沿用前一段）
 *   值 = start_value + per_level × k + accel × k × (k-1) / 2    （k = 目标级 − from_level）
 *
 * `level > 最后一段 to_level` 用最后一段外推 —— 调高等级上限不需要改曲线。
 *
 * ## 为什么只吃行数组
 *
 * 曲线是**配置**，读库是 Infra 的事。这个类不 import 任何东西（连 TSF 都不），
 * 于是经验公式可以进 `tests/unit` 跑单测：不连库、不编译、几百毫秒出结果。
 */
final class LevelCurve
{
    /** @var array<string, array<int, array>> curve 名 → 段列表 */
    private array $curves = [];

    /**
     * @param array<int, array> $rows `role_level_curves` 的行
     *                            （curve / from_level / start_value / per_level / accel）
     */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $name = (string) ($row["curve"] ?? "");
            if ($name === "") {
                continue;
            }
            $this->curves[$name][] = $row;
        }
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
        $segments = $this->curves[$curve] ?? [];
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
}
