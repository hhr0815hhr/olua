<?php

namespace App;

use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\RoleRepo;
use Shared\Infra\Db\WorldRepo;
use Shared\Domain\RoomKey;
use Shared\Protocol\MsgId;
use Shared\Protocol\SvcCmd;
use TSF\Service\Message;
use TSF\Service\Service;
use TSF\Gateway\Gateway;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;
use TSF\Protocol\Msg;

/**
 * 世界与在场（P3）。
 *
 * 单进程单 worker 下，世界状态就是一个进程内静态表：`roomKey → fd → 玩家`。
 * 这样做的前提在 main.php 里写死了（worker_num=1、不开协程）—— 换成多 worker 时必须
 * 改成每区一个 actor（`Service`），否则同一张图会被几个 worker 各存一份。
 *
 * 本阶段实现的是「进图 → 拿到世界快照 → 互相看见」这条链：
 *   - `WORLD_JOIN`：把玩家放进房间，回一帧 `WORLD`（怪物/掉落全量）
 *   - `POS`：更新位置标记为脏
 *   - 100ms tick：把脏房间的 `PLAYERS` 增量广播出去（同一拍共用一个 `t`）
 *   - 断线/离开：给同房间其他人发 `left`
 *
 * **还没做**（P4/P5）：怪物 AI 与位置广播（`MONSTER_AI`）、战斗结算、掉落、进图门槛校验、
 * 分线与副本。怪物的 hp 目前只来自 `world_monsters` 的落库值，进程内不改它。
 */
final class WorldService extends Service
{
    private Gateway $gw;

    /** @var array<string, array<int, array>> roomKey → fd → 玩家 */
    private array $rooms = [];

    /** @var array<string, array<string, array>> roomKey → instanceId → 怪物实例（内存权威） */
    private array $monsters = [];

    /** 100ms 每拍自增；每 10 拍（1s）做一次重生检查 */
    private int $beats = 0;

    /** 怪物静态数值缓存（key → 移动/侦测/攻击），一个进程读一次 */
    private array $monsterStatic = [];

    /** 每秒回蓝（-1 = 还没读过） */
    private int $mpRecover = -1;

    /** 寻路网格（懒加载，进程内复用） */
    private ?\Shared\Domain\NavGrid $navGrid = null;

    /**
     * 攻击判定距离（世界单位）：进了这个圈就停下开打。
     *
     * **必须小于玩家的近战有效射程**（技能 `distance` 10 + 余量 24 = 34）：
     * 否则怪物会停在玩家打不到的地方，一边挨打一边还不了手 —— 这在冒烟里表现为
     * 「怪物就站在 48px，所有出手都被 out-of-range 拒掉」。改这个值前先看技能射程。
     */
    private const ATTACK_RANGE = 30;

    /** 有位置变化待广播（100ms 一拍，没变化就不发） */
    private bool $dirty = false;

    /** 战斗与掉落是「同一个 actor 内的协作对象」：共享世界状态，不各自持有一份 */
    private CombatRunner $combat;
    private DropRunner $drop;

    public function __construct(Gateway $gw)
    {
        $this->gw = $gw;
        $this->combat = new CombatRunner($this);
        $this->drop = new DropRunner($this);
    }

    /** 掉落器对外暴露：击杀结算在 CombatRunner 里，掉落由 DropRunner 负责，两者都归这个 actor */
    public function dropRunner(): DropRunner
    {
        return $this->drop;
    }

    public function onStart(): void
    {
        // 世界节拍：100ms 一拍（在场广播 + 怪物 AI + 血蓝结算）
        $this->interval(100, SvcCmd::TICK);
        Logger::info("world service started", ["addr" => $this->addr()]);
    }

    /**
     * handler 只做「拆参数 + 投递」，规则全在这里 —— 这样同一段逻辑也能被定时器
     * 和 GM 命令复用（它们发的也是同一条内部消息）。
     *
     * AOT 红线：**不能 `switch ($m->msgId)`**（对象属性不能进 switch），必须用 if 链。
     */
    public function onMessage(Message $m): void
    {
        if ($m->msgId === SvcCmd::TICK) {
            $this->tick();
            return;
        }
        $data = is_array($m->data) ? $m->data : [];
        $fd = (int) ($data["fd"] ?? 0);
        if ($fd <= 0) {
            return;
        }
        if ($m->msgId === SvcCmd::JOIN) {
            $this->join($fd, (int) ($data["uid"] ?? 0), (string) ($data["mapId"] ?? ""));
            return;
        }
        if ($m->msgId === SvcCmd::MOVE) {
            $this->move(
                $fd,
                (string) ($data["mapId"] ?? ""),
                (int) ($data["x"] ?? 0),
                (int) ($data["y"] ?? 0),
                (bool) ($data["moving"] ?? false)
            );
            return;
        }
        if ($m->msgId === SvcCmd::CAST) {
            $cast = is_array($data["cast"] ?? null) ? $data["cast"] : [];
            $this->combat->cast($fd, (int) ($data["uid"] ?? 0), $cast);
            return;
        }
        if ($m->msgId === SvcCmd::PICK) {
            $this->drop->pick($fd, (int) ($data["uid"] ?? 0), (string) ($data["dropId"] ?? ""));
            return;
        }
        if ($m->msgId === SvcCmd::DISCONNECT) {
            $this->disconnect($fd);
        }
    }

