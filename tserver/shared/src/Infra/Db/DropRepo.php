<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 掉落：配置读取（`monster_drops` / `drop_tables`）+ 地面实例（`world_drops`）。
 *
 * 配置形状（与参考端一致）：
 *   `monster_drops`：`source` = `table`（引用 `drop_tables.id`）或 `entries`（自带 `entries` JSON）；
 *                    `picks` = JSON `[min,max]`，表示**掷几次**；
 *   `entries`：JSON 数组，每项 `{goodId, weight, chance, count:[min,max]}`。
 *
 * 实例形状：`world_drops` 一行 = 地上一件东西（含归属、保护期、过期时刻）。
 */
final class DropRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** @return array 该怪的掉落配置；没配过返回空数组 */
    public function configOf(string $monsterKey): array
    {
        return $this->db->first(
            "SELECT monster_key, source, table_id, picks, entries FROM monster_drops WHERE monster_key = ?",
            [$monsterKey]
        );
    }

    /** @return array 具名掉落表；找不到返回空数组 */
    public function tableById(string $tableId): array
    {
        return $this->db->first("SELECT id, picks, entries FROM drop_tables WHERE id = ?", [$tableId]);
    }

    /**
     * 落一件到地上。
     *
     * @return string dropId
     */
    public function insertDrop(
        int $zoneId,
        string $mapId,
        string $goodId,
        int $count,
        bool $bound,
        int $x,
        int $y,
        string $ownerAccountId,
        string $ownerRoleId,
        string $ownerName,
        string $monsterKey,
        string $monsterLabel,
        string $monsterInstanceId,
        int $protectUntil,
        int $expireAt
    ): string {
        $dropId = Ids::uuid();
        $this->db->exec(
            "INSERT INTO world_drops (drop_id, zone_id, map_id, good_id, count, bound, x, y,"
            . " owner_account_id, owner_role_id, owner_name, party_id, monster_key, monster_label,"
            . " monster_instance_id, origin_role, origin_at, created_at, expire_at, protect_until)"
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $dropId, $zoneId, $mapId, $goodId, $count, $bound ? 1 : 0, $x, $y,
                $ownerAccountId, $ownerRoleId, $ownerName, $monsterKey, $monsterLabel,
                $monsterInstanceId, $ownerRoleId, AccountRepo::nowMs(), AccountRepo::nowMs(),
                $expireAt, $protectUntil,
            ]
        );
        return $dropId;
    }

    /** @return array<int, array> 某张图上还没过期的掉落 */
    public function liveDrops(int $zoneId, string $mapId, int $now): array
    {
        return $this->db->select(
            "SELECT drop_id, good_id, count, bound, x, y, owner_name, owner_account_id,"
            . " protect_until, expire_at FROM world_drops"
            . " WHERE zone_id = ? AND map_id = ? AND expire_at > ? ORDER BY created_at ASC",
            [$zoneId, $mapId, $now]
        );
    }

    /** @return array 单件；不存在返回空数组 */
    public function dropById(string $dropId): array
    {
        return $this->db->first(
            "SELECT drop_id, zone_id, map_id, good_id, count, bound, x, y, owner_account_id,"
            . " owner_role_id, owner_name, monster_key, monster_label, monster_instance_id,"
            . " created_at, expire_at, protect_until FROM world_drops WHERE drop_id = ?",
            [$dropId]
        );
    }

    public function deleteDrop(string $dropId): void
    {
        $this->db->exec("DELETE FROM world_drops WHERE drop_id = ?", [$dropId]);
    }

    /**
     * 批量删（清扫用）。
     *
     * 逐条 `deleteDrop` 实测只有 ~30 行/秒（每条一次往返），积压上千行时会拖到分钟级；
     * 一条 `IN (...)` 能把这个数字提高一个量级。
     *
     * @param array<int, string> $dropIds
     */
    public function deleteMany(array $dropIds): int
    {
        $count = count($dropIds);
        if ($count === 0) {
            return 0;
        }
        $holders = [];
        $args = [];
        foreach ($dropIds as $id) {
            $holders[] = "?";
            $args[] = $id;
        }
        return $this->db->exec(
            "DELETE FROM world_drops WHERE drop_id IN (" . implode(",", $holders) . ")",
            $args
        );
    }

    /**
     * 已过期、还没被删的行（清扫用）。
     *
     * 读的时候已经按 `expire_at` 过滤了，但**行不会自己消失** —— 不清扫的话 `world_drops`
     * 会一直涨（每只怪 10 行，一天就是几万行）。这里按批取，避免一次删太多锁表。
     *
     * @return array<int, array>
     */
    public function expiredRows(int $now, int $limit): array
    {
        return $this->db->select(
            "SELECT drop_id, zone_id, map_id FROM world_drops WHERE expire_at <= ? ORDER BY expire_at ASC LIMIT " . $limit,
            [$now]
        );
    }

    /**
     * 物品显示名（`items` 与 `equipments` 两张表都可能命中；都没有就回落到 id）。
     *
     * 公告里宁可显示 id，也不要显示空白 —— 玩家至少能对上是掉了什么东西。
     */
    public function itemLabel(string $goodId): string
    {
        foreach (["items", "equipment_variants", "equipments"] as $table) {
            $row = $this->db->first("SELECT label FROM `" . $table . "` WHERE id = ?", [$goodId]);
            if (count($row) === 0) {
                continue;
            }
            $label = (string) ($row["label"] ?? "");
            if ($label !== "") {
                return $label;
            }
        }
        return $goodId;
    }

    /**
     * 该物品的叠加上限。
     *
     * `items` 里没有就是装备 / 货币这类唯一物 —— 按 1 处理（不可叠加）。
     * 装备 id 在 `equipments` 表里，不该混进 `items` 的叠堆逻辑。
     */
    public function maxStackOf(string $goodId): int
    {
        $value = $this->db->value("SELECT max_stack FROM items WHERE id = ?", [$goodId], 1);
        $stack = (int) $value;
        return $stack > 0 ? $stack : 1;
    }
}
