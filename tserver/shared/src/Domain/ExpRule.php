<?php

namespace Shared\Domain;

/**
 * 击杀经验公式（纯函数，可单测）。
 *
 * ```
 * gap  = |角色等级 − 怪物等级|
 * gap >= maxGap            → 0
 * base = round((怪级 + 1) × perLevel × (1 − gap / maxGap))，下限 1
 * gain = floor(base × mapExpRate / 100)          // 100 = 原值，0 = 这张图不给经验
 * ```
 *
 * 与参考端 `killExpFor` 同口径。读配置是 Infra 的事，这里只接数字。
 */
final class ExpRule
{
    public static function killExp(
        int $roleLevel,
        int $monsterLevel,
        int $mapExpRate,
        float $perLevel,
        float $maxGap
    ): int {
        if ($perLevel <= 0.0 || $maxGap <= 0.0) {
            // 配置读不到就不给经验（显眼的坏配置，比悄悄用常数好）
            return 0;
        }
        $gap = abs($roleLevel - $monsterLevel);
        if ((float) $gap >= $maxGap) {
            return 0;
        }
        $base = (int) round(($monsterLevel + 1) * $perLevel * (1.0 - (float) $gap / $maxGap));
        if ($base < 1) {
            $base = 1;
        }
        if ($mapExpRate <= 0) {
            return 0;
        }
        $gain = (int) floor($base * $mapExpRate / 100);
        return $gain > 0 ? $gain : 0;
    }
}