    //#region 进出房间

    /** 进图登记：回 `WORLD`（全量怪物）+ 一帧 `PLAYERS(full)` */
    public function join(int $fd, int $uid, string $mapId): void
    {
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        if ($uid <= 0) {
            $gw->send($fd, Msg::ERR, ["message" => "未登录"]);
            return;
        }

        $db = DbFactory::make();
        $account = (new AccountRepo($db))->byNumId($uid);
        if (count($account) === 0) {
            $gw->send($fd, Msg::ERR, ["message" => "账号不存在"]);
            return;
        }
        $roleId = (string) ($account["online_role_id"] ?? "");
        if ($roleId === "") {
            $gw->send($fd, Msg::ERR, ["message" => "还没选角色"]);
            return;
        }
        $role = (new RoleRepo($db))->byId($roleId);
        if (count($role) === 0) {
            $gw->send($fd, Msg::ERR, ["message" => "角色不存在"]);
            return;
        }

        $zoneId = (int) ($account["active_zone_id"] ?? 0);
        if ($zoneId <= 0) {
            $zoneId = 1;
        }

        // 进图门槛：地图必须存在，且角色等级不低于该图要求（`maps.level`）
        $mapRow = $db->first("SELECT map_id, label, level FROM maps WHERE map_id = ?", [$mapId]);
        if (count($mapRow) === 0) {
            $gw->send($fd, Msg::ERR, ["message" => "地图不存在"]);
            return;
        }
        $roleLevel = (int) ($role["level"] ?? 1);
        $mapLevel = (int) ($mapRow["level"] ?? 1);
        if ($mapLevel > 1 && $roleLevel < $mapLevel) {
            $gw->send($fd, Msg::ERR, ["message" => "等级不足：" . (string) $mapLevel . " 级才能进入"]);
            Logger::info("world join rejected", ["role" => $roleId, "map" => $mapId, "need" => $mapLevel, "level" => $roleLevel]);
            return;
        }

        $slot = RoomKey::publicSlot();
        $key = RoomKey::of($zoneId, $mapId, $slot);

        // 换图：先从旧房间退出去（会通知旧房间的人）
        $this->leave($fd);

        $data = $this->roleData($role);
        // 服务端承认的位置（mapAt）：客户端无权书写，进图门槛以后只认它
        (new RoleRepo($db))->setMapAt($roleId, $mapId);
        $maxHp = (int) ($data["maxHp"] ?? 100);
        if ($maxHp <= 0) {
            $maxHp = 100;
        }
        $hp = (int) ($data["hp"] ?? $maxHp);
        if ($hp <= 0) {
            $hp = $maxHp;
        }
        $sex = (string) ($data["sex"] ?? ($role["sex"] ?? "1"));

        $player = [
            "fd" => $fd,
            "accountId" => (string) ($account["id"] ?? ""),
            "name" => (string) ($role["name"] ?? ""),
            "roleId" => $roleId,
            "mapId" => $mapId,
            "x" => 0,
            "y" => 0,
            "hp" => $hp,
            "maxHp" => $maxHp,
            // 血蓝由服务端结算（客户端 POS 里那份 hp 不再采信，见 move()）
            "mp" => (int) ($data["mp"] ?? 0),
            "maxMp" => (int) ($data["maxMp"] ?? 0),
            "hpRecover" => (int) ($data["hpRecover"] ?? 0),
            "mv" => false,
            "sx" => $sex,
            "def" => $this->defenseOf($data),
            "dead" => false,
            "respawnAt" => 0,
            "vitalsSavedAt" => $this->nowMs(),
        ];
        $this->rooms[$key][$fd] = $player;

        // 世界快照：怪物来自 world_monsters（这张图这一线的存活实例）
        $this->monsters[$key] = [];
        foreach ((new WorldRepo($db))->monsters($zoneId, $mapId, $slot) as $row) {
            $id = (string) ($row["instance_id"] ?? "");
            $monsterKey = (string) ($row["monster_key"] ?? "");
            $stats = $this->statsOf($monsterKey);
            $this->monsters[$key][$id] = [
                "instanceId" => $id,
                "monsterKey" => $monsterKey,
                "hp" => (int) ($row["hp"] ?? 0),
                "maxHp" => (int) ($row["max_hp"] ?? 0),
                "alive" => ((int) ($row["alive"] ?? 0)) === 1,
                "x" => (int) ($row["x"] ?? 0),
                "y" => (int) ($row["y"] ?? 0),
                "spawnX" => (int) ($row["x"] ?? 0),
                "spawnY" => (int) ($row["y"] ?? 0),
                "mv" => false,
                "atkMin" => $stats["atkMin"],
                "atkMax" => $stats["atkMax"],
                "moveSpeed" => $stats["moveSpeed"],
                "detectRange" => $stats["detectRange"],
                "nextAttackAt" => 0,
            ];
        }
        $gw->send($fd, MsgId::WORLD, $this->worldPayload($key, $zoneId, $mapId, $slot));

        // 先给新来的人一份全量在场
        $gw->send($fd, MsgId::PLAYERS, [
            "mapId" => $mapId,
            "t" => $this->nowMs(),
            "full" => true,
            "players" => $this->entriesOf($key),
            "left" => [],
        ]);
        // 再让别人看见他（增量里带他这一条）
        $this->dirty = true;
        Logger::info("world join", ["fd" => $fd, "uid" => $uid, "room" => $key, "monsters" => count($this->monsters[$key] ?? [])]);
    }

