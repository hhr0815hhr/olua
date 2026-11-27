<?php

namespace Shared\Infra\Db;

use TSF\Db\Db;

/**
 * 区服仓储。
 *
 * 口径（与参考端一致）：
 *   - 「活区」= `merged_into IS NULL`（被合并的区不再出现在列表里；status 是运营开关，两者不是一回事）
 *   - 列表按 `sort` 升序、同 sort 按 id 升序（开区顺序）
 */
final class ZoneRepo
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /** @return array<int, array> */
    public function listAlive(): array
    {
        return $this->db->select(
            "SELECT id, name, status, sort, opened_at, recommended, note FROM zones"
            . " WHERE merged_into IS NULL ORDER BY sort ASC, id ASC"
        );
    }

    /** @return array 找不到返回空数组 */
    public function byId(int $id): array
    {
        return $this->db->first(
            "SELECT id, name, status, sort, opened_at, recommended, note, merged_into FROM zones WHERE id = ?",
            [$id]
        );
    }

    /** 注册时落的默认区：第一个 open 区（没有 open 就取最小 id 的活区） */
    public function defaultZoneId(): int
    {
        $open = (int) $this->db->value(
            "SELECT MIN(id) FROM zones WHERE merged_into IS NULL AND status = 'open'",
            [],
            0
        );
        if ($open > 0) {
            return $open;
        }
        return (int) $this->db->value("SELECT MIN(id) FROM zones WHERE merged_into IS NULL", [], 0);
    }
}
