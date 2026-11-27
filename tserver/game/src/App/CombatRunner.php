<?php

namespace App;

use Shared\Infra\Db\CombatRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Protocol\MsgId;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * 战斗结算（P4 第一刀）：`CAST` → 服务端扣血 → `SETTLE`。
 *
 * ## 这一版覆盖什么
 *
 * - 目标校验（不存在 / 已死）、伤害计算、扣血、死亡标记、落库、重生预约
 * - 倍率取自 `skills.damage_coefficients[等级-1].baseTypeRate`（普攻 1000 的 1 级是 1）
 *
 * ## 明确**还没做**（不要当成已实现）
 *
 * - **角色攻击力不是算出来的**：参考端由 `role-authority` 按成长曲线 + 装备重算，
 *   这里用配置常量 `combat.base_attack`（默认 50）代替 —— 所以面板上的属性目前不影响伤害。
 * - 冷却 / 蓝耗 / 距离校验 / 暴击 / 等级压制 / DoT / 第二段伤害都没做。
 * - 怪物死亡**只通知出手者**（`settle.killed`）：其他玩家看不到这只怪消失（缺 `MONSTER_AI` 广播）。
 * - 掉落没接（`PICK`/`PICKED`/`DROP_SPAWN` 是下一刀）。
 */
final class CombatRunner
{
    /** 世界状态由 WorldService 持有：runner 只借用，不复制 */
    private WorldService $world;

    public function __construct(WorldService $world)
    {
        $this->world = $world;
    }
    /** 距离闸的余量（与参考端 `jitterPx` 同值：24px，抵消两端移动插值的抖动） */
    private const CAST_JITTER = 24.0;

    /** @var array<string, int> `角色id|技能id` → 冷却结束时刻（内存态，重启即清） */
    private array $cooldowns = [];

    /** 两点距离（世界坐标） */
    private function distanceOf(int $ax, int $ay, int $bx, int $by): float
    {
        $dx = (float) ($ax - $bx);
        $dy = (float) ($ay - $by);
        return sqrt($dx * $dx + $dy * $dy);
    }