    /**
     * 位置上报：只更新位置并标记脏，广播交给 tick（避免每个上报都推一轮）。
     *
     * **不收客户端的 hp**：血蓝归服务端结算。客户端帧里可能还带着 `hp`（旧协议），
     * 一律忽略 —— 采信它等于给改包开了"自己回血"的口子。
     */
    public function move(int $fd, string $mapId, int $x, int $y, bool $moving): void
    {
        $key = $this->roomOf($fd);
        if ($key === "") {
            return;
        }
        $player = $this->rooms[$key][$fd];
        if ((string) ($player["mapId"] ?? "") !== $mapId) {
            // 位置上报的图与登记的不同：说明客户端还没换图成功，忽略这一帧（等 worldJoin 重登记）
            return;
        }
        $this->rooms[$key][$fd]["x"] = $x;
        $this->rooms[$key][$fd]["y"] = $y;
        $this->rooms[$key][$fd]["mv"] = $moving;
        $this->dirty = true;
    }

    /** 离开房间（断线 / 换图）：通知同房间的人 he left */
    public function leave(int $fd): void
    {
        $key = $this->roomOf($fd);
        if ($key === "") {
            return;
        }
        $player = $this->rooms[$key][$fd];
        $accountId = (string) ($player["accountId"] ?? "");
        $mapId = (string) ($player["mapId"] ?? "");
        unset($this->rooms[$key][$fd]);
        if (count($this->rooms[$key]) === 0) {
            unset($this->rooms[$key]);
        }

        $gw = $this->gw;
        if ($gw === null || count($this->rooms[$key] ?? []) === 0) {
            return;
        }
        foreach ($this->rooms[$key] as $otherFd => $other) {
            $gw->send((int) $otherFd, MsgId::PLAYERS, [
                "mapId" => $mapId,
                "t" => $this->nowMs(),
                "full" => false,
                "players" => [],
                "left" => [$accountId],
            ]);
        }
    }

    /** 断线回调入口 */
    public function disconnect(int $fd): void
    {
        $this->leave($fd);
    }

    //#endregion

    //#region 战斗侧访问

    public function gatewayOrNull(): ?Gateway
    {
        return $this->gw;
    }

    /** 玩家所在房间键（不在任何房间返回空串） */
    public function roomKeyOf(int $fd): string
    {
        return $this->roomOf($fd);
    }

    /** 给房间里所有人发同一帧 */
    public function broadcast(string $roomKey, int $msgId, array $payload): void
    {
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        foreach ($this->rooms[$roomKey] ?? [] as $fd => $unused) {
            $gw->send((int) $fd, $msgId, $payload);
        }
    }

    /**
     * 全服广播（目前只有稀有掉落公告用它）。
     *
     * 「全服」= 本进程持有的所有在线连接。单进程单 worker 的部署下这就是全服；
     * 拆多进程后要改成走跨进程通道（与热重载同一形状：落表 + 轮询）。
     */
    public function broadcastAll(int $msgId, array $payload): void
    {
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        foreach ($this->rooms as $players) {
            foreach ($players as $fd => $unused) {
                $gw->send((int) $fd, $msgId, $payload);
            }
        }
    }

    /**
     * 广播「别人打死了一只怪」（`MONSTER_AI.kills`）。
     *
     * 客户端对 `kills` 只做**清场 + 死亡演出**：掉落不走这条（统一由 `dropSpawn` 广播），
     * 所以 `dp` 传空数组即可 —— 服务端不会因为少发这个字段让旁观者少捡东西。
     */
    public function broadcastMonsterKill(
        string $roomKey,
        string $instanceId,
        string $attackerAccountId,
        int $x,
        int $y
    ): void {
        $meta = RoomKey::parse($roomKey);
        $this->broadcast($roomKey, MsgId::MONSTER_AI, [
            "mapId" => (string) ($meta["map"] ?? ""),
            "t" => $this->nowMs(),
            "monsters" => [],
            "hits" => [],
            "casts" => [],
            "kills" => [[
                "i" => $instanceId,
                "a" => $attackerAccountId,
                "x" => $x,
                "y" => $y,
                "dp" => [],
            ]],
        ]);
    }

