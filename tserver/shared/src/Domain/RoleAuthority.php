<?php

namespace Shared\Domain;

/**
 * 角色存档的**权威边界**：`PUT /roles/:id` 收到的是整份 `data`，但其中有些字段客户端说了不算。
 *
 * 口径照搬参考端 `role-authority.ts`（那是这一层的唯一定义处），分五类：
 *
 * | 类别 | 字段 | 处理 |
 * |---|---|---|
 * | 账本 | `bindGold` | 以库里的值为准（商城/任务/回收都要有服务端写点） |
 * | 成长阶位 | `title` / `soulOfWar` / `rank` | 只有升级接口能推进 |
 * | 进度 | `level` / `exp` | 只有服务端结算能给（客户端没有本地加经验路径） |
 * | 背包穿戴 | `bag` / `equipments` / `skills` / `skillPoints` / `attrs` / `attrPoints` | 五个写操作全在服务端接口里 |
 * | 时装穿着 | `fashionCloth` | 穿脱要校验「拥有」 |
 * | **独占** | `fashionsOwned` / `mapAt` | 库里没有就**删掉**上报值（不留"老档放行"这条提权通道） |
 *
 * 两条纪律：
 * 1. **回填而不是拒收**：值不一致就用库里的覆盖、继续落库。拒收会把"少收了一帧"变成玩不了。
 * 2. **库里没有也不采信客户端那份**：一律写该字段的空值。否则"制造一次坏档 → 每个字段都算库里没有
 *    → 客户端那份成了唯一来源"，改包就能白拿货币和背包。
 *
 * `bag` 是特例：**内容取库里的、尺寸取客户端这次的** —— 网格尺寸由客户端配置管
 * （`bagRow × bagCol`），服务端不认识它；整份抄库里的会让改了格子数的角色永远不长个。
 */
final class RoleAuthority
{
    /** 账本（货币收敛后只有绑定元宝一种） */
    public const LEDGER_FIELDS = ["bindGold"];

    /** 已删除的历史币种键：收权时顺手剥掉，别让改包的键随整份存档留在库里 */
    public const LEGACY_FIELDS = ["gold", "silver"];

    /** 成长线阶位 */
    public const GROWTH_FIELDS = ["title", "soulOfWar", "rank"];

    /** 进度（`level` 同时是索引列，回填后调用方要用最终值重取列） */
    public const PROGRESS_FIELDS = ["level", "exp"];

    /** 背包与穿戴（都是属性/伤害的输入，必须与账本同权） */
    public const INVENTORY_FIELDS = ["bag", "equipments", "skills", "skillPoints", "attrs", "attrPoints"];

    /** 时装穿着态（拥有清单另算） */
    public const FASHION_FIELDS = ["fashionCloth"];

    /**
     * 血蓝：**服务端结算**（受击、用药、升级补满、自然回复各有服务端写点）。
     *
     * 客户端那份只是血条平滑用的**演出预测** —— 存档时整体回填，写不进去。
     * 不收权的话改包一个 `hp: 999999` 就是无敌。
     */
    public const VITALS_FIELDS = ["hp", "mp"];

    /**
     * 药品冷却表（`药品id → 可用时刻`）：**只有服务端能写**。
     *
     * 客户端那一层节流（#848 的连点保护）只是 UX；真正防刷必须在这里 ——
     * 能改包就能绕过任何前端节流。
     */
    public const DRUG_FIELDS = ["drugCooldowns"];

    /** 独占字段：库里没有也删掉上报值 */
    public const EXCLUSIVE_FIELDS = ["fashionsOwned", "mapAt"];

