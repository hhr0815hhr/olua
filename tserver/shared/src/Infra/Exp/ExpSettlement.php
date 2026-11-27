<?php

namespace Shared\Infra\Exp;

use Shared\Domain\ExpRule;
use Shared\Domain\LevelCurve;
use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\RoleRepo;
use Shared\Infra\Game\GameData;
use TSF\Db\Db;
use TSF\Kernel\Logger;

/**
 * 击杀经验与升级结算（服务端唯一能给经验的地方）。
 *
 * 规则在 `Domain\ExpRule`（纯函数，`tests/unit` 可测），这里只负责：
 * 读配置 → 调规则 → 循环升级 → 重算属性 → 写库。
 *
 * ## 升级规则
 *
 * 循环：`exp >= 本级所需` → 扣掉、等级 +1、**技能点 +1、属性点 +1**（与参考端一致），
 * 直到经验不够或到 `roleMaxLevel`。所需经验来自 `role_level_curves` 的 `exp` 曲线。
 *
 * ## 修订号冲突
 *
 * 经验入账**不抛冲突**（这条路径由服务端自己驱动，玩家没有可重试的基线）：
 * 写不进去就丢掉这一笔并记 warn —— 丢掉一笔经验远比覆盖掉别人刚存的档便宜。
 */
final class ExpSettlement
{
    private Db $db;
    private GameData $game;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->game = new GameData($db);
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

        $curves = $this->game->levelCurve();
        $maxLevel = (int) $this->game->scalar("roleMaxLevel", 200.0);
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
        $applied = $this->game->attributes()->apply($data);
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
        return ExpRule::killExp(
            $roleLevel,
            $monsterLevel,
            $this->game->mapExpRate($mapId),
            $this->game->scalar("expGain.expPerLevel", 0.0),
            $this->game->scalar("expGain.maxLevelGap", 0.0)
        );
    }

    /** 当前毫秒（与账号表同一口径） */
    public static function nowMs(): int
    {
        return AccountRepo::nowMs();
    }

    /** 曲线（给调用方算 expNeed 用，避免各自再 new 一次） */
    public function curve(): LevelCurve
    {
        return $this->game->levelCurve();
    }
}