    /**
     * 重推整份世界快照（重生用）。
     *
     * 为什么必须重推 WORLD 而不是只发一条 AI 增量：客户端收到 `monsters` 增量时若本地没有这个
     * 实例会直接跳过（`if (!node) continue`，注释写着"重生广播的 world 帧会先落场"）——
     * 怪被打死时节点已经移除，只发增量等于让旁观者永远看不到它复活。
     */
    public function broadcastWorld(string $roomKey): void
    {
        $meta = RoomKey::parse($roomKey);
        $zoneId = (int) ($meta["zone"] ?? 0);
        $mapId = (string) ($meta["map"] ?? "");
        $slot = (string) ($meta["slot"] ?? RoomKey::publicSlot());
        if ($zoneId <= 0 || $mapId === "") {
            return;
        }
        $payload = $this->worldPayload($roomKey, $zoneId, $mapId, $slot);
        $this->broadcast($roomKey, MsgId::WORLD, $payload);
    }

    /** 构造 WORLD 帧（进图与重生共用，避免两份形状漂移） */
    private function worldPayload(string $roomKey, int $zoneId, string $mapId, string $slot): array
    {
        $monsters = [];
        foreach ($this->monsters[$roomKey] ?? [] as $id => $one) {
            $monsters[] = [
                "instanceId" => (string) $id,
                "monsterKey" => (string) ($one["monsterKey"] ?? ""),
                "hp" => (int) ($one["hp"] ?? 0),
                "maxHp" => (int) ($one["maxHp"] ?? 0),
                "alive" => (bool) ($one["alive"] ?? false),
                "x" => (int) ($one["x"] ?? 0),
                "y" => (int) ($one["y"] ?? 0),
            ];
        }
        $drops = [];
        foreach ((new \Shared\Infra\Db\DropRepo(DbFactory::make()))->liveDrops($zoneId, $mapId, $this->nowMs()) as $row) {
            $expireAt = (int) ($row["expire_at"] ?? 0);
            $drops[] = [
                "dropId" => (string) ($row["drop_id"] ?? ""),
                "goodId" => (string) ($row["good_id"] ?? ""),
                "count" => (int) ($row["count"] ?? 1),
                "bound" => ((int) ($row["bound"] ?? 0)) === 1,
                "x" => (int) ($row["x"] ?? 0),
                "y" => (int) ($row["y"] ?? 0),
                "ownerName" => (string) ($row["owner_name"] ?? ""),
                "ownerAccountId" => (string) ($row["owner_account_id"] ?? ""),
                "protectUntil" => (int) ($row["protect_until"] ?? 0),
                "expireAt" => $expireAt,
                "expireInMs" => max(0, $expireAt - $this->nowMs()),
            ];
        }
        return [
            "mapId" => $mapId,
            "roomId" => $roomKey,
            "slot" => $slot,
            "channel" => 0,
            "capacity" => 30,
            "monsters" => $monsters,
            "drops" => $drops,
        ];
    }

    /** 结算后写回内存血量（服务端权威；落库由调用方按节流做） */
    public function setHp(int $fd, int $hp): void
    {
        $key = $this->roomOf($fd);
        if ($key === "") {
            return;
        }
        $this->rooms[$key][$fd]["hp"] = $hp;
        $this->dirty = true;
    }

    /**
     * 结算后写回内存蓝量。
     *
     * **必须同步**：施法扣蓝写的是库，内存里那份如果不动，下一次 `vitalsTick` 会拿旧的
     * （满）蓝去比较，既不会回复，5 秒后的 `saveVitals` 还会把库里刚扣掉的蓝覆盖回去。
     */
    public function setMp(int $fd, int $mp): void
    {
        $key = $this->roomOf($fd);
        if ($key === "") {
            return;
        }
        $this->rooms[$key][$fd]["mp"] = $mp;
    }

    /** @return array 某条连接对应的玩家状态；不在房间里返回空数组 */
    public function playerOf(int $fd): array
    {
        $key = $this->roomOf($fd);
        if ($key === "") {
            return [];
        }
        return $this->rooms[$key][$fd] ?? [];
    }

    /** @return array 房间里的某只怪（内存权威）；找不到返回空数组 */
    public function monsterIn(string $roomKey, string $instanceId): array
    {
        return $this->monsters[$roomKey][$instanceId] ?? [];
    }

    /** 结算后写回内存（落库由调用方做，避免每发一次攻击都写一次盘） */
    public function updateMonster(string $roomKey, string $instanceId, int $hp, bool $alive): void
    {
        if (!isset($this->monsters[$roomKey][$instanceId])) {
            return;
        }
        $this->monsters[$roomKey][$instanceId]["hp"] = $hp;
        $this->monsters[$roomKey][$instanceId]["alive"] = $alive;
    }

    //#endregion

    //#region 节拍

    /** 100ms 一拍：有位置变化就广播增量（同一拍共用一个 `t`） */
    public function tick(): void
    {
        $this->beats += 1;
        if ($this->beats % 10 === 0) {
            $this->respawnDue();
            $this->sweepExpiredDrops();
        }
        $this->aiTick();
        $this->playerRespawnTick();
        if ($this->beats % 10 === 0) {
            $this->vitalsTick();
        }
        if (!$this->dirty) {
            return;
        }
        $this->dirty = false;
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        $now = $this->nowMs();
        foreach ($this->rooms as $key => $players) {
            if (count($players) === 0) {
                continue;
            }
            $first = null;
            foreach ($players as $one) {
                $first = $one;
                break;
            }
            $mapId = (string) ($first["mapId"] ?? "");
            $entries = $this->entriesOf($key);
            foreach ($players as $fd => $one) {
                $gw->send((int) $fd, MsgId::PLAYERS, [
                    "mapId" => $mapId,
                    "t" => $now,
                    "full" => false,
                    "players" => $entries,
                    "left" => [],
                ]);
            }
        }
    }