    public function cast(int $fd, int $uid, array $data): void
    {
        $gw = $this->world->gatewayOrNull();
        if ($gw === null) {
            return;
        }
        if ($uid <= 0) {
            $gw->send($fd, MsgId::SETTLE, ["castId" => 0, "ok" => false, "code" => "unauthorized", "message" => "未登录"]);
            return;
        }

        $castId = (int) ($data["castId"] ?? 0);
        $skillId = (string) ($data["skillId"] ?? "");
        $targetId = (string) ($data["targetId"] ?? "");
        if ($castId <= 0) {
            $gw->send($fd, MsgId::SETTLE, ["castId" => 0, "ok" => false, "code" => "bad-request", "message" => "缺少 castId"]);
            return;
        }

        $roomKey = $this->world->roomKeyOf($fd);
        if ($roomKey === "") {
            $this->fail($gw, $fd, $castId, "not-in-world", "还没进图");
            return;
        }
        $player = $this->world->playerOf($fd);
        if ((bool) ($player["dead"] ?? false)) {
            $this->fail($gw, $fd, $castId, "dead", "你已倒地，等待复活");
            return;
        }
        $monster = $this->world->monsterIn($roomKey, $targetId);
        if (count($monster) === 0) {
            $this->fail($gw, $fd, $castId, "target-missing", "目标不存在");
            return;
        }
        if (!((bool) ($monster["alive"] ?? false))) {
            $this->fail($gw, $fd, $castId, "target-dead", "目标已死亡");
            return;
        }

        $db = DbFactory::make();
        $repo = new CombatRepo($db);
        $skill = $repo->skill($skillId);
        if (count($skill) === 0) {
            $this->fail($gw, $fd, $castId, "unknown-skill", "技能不存在");
            return;
        }

        // ---- 距离闸（与客户端 canAttackTarget 同一式）：distance<=0 = 不限距离 ----
        $skillDistance = (int) ($skill["distance"] ?? 0);
        if ($skillDistance > 0) {
            $gap = $this->distanceOf(
                (int) ($player["x"] ?? 0),
                (int) ($player["y"] ?? 0),
                (int) ($monster["x"] ?? 0),
                (int) ($monster["y"] ?? 0)
            );
            $allow = (float) max(1, $skillDistance) + self::CAST_JITTER;
            if ($gap > $allow) {
                $this->fail(
                    $gw,
                    $fd,
                    $castId,
                    "out-of-range",
                    "目标距离 " . (int) round($gap) . "，超出技能射程（" . (int) round($allow) . "）—— 走近再打"
                );
                return;
            }
        }

        // ---- 冷却闸（`skills.cooldown` 单位是**秒**，客户端提示文案也按秒显示）----
        $roleKey = (string) ($player["roleId"] ?? "");
        $cooldownSeconds = (int) ($skill["cooldown"] ?? 0);
        $nowMs = $this->nowMs();
        $cooldownUntil = 0;
        if ($cooldownSeconds > 0 && $roleKey !== "") {
            $slot = $roleKey . "|" . $skillId;
            $ready = (int) ($this->cooldowns[$slot] ?? 0);
            if ($nowMs < $ready) {
                $gw->send($fd, MsgId::SETTLE, [
                    "castId" => $castId,
                    "ok" => false,
                    "code" => "cooldown",
                    "message" => "技能冷却中",
                    "waitMs" => $ready - $nowMs,
                ]);
                return;
            }
            $cooldownUntil = $nowMs + $cooldownSeconds * 1000;
            $this->cooldowns[$slot] = $cooldownUntil;
        }

        // 倍率的等级在下面读到存档才知道（`data.skills`），这里先占位
        $rate = 1.0;
        $stats = $repo->monsterStats((string) ($monster["monsterKey"] ?? ""));
        $defMin = (int) ($stats["physical_defense_min"] ?? 0);
        $defMax = (int) ($stats["physical_defense_max"] ?? 0);
        $defRoll = $defMin === $defMax ? $defMin : random_int($defMin, $defMax);

        // ---- 蓝耗闸：先扣再结算（扣不动就不出手，避免"白打一发不花钱"）----
        $roles = new \Shared\Infra\Db\RoleRepo($db);
        $roleRow = $roleKey === "" ? [] : $roles->byId($roleKey);
        $roleData = $this->decodeData((string) ($roleRow["data"] ?? ""));
        // 技能等级取存档里的（客户端不能自己报等级；升到几级就打几档倍率）
        $skillLevel = 1;
        $learned = $roleData["skills"] ?? null;
        if (is_array($learned) && array_key_exists($skillId, $learned)) {
            $skillLevel = (int) $learned[$skillId];
        } else {
            // 没学会的技能不给打（否则"解锁前就能用"等于把技能线废掉）
            $this->fail($gw, $fd, $castId, "skill-locked", "还没学会这个技能");
            return;
        }
        $rate = $this->rateOf($skill, $skillLevel);
        $mpCost = (int) ($skill["mp_cost"] ?? 0);
        if ($mpCost > 0) {
            $mp = (int) ($roleData["mp"] ?? 0);
            if ($mp < $mpCost) {
                $this->fail($gw, $fd, $castId, "no-mp", "法力不足（需要 " . $mpCost . "，当前 " . $mp . "）");
                return;
            }
            $roleData["mp"] = $mp - $mpCost;
            $json = json_encode($roleData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $charged = is_string($json) && count($roleRow) > 0
                && $roles->save($roleKey, $json, (int) ($roleRow["revision"] ?? 0), (int) ($roleRow["level"] ?? 1));
            if (!$charged) {
                $this->fail($gw, $fd, $castId, "busy", "存档正在更新，请再试一次");
                return;
            }
            // 内存那份也要跟着扣：不然自然回复会按旧的满蓝算，5 秒后的落库还会把扣掉的蓝改回去
            $this->world->setMp($fd, (int) $roleData["mp"]);
            // 蓝量变化要让客户端立刻跟上（帧里不带 mp 的话面板会停在旧值）
            $gw->send($fd, MsgId::ROLE_UPDATE, [
                "level" => (int) ($roleRow["level"] ?? 1),
                "exp" => (int) ($roleData["exp"] ?? 0),
                "expNeed" => (new \Shared\Infra\Game\GameData($db))->levelCurve()->expNeed((int) ($roleRow["level"] ?? 1)),
                "hp" => (int) ($roleData["hp"] ?? 0),
                "mp" => (int) $roleData["mp"],
                "bindGold" => (int) ($roleData["bindGold"] ?? 0),
                "combat" => (int) ($roleData["combat"] ?? 0),
                "title" => (int) ($roleData["title"] ?? 0),
                "soulOfWar" => (int) ($roleData["soulOfWar"] ?? 0),
                "rank" => (int) ($roleData["rank"] ?? 0),
                "skillPoints" => (int) ($roleData["skillPoints"] ?? 0),
                "attrPoints" => (int) ($roleData["attrPoints"] ?? 0),
                "attrs" => $roleData["attrs"] ?? ["str" => 0, "agi" => 0, "vit" => 0, "spi" => 0],
                "revision" => (int) ($roleRow["revision"] ?? 0) + 1,
            ]);
        }

        // ---- 伤害：压制乘在扣防之前，暴击在最后（与参考端 `rollCastDamage` 同序）----
        $attack = $this->attackPowerOf($roleData);
        $roleLevel = (int) ($roleRow["level"] ?? 1);
        $monsterLevel = (int) ($stats["level"] ?? 1);
        $suppression = $this->suppressionOf($roleLevel, $monsterLevel, $db);
        $base = (int) round($attack * $rate * $suppression) - $defRoll;
        if ($base < 0) {
            $base = 0;
        }
        $damage = $base;
        $critical = false;
        $suppressed = $suppression < 1.0;
        if ($base > 0) {
            $critRate = $this->critRateOf($skill, $roleData, $db);
            if ($critRate > 0.0 && (random_int(0, 10000) / 10000.0) < $critRate) {
                $critDamage = $this->critDamageOf($db);
                $damage = (int) round($base * $critDamage);
                $critical = true;
            }
        }

        $maxHp = (int) ($monster["maxHp"] ?? 0);
        $hp = (int) ($monster["hp"] ?? 0) - $damage;
        if ($hp < 0) {
            $hp = 0;
        }
        $killed = $hp <= 0;

        $this->world->updateMonster($roomKey, $targetId, $hp, !$killed);

        $now = $this->nowMs();
        $respawnMs = Config::getInt("combat.respawn_ms", 30000);
        $repo->saveMonsterState($targetId, $hp, !$killed, $killed ? $now : 0, $killed ? $now + $respawnMs : 0);

        $settle = [
            "castId" => $castId,
            "ok" => true,
            "skillId" => $skillId,
            "targetId" => $targetId,
            "damage" => $damage,
            "hp" => $hp,
            "maxHp" => $maxHp,
            "killed" => $killed,
        ];
        if ($cooldownUntil > 0) {
            // 冷却显示的唯一起点（客户端换算成本地时钟，不再自己起钟）
            $settle["cooldownUntilMs"] = $cooldownUntil;
        }
        if ($critical) {
            $settle["critical"] = true;
        }
        if ($suppressed) {
            $settle["suppressed"] = true;
        }
        $gw->send($fd, MsgId::SETTLE, $settle);

        if ($killed) {
            // 掉落：按 monster_drops 掷，落 world_drops 并广播 dropSpawn
            $attacker = $this->world->playerOf($fd);
            $killedMonster = $monster;
            $killedMonster["hp"] = 0;
            $killedMonster["alive"] = false;
            $this->world->dropRunner()->onKill(
                $roomKey,
                $killedMonster,
                [
                    "accountId" => (string) ($attacker["accountId"] ?? ""),
                    "roleId" => (string) ($attacker["roleId"] ?? ""),
                    "name" => (string) ($attacker["name"] ?? ""),
                ],
                (string) ($stats["label"] ?? ""),
                (string) ($stats["tier"] ?? "")
            );

            // 别人也要看到这只怪死了（清场 + 死亡演出）；掉落统一走 dropSpawn
            $this->world->broadcastMonsterKill(
                $roomKey,
                $targetId,
                (string) ($attacker["accountId"] ?? ""),
                (int) ($monster["x"] ?? 0),
                (int) ($monster["y"] ?? 0)
            );

            // 经验与升级：服务端唯一能给经验的地方（客户端那条路已在存档层收权）
            $this->grantExp($gw, $fd, $db, (string) ($attacker["roleId"] ?? ""), (int) ($stats["level"] ?? 1), $roomKey);

            Logger::info("monster killed", [
                "target" => $targetId,
                "room" => $roomKey,
                "respawnInMs" => $respawnMs,
            ]);
        }
    }

    /**
     * 取技能某一级的倍率。
     *
     * `damage_coefficients` 是 JSON 数组（按等级 1..N），本阶段客户端不传等级，
     * 统一按 1 级算；普攻 1000 的 1 级倍率是 1，所以「普攻 = 攻击力 - 防御/2」。
     */
    private function rateOf(array $skill, int $level): float
    {
        $raw = (string) ($skill["damage_coefficients"] ?? "");
        if ($raw === "") {
            return 1.0;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || count($decoded) === 0) {
            return 1.0;
        }
        $index = $level - 1;
        if ($index < 0) {
            $index = 0;
        }
        if ($index >= count($decoded)) {
            $index = count($decoded) - 1;
        }
        $entry = $decoded[$index];
        if (!is_array($entry)) {
            return 1.0;
        }
        $rate = (float) ($entry["baseTypeRate"] ?? 1.0);
        return $rate > 0.0 ? $rate : 1.0;
    }

    /**
     * 击杀经验入账 + `ROLE_UPDATE` 回执。
     *
     * 帧里带 `combat`（客户端 `dispatchRoleUpdate` 用它判帧有效）：属性重算还没做，
     * 所以沿用存档里的值 —— **不要**在这里发 0，那会把客户端面板的战斗力清零。
     */
    private function grantExp(
        \TSF\Gateway\Gateway $gw,
        int $fd,
        \TSF\Db\Db $db,
        string $roleId,
        int $monsterLevel,
        string $roomKey
    ): void {
        if ($roleId === "") {
            Logger::warn("kill exp skipped", ["why" => "no-role-id", "fd" => $fd]);
            return;
        }
        $role = (new \Shared\Infra\Db\RoleRepo($db))->byId($roleId);
        if (count($role) === 0) {
            Logger::warn("kill exp skipped", ["why" => "role-missing", "role" => $roleId]);
            return;
        }
        $meta = \Shared\Domain\RoomKey::parse($roomKey);
        $mapId = (string) ($meta["map"] ?? "");
        $settled = (new \Shared\Infra\Exp\ExpSettlement($db))->grantKill(
            $roleId,
            (int) ($role["level"] ?? 1),
            $monsterLevel,
            $mapId
        );
        if ($settled === null) {
            Logger::warn("kill exp skipped", ["why" => "no-gain", "role" => $roleId, "monsterLevel" => $monsterLevel, "map" => $mapId]);
            return;
        }
        $data = $settled["data"] ?? [];
        $attrs = $data["attrs"] ?? ["str" => 0, "agi" => 0, "vit" => 0, "spi" => 0];
        $gw->send($fd, MsgId::ROLE_UPDATE, [
            "level" => (int) ($settled["level"] ?? 1),
            "exp" => (int) ($settled["exp"] ?? 0),
            "expNeed" => (int) ($settled["expNeed"] ?? 0),
            "hp" => (int) ($data["hp"] ?? 0),
            "mp" => (int) ($data["mp"] ?? 0),
            "bindGold" => (int) ($data["bindGold"] ?? 0),
            "combat" => (int) ($data["combat"] ?? 0),
            "title" => (int) ($data["title"] ?? 0),
            "soulOfWar" => (int) ($data["soulOfWar"] ?? 0),
            "rank" => (int) ($data["rank"] ?? 0),
            "skillPoints" => (int) ($data["skillPoints"] ?? 0),
            "attrPoints" => (int) ($data["attrPoints"] ?? 0),
            "attrs" => $attrs,
            "revision" => (int) ($settled["revision"] ?? 0),
        ]);
        Logger::info("kill exp", [
            "role" => $roleId,
            "gain" => (int) ($settled["gain"] ?? 0),
            "level" => (int) ($settled["level"] ?? 1),
            "leveledUp" => (bool) ($settled["leveledUp"] ?? false),
        ]);
    }

    /**
     * 出手者的物攻（取 `[下限,上限]` 的均值）。
     *
     * 属性由服务端算（`Attributes`），这里读的是**服务端写进存档的那份**；
     * 读不到（老档 / 等级超曲线）才退回配置里的 `combat.base_attack` 兜底。
     */
    private function attackPowerOf(array $roleData): float
    {
        $range = $roleData["physicalAttack"] ?? null;
        if (is_array($range) && count($range) >= 2) {
            $avg = ((int) $range[0] + (int) $range[1]) / 2.0;
            if ($avg > 0.0) {
                return $avg;
            }
        }
        return (float) Config::getInt("combat.base_attack", 50);
    }

    /**
     * 等级压制系数：`max(0, 1 - 每级系数 × (目标级 - 自身级))`。
     *
     * 打同级或低级怪恒为 1（连配置都不读）。系数读 `growth_scalars.levelGapSuppressPerLevel`，
     * 缺行按 0（= 不压制）——「悄悄用一个常数」会让运营改不动它。
     */
    private function suppressionOf(int $roleLevel, int $monsterLevel, \TSF\Db\Db $db): float
    {
        $gap = $monsterLevel - $roleLevel;
        if ($gap <= 0) {
            return 1.0;
        }
        $row = $db->first("SELECT value FROM growth_scalars WHERE `key` = 'levelGapSuppressPerLevel'");
        $perLevel = count($row) === 0 ? 0.0 : (float) ($row["value"] ?? 0.0);
        if ($perLevel <= 0.0) {
            return 1.0;
        }
        $factor = 1.0 - $perLevel * (float) $gap;
        return $factor > 0.0 ? $factor : 0.0;
    }

    /**
     * 暴击率：技能自带 + 成长标量 + 四维敏捷（敏捷加的是**绝对百分点**）。
     *
     * 全部按「百分比 / 100」收成 0~1；读不到就是 0（新号不暴击是出厂口径）。
     */
    private function critRateOf(array $skill, array $roleData, \TSF\Db\Db $db): float
    {
        $rate = (float) (int) ($skill["crit_rate"] ?? 0) / 100.0;
        $row = $db->first("SELECT value FROM growth_scalars WHERE `key` = 'critRate'");
        if (count($row) > 0) {
            $rate += (float) ($row["value"] ?? 0.0) / 100.0;
        }
        $attrs = is_array($roleData["attrs"] ?? null) ? $roleData["attrs"] : [];
        $agi = (int) ($attrs["agi"] ?? 0);
        if ($agi > 0) {
            $attrRow = $db->first("SELECT value FROM growth_scalars WHERE `key` = 'attrPointRatio'");
            $ratio = count($attrRow) === 0 ? 0.005 : (float) ($attrRow["value"] ?? 0.005);
            $rate += $ratio * (float) $agi;
        }
        if ($rate < 0.0) {
            return 0.0;
        }
        return $rate > 1.0 ? 1.0 : $rate;
    }

    /** 暴击倍率（`skills.crit_damage` 优先，其次成长标量，最后 1.5） */
    private function critDamageOf(\TSF\Db\Db $db, array $skill = []): float
    {
        $fromSkill = (float) ($skill["crit_damage"] ?? 0.0);
        if ($fromSkill > 1.0) {
            return $fromSkill;
        }
        $row = $db->first("SELECT value FROM growth_scalars WHERE `key` = 'critDamage'");
        $value = count($row) === 0 ? 1.5 : (float) ($row["value"] ?? 1.5);
        return $value > 1.0 ? $value : 1.5;
    }

    /** @return array 角色存档（JSON 文本解出来） */
    private function decodeData(string $raw): array
    {
        if ($raw === "") {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function fail(\TSF\Gateway\Gateway $gw, int $fd, int $castId, string $code, string $message): void
    {
        $gw->send($fd, MsgId::SETTLE, [
            "castId" => $castId,
            "ok" => false,
            "code" => $code,
            "message" => $message,
        ]);
    }

    private function nowMs(): int
    {
        return (int) (microtime(true) * 1000.0);
    }
}
