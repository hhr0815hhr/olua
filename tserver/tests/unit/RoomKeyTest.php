<?php

/**
 * Domain 层规则测试：房间键的拼装与解析。
 *
 * 这个字符串同时是「房间里所有人的共同标识」和「存档里的位置」，
 * 拼错一位就会把玩家放进另一个房间（而且不报错）—— 所以单独锁死。
 */

use Shared\Domain\RoomKey;

require_once __DIR__ . "/../../shared/src/Domain/RoomKey.php";

$failed = 0;
$check = function (string $name, bool $ok, string $detail = "") use (&$failed): void {
    if ($ok) {
        return;
    }
    echo "  FAIL  " . $name . ($detail !== "" ? "（" . $detail . "）" : "") . PHP_EOL;
    $failed++;
};

// ---- 拼装 ----
$check("公共线键形如 zone:map:0", RoomKey::of(1, "1", RoomKey::publicSlot()) === "1:1:0",
    RoomKey::of(1, "1", RoomKey::publicSlot()));
$check("分线写入 slot", RoomKey::of(2, "3", "5") === "2:3:5", RoomKey::of(2, "3", "5"));
$check("副本 slot 前缀 i", RoomKey::of(1, "9", "i42") === "1:9:i42", RoomKey::of(1, "9", "i42"));

// ---- 解析（往返一致） ----
$parsed = RoomKey::parse("1:1:0");
$check("解析 zone", $parsed["zone"] === 1, (string) $parsed["zone"]);
$check("解析 map", $parsed["map"] === "1", $parsed["map"]);
$check("解析 slot", $parsed["slot"] === "0", $parsed["slot"]);

$copy = RoomKey::parse(RoomKey::of(7, "12", "i9"));
$check("往返后三个字段都不变",
    $copy["zone"] === 7 && $copy["map"] === "12" && $copy["slot"] === "i9",
    json_encode($copy));

// ---- 坏输入不能崩，也不能被当成合法房间 ----
$bad = RoomKey::parse("1:1");
$check("段数不对时 zone=0", $bad["zone"] === 0, json_encode($bad));
$check("段数不对时 map 为空", $bad["map"] === "", json_encode($bad));

$bad2 = RoomKey::parse("");
$check("空串解析不崩", $bad2["zone"] === 0 && $bad2["map"] === "", json_encode($bad2));

if ($failed === 0) {
    echo "  PASS  9 项" . PHP_EOL;
}

return $failed === 0;