    //#endregion

    //#region 内部

    /**
     * 怪物 AI（每拍 100ms）：找最近的活人 → 进侦测圈就追 → 进攻击距离就按间隔打。
     *
     * 这一版刻意简单：**没有寻路**（直线逼近）、**没有脱战回归**（追出侦测圈就停住）、
     * **没有怪物技能**（只普攻）。够让世界"活"起来，不够当成品 —— 做分线/副本前要补。
     */
    private function aiTick(): void
    {
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        $now = $this->nowMs();
        $attackInterval = Config::getInt("ai.attack_interval_ms", 1500);
        $step = 0.1; // 一拍 = 100ms

        foreach ($this->rooms as $key => $players) {
            if (count($players) === 0) {
                continue;
            }
            $meta = RoomKey::parse((string) $key);
            $mapId = (string) ($meta["map"] ?? "");
            $changed = false;
            $hits = [];

            foreach ($this->monsters[$key] ?? [] as $id => $monster) {
                if (!((bool) ($monster["alive"] ?? false))) {
                    continue;
                }
                // 找最近的活人（倒地的跳过，等他自己复活）
                $bestFd = 0;
                $bestDist = 0.0;
                foreach ($players as $fd => $p) {
                    if ((bool) ($p["dead"] ?? false)) {
                        continue;
                    }
                    $dx = (float) ((int) ($p["x"] ?? 0) - (int) ($monster["x"] ?? 0));
                    $dy = (float) ((int) ($p["y"] ?? 0) - (int) ($monster["y"] ?? 0));
                    $dist = sqrt($dx * $dx + $dy * $dy);
                    if ($bestFd === 0 || $dist < $bestDist) {
                        $bestFd = (int) $fd;
                        $bestDist = $dist;
                    }
                }
                if ($bestFd === 0 || $bestDist > (float) ($monster["detectRange"] ?? 200)) {
                    // 脱战回归：没人 / 人都跑出侦测圈 → 走回出生点（不补血，补血是玩法决定）
                    $homeDist = $this->walkBackHome($key, (string) $id);
                    if ($homeDist) {
                        $changed = true;
                    }
                    continue;
                }
                if ($bestDist > (float) self::ATTACK_RANGE) {
                    // 有碰撞数据就走 A*（绕墙），没有就直线逼近 —— 地图本来就没墙的图不该被卡住
                    $target = $this->rooms[$key][$bestFd] ?? [];
                    $speed = (float) (int) ($monster["moveSpeed"] ?? 60);
                    $stepPx = $speed * $step;
                    $nav = $this->nav();
                    $next = $nav->step(
                        $mapId,
                        (int) ($monster["x"] ?? 0),
                        (int) ($monster["y"] ?? 0),
                        (int) ($target["x"] ?? 0),
                        (int) ($target["y"] ?? 0),
                        $stepPx
                    );
                    if ($next !== null) {
                        $this->monsters[$key][$id]["x"] = $next[0];
                        $this->monsters[$key][$id]["y"] = $next[1];
                        $this->monsters[$key][$id]["mv"] = true;
                        $changed = true;
                        continue;
                    }
                    $dx = (float) ((int) ($target["x"] ?? 0) - (int) ($monster["x"] ?? 0));
                    $dy = (float) ((int) ($target["y"] ?? 0) - (int) ($monster["y"] ?? 0));
                    $len = $bestDist > 0.0001 ? $bestDist : 0.0001;
                    $candidateX = (int) round((int) ($monster["x"] ?? 0) + $dx / $len * $stepPx);
                    $candidateY = (int) round((int) ($monster["y"] ?? 0) + $dy / $len * $stepPx);
                    // 直线也要挡住穿墙：落点不可走就退而求其次（只走一个轴）
                    if ($nav->blocked($mapId, $candidateX, $candidateY)) {
                        $tryX = (int) round((int) ($monster["x"] ?? 0) + $dx / $len * $stepPx);
                        $tryY = (int) ($monster["y"] ?? 0);
                        if (!$nav->blocked($mapId, $tryX, $tryY)) {
                            $candidateX = $tryX;
                            $candidateY = $tryY;
                        } else {
                            $tryX = (int) ($monster["x"] ?? 0);
                            $tryY = (int) round((int) ($monster["y"] ?? 0) + $dy / $len * $stepPx);
                            if (!$nav->blocked($mapId, $tryX, $tryY)) {
                                $candidateX = $tryX;
                                $candidateY = $tryY;
                            } else {
                                // 两面都是墙：这一拍不动（原地等目标离开死角）
                                $this->monsters[$key][$id]["mv"] = false;
                                continue;
                            }
                        }
                    }
                    $this->monsters[$key][$id]["x"] = $candidateX;
                    $this->monsters[$key][$id]["y"] = $candidateY;
                    $this->monsters[$key][$id]["mv"] = true;
                    $changed = true;
                    continue;
                }

                // 已在攻击距离内：按间隔出手
                $this->monsters[$key][$id]["mv"] = false;
                if ($now < (int) ($monster["nextAttackAt"] ?? 0)) {
                    continue;
                }
                $target = $this->rooms[$key][$bestFd] ?? [];
                if (count($target) === 0) {
                    continue;
                }
                $atkMin = (int) ($monster["atkMin"] ?? 1);
                $atkMax = (int) ($monster["atkMax"] ?? $atkMin);
                if ($atkMax < $atkMin) {
                    $atkMax = $atkMin;
                }
                $raw = $atkMin === $atkMax ? $atkMin : random_int($atkMin, $atkMax);
                $def = (int) ($target["def"] ?? 0);
                $damage = (int) round((float) $raw - $def * 0.5);
                if ($damage < 1) {
                    $damage = 1;
                }
                $hp = (int) ($target["hp"] ?? 0) - $damage;
                if ($hp < 0) {
                    $hp = 0;
                }
                $this->rooms[$key][$bestFd]["hp"] = $hp;
                if ($hp === 0) {
                    $this->rooms[$key][$bestFd]["dead"] = true;
                    $this->rooms[$key][$bestFd]["respawnAt"] = $now + Config::getInt("ai.player_respawn_ms", 5000);
                    $this->persistVitals($bestFd);
                }
                $this->monsters[$key][$id]["nextAttackAt"] = $now + $attackInterval;
                $hits[] = [
                    "i" => (string) $id,
                    "a" => (string) ($target["accountId"] ?? ""),
                    "d" => $damage,
                    "hp" => $hp,
                    "m" => (int) ($target["maxHp"] ?? 0),
                ];
                $changed = true;
                $this->dirty = true;
            }

            if (!$this->dirty && !$changed && count($hits) === 0) {
                continue;
            }
            if (count($hits) > 0) {
                $this->dirty = true;
            }
            if (!$changed) {
                continue;
            }
            $entries = [];
            foreach ($this->monsters[$key] ?? [] as $id => $monster) {
                $entries[] = [
                    "i" => (string) $id,
                    "x" => (int) ($monster["x"] ?? 0),
                    "y" => (int) ($monster["y"] ?? 0),
                    "mv" => (bool) ($monster["mv"] ?? false),
                    "hp" => (int) ($monster["hp"] ?? 0),
                    "m" => (int) ($monster["maxHp"] ?? 0),
                ];
            }
            $this->broadcast((string) $key, MsgId::MONSTER_AI, [
                "mapId" => $mapId,
                "t" => $now,
                "monsters" => $entries,
                "hits" => $hits,
                "casts" => [],
                "kills" => [],
            ]);
        }
    }

