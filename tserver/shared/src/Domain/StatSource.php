<?php

namespace Shared\Domain;

/**
 * 属性计算需要的外部数据（**端口**，由 Infra 实现）。
 *
 * 为什么是接口而不是直接传 `Db`：Domain 不该知道数据库长什么样，
 * 也不该 import TSF —— 否则公式就没法在 `tests/unit` 里跑。
 *
 * 实现见 `Shared\Infra\Game\GameData`（进程内缓存，读库一次）。
 * 单测里可以给一个几行的假实现，几百毫秒验证完一段公式。
 */
interface StatSource
{
    /**
     * 某件装备的数值行（**已把变体解析成基础装备**）。
     *
     * @param string $goodId 装备 id（可能是变体 id，如 `weapon_1_p2s0`）
     * @return array 空数组 = 这不是装备
     */
    public function equipmentRow(string $goodId): array;

    /**
     * 战魂 / 称号 / 军衔按等级取整行（`souls` / `titles` / `ranks`）。
     *
     * @return array 空数组 = 这一级没配
     */
    public function growthRow(string $table, int $level): array;

    /** @return array<string, float> 成长标量（`growth_scalars`） */
    public function scalars(): array;

    /** @return array<int, array> 战斗力权重（`combat_weights`，key → weight） */
    public function weights(): array;
}
