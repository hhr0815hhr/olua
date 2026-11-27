<?php

namespace App;

use Shared\Infra\Db\DropRepo;
use Shared\Domain\RoomKey;
use Shared\Protocol\MsgId;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * 掉落生成（P4 第二刀之一）：怪物被击杀 → 按 `monster_drops` 掷 → 落 `world_drops` → 广播 `DROP_SPAWN`。
 *
 * ## 掷法（与参考端同形）
 *
 * `picks = [min,max]` 表示**掷几次**；每次在 `entries` 里按 `weight` 加权取一项，
 * 先过 `chance`（0~1）再取数量 `count=[min,max]`。`source=table` 时 entries 来自 `drop_tables.id`。
 *
 * ## 还没做
 *
 * - **拾取**（`PICK`/`PICKED`/`DROP_REMOVE` + 背包入包）：要先对齐客户端的背包网格模型
 *   （`bagRow × bagCol` 在客户端配置里），否则 `placed` 的 row/col 会算错格子。
 * - 稀有掉落的全服公告（`DROP_NOTICE`）、单图掉落数量上限、过期清扫。
 */
final class DropRunner
{
    /** 世界状态由 WorldService 持有：runner 只借用，不复制 */
    private WorldService $world;

    public function __construct(WorldService $world)
    {
        $this->world = $world;
    }
    /**
     * 拾取（`PICK` → `PICKED` + `DROP_REMOVE`）。
     *
     * 校验顺序刻意与客户端的提示文案对齐（docs/18 §6.4）：不存在 / 过期 / 保护期 / 背包满。
     * 入包是**服务端算落点**（`Bag::findSlot` 按 7×11 网格），客户端只照着 `placed` 填格子。
     */
    public function pick(int $fd, int $uid, string $dropId): void
    {
        $gw = $this->world->gatewayOrNull();
        if ($gw === null) {
            return;
        }
        if ($dropId === "") {
            $this->pickFail($gw, $fd, "", "bad-request", "缺少 dropId");
            return;
        }
        $player = $this->world->playerOf($fd);
        $roomKey = $this->world->roomKeyOf($fd);
        if ($roomKey === "" || count($player) === 0) {
            $this->pickFail($gw, $fd, $dropId, "not-in-world", "还没进图");
            return;
        }
        $meta = RoomKey::parse($roomKey);
        $zoneId = (int) ($meta["zone"] ?? 0);
        $mapId = (string) ($meta["map"] ?? "");

        $db = \Shared\Infra\Db\DbFactory::make();
        $repo = new DropRepo($db);
        $drop = $repo->dropById($dropId);
        if (count($drop) === 0 || (string) ($drop["map_id"] ?? "") !== $mapId || (int) ($drop["zone_id"] ?? 0) !== $zoneId) {
            $this->pickFail($gw, $fd, $dropId, "missing", "东西已经不在地上了");
            return;
        }

        $now = $this->nowMs();
        if ((int) ($drop["expire_at"] ?? 0) <= $now) {
            $repo->deleteDrop($dropId);
            $this->world->broadcast($roomKey, MsgId::DROP_REMOVE, [
                "mapId" => $mapId,
                "dropIds" => [$dropId],
                "reason" => "expired",
            ]);
            $this->pickFail($gw, $fd, $dropId, "expired", "已经消失了");
            return;
        }

        $myAccountId = (string) ($player["accountId"] ?? "");
        $ownerAccountId = (string) ($drop["owner_account_id"] ?? "");
        $protectUntil = (int) ($drop["protect_until"] ?? 0);
        if ($ownerAccountId !== "" && $ownerAccountId !== $myAccountId && $protectUntil > $now) {
            $gw->send($fd, MsgId::PICKED, [
                "dropId" => $dropId,
                "ok" => false,
                "code" => "protected",
                "message" => "保护期内只有归属者能捡",
                "waitMs" => $protectUntil - $now,
                "ownerName" => (string) ($drop["owner_name"] ?? ""),
            ]);
            return;
        }

        $goodId = (string) ($drop["good_id"] ?? "");
        $wantCount = (int) ($drop["count"] ?? 1);
        if ($wantCount <= 0) {
            $wantCount = 1;
        }
        $bound = ((int) ($drop["bound"] ?? 0)) === 1;
        $maxStack = $repo->maxStackOf($goodId);

        $accounts = new \Shared\Infra\Db\AccountRepo($db);
        $account = $accounts->byNumId($uid);
        $roleId = (string) ($account["online_role_id"] ?? "");
        if ($roleId === "") {
            $this->pickFail($gw, $fd, $dropId, "no-role", "还没选角色");
            return;
        }
        $roles = new \Shared\Infra\Db\RoleRepo($db);

        // 乐观锁可能被别处的存档推送打断：读-改-写失败就重读一次再试
        $placed = null;
        $revision = 0;
        for ($attempt = 0; $attempt < 2; $attempt += 1) {
            $role = $roles->byId($roleId);
            if (count($role) === 0) {
                $this->pickFail($gw, $fd, $dropId, "no-role", "角色不存在");
                return;
            }
            $data = $this->decodeData((string) ($role["data"] ?? ""));
            $grid = \Shared\Domain\Bag::ensureGrid($data["bag"] ?? []);
            $slot = \Shared\Domain\Bag::findSlot($grid, $goodId, $wantCount, $maxStack, $bound);
            if ($slot === null) {
                $this->pickFail($gw, $fd, $dropId, "full", "背包已满");
                return;
            }
            $take = $wantCount;
            if ($slot["room"] > 0 && $take > $slot["room"]) {
                $take = $slot["room"];
            }
            $from = [];
            if (!$slot["stack"] && $maxStack === 1) {
                $from = [
                    "role" => (string) ($drop["owner_name"] ?? ""),
                    "monster" => (string) ($drop["monster_key"] ?? ""),
                    "at" => (int) ($drop["created_at"] ?? 0),
                ];
            }
            $grid = \Shared\Domain\Bag::place(
                $grid,
                (int) $slot["row"],
                (int) $slot["col"],
                $goodId,
                $take,
                $bound,
                (bool) $slot["stack"],
                $from
            );
            $data["bag"] = $grid;
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $expected = (int) ($role["revision"] ?? 0);
            $ok = $roles->save($roleId, is_string($json) ? $json : "{}", $expected, (int) ($role["level"] ?? 1));
            if ($ok) {
                $placed = [
                    "row" => (int) $slot["row"],
                    "col" => (int) $slot["col"],
                    "id" => $goodId,
                    "count" => $take,
                    "bound" => $bound,
                    "from" => $from,
                ];
                $revision = $expected + 1;
                break;
            }
        }
        if ($placed === null) {
            $this->pickFail($gw, $fd, $dropId, "busy", "存档正在更新，请再试一次");
            return;
        }

        $taken = (int) $placed["count"];
        $remain = $wantCount - $taken;
        if ($remain > 0) {
            // 没捡完（叠堆装不下）：地上留剩余，不广播收节点
            $db->exec("UPDATE world_drops SET count = ? WHERE drop_id = ?", [$remain, $dropId]);
        } else {
            $repo->deleteDrop($dropId);
            $this->world->broadcast($roomKey, MsgId::DROP_REMOVE, [
                "mapId" => $mapId,
                "dropIds" => [$dropId],
                "reason" => "picked",
                "byName" => (string) ($player["name"] ?? ""),
            ]);
        }

        $placedList = [$placed];
        $gw->send($fd, MsgId::PICKED, [
            "dropId" => $dropId,
            "ok" => true,
            "revision" => $revision,
            "placed" => $placedList,
            "alreadyPicked" => false,
            "goodId" => $goodId,
            "count" => $taken,
        ]);

        Logger::info("picked", ["drop" => $dropId, "good" => $goodId, "count" => $taken, "role" => $roleId]);
    }