    /**
     * 掉落过期清扫（1s 一次，按批 200 行）。
     *
     * 读路径本来就按 `expire_at` 过滤，所以**不清扫也不会让玩家捡到过期物品** ——
     * 清的是存储：每只怪 10 行，不清的话这张表只涨不跌。
     * 删完按房间广播 `dropRemove{reason:"expired"}`，让地上的节点跟着收掉。
     */
    private function sweepExpiredDrops(): void
    {
        $repo = new \Shared\Infra\Db\DropRepo(DbFactory::make());
        $rows = $repo->expiredRows($this->nowMs(), 200);
        if (count($rows) === 0) {
            return;
        }
        $deleted = 0;
        $expiredIds = [];
        foreach ($rows as $row) {
            $dropId = (string) ($row["drop_id"] ?? "");
            if ($dropId === "") {
                continue;
            }
            $expiredIds[] = $dropId;
            // 一条一帧：清扫是低频路径（正常只有零星几件），不值得为「攒一批」写分组逻辑
            $roomKey = RoomKey::of((int) ($row["zone_id"] ?? 0), (string) ($row["map_id"] ?? ""), RoomKey::publicSlot());
            $this->broadcast($roomKey, MsgId::DROP_REMOVE, [
                "mapId" => (string) ($row["map_id"] ?? ""),
                "dropIds" => [$dropId],
                "reason" => "expired",
            ]);
        }
        $deleted = $repo->deleteMany($expiredIds);
        Logger::info("expired drops swept", ["count" => $deleted]);
    }

    /** 倒地玩家到点复活：满血 + 回到出生点（P4 简化版，参考端的复活接口带费用与选择） */
    private function playerRespawnTick(): void
    {
        $now = $this->nowMs();
        $gw = $this->gw;
        if ($gw === null) {
            return;
        }
        foreach ($this->rooms as $key => $players) {
            foreach ($players as $fd => $player) {
                if (!((bool) ($player["dead"] ?? false))) {
                    continue;
                }
                if ((int) ($player["respawnAt"] ?? 0) > $now) {
                    continue;
                }
                $this->rooms[$key][$fd]["dead"] = false;
                $this->rooms[$key][$fd]["hp"] = (int) ($player["maxHp"] ?? 1);
                $this->rooms[$key][$fd]["x"] = 0;
                $this->rooms[$key][$fd]["y"] = 0;
                $this->rooms[$key][$fd]["respawnAt"] = 0;
                $this->persistVitals($fd);
                $this->dirty = true;
            }
        }
    }

