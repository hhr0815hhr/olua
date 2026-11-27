<?php

/**
 * Domain 层规则测试：背包网格与落点。
 *
 * 这里**没有** `use TSF\...` —— Domain 不依赖框架，测试也就不需要框架、不需要编译、
 * 不需要数据库。`php85 tests/run.php` 几百毫秒出结果。
 */

use Shared\Domain\Bag;

require_once __DIR__ . "/../../shared/src/Domain/Bag.php";

$failed = 0;
$check = function (string $name, bool $ok, string $detail = "") use (&$failed): void {
    if ($ok) {
        return;
    }
    echo "  FAIL  " . $name . ($detail !== "" ? "（" . $detail . "）" : "") . PHP_EOL;
    $failed++;
};

// ---- 网格规整 ----
$grid = Bag::ensureGrid([]);
$check("空背包补成 7 行", count($grid) === Bag::ROWS, "行数 " . count($grid));
$check("每行 11 列", count($grid[0]) === Bag::COLS, "列数 " . count($grid[0]));
$check("补出来的格子是 null", $grid[3][5] === null);

// 短行要补齐，长行要截断（客户端存档可能是老尺寸）
$ragged = Bag::ensureGrid([[["id" => "x", "count" => 1]], ["a", "b"]]);
$check("短行补 null", $ragged[0][1] === null);
$check("行数仍然规整", count($ragged) === Bag::ROWS);
$check("原值保留", $ragged[0][0]["id"] === "x");

// ---- 落点：可叠加的先叠 ----
$g = Bag::ensureGrid([]);
$g[0][0] = ["id" => "cloth", "count" => 5];
$slot = Bag::findSlot($g, "cloth", 3, 99, false);
$check("同 id 可叠加时落在同一格", $slot !== null && $slot["row"] === 0 && $slot["col"] === 0 && $slot["stack"] === true,
    $slot === null ? "null" : json_encode($slot));

// ---- 落点：不可叠加的走空格 ----
$slot2 = Bag::findSlot($g, "sword", 1, 1, false);
$check("不可叠加落到空格", $slot2 !== null && $slot2["stack"] === false && ($slot2["row"] !== 0 || $slot2["col"] !== 0),
    $slot2 === null ? "null" : json_encode($slot2));

// ---- 绑定与不绑定不混堆 ----
$g2 = Bag::ensureGrid([]);
$g2[0][0] = ["id" => "cloth", "count" => 1, "bound" => true];
$slotBound = Bag::findSlot($g2, "cloth", 1, 99, false);
$check("绑定的格子不接收非绑定物品", $slotBound !== null && ($slotBound["row"] !== 0 || $slotBound["col"] !== 0),
    $slotBound === null ? "null" : json_encode($slotBound));

// ---- 背包满 ----
$full = Bag::ensureGrid([]);
for ($r = 0; $r < Bag::ROWS; $r += 1) {
    for ($c = 0; $c < Bag::COLS; $c += 1) {
        $full[$r][$c] = ["id" => "junk_" . $r . "_" . $c, "count" => 1];
    }
}
$noSlot = Bag::findSlot($full, "sword", 1, 1, false);
$check("背包满返回 null", $noSlot === null, $noSlot === null ? "" : json_encode($noSlot));

if ($failed === 0) {
    echo "  PASS  9 项" . PHP_EOL;
}

return $failed === 0;