    /**
     * 回填服务端独占字段（就地返回新数组）。
     *
     * @param array $stored 库里当前的存档文档
     * @param array $incoming 客户端推上来的文档
     * @return array{array: array, drift: array<int, array{field: string, stored: mixed, reported: mixed}>}
     */
    public static function apply(array $stored, array $incoming): array
    {
        $out = $incoming;
        $drift = [];

        foreach (self::ownedFields() as $field) {
            $hasStored = array_key_exists($field, $stored);
            $authoritative = $hasStored ? $stored[$field] : self::emptyValueOf($field);

            if ($field === "bag" && $hasStored) {
                $authoritative = self::reconcileBag($stored[$field], $incoming[$field] ?? null);
            }

            $reported = array_key_exists($field, $incoming) ? $incoming[$field] : null;
            if ($reported !== null && !self::sameValue($authoritative, $reported)) {
                $drift[] = ["field" => $field, "stored" => $authoritative, "reported" => $reported];
            }
            $out[$field] = $authoritative;
        }

        // 独占字段：库里没有就整个删掉（不是写成空值，别给客户端一个"我写的空清单"的落点）
        foreach (self::EXCLUSIVE_FIELDS as $field) {
            if (!array_key_exists($field, $stored)) {
                unset($out[$field]);
            } else {
                $out[$field] = $stored[$field];
            }
        }

        // 历史币种键直接剥掉（已收敛到 bindGold）
        foreach (self::LEGACY_FIELDS as $legacy) {
            unset($out[$legacy]);
        }

        return ["data" => $out, "drift" => $drift];
    }

    /** @return array<int, string> 服务端独占的全部字段 */
    public static function ownedFields(): array
    {
        return array_merge(
            self::LEDGER_FIELDS,
            self::GROWTH_FIELDS,
            self::PROGRESS_FIELDS,
            self::INVENTORY_FIELDS,
            self::FASHION_FIELDS,
            self::VITALS_FIELDS,
            self::DRUG_FIELDS
        );
    }

    /** 某字段"库里没有"时的回填值 */
    private static function emptyValueOf(string $field)
    {
        if ($field === "bag") {
            return [];
        }
        if ($field === "equipments" || $field === "skills") {
            // 必须是**空对象**不是空数组：客户端按 map 读，`[]` 会让 `Object.keys` 之类走错分支
            return new \stdClass();
        }
        if ($field === "fashionCloth") {
            return null;
        }
        if ($field === "drugCooldowns") {
            // 空对象不是 0：客户端按 map 读，写 0 会让「有没有冷却」这个判断直接崩掉
            return new \stdClass();
        }
        if ($field === "level") {
            // 合法区间从 1 起：写 0 会让整次存档被下游判成非法
            return 1;
        }
        if ($field === "attrs") {
            return ["str" => 0, "agi" => 0, "vit" => 0, "spi" => 0];
        }
        return 0;
    }

    /**
     * 背包：**内容取库里的、尺寸取客户端的**。
     *
     * 两边都解析不出（库里的行坏了 / 客户端报了个不是二维数组的东西）→ 退回库里的原值，
     * 不用一次解析失败拦掉整次存档：背包动不了总比玩不了强。
     */
    private static function reconcileBag($storedBag, $incomingBag)
    {
        $storedGrid = self::readGrid($storedBag);
        $incomingGrid = self::readGrid($incomingBag);
        if ($storedGrid === null || $incomingGrid === null) {
            return $storedBag;
        }

        $rows = count($incomingGrid);
        $cols = 0;
        foreach ($incomingGrid as $line) {
            if (is_array($line) && count($line) > $cols) {
                $cols = count($line);
            }
        }
        if ($rows <= 0 || $cols <= 0) {
            return $storedBag;
        }

        $grid = [];
        for ($row = 0; $row < $rows; $row += 1) {
            $line = [];
            for ($col = 0; $col < $cols; $col += 1) {
                $line[$col] = $storedGrid[$row][$col] ?? null;
            }
            $grid[$row] = $line;
        }
        return $grid;
    }

    /** @return array|null 二维数组才认；否则 null */
    private static function readGrid($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $line) {
            if (!is_array($line)) {
                return null;
            }
        }
        return $value;
    }

    private static function sameValue($a, $b): bool
    {
        $left = json_encode($a);
        $right = json_encode($b);
        return is_string($left) && is_string($right) && $left === $right;
    }
}
