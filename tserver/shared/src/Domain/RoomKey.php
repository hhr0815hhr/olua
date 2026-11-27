<?php

namespace Shared\Domain;

/**
 * 房间键（不变量，与参考端 `room-key.util.ts` 同形）。
 *
 *   `roomKey(zone, map, slot) = "<zone>:<map>:<slot>"`
 *   slot: `0` 公共线 · `1..N` 分线 · `i<seq>` 副本
 *
 * 这个字符串同时是「房间里所有人的共同标识」和「存档里的位置」，所以**不能各写一份**：
 * 客户端的小地图标题、服务端的房间索引、日志里的人工排障都读它。
 */
final class RoomKey
{
    public static function of(int $zoneId, string $mapId, string $slot): string
    {
        return $zoneId . ":" . $mapId . ":" . $slot;
    }

    /** 公共线（未分线时的默认房间） */
    public static function publicSlot(): string
    {
        return "0";
    }

    /** @return array{zone: int, map: string, slot: string} 解析失败时 zone=0 / map="" */
    public static function parse(string $key): array
    {
        $parts = explode(":", $key);
        if (count($parts) !== 3) {
            return ["zone" => 0, "map" => "", "slot" => ""];
        }
        return ["zone" => (int) $parts[0], "map" => $parts[1], "slot" => $parts[2]];
    }
}
