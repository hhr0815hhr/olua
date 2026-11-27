<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 角色仓储（薄，显式列名）。
 *
 * 存档是**半结构化**：`roles` 列只放索引字段（名字/职业/等级/修订号），
 * 绝大部分状态在 `data`（JSON 文本）里。所以列表查询刻意**不带 data** ——
 * 选角页只要索引字段，把几 MB 的存档一起拉出来是浪费。
 */
final class RoleRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** 列表用：不含 data；按创建时间升序 */
    public function listByAccount(string $accountId, int $zoneId): array
    {
        return $this->db->select(
            "SELECT id, account_id, zone_id, name, occupation, sex, level, revision, created_at, updated_at"
            . " FROM roles WHERE account_id = ? AND zone_id = ? ORDER BY created_at ASC, id ASC",
            [$accountId, $zoneId]
        );
    }

    /** @return array 含 data（详情 / 进游戏用）；找不到返回空数组 */
    public function byId(string $id): array
    {
        return $this->db->first(
            "SELECT id, account_id, zone_id, name, occupation, sex, level, kills, data, revision,"
            . " corrupted, created_at, updated_at FROM roles WHERE id = ?",
            [$id]
        );
    }

    public function countByAccount(string $accountId, int $zoneId): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(1) FROM roles WHERE account_id = ? AND zone_id = ?",
            [$accountId, $zoneId],
            0
        );
    }

    public function nameExists(string $accountId, int $zoneId, string $name): bool
    {
        $n = (int) $this->db->value(
            "SELECT COUNT(1) FROM roles WHERE account_id = ? AND zone_id = ? AND name = ?",
            [$accountId, $zoneId, $name],
            0
        );
        return $n > 0;
    }

    public function create(
        string $id,
        string $accountId,
        int $zoneId,
        string $name,
        string $occupation,
        string $sex,
        int $level,
        string $dataJson
    ): void {
        $now = AccountRepo::nowMs();
        $this->db->exec(
            "INSERT INTO roles (id, account_id, zone_id, name, occupation, sex, level, kills, data,"
            . " revision, corrupted, created_at, updated_at)"
            . " VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, 1, 0, ?, ?)",
            [$id, $accountId, $zoneId, $name, $occupation, $sex, $level, $dataJson, $now, $now]
        );
    }

    /**
     * 乐观锁保存：`WHERE revision = ?` 做比较并写。
     *
     * @return bool false = 版本不匹配（调用方回 20006，让客户端先拉最新存档）
     */
    public function save(string $id, string $dataJson, int $expectedRevision, int $level): bool
    {
        $now = AccountRepo::nowMs();
        $affected = $this->db->exec(
            "UPDATE roles SET data = ?, revision = revision + 1, level = ?, updated_at = ?"
            . " WHERE id = ? AND revision = ?",
            [$dataJson, $level, $now, $id, $expectedRevision]
        );
        return $affected === 1;
    }

    public function revisionOf(string $id): int
    {
        return (int) $this->db->value("SELECT revision FROM roles WHERE id = ?", [$id], 0);
    }

    public function remove(string $id): void
    {
        $this->db->exec("DELETE FROM roles WHERE id = ?", [$id]);
    }

    /** 把账号的在线角色指向某条角色（删角色 / 选角都走它） */
    public function setOnline(string $accountId, string $roleId): void
    {
        $this->db->exec(
            "UPDATE accounts SET online_role_id = ?, updated_at = ? WHERE id = ?",
            [$roleId, AccountRepo::nowMs(), $accountId]
        );
    }

    public function clearOnline(string $accountId, string $roleId): void
    {
        $this->db->exec(
            "UPDATE accounts SET online_role_id = NULL, updated_at = ? WHERE id = ? AND online_role_id = ?",
            [AccountRepo::nowMs(), $accountId, $roleId]
        );
    }

    /**
     * 只写血蓝（不动 revision 以外的字段，也不推进 revision）。
     *
     * 血蓝是**高频、由服务端结算**的字段：受击 / 回血 / 死亡都要落一次，
     * 整份存档读改写太贵，用 `JSON_SET` 原子改两个键。
     * 用 `WHERE revision = ?` 保证不覆盖别人刚存的整份档（失败就下次再存，血蓝本来就有内存态）。
     */
    public function saveVitals(string $roleId, int $hp, int $mp): bool
    {
        $affected = $this->db->exec(
            "UPDATE roles SET data = JSON_SET(data, '$.hp', ?, '$.mp', ?), updated_at = ?"
            . " WHERE id = ? AND revision = ?",
            [$hp, $mp, AccountRepo::nowMs(), $roleId, $this->revisionOf($roleId)]
        );
        return $affected === 1;
    }

    /** 玩家技能 id（`skills.owner = 'role'`）—— 建号时全部置 1 级 */
    public function playerSkillIds(): array
    {
        $rows = $this->db->select("SELECT id FROM skills WHERE owner = 'role' ORDER BY id ASC");
        $out = [];
        foreach ($rows as $row) {
            $out[] = (string) ($row["id"] ?? "");
        }
        return $out;
    }

    /**
     * 写「服务端承认的当前位置」`mapAt`（进图门槛的唯一依据，客户端无权书写）。
     *
     * **不推进 revision**：这是位置流水，不是玩家存档变更 —— 推进了会让客户端下一次
     * 正常存档撞 20006（它手上的 revision 还是旧的），白制造一次"存档冲突"。
     *
     * @return bool false = 版本已被别处改动（下一次进图会再写一次，不影响正确性）
     */
    public function setMapAt(string $roleId, string $mapId): bool
    {
        $row = $this->byId($roleId);
        if (count($row) === 0) {
            return false;
        }
        $raw = (string) ($row["data"] ?? "");
        $decoded = $raw === "" ? [] : json_decode($raw, true);
        $data = is_array($decoded) ? $decoded : [];
        $data["mapAt"] = $mapId;
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        $affected = $this->db->exec(
            "UPDATE roles SET data = ?, updated_at = ? WHERE id = ? AND revision = ?",
            [$json, AccountRepo::nowMs(), $roleId, (int) ($row["revision"] ?? 0)]
        );
        return $affected === 1;
    }
}