    /**
     * 血蓝的自然回复与落库（1s 一次）。
     *
     * - 回复量取 `data.hpRecover`（服务端按等级曲线算出来的，见 `Attributes`）；
     * - 落库用 `saveVitals` 原子改两个键，**5 秒一次**：每次受击都写会把写放大做爆，
     *   而血蓝是内存权威 —— 就算这次没写进去，下一次拍还会再写。
     */
    private function vitalsTick(): void
    {
        $now = $this->nowMs();
        $repo = new RoleRepo(DbFactory::make());
        foreach ($this->rooms as $key => $players) {
            foreach ($players as $fd => $p) {
                if ((bool) ($p["dead"] ?? false)) {
                    continue;
                }
                $hp = (int) ($p["hp"] ?? 0);
                $maxHp = (int) ($p["maxHp"] ?? 0);
                $recover = (int) ($p["hpRecover"] ?? 0);
                if ($recover > 0 && $hp < $maxHp) {
                    $hp = $hp + $recover;
                    if ($hp > $maxHp) {
                        $hp = $maxHp;
                    }
                    $this->rooms[$key][$fd]["hp"] = $hp;
                    $this->dirty = true;
                }
                // 法力按标量每秒回（`mpRecoverPerSecond`，出厂 2）——不是百分比，简单直接
                $mp = (int) ($p["mp"] ?? 0);
                $maxMp = (int) ($p["maxMp"] ?? 0);
                $mpGain = $this->mpRecoverPerSecond();
                if ($mpGain > 0 && $mp < $maxMp) {
                    $mp = $mp + $mpGain;
                    if ($mp > $maxMp) {
                        $mp = $maxMp;
                    }
                    $this->rooms[$key][$fd]["mp"] = $mp;
                }
                if ($now - (int) ($p["vitalsSavedAt"] ?? 0) >= 5000) {
                    $this->rooms[$key][$fd]["vitalsSavedAt"] = $now;
                    $roleId = (string) ($p["roleId"] ?? "");
                    if ($roleId !== "") {
                        $repo->saveVitals($roleId, $hp, (int) ($p["mp"] ?? 0));
                    }
                }
            }
        }
    }

    /**
     * 脱战回归：朝出生点走一步（一拍 = 100ms）。
     *
     * @return bool 这一步是否发生了移动（调用方据此决定要不要广播）
     */
    private function walkBackHome(string $roomKey, string $instanceId): bool
    {
        $monster = $this->monsters[$roomKey][$instanceId] ?? [];
        if (count($monster) === 0) {
            return false;
        }
        $x = (int) ($monster["x"] ?? 0);
        $y = (int) ($monster["y"] ?? 0);
        $homeX = (int) ($monster["spawnX"] ?? $x);
        $homeY = (int) ($monster["spawnY"] ?? $y);
        if ($x === $homeX && $y === $homeY) {
            $this->monsters[$roomKey][$instanceId]["mv"] = false;
            return false;
        }
        $dx = (float) ($homeX - $x);
        $dy = (float) ($homeY - $y);
        $dist = sqrt($dx * $dx + $dy * $dy);
        $speed = (float) (int) ($monster["moveSpeed"] ?? 60);
        if ($dist <= $speed * 0.1 || $dist < 1.0) {
            // 最后一小步直接落位，避免在出生点附近抖动
            $this->monsters[$roomKey][$instanceId]["x"] = $homeX;
            $this->monsters[$roomKey][$instanceId]["y"] = $homeY;
            $this->monsters[$roomKey][$instanceId]["mv"] = false;
            return true;
        }
        $this->monsters[$roomKey][$instanceId]["x"] = (int) round($x + $dx / $dist * $speed * 0.1);
        $this->monsters[$roomKey][$instanceId]["y"] = (int) round($y + $dy / $dist * $speed * 0.1);
        $this->monsters[$roomKey][$instanceId]["mv"] = true;
        return true;
    }

    /** 寻路网格（进程内缓存整张图的栅格化结果） */
    private function nav(): \Shared\Domain\NavGrid
    {
        if ($this->navGrid === null) {
            // 碰撞多边形由 Infra 读好传进来：NavGrid 只做几何与寻路，不碰数据库
            $game = new \Shared\Infra\Game\GameData(DbFactory::make());
            $this->navGrid = new \Shared\Domain\NavGrid($game->allCollisions());
        }
        return $this->navGrid;
    }

    /** 每秒回蓝量（`growth_scalars.mpRecoverPerSecond`，进程内读一次） */
    private function mpRecoverPerSecond(): int
    {
        if ($this->mpRecover >= 0) {
            return $this->mpRecover;
        }
        // 标量统一走 GameData：`Db::value()` 对 float 列会静默返回默认值，踩过一次
        $value = (int) (new \Shared\Infra\Game\GameData(DbFactory::make()))->scalar("mpRecoverPerSecond", 0.0);
        $this->mpRecover = $value > 0 ? $value : 0;
        return $this->mpRecover;
    }

