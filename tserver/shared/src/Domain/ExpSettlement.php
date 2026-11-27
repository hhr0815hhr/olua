<?php

namespace Shared\Domain;

use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\RoleRepo;
use TSF\Db\Db;
use TSF\Kernel\Logger;

/**
 * 击杀经验与升级结算（服务端唯一能给经验的地方）。
 *
 * ## 公式（与参考端 `killExpFor` + 地图倍率同口径）
 *
 * ```
 * gap = |角色等级 − 怪物等级|；gap >= expGain.maxLevelGap → 0 经验
 * base = round((怪物等级 + 1) × expGain.expPerLevel × (1 − gap / maxLevelGap))，下限 1
 * gain = floor(base × map_rules.exp_rate / 100)      // exp_rate 缺省 100；0 = 这张图不给经验
 * ```
 *
 * 标量读 `growth_scalars`（管理端改完下一刀就生效）。
 *
 * ## 升级规则
 *
 * 循环：`exp >= 本级所需` → 扣掉、等级 +1、**技能点 +1、属性点 +1**（与参考端一致），
 * 直到经验不够或到 `roleMaxLevel`。所需的「本级经验」来自 `role_level_curves` 的 `exp` 曲线。
 *
 * ## 修订号冲突
 *
 * 经验入账**不抛冲突**（这条路径由服务端自己驱动，玩家没有可重试的基线）：
 * 写不进去就丢掉这一笔并记 warn —— 丢掉一笔经验远比覆盖掉别人刚存的档便宜。
 */
final class ExpSettlement
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * 给击杀者入账经验。
     *
     * @return array|null null = 没经验或入账失败（调用方按「没有奖励」处理）
     */
    public function grantKill(string $roleId, int $roleLevel, int $monsterLevel, string $mapId): ?array
    {
        $gain = $this->killExp($roleLevel, $monsterLevel, $mapId);
        if ($gain <= 0) {
            return null;
        }

        $roles = new RoleRepo($this->db);
        $role = $roles->byId($roleId);
        if (count($role) === 0) {
            return null;
        }
        $raw = (string) ($role["data"] ?? "");
        $decoded = $raw === "" ? [] : json_decode($raw, true);
        $data = is_array($decoded) ? $decoded : [];

        $level = (int) ($role["level"] ?? 1);
        if ($level < 1) {
            $level = 1;
        }
        $exp = (int) ($data["exp"] ?? 0) + $gain;

        $curves = new LevelCurve($this->db);
        $maxLevel = $this->scalar("roleMaxLevel", 200);
        $leveledUp = false;
        $gained = 0;
        while ($level < $maxLevel) {
            $need = $curves->expNeed($level);
            if ($need <= 0 || $exp < $need) {
                break;
            }
            $exp -= $need;
            $level += 1;
            $leveledUp = true;
            $gained += 1;
        }
        // 满级后经验没有去处：不再累计（免得无限膨胀）
        if ($level >= $maxLevel) {
            $exp = 0;
        }

        $data["level"] = $level;
        $data["exp"] = $exp;
        if ($gained > 0) {
            $data["skillPoints"] = (int) ($data["skillPoints"] ?? 0) + $gained;
            $data["attrPoints"] = (int) ($data["attrPoints"] ?? 0) + $gained;
        }
        // 升级后属性必须重算（上限变大、面板变强）—— 与存档保存路径同一套算法
        $attributes = new Attributes($this->db);
        $applied = $attributes->apply($data);
        if (count($applied) > 0) {
            $data = $applied;
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return null;
        }
        $expected = (int) ($role["revision"] ?? 0);
        if (!$roles->save($roleId, $json, $expected, $level)) {
            Logger::warn("kill exp dropped", ["role" => $roleId, "exp" => $gain, "base" => $expected]);
            return null;
        }

        return [
            "gain" => $gain,
            "level" => $level,
            "exp" => $exp,
            "expNeed" => $curves->expNeed($level),
            "leveledUp" => $leveledUp,
            "revision" => $expected + 1,
            "data" => $data,
        ];
    }

    /** 一次击杀该给多少经验（0 = 不给） */
    public function killExp(int $roleLevel, int $monsterLevel, string $mapId): int
    {
        $perLevel = $this->scalar("expGain.expPerLevel", 0);
        $maxGap = $this->scalar("expGain.maxLevelGap", 0);
        if ($perLevel <= 0 || $maxGap <= 0) {
            // 配置读不到就不给经验（显眼的坏配置，比悄悄用常数好）
            return 0;
        }
        $gap = abs($roleLevel - $monsterLevel);
        if ($gap >= $maxGap) {
            return 0;
        }
        $base = (int) round(($monsterLevel + 1) * $perLevel * (1.0 - $gap / $maxGap));
        if ($base < 1) {
            $base = 1;
        }
        $rate = $this->expRateOf($mapId);
        if ($rate <= 0) {
            return 0;
        }
        $gain = (int) floor($base * $rate / 100);
        return $gain > 0 ? $gain : 0;
    }

    /** 地图经验倍率（`map_rules.exp_rate`，100 = 原值；没这一行按 100） */
    private function expRateOf(string $mapId): int
    {
        $value = $this->db->value("SELECT exp_rate FROM map_rules WHERE map_id = ?", [$mapId], 100);
        $rate = (int) $value;
        return $rate >= 0 ? $rate : 100;
    }

    /**
     * `growth_scalars` 标量。
     *
     * **不能用 `Db::value()`**：它只接受 int / string 首列，遇到 `float`（本表的 `value` 是 DOUBLE）
     * 会**静默返回默认值** —— 表现为「配置明明配了 5，代码里读到 0」，排查代价很高。
     */
    private function scalar(string $key, int $fallback): int
    {
        $row = $this->db->first("SELECT value FROM growth_scalars WHERE `key` = ?", [$key]);
        if (count($row) === 0) {
            return $fallback;
        }
        $raw = $row["value"] ?? null;
        if ($raw === null || $raw === "") {
            return $fallback;
        }
        $number = (int) $raw;
        return $number > 0 ? $number : $fallback;
    }

    /** 当前毫秒（与账号表同一口径） */
    public static function nowMs(): int
    {
        return AccountRepo::nowMs();
    }
}
