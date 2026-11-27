<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 账号仓储（薄，永远显式列名）。
 *
 * 列语义对齐参考端 `accounts`：
 *   - `status`：active / disabled；`ban_until` 已过期时由登录流程扫回 active
 *   - `token_version`：登出 +1，旧令牌全部失效（JWT 里带 tv，每次校验）
 *   - `active_zone_id`：账号的「当前浏览区」（角色才属于区）
 *   - `online_role_id`：当前选中角色（game 进程会写它，用来同步进图状态）
 */
final class AccountRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** @return array 找不到返回空数组 */
    public function byUsername(string $username): array
    {
        return $this->db->first(
            "SELECT id, num_id, username, password, status, ban_reason, ban_until, banned_by, banned_at,"
            . " online_role_id, token_version, active_zone_id, created_at, updated_at, last_login_at"
            . " FROM accounts WHERE username = ?",
            [$username]
        );
    }

    /** @return array 找不到返回空数组 */
    public function byId(string $id): array
    {
        return $this->db->first(
            "SELECT id, num_id, username, password, status, ban_reason, ban_until, banned_by, banned_at,"
            . " online_role_id, token_version, active_zone_id, created_at, updated_at, last_login_at"
            . " FROM accounts WHERE id = ?",
            [$id]
        );
    }

    /**
     * 按网关身份（`num_id`）取账号。
     *
     * 网关会话只认 int uid，所以 WS 侧拿到的永远是 num_id；业务侧要 UUID 时走这里换回来。
     *
     * @return array 找不到返回空数组
     */
    public function byNumId(int $numId): array
    {
        return $this->db->first(
            "SELECT id, num_id, username, password, status, ban_reason, ban_until, banned_by, banned_at,"
            . " online_role_id, token_version, active_zone_id, created_at, updated_at, last_login_at"
            . " FROM accounts WHERE num_id = ?",
            [$numId]
        );
    }

    public function existsUsername(string $username): bool
    {
        return count($this->byUsername($username)) > 0;
    }

    /** 建账号；`$zoneId` 是注册时落的「当前浏览区」（第一个 open 区） */
    public function create(string $username, string $passwordHash, int $zoneId): string
    {
        $id = Ids::uuid();
        $now = self::nowMs();
        $this->db->exec(
            "INSERT INTO accounts (id, username, password, status, token_version, active_zone_id,"
            . " online_role_id, created_at, updated_at, last_login_at)"
            . " VALUES (?, ?, ?, 'active', 0, ?, NULL, ?, ?, NULL)",
            [$id, $username, $passwordHash, $zoneId, $now, $now]
        );
        return $id;
    }

    public function touchLogin(string $id): void
    {
        $now = self::nowMs();
        $this->db->exec("UPDATE accounts SET last_login_at = ?, updated_at = ? WHERE id = ?", [$now, $now, $id]);
    }

    /** 登出：令牌版本 +1，这台设备与其他设备的旧令牌一起失效 */
    public function bumpTokenVersion(string $id): void
    {
        $this->db->exec(
            "UPDATE accounts SET token_version = token_version + 1, updated_at = ? WHERE id = ?",
            [self::nowMs(), $id]
        );
    }

    public function setActiveZone(string $id, int $zoneId): void
    {
        $this->db->exec(
            "UPDATE accounts SET active_zone_id = ?, updated_at = ? WHERE id = ?",
            [$zoneId, self::nowMs(), $id]
        );
    }

    /** 封禁到期扫回 active（登录时判一次，避免依赖定时任务） */
    public function reviveIfBanExpired(string $id, int $banUntil): void
    {
        $this->db->exec(
            "UPDATE accounts SET status = 'active', ban_reason = NULL, ban_until = NULL,"
            . " banned_by = NULL, banned_at = NULL, updated_at = ? WHERE id = ?",
            [self::nowMs(), $id]
        );
    }

    public static function nowMs(): int
    {
        return (int) (microtime(true) * 1000.0);
    }
}
