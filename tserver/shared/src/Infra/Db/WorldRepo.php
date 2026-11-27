<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 世界怪物仓储（`world_monsters`）= 地图上**存活实例**的权威表。
 *
 * 与配置表的分工：`monsters` 是每种怪的静态数值（hp/攻防），`world_monsters` 是
 * 「这张图这一线上此刻有哪几只、血量多少、死没死、什么时候重生」。
 * 实例 id 由服务端发牌并跨重启稳定 —— 客户端 `cast.targetId` 用的就是它。
 */
final class WorldRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * 某张图某条线上的全部实例。
     *
     * @return array<int, array>
     */
    public function monsters(int $zoneId, string $mapId, string $slot): array
    {
        return $this->db->select(
            "SELECT instance_id, monster_key, x, y, hp, max_hp, alive, respawn_at"
            . " FROM world_monsters WHERE zone_id = ? AND map_id = ? AND slot = ?"
            . " ORDER BY instance_id ASC",
            [$zoneId, $mapId, $slot]
        );
    }

    /** 某张图某条线上还有几只活的（掉落/战斗判空用） */
    public function aliveCount(int $zoneId, string $mapId, string $slot): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(1) FROM world_monsters WHERE zone_id = ? AND map_id = ? AND slot = ? AND alive = 1",
            [$zoneId, $mapId, $slot],
            0
        );
    }
}
