<?php

namespace Shared\Domain;

/**
 * 新角色的初始存档（移植参考端 `roles/initial-role.ts` 的口径）。
 *
 * 口径（用户 2026-11-02 定，逐条照搬）：
 *   - **背包 / 装备 / 货币全空，不赠送任何物品**（旧客户端 `new Role()` 塞新手装备的做法已废）
 *   - **技能全部解锁 1 级**（技能等级是玩法数据不是物品，全 0 会让新号没法战斗）
 *   - **技能点 1 点、属性点 1 点**（让开局就能看见「能升级」的按钮；之后每级各 +1）
 *   - 「只有客户端配置才知道形状」的字段发**空壳**（装备槽名 / 背包尺寸 / 快捷键），
 *     由客户端 `ensureRoleDefaults` 按当前配置补齐 —— 服务端复制一份必然漂移
 *   - 等级钉 1；战斗属性由调用方重算回填
 */
final class InitialRole
{
    /** 存档结构版本（与参考端 ROLE_DATA_VERSION 对齐） */
    public const SCHEMA_VERSION = 3;

    /** 建号时的技能点 / 属性点（参考端同值） */
    public const SKILL_POINTS = 1;
    public const ATTR_POINTS = 1;

    /**
     * 构造初始 data 文档。
     *
     * @param array<int, string> $playerSkillIds `skills` 表里 owner='role' 的技能 id
     * @return array
     */
    public static function build(
        string $id,
        string $name,
        string $occupation,
        string $sex,
        array $playerSkillIds
    ): array {
        $skills = [];
        foreach ($playerSkillIds as $skillId) {
            $skills[$skillId] = 1;
        }

        return [
            // 索引字段与列保持一致（管理端编辑要求文档里带这些键）
            "id" => $id,
            "name" => $name,
            "occupation" => $occupation,
            "sex" => $sex,
            "level" => 1,
            "schemaVersion" => self::SCHEMA_VERSION,
            "exp" => 0,
            // 货币收敛成一个账本字段（绑定元宝）
            "bindGold" => 0,
            "equipments" => [],
            "bag" => [],
            "skills" => $skills,
            "skillPoints" => self::SKILL_POINTS,
            "attrs" => ["str" => 0, "agi" => 0, "vit" => 0, "spi" => 0],
            "attrPoints" => self::ATTR_POINTS,
            "shortcutKeys" => [],
            "speedRate" => self::defaultSpeedRate(),
            "fashionCloth" => null,
            "avatar" => 0,
            // 关系显示位 = SELF；出生点地图 0（卧龙城）
            "relationShip" => "1",
            "onMap" => "0",
            "soulOfWar" => 0,
            "soulShow" => false,
            "title" => 0,
            "rank" => 0,
            "guide" => ["step" => 0, "done" => false, "skipped" => false],
        ];
    }

    /** 默认速度倍率：普攻 4 倍速，其余 1（与客户端 configs/role 同一语义） */
    private static function defaultSpeedRate(): array
    {
        return [
            "stand" => 1,
            "walk" => 1,
            "run" => 1,
            "attack_near" => 4,
            "attack_skill_1" => 1,
            "test3" => 1,
            "attack_far" => 4,
            "injured" => 1,
            "a1" => 1,
            "die" => 1,
            "test1" => 1,
        ];
    }
}