    private function pickFail(\TSF\Gateway\Gateway $gw, int $fd, string $dropId, string $code, string $message): void
    {
        $gw->send($fd, MsgId::PICKED, [
            "dropId" => $dropId,
            "ok" => false,
            "code" => $code,
            "message" => $message,
        ]);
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

    /** 公告抑制窗口（30 秒内最多一条，与参考端一致） */
    private const ANNOUNCE_MIN_INTERVAL_MS = 30000;

    /** 最近一次公告时刻（进程内；单进程部署下这就是全服节流） */
    private int $announcedAt = 0;

    /**
     * 击杀掉落。
     *
     * @param array $attacker {accountId, roleId, name}
     */
    public function onKill(
        string $roomKey,
        array $monster,
        array $attacker,
        string $monsterLabel,
        string $monsterTier = ""
    ): void {
        $meta = RoomKey::parse($roomKey);
        $zoneId = (int) ($meta["zone"] ?? 0);
        $mapId = (string) ($meta["map"] ?? "");
        if ($zoneId <= 0 || $mapId === "") {
            return;
        }

        $repo = new DropRepo(\Shared\Infra\Db\DbFactory::make());
        $config = $repo->configOf((string) ($monster["monsterKey"] ?? ""));
        if (count($config) === 0) {
            return;
        }

        $entries = $this->entriesOf($repo, $config);
        if (count($entries) === 0) {
            return;
        }
        $picks = $this->rangeOf($config["picks"] ?? "", 1, 1);

        $now = $this->nowMs();
        $protectMs = Config::getInt("drop.protect_ms", 5000);
        $ttlMs = Config::getInt("drop.ttl_ms", 60000);
        $scatter = Config::getInt("drop.scatter_radius", 24);
        $bound = ((int) ($config["bind_drops"] ?? 0)) === 1;

        $baseX = (int) ($monster["x"] ?? 0);
        $baseY = (int) ($monster["y"] ?? 0);

        $rolls = $this->randInt($picks[0], $picks[1]);
        $spawned = 0;
        $announceItems = [];
        for ($i = 0; $i < $rolls; $i += 1) {
            $picked = $this->pickOne($entries);
            if ($picked === null) {
                continue;
            }
            $countRange = $this->rangeOf($picked["count"] ?? "", 1, 1);
            $count = $this->randInt($countRange[0], $countRange[1]);
            if ($count <= 0) {
                $count = 1;
            }
            $x = $baseX + $this->randInt(-$scatter, $scatter);
            $y = $baseY + $this->randInt(-$scatter, $scatter);

            $dropId = $repo->insertDrop(
                $zoneId,
                $mapId,
                (string) ($picked["goodId"] ?? ""),
                $count,
                $bound,
                $x,
                $y,
                (string) ($attacker["accountId"] ?? ""),
                (string) ($attacker["roleId"] ?? ""),
                (string) ($attacker["name"] ?? ""),
                (string) ($monster["monsterKey"] ?? ""),
                $monsterLabel,
                (string) ($monster["instanceId"] ?? ""),
                $now + $protectMs,
                $now + $ttlMs
            );

            // 同一房间所有在场者都收到（含击杀者自己 —— 铺地只有这一条入口）
            $this->world->broadcast($roomKey, MsgId::DROP_SPAWN, [
                "dropId" => $dropId,
                "goodId" => (string) ($picked["goodId"] ?? ""),
                "count" => $count,
                "bound" => $bound,
                "x" => $x,
                "y" => $y,
                "ownerName" => (string) ($attacker["name"] ?? ""),
                "ownerAccountId" => (string) ($attacker["accountId"] ?? ""),
                "protectUntil" => $now + $protectMs,
                "expireAt" => $now + $ttlMs,
                "expireInMs" => $ttlMs,
            ]);
            $spawned += 1;
            if (count($announceItems) < 3) {
                $announceItems[] = ["goodId" => (string) ($picked["goodId"] ?? ""), "count" => $count];
            }
        }

        if ($spawned > 0) {
            Logger::info("drops spawned", ["room" => $roomKey, "count" => $spawned]);
            $this->maybeAnnounce($mapId, (string) ($attacker["name"] ?? ""), $monsterLabel, $monsterTier, $announceItems);
        }
    }

    /**
     * Boss 掉落 → 全服公告（30 秒最多一条）。
     *
     * 只对 `tier='boss'` 生效，且本次掉落里至少有一件——掉一堆杂货不该刷屏。
     * 物品显示名优先取 `items`/`equipments` 的 `label`，查不到回落到 id（宁可显示 id，不要不显示）。
     */
    private function maybeAnnounce(
        string $mapId,
        string $killerName,
        string $monsterLabel,
        string $monsterTier,
        array $items
    ): void {
        if ($monsterTier !== "boss" || count($items) === 0) {
            return;
        }
        $now = $this->nowMs();
        if ($now - $this->announcedAt < self::ANNOUNCE_MIN_INTERVAL_MS) {
            return;
        }
        $this->announcedAt = $now;

        $repo = new DropRepo(\Shared\Infra\Db\DbFactory::make());
        $payloadItems = [];
        foreach ($items as $item) {
            $goodId = (string) ($item["goodId"] ?? "");
            $payloadItems[] = [
                "goodId" => $goodId,
                "label" => $repo->itemLabel($goodId),
                "count" => (int) ($item["count"] ?? 1),
            ];
        }
        $this->world->broadcastAll(MsgId::DROP_NOTICE, [
            "killerName" => $killerName,
            "monsterLabel" => $monsterLabel,
            "mapId" => $mapId,
            "items" => $payloadItems,
        ]);
        Logger::info("drop notice", ["killer" => $killerName, "monster" => $monsterLabel, "items" => count($payloadItems)]);
    }

    /** @return array<int, array> 掉落项列表 */
    private function entriesOf(DropRepo $repo, array $config): array
    {
        $source = (string) ($config["source"] ?? "");
        $raw = "";
        if ($source === "table") {
            $table = $repo->tableById((string) ($config["table_id"] ?? ""));
            $raw = (string) ($table["entries"] ?? "");
        } else {
            $raw = (string) ($config["entries"] ?? "");
        }
        if ($raw === "") {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 按权重取一项；先过 chance。
     *
     * @param array<int, array> $entries
     * @return array|null null = 这一次什么也没掉
     */
    private function pickOne(array $entries): ?array
    {
        $candidates = [];
        $total = 0.0;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $chance = (float) ($entry["chance"] ?? 1.0);
            if ($chance <= 0.0) {
                continue;
            }
            if ($chance < 1.0 && ($this->randInt(0, 10000) / 10000.0) > $chance) {
                continue;
            }
            $weight = (float) ($entry["weight"] ?? 0.0);
            if ($weight <= 0.0) {
                continue;
            }
            $candidates[] = ["entry" => $entry, "weight" => $weight];
            $total += $weight;
        }
        if ($total <= 0.0 || count($candidates) === 0) {
            return null;
        }
        $roll = $this->randInt(0, 1000000) / 1000000.0 * $total;
        $acc = 0.0;
        foreach ($candidates as $item) {
            $acc += (float) $item["weight"];
            if ($roll <= $acc) {
                $picked = $item["entry"];
                return is_array($picked) ? $picked : null;
            }
        }
        $lastOne = $candidates[count($candidates) - 1]["entry"];
        return is_array($lastOne) ? $lastOne : null;
    }

    /** 解析 `[min,max]`（也接受单个数字）；解析失败用兜底 */
    private function rangeOf($raw, int $fallbackMin, int $fallbackMax): array
    {
        if (is_array($raw)) {
            $min = (int) ($raw[0] ?? $fallbackMin);
            $max = (int) ($raw[1] ?? $min);
            return [$min, $max >= $min ? $max : $min];
        }
        if (is_string($raw) && $raw !== "") {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $min = (int) ($decoded[0] ?? $fallbackMin);
                $max = (int) ($decoded[1] ?? $min);
                return [$min, $max >= $min ? $max : $min];
            }
        }
        return [$fallbackMin, $fallbackMax];
    }

    private function randInt(int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }
        return random_int($min, $max);
    }

    private function nowMs(): int
    {
        return (int) (microtime(true) * 1000.0);
    }
}