    /** 立即落一次血蓝（死亡 / 复活这种关键时刻不能等 5 秒的节流） */
    private function persistVitals(int $fd): void
    {
        $player = $this->playerOf($fd);
        if (count($player) === 0) {
            return;
        }
        $roleId = (string) ($player["roleId"] ?? "");
        if ($roleId === "") {
            return;
        }
        (new RoleRepo(DbFactory::make()))->saveVitals(
            $roleId,
            (int) ($player["hp"] ?? 0),
            (int) ($player["mp"] ?? 0)
        );
    }

    /** 怪物静态数值（移动/侦测/攻击），进程内缓存 */
    private function statsOf(string $monsterKey): array
    {
        $hit = $this->monsterStatic[$monsterKey] ?? null;
        if ($hit !== null) {
            return $hit;
        }
        $row = DbFactory::make()->first(
            "SELECT m.physical_attack_min, m.physical_attack_max, p.move_speed, p.detect_range"
            . " FROM monsters m LEFT JOIN monster_presentation p ON p.id = m.id WHERE m.id = ?",
            [$monsterKey]
        );
        $stats = [
            "atkMin" => (int) ($row["physical_attack_min"] ?? 1),
            "atkMax" => (int) ($row["physical_attack_max"] ?? 1),
            "moveSpeed" => (int) ($row["move_speed"] ?? 60),
            "detectRange" => (int) ($row["detect_range"] ?? 200),
        ];
        if ($stats["moveSpeed"] <= 0) {
            $stats["moveSpeed"] = 60;
        }
        if ($stats["detectRange"] <= 0) {
            $stats["detectRange"] = 200;
        }
        $this->monsterStatic[$monsterKey] = $stats;
        return $stats;
    }

    /** 玩家物防均值（受击减伤用；算不出按 0） */
    private function defenseOf(array $data): int
    {
        $range = $data["physicalDefense"] ?? null;
        if (!is_array($range) || count($range) < 2) {
            return 0;
        }
        return (int) round(((int) $range[0] + (int) $range[1]) / 2.0);
    }

    /** 到点重生（1s 一次）：库里到点的实例复活，内存里同步改回满血 */
    private function respawnDue(): void
    {
        $due = (new \Shared\Infra\Db\CombatRepo(DbFactory::make()))->dueRespawns($this->nowMs());
        if (count($due) === 0) {
            return;
        }
        $repo = new \Shared\Infra\Db\CombatRepo(DbFactory::make());
        $touchedRooms = [];
        foreach ($due as $row) {
            $instanceId = (string) ($row["instance_id"] ?? "");
            $maxHp = (int) ($row["max_hp"] ?? 0);
            $repo->reviveMonster($instanceId, $maxHp);
            foreach ($this->monsters as $key => $list) {
                if (isset($list[$instanceId])) {
                    $this->monsters[$key][$instanceId]["hp"] = $maxHp;
                    $this->monsters[$key][$instanceId]["alive"] = true;
                    $touchedRooms[$key] = true;
                }
            }
        }
        // 重生必须重推 WORLD：客户端的 AI 增量对"本地不存在的实例"直接跳过，
        // 只发增量等于让旁观者永远看不到复活
        foreach ($touchedRooms as $key => $unused) {
            $this->broadcastWorld((string) $key);
        }
        Logger::info("monsters respawned", ["count" => count($due)]);
    }

    /** @return array 该房间的在线玩家（缩写字段，与客户端 PlayerEntry 一致） */
    private function entriesOf(string $key): array
    {
        $out = [];
        foreach ($this->rooms[$key] ?? [] as $player) {
            $out[] = [
                "a" => (string) ($player["accountId"] ?? ""),
                "n" => (string) ($player["name"] ?? ""),
                "r" => (string) ($player["roleId"] ?? ""),
                "g" => "",
                "gn" => "",
                "p" => "",
                "x" => (int) ($player["x"] ?? 0),
                "y" => (int) ($player["y"] ?? 0),
                "hp" => (int) ($player["hp"] ?? 0),
                "m" => (int) ($player["maxHp"] ?? 0),
                "mv" => (bool) ($player["mv"] ?? false),
                "ap" => [
                    "sx" => (string) ($player["sx"] ?? "1"),
                    "c" => "",
                    "w" => "",
                    "f" => "",
                ],
            ];
        }
        return $out;
    }

    private function roomOf(int $fd): string
    {
        foreach ($this->rooms as $key => $players) {
            if (isset($players[$fd])) {
                return (string) $key;
            }
        }
        return "";
    }

    /** @return array 角色存档（JSON 文本解出来） */
    private function roleData(array $role): array
    {
        $raw = (string) ($role["data"] ?? "");
        if ($raw === "") {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function nowMs(): int
    {
        return (int) (microtime(true) * 1000.0);
    }

    //#endregion
}
