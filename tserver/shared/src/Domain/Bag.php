<?php

namespace Shared\Domain;

/**
 * 背包网格（**尺寸必须与客户端一致**：`configs/role.ts` 的 `bagRow=7` / `bagCol=11`）。
 *
 * 存档里的 `bag` 是二维数组 `rows × cols`，空格是 `null`，占用格是
 * `{id, count, bound?, from?}`。服务端不发明第二套结构 —— 它和客户端读写的是同一份 JSON。
 *
 * 为什么尺寸写死在服务端：入包落点（`placed` 的 row/col）由服务端算、客户端照着填。
 * 两边尺寸不一致时客户端会**静默丢格**（`applyPickResult` 越界跳过），玩家看起来就是"东西没捡到"。
 * 所以这里与客户端配置同源，改尺寸必须两边一起改。
 */
final class Bag
{
    public const ROWS = 7;
    public const COLS = 11;

    /**
     * 把存档里的 bag 规整成 `7 × 11`：缺行/缺列补 `null`，多余的列截掉。
     *
     * @param mixed $bag 存档里的原值（可能是 []、可能有短行）
     * @return array<int, array<int, mixed>>
     */
    public static function ensureGrid($bag): array
    {
        $source = is_array($bag) ? $bag : [];
        $grid = [];
        for ($row = 0; $row < self::ROWS; $row += 1) {
            $line = $source[$row] ?? [];
            $cells = [];
            for ($col = 0; $col < self::COLS; $col += 1) {
                $cells[$col] = is_array($line) ? ($line[$col] ?? null) : null;
            }
            $grid[$row] = $cells;
        }
        return $grid;
    }

    /**
     * 找落点：先尝试叠加到同 id 的格子，再找第一个空格。
     *
     * @param array $grid 规整后的网格
     * @param int $maxStack 该物品的叠加上限（1 = 不可叠加，如装备）
     * @return array{row: int, col: int, stack: bool, room: int}|null null = 背包满
     */
    public static function findSlot(array $grid, string $id, int $count, int $maxStack, bool $bound): ?array
    {
        if ($maxStack > 1) {
            for ($row = 0; $row < self::ROWS; $row += 1) {
                for ($col = 0; $col < self::COLS; $col += 1) {
                    $cell = $grid[$row][$col] ?? null;
                    if (!is_array($cell)) {
                        continue;
                    }
                    if ((string) ($cell["id"] ?? "") !== $id) {
                        continue;
                    }
                    // 绑定与不绑定不混堆（绑定的那件不能交易，混进去就说不清了）
                    if (((bool) ($cell["bound"] ?? false)) !== $bound) {
                        continue;
                    }
                    $have = (int) ($cell["count"] ?? 0);
                    $room = $maxStack - $have;
                    if ($room > 0) {
                        return ["row" => $row, "col" => $col, "stack" => true, "room" => $room];
                    }
                }
            }
        }

        for ($row = 0; $row < self::ROWS; $row += 1) {
            for ($col = 0; $col < self::COLS; $col += 1) {
                if (($grid[$row][$col] ?? null) === null) {
                    return ["row" => $row, "col" => $col, "stack" => false, "room" => $maxStack];
                }
            }
        }
        return null;
    }

    /** 往网格里写一格（叠加或新建），返回写进去的数量 */
    public static function place(
        array $grid,
        int $row,
        int $col,
        string $id,
        int $count,
        bool $bound,
        bool $stack,
        array $from
    ): array {
        $cell = $grid[$row][$col] ?? null;
        if ($stack && is_array($cell)) {
            $cell["count"] = (int) ($cell["count"] ?? 0) + $count;
            $grid[$row][$col] = $cell;
            return $grid;
        }
        $newCell = ["id" => $id, "count" => $count];
        if ($bound) {
            $newCell["bound"] = true;
        }
        if (count($from) > 0) {
            $newCell["from"] = $from;
        }
        $grid[$row][$col] = $newCell;
        return $grid;
    }
}
