<?php

/**
 * Domain 层规则测试：经验公式（纯函数，不连库）。
 *
 * 这条公式决定"打怪赚多少"，改动影响所有玩家的成长节奏 —— 有单测才敢动它。
 */

use Shared\Domain\ExpRule;

require_once __DIR__ . "/../../shared/src/Domain/ExpRule.php";

$failed = 0;
$check = function (string $name, bool $ok, string $detail = "") use (&$failed): void {
    if ($ok) {
        return;
    }
    echo "  FAIL  " . $name . ($detail !== "" ? "（" . $detail . "）" : "") . PHP_EOL;
    $failed++;
};

// 同级、100% 倍率：base = round((1+1) × 10 × 1) = 20
$check("同级同倍率", ExpRule::killExp(1, 1, 100, 10.0, 10.0) === 20,
    (string) ExpRule::killExp(1, 1, 100, 10.0, 10.0));

// 地图倍率 50% → 减半
$check("地图倍率打折", ExpRule::killExp(1, 1, 50, 10.0, 10.0) === 10,
    (string) ExpRule::killExp(1, 1, 50, 10.0, 10.0));

// 倍率 0 = 这张图不给经验
$check("倍率 0 不给经验", ExpRule::killExp(1, 1, 0, 10.0, 10.0) === 0);

// 等级差 5 / 上限 10 → 系数 0.5 → base = round((6+1)×10×0.5) = 35
// （注意基数是「怪级 + 1」，不是角色等级）
$check("跨级衰减", ExpRule::killExp(1, 6, 100, 10.0, 10.0) === 35,
    (string) ExpRule::killExp(1, 6, 100, 10.0, 10.0));

// 等级差达到上限 → 0
$check("差距到上限归零", ExpRule::killExp(1, 11, 100, 10.0, 10.0) === 0);

// 配置缺失（perLevel = 0）→ 不给经验，而不是给 1
$check("配置缺失不给经验", ExpRule::killExp(1, 1, 100, 0.0, 10.0) === 0);

// 负数等级差不影响（取绝对值）
$check("高级打低级同样按差距算", ExpRule::killExp(11, 1, 100, 10.0, 10.0) === 0);

// 结果为 0 时不能返回负数
$check("结果非负", ExpRule::killExp(1, 1, 1, 1.0, 10.0) >= 0);

if ($failed === 0) {
    echo "  PASS  8 项" . PHP_EOL;
}

return $failed === 0;
