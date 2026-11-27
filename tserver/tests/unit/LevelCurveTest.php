<?php

/**
 * Domain 层规则测试：等级曲线求值（只吃行数组，不连库）。
 *
 * 覆盖三段容易错的口径：
 *  1. 段内线性 + 加速项
 *  2. 跨段要取「from_level 不大于目标级」里最大的那一段
 *  3. 超出最后一段用最后一段外推
 */

use Shared\Domain\LevelCurve;

require_once __DIR__ . "/../../shared/src/Domain/LevelCurve.php";

$failed = 0;
$check = function (string $name, bool $ok, string $detail = "") use (&$failed): void {
    if ($ok) {
        return;
    }
    echo "  FAIL  " . $name . ($detail !== "" ? "（" . $detail . "）" : "") . PHP_EOL;
    $failed++;
};

$rows = [
    ["curve" => "exp", "from_level" => 1, "start_value" => 100, "per_level" => 20, "accel" => 0],
    ["curve" => "exp", "from_level" => 10, "start_value" => 400, "per_level" => 100, "accel" => 10],
    ["curve" => "hp", "from_level" => 1, "start_value" => 100, "per_level" => 18, "accel" => 0],
];
$curves = new LevelCurve($rows);

$check("第一段起点", $curves->valueAt("exp", 1) === 100, (string) $curves->valueAt("exp", 1));
$check("第一段线性", $curves->valueAt("exp", 2) === 120, (string) $curves->valueAt("exp", 2));
$check("第一段末", $curves->valueAt("exp", 9) === 260, (string) $curves->valueAt("exp", 9));

// 第 10 级换段：400 + 0
$check("换段取新段起点", $curves->valueAt("exp", 10) === 400, (string) $curves->valueAt("exp", 10));
// 第 12 级：400 + 100×2 + 10×2×1/2 = 610
$check("加速项按 k(k-1)/2", $curves->valueAt("exp", 12) === 610, (string) $curves->valueAt("exp", 12));
// 超出最后一段：继续按最后一段外推（k=13: 400+1300+10*13*12/2=2480）
$check("超段外推", $curves->valueAt("exp", 23) === 400 + 100 * 13 + (int) (10 * 13 * 12 / 2),
    (string) $curves->valueAt("exp", 23));

$check("expNeed 走 exp 曲线", $curves->expNeed(1) === 100, (string) $curves->expNeed(1));
$check("hp 曲线独立", $curves->valueAt("hp", 2) === 118, (string) $curves->valueAt("hp", 2));

// 边界
$check("0 级返回 null", $curves->valueAt("exp", 0) === null);
$check("没配的曲线返回 null", $curves->valueAt("mp", 5) === null);
$check("没配曲线 expNeed 为 0", (new LevelCurve([]))->expNeed(10) === 0);

if ($failed === 0) {
    echo "  PASS  10 项" . PHP_EOL;
}

return $failed === 0;
