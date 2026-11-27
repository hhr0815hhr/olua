<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 战斗相关读取：技能系数、怪物数值、实例血量落库。
 *
 * 只碰「读配置 + 写实例」两件事；伤害公式在 `game/src/Combat.php`（那是玩法，不是存储）。
 */
final class CombatRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** @return array 找不到返回空数组 */
    public function skill(string $skillId): array
    {
        return $this->db->first(
            "SELECT id, owner, category, damage_coefficients, cooldown, mp_cost, distance, can_auto"
            . " FROM skills WHERE id = ?",
            [$skillId]
        );
    }

    /** 怪物静态数值（hp 与防御区间 + 档次） @return array */
    public function monsterStats(string $monsterKey): array
    {
        return $this->db->first(
            "SELECT id, label, level, tier, max_hp, physical_defense_min, physical_defense_max"
            . " FROM monsters WHERE id = ?",
            [$monsterKey]
        );
    }

    /** 写回实例血量/存活（死亡时同时写 killed_at / respawn_at） */
    public function saveMonsterState(
        string $instanceId,
        int $hp,
        bool $alive,
        int $killedAt,
        int $respawnAt
    ): void {
        $this->db->exec(
            "UPDATE world_monsters SET hp = ?, alive = ?, killed_at = ?, respawn_at = ?, updated_at = ?"
            . " WHERE instance_id = ?",
            [$hp, $alive ? 1 : 0, $killedAt > 0 ? $killedAt : null, $respawnAt > 0 ? $respawnAt : null,
                AccountRepo::nowMs(), $instanceId]
        );
    }

    /** 到点重生的实例（`respawn_at <= now` 且已死） @return array<int, array> */
    public function dueRespawns(int $now): array
    {
        return $this->db->select(
            "SELECT instance_id, max_hp, respawn_at FROM world_monsters"
            . " WHERE alive = 0 AND respawn_at IS NOT NULL AND respawn_at <= ?",
            [$now]
        );
    }

    public function reviveMonster(string $instanceId, int $hp): void
    {
        $this->db->exec(
            "UPDATE world_monsters SET hp = ?, alive = 1, killed_at = NULL, respawn_at = NULL, updated_at = ?"
            . " WHERE instance_id = ?",
            [$hp, AccountRepo::nowMs(), $instanceId]
        );
    }
}
