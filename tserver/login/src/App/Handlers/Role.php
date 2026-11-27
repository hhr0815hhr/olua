<?php

namespace App\Handlers;

use Shared\Infra\Db\AccountRepo;
use Shared\Infra\Db\DbFactory;
use Shared\Infra\Db\Ids;
use Shared\Infra\Db\RoleRepo;
use Shared\Domain\InitialRole;
use Shared\Support\Http\Envelope;
use Shared\Support\Http\HttpServer;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Kernel\Config;
use TSF\Kernel\Logger;

/**
 * 角色路由：列表 / 建角 / 详情 / 保存 / 删除 / 选中。
 *
 * 区归属：**角色属于区**（#957）。玩家侧接口不接受 `zoneId` 入参 —— 一律用账号的
 * 「当前浏览区」（`accounts.active_zone_id`），建角与列表都落在它上面。
 *
 * 乐观锁：`PUT /roles/:id` 必须带 `revision`，`WHERE revision = ?` 比较并写，
 * 不匹配回 **20006**（客户端收到后拉一次详情再继续，见 utils/net/RoleSync）。
 *
 * **尚未移植**：参考端的 `enforceServerAuthority`（把背包/装备/技能等字段以服务端为准回填）。
 * 那套依赖服务端的掉落与背包账本，属于 P4；在此之前存档里的这些字段是"客户端说了算"。
 */
final class Role
{
    /** 同账号同区的角色上限（参考端 ROLE_MAX_PER_ACCOUNT 默认 6） */
    private const MAX_PER_ACCOUNT = 6;

    public static function register(HttpServer $app): void
    {
        $app->get("/api/roles", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $repos = self::repos();
            $zoneId = self::zoneIdOf($account);
            $rows = $repos["roles"]->listByAccount((string) $account["id"], $zoneId);
            $onlineId = (string) ($account["online_role_id"] ?? "");
            $out = [];
            foreach ($rows as $row) {
                $out[] = self::listDto($row, $onlineId);
            }
            return Envelope::ok($out);
        });

        $app->post("/api/roles", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $body = $req->json();
            $name = trim((string) ($body["name"] ?? ""));
            $occupation = trim((string) ($body["occupation"] ?? ""));
            $sex = trim((string) ($body["sex"] ?? ""));

            if ($name === "" || mb_strlen($name) > 12) {
                return Envelope::fail(40000, "角色名需为 1~12 个字", 400);
            }
            if ($occupation === "" || $sex === "") {
                return Envelope::fail(40000, "职业与性别不能为空", 400);
            }

            $repos = self::repos();
            $roles = $repos["roles"];
            $accountId = (string) $account["id"];
            $zoneId = self::zoneIdOf($account);

            if ($roles->nameExists($accountId, $zoneId, $name)) {
                return Envelope::fail(20005, "该区已有同名角色", 409);
            }
            if ($roles->countByAccount($accountId, $zoneId) >= self::MAX_PER_ACCOUNT) {
                // 20018 = 角色数上限（不是 20006 —— 那个是存档版本冲突，客户端会去拉详情）
                return Envelope::fail(20018, "该区角色数量已达上限（" . self::MAX_PER_ACCOUNT . " 个）", 409);
            }

            $id = Ids::uuid();
            $data = InitialRole::build($id, $name, $occupation, $sex, $roles->playerSkillIds());
            // 建号即算一次属性：新号进游戏就该是满血满蓝、面板有数（不是等第一次存档才补）
            $applied = (new \Shared\Infra\Game\GameData(DbFactory::make()))->attributes()->apply($data);
            if (count($applied) > 0) {
                $data = $applied;
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $roles->create(
                $id,
                $accountId,
                $zoneId,
                $name,
                $occupation,
                $sex,
                (int) ($data["level"] ?? 1),
                is_string($json) ? $json : "{}"
            );

            // 第一个角色自动设为在线角色（参考端同口径）
            $onlineId = (string) ($account["online_role_id"] ?? "");
            if ($onlineId === "") {
                $roles->setOnline($accountId, $id);
                $onlineId = $id;
            }
            Logger::info("role created", ["id" => $id, "account" => $accountId, "zone" => $zoneId]);

            $row = $roles->byId($id);
            return Envelope::ok(self::detailDto($row, $onlineId));
        });

        $app->get("/api/roles/:id", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            return Envelope::ok(self::detailDto($row, (string) ($account["online_role_id"] ?? "")));
        });

        $app->put("/api/roles/:id", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }

            $body = $req->json();
            $data = $body["data"] ?? null;
            if (!is_array($data)) {
                return Envelope::fail(40000, "角色数据必须是对象", 400);
            }
            if (!isset($body["revision"]) || !is_int($body["revision"])) {
                return Envelope::fail(40000, "缺少修订号 revision", 400);
            }
            $expected = (int) $body["revision"];
            if ($expected < 0) {
                return Envelope::fail(40000, "修订号不能为负", 400);
            }

            $level = (int) ($data["level"] ?? ($row["level"] ?? 1));
            if ($level < 1) {
                $level = 1;
            }

            // 权威边界：账本 / 阶位 / 进度 / 背包穿戴 / 时装 以库里的为准（回填而不是拒收）。
            // 顺序很重要 —— 必须在算 level 与序列化之前做，否则落的还是客户端那份。
            $stored = [];
            $storedRaw = (string) ($row["data"] ?? "");
            if ($storedRaw !== "") {
                $decodedStored = json_decode($storedRaw, true);
                $stored = is_array($decodedStored) ? $decodedStored : [];
            }
            $arbitrated = \Shared\Domain\RoleAuthority::apply($stored, $data);
            $data = $arbitrated["data"];
            $drift = $arbitrated["drift"];
            if (count($drift) > 0) {
                Logger::info("role save drift", ["role" => (string) ($row["id"] ?? ""), "fields" => implode(",", array_map(
                    static fn(array $d): string => (string) ($d["field"] ?? ""),
                    $drift
                ))]);
            }
            $level = (int) ($data["level"] ?? $level);
            if ($level < 1) {
                $level = 1;
            }
            $data["level"] = $level;

            // 派生值重算（战斗属性只有服务端算）：算不出来（等级超曲线）就沿用库里的旧值，
            // 不要写 0 —— 写 0 等于把能玩的号变成一击必死
            $game = new \Shared\Infra\Game\GameData(DbFactory::make());
            $attrsCalc = $game->attributes();
            $appliedData = $attrsCalc->apply($data);
            if (count($appliedData) > 0) {
                $data = $appliedData;
            } else {
                foreach ([
                    "maxHp", "hpRecover", "maxMp", "physicalAttack", "magicAttack", "taoistAttack",
                    "physicalDefense", "magicDefense", "taoistDefense", "combat", "hp", "mp",
                ] as $derived) {
                    if (array_key_exists($derived, $stored)) {
                        $data[$derived] = $stored[$derived];
                    }
                }
                Logger::warn("attributes not recomputed", ["role" => (string) ($row["id"] ?? ""), "level" => $level]);
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ok = self::repos()["roles"]->save(
                (string) $row["id"],
                is_string($json) ? $json : "{}",
                $expected,
                $level
            );
            if (!$ok) {
                // 修订号不一致：客户端应拉一次详情再继续
                return Envelope::fail(20006, "存档已被更新，请重新加载", 409);
            }
            $fresh = self::repos()["roles"]->byId((string) $row["id"]);
            return Envelope::ok([
                "revision" => (int) ($fresh["revision"] ?? 0),
                "updatedAt" => (int) ($fresh["updated_at"] ?? 0),
                "level" => (int) ($fresh["level"] ?? 1),
            ]);
        });

        $app->delete("/api/roles/:id", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            $repos = self::repos();
            $repos["roles"]->remove((string) $row["id"]);
            $repos["roles"]->clearOnline((string) $account["id"], (string) $row["id"]);
            return Envelope::ok(["ok" => true]);
        });

        $app->post("/api/roles/:id/drug-use", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }

            $body = $req->json();
            $rowIdx = (int) ($body["row"] ?? -1);
            $colIdx = (int) ($body["col"] ?? -1);
            $expected = (int) ($body["revision"] ?? -1);
            if ($rowIdx < 0 || $colIdx < 0 || $expected < 0) {
                return Envelope::fail(40000, "缺少格子坐标或修订号", 400);
            }

            $raw = (string) ($row["data"] ?? "");
            $decoded = $raw === "" ? [] : json_decode($raw, true);
            $data = is_array($decoded) ? $decoded : [];
            $bag = \Shared\Domain\Bag::ensureGrid($data["bag"] ?? []);
            $cell = $bag[$rowIdx][$colIdx] ?? null;
            if (!is_array($cell)) {
                return Envelope::fail(40400, "这个格子里没有物品", 404);
            }
            $goodId = (string) ($cell["id"] ?? "");

            $db = DbFactory::make();
            $drug = $db->first(
                "SELECT id, cooldown, effect_hp, effect_mp, effect_hp_percent, effect_mp_percent FROM drugs WHERE id = ?",
                [$goodId]
            );
            if (count($drug) === 0) {
                return Envelope::fail(40000, "这不是可使用的药品", 400);
            }

            $maxHp = (int) ($data["maxHp"] ?? 0);
            $maxMp = (int) ($data["maxMp"] ?? 0);
            $hp = (int) ($data["hp"] ?? 0);
            $mp = (int) ($data["mp"] ?? 0);

            // 药品冷却：服务端裁（客户端那层节流只是 UX，改包就能绕过）
            $now = AccountRepo::nowMs();
            $cooldowns = is_array($data["drugCooldowns"] ?? null) ? $data["drugCooldowns"] : [];
            $readyAt = (int) ($cooldowns[$goodId] ?? 0);
            if ($readyAt > $now) {
                $waitSeconds = (int) ceil(($readyAt - $now) / 1000);
                if ($waitSeconds < 1) {
                    $waitSeconds = 1;
                }
                return Envelope::fail(40003, "药品冷却中，还需 " . $waitSeconds . " 秒", 400);
            }
            $healHp = (int) ($drug["effect_hp"] ?? 0)
                + (int) round((float) $maxHp * (float) ($drug["effect_hp_percent"] ?? 0) / 100.0);
            $healMp = (int) ($drug["effect_mp"] ?? 0)
                + (int) round((float) $maxMp * (float) ($drug["effect_mp_percent"] ?? 0) / 100.0);
            if ($healHp <= 0 && $healMp <= 0) {
                return Envelope::fail(40003, "这瓶药没有任何回复效果", 400);
            }
            $canHealHp = $healHp > 0 && $hp < $maxHp;
            $canHealMp = $healMp > 0 && $mp < $maxMp;
            if (!$canHealHp && !$canHealMp) {
                return Envelope::fail(40003, $healHp > 0 ? "生命已满" : "法力已满", 400);
            }

            $hp = min($maxHp, $hp + $healHp);
            $mp = min($maxMp, $mp + $healMp);

            // 扣格子：数量归零就清空格子（与拾取入包同一套网格语义）
            $left = (int) ($cell["count"] ?? 1) - 1;
            if ($left > 0) {
                $bag[$rowIdx][$colIdx]["count"] = $left;
            } else {
                $bag[$rowIdx][$colIdx] = null;
            }

            $data["hp"] = $hp;
            $data["mp"] = $mp;
            $data["bag"] = $bag;
            $cooldownSeconds = (int) ($drug["cooldown"] ?? 0);
            if ($cooldownSeconds > 0) {
                $cooldowns = is_array($data["drugCooldowns"] ?? null) ? $data["drugCooldowns"] : [];
                $cooldowns[$goodId] = $now + $cooldownSeconds * 1000;
                $data["drugCooldowns"] = $cooldowns;
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return Envelope::fail(50000, "存档序列化失败", 500);
            }
            $roles = new RoleRepo($db);
            if (!$roles->save((string) ($row["id"] ?? ""), $json, $expected, (int) ($row["level"] ?? 1))) {
                return Envelope::fail(20006, "存档已被更新，请重试", 409);
            }

            return Envelope::ok([
                "hp" => $hp,
                "mp" => $mp,
                "bag" => $bag,
                "revision" => $expected + 1,
            ]);
        });

        // ---- 技能升级：1 点技能点 = 1 级（上限取该技能 `damage_coefficients` 的档数）----
        $app->post("/api/roles/:id/skill-upgrade", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            $body = $req->json();
            $skillId = (string) ($body["skillId"] ?? "");
            $expected = (int) ($body["revision"] ?? -1);
            if ($skillId === "" || $expected < 0) {
                return Envelope::fail(40000, "缺少技能 id 或修订号", 400);
            }
            $data = self::decodeRoleData((string) ($row["data"] ?? ""));
            $skills = is_array($data["skills"] ?? null) ? $data["skills"] : [];
            if (!array_key_exists($skillId, $skills)) {
                return Envelope::fail(40003, "还没学会这个技能", 400);
            }
            $points = (int) ($data["skillPoints"] ?? 0);
            if ($points < 1) {
                return Envelope::fail(40003, "技能点不足", 400);
            }
            $level = (int) ($skills[$skillId] ?? 1);
            $db = DbFactory::make();
            $skillRow = $db->first("SELECT damage_coefficients FROM skills WHERE id = ?", [$skillId]);
            $maxLevel = 1;
            if (count($skillRow) > 0) {
                $decoded = json_decode((string) ($skillRow["damage_coefficients"] ?? ""), true);
                $maxLevel = is_array($decoded) && count($decoded) > 0 ? count($decoded) : 1;
            }
            if ($level >= $maxLevel) {
                return Envelope::fail(40003, "该技能已满级", 400);
            }
            $skills[$skillId] = $level + 1;
            $data["skills"] = $skills;
            $data["skillPoints"] = $points - 1;

            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return Envelope::fail(50000, "存档序列化失败", 500);
            }
            $roles = new RoleRepo($db);
            if (!$roles->save((string) ($row["id"] ?? ""), $json, $expected, (int) ($row["level"] ?? 1))) {
                return Envelope::fail(20006, "存档已被更新，请重新加载", 409);
            }
            $fresh = $roles->byId((string) ($row["id"] ?? ""));
            return Envelope::ok(self::detailDto($fresh, (string) ($account["online_role_id"] ?? "")));
        });

        // ---- 四维加点：点数只能从升级来，这里只做「花掉」----
        $app->post("/api/roles/:id/attrs/allocate", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            $body = $req->json();
            $expected = (int) ($body["revision"] ?? -1);
            if ($expected < 0) {
                return Envelope::fail(40000, "缺少修订号", 400);
            }
            $add = [
                "str" => max(0, (int) ($body["str"] ?? 0)),
                "agi" => max(0, (int) ($body["agi"] ?? 0)),
                "vit" => max(0, (int) ($body["vit"] ?? 0)),
                "spi" => max(0, (int) ($body["spi"] ?? 0)),
            ];
            $total = $add["str"] + $add["agi"] + $add["vit"] + $add["spi"];
            if ($total <= 0) {
                return Envelope::fail(40000, "至少要加 1 点", 400);
            }
            $data = self::decodeRoleData((string) ($row["data"] ?? ""));
            $available = (int) ($data["attrPoints"] ?? 0);
            if ($total > $available) {
                return Envelope::fail(40003, "属性点不足（剩余 " . $available . "）", 400);
            }
            $attrs = is_array($data["attrs"] ?? null) ? $data["attrs"] : [];
            foreach ($add as $key => $value) {
                $attrs[$key] = (int) ($attrs[$key] ?? 0) + $value;
            }
            $data["attrs"] = $attrs;
            $data["attrPoints"] = $available - $total;

            // 四维是面板的输入：加点后必须重算（str→物攻 / vit→生命 / spi→法力）
            $applied = (new \Shared\Infra\Game\GameData(DbFactory::make()))->attributes()->apply($data);
            if (count($applied) > 0) {
                $data = $applied;
            }

            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return Envelope::fail(50000, "存档序列化失败", 500);
            }
            $roles = new RoleRepo(DbFactory::make());
            if (!$roles->save((string) ($row["id"] ?? ""), $json, $expected, (int) ($row["level"] ?? 1))) {
                return Envelope::fail(20006, "存档已被更新，请重新加载", 409);
            }
            $fresh = $roles->byId((string) ($row["id"] ?? ""));
            $dto = self::detailDto($fresh, (string) ($account["online_role_id"] ?? ""));
            // 客户端读的是顶层 attrs / attrPoints（不在 data 里）
            $dto["attrs"] = $data["attrs"];
            $dto["attrPoints"] = (int) ($data["attrPoints"] ?? 0);
            return Envelope::ok($dto);
        });

        // ---- 背包操作：穿 / 脱 / 丢 / 搬 / 整理（五个动作全在服务端）----
        $app->post("/api/roles/:id/bag-op", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            $body = $req->json();
            $action = (string) ($body["action"] ?? "");
            $expected = (int) ($body["revision"] ?? -1);
            if ($expected < 0) {
                return Envelope::fail(40000, "缺少修订号", 400);
            }
            $data = self::decodeRoleData((string) ($row["data"] ?? ""));
            $bag = \Shared\Domain\Bag::ensureGrid($data["bag"] ?? []);
            $equips = is_array($data["equipments"] ?? null) ? $data["equipments"] : [];
            $db = DbFactory::make();
            $slotOut = null;

            if ($action === "equip") {
                $r = (int) ($body["row"] ?? -1);
                $c = (int) ($body["col"] ?? -1);
                $cell = ($r >= 0 && $c >= 0) ? ($bag[$r][$c] ?? null) : null;
                if (!is_array($cell)) {
                    return Envelope::fail(40400, "这个格子里没有物品", 404);
                }
                $goodId = (string) ($cell["id"] ?? "");
                $meta = self::equipmentMetaOf($db, $goodId);
                if (count($meta) === 0) {
                    return Envelope::fail(40003, "这件物品不能穿戴", 400);
                }
                $slot = (string) ($meta["slot"] ?? "");
                if ($slot === "") {
                    return Envelope::fail(40003, "这件装备没有可用槽位", 400);
                }
                $reason = self::equipRejectReason($meta, (int) ($row["level"] ?? 1), (string) ($row["occupation"] ?? ""), (string) ($row["sex"] ?? ""));
                if ($reason !== "") {
                    return Envelope::fail(40003, $reason, 400);
                }
                // 换下的装备回到同一个格子（交换语义），空格子就留空
                $previous = $equips[$slot] ?? null;
                $equips[$slot] = ["id" => $goodId];
                if (is_array($cell) && array_key_exists("bound", $cell)) {
                    $equips[$slot]["bound"] = (bool) $cell["bound"];
                }
                if (is_array($cell) && array_key_exists("from", $cell)) {
                    $equips[$slot]["from"] = $cell["from"];
                }
                $bag[$r][$c] = is_array($previous) ? $previous : null;
                $slotOut = $slot;
            } elseif ($action === "unequip") {
                $slot = (string) ($body["slot"] ?? "");
                $worn = $equips[$slot] ?? null;
                if (!is_array($worn)) {
                    return Envelope::fail(40400, "这个槽位没有装备", 404);
                }
                $placed = null;
                for ($r = 0; $r < \Shared\Domain\Bag::ROWS && $placed === null; $r += 1) {
                    for ($c = 0; $c < \Shared\Domain\Bag::COLS; $c += 1) {
                        if (($bag[$r][$c] ?? null) === null) {
                            $placed = [$r, $c];
                            break;
                        }
                    }
                }
                if ($placed === null) {
                    return Envelope::fail(40003, "背包已满，先腾出格子", 400);
                }
                // 槽位里的装备**没有 count**（装备恒为 1 件）：放进背包必须补上，
                // 否则背包里会出现「有 id 没数量」的格子，后续守恒校验与客户端渲染都会错
                if (!array_key_exists("count", $worn)) {
                    $worn["count"] = 1;
                }
                $bag[$placed[0]][$placed[1]] = $worn;
                unset($equips[$slot]);
                $slotOut = $slot;
            } elseif ($action === "discard") {
                $r = (int) ($body["row"] ?? -1);
                $c = (int) ($body["col"] ?? -1);
                $cell = ($r >= 0 && $c >= 0) ? ($bag[$r][$c] ?? null) : null;
                if (!is_array($cell)) {
                    return Envelope::fail(40400, "这个格子里没有物品", 404);
                }
                $bag[$r][$c] = null;
            } elseif ($action === "move" || $action === "tidy") {
                // 客户端推**结果网格**（稀疏 cells），服务端只做守恒校验：物品不能凭空多也不能少
                $cells = is_array($body["cells"] ?? null) ? $body["cells"] : [];
                $before = self::bagMultiset($bag);
                $next = \Shared\Domain\Bag::ensureGrid([]);
                foreach ($cells as $one) {
                    if (!is_array($one)) {
                        continue;
                    }
                    $r = (int) ($one["row"] ?? -1);
                    $c = (int) ($one["col"] ?? -1);
                    if ($r < 0 || $r >= \Shared\Domain\Bag::ROWS || $c < 0 || $c >= \Shared\Domain\Bag::COLS) {
                        return Envelope::fail(40000, "格子坐标越界", 400);
                    }
                    $id = (string) ($one["id"] ?? "");
                    $count = (int) ($one["count"] ?? 0);
                    if ($id === "" || $count <= 0) {
                        continue;
                    }
                    $next[$r][$c] = ["id" => $id, "count" => $count];
                }
                $after = self::bagMultiset($next);
                if ($before !== $after) {
                    return Envelope::fail(40003, "整理后的物品与原来不一致", 400);
                }
                $bag = $next;
            } else {
                return Envelope::fail(40000, "未知的背包操作", 400);
            }

            $data["bag"] = $bag;
            $data["equipments"] = $equips;
            // 穿脱改变属性输入，必须重算面板（整理/丢弃不影响，但算一次也无害）
            $applied = (new \Shared\Infra\Game\GameData(DbFactory::make()))->attributes()->apply($data);
            if (count($applied) > 0) {
                $data = $applied;
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return Envelope::fail(50000, "存档序列化失败", 500);
            }
            $roles = new RoleRepo($db);
            if (!$roles->save((string) ($row["id"] ?? ""), $json, $expected, (int) ($row["level"] ?? 1))) {
                return Envelope::fail(20006, "存档已被更新，请重新加载", 409);
            }
            $fresh = $roles->byId((string) ($row["id"] ?? ""));
            $dto = self::detailDto($fresh, (string) ($account["online_role_id"] ?? ""));
            $dto["action"] = $action;
            $dto["slot"] = $slotOut;
            $dto["bag"] = $bag;
            $dto["equipments"] = $equips;
            $dto["moved"] = $action === "move" || $action === "tidy";
            return Envelope::ok($dto);
        });

        $app->post("/api/roles/:id/select", function (Request $req): Response {
            $account = Auth::authedAccount($req);
            if (count($account) === 0) {
                return Envelope::fail(40100, "未登录或登录已过期", 401);
            }
            $row = self::ownedRole($req, (string) $account["id"]);
            if (count($row) === 0) {
                return Envelope::fail(40300, "角色不存在或不属于当前账号", 403);
            }
            if ((int) ($row["corrupted"] ?? 0) === 1) {
                return Envelope::fail(20028, "存档损坏，请联系客服", 409);
            }
            self::repos()["roles"]->setOnline((string) $account["id"], (string) $row["id"]);
            return Envelope::ok(self::detailDto($row, (string) $row["id"]));
        });
    }

    /** @return array{roles: RoleRepo, accounts: AccountRepo} */
    private static function repos(): array
    {
        $db = DbFactory::make();
        return ["roles" => new RoleRepo($db), "accounts" => new AccountRepo($db)];
    }

    /** 当前浏览区（账号没选过就落到第一个 open 区） */
    private static function zoneIdOf(array $account): int
    {
        $zoneId = (int) ($account["active_zone_id"] ?? 0);
        if ($zoneId > 0) {
            return $zoneId;
        }
        return (new \Shared\Infra\Db\ZoneRepo(DbFactory::make()))->defaultZoneId();
    }

    /**
     * 取路径上的角色并校验归属。
     *
     * @return array 不属于当前账号（或不存在）时返回空数组
     */
    private static function ownedRole(Request $req, string $accountId): array
    {
        $id = $req->param("id", "");
        if ($id === "") {
            return [];
        }
        $row = self::repos()["roles"]->byId($id);
        if (count($row) === 0) {
            return [];
        }
        if ((string) ($row["account_id"] ?? "") !== $accountId) {
            return [];
        }
        return $row;
    }

    /** 列表项（不含 data） */
    private static function listDto(array $row, string $onlineId): array
    {
        return [
            "id" => (string) ($row["id"] ?? ""),
            "accountId" => (string) ($row["account_id"] ?? ""),
            "zoneId" => (int) ($row["zone_id"] ?? 0),
            "name" => (string) ($row["name"] ?? ""),
            "occupation" => (string) ($row["occupation"] ?? ""),
            "sex" => (string) ($row["sex"] ?? ""),
            "level" => (int) ($row["level"] ?? 1),
            "online" => (string) ($row["id"] ?? "") === $onlineId,
            "revision" => (int) ($row["revision"] ?? 1),
            "createdAt" => (int) ($row["created_at"] ?? 0),
            "updatedAt" => (int) ($row["updated_at"] ?? 0),
        ];
    }

    /** 详情（带 data） */
    /**
     * 装备元信息（槽位 / 等级 / 职业 / 性别）。
     *
     * 掉落出来的可能是**变体 id**（`weapon_1_p2s0`），它不在 `equipments` 里，
     * 要通过 `equipment_variants.base_id` 回到基础装备那一行取槽位与需求。
     */
    private static function equipmentMetaOf(\TSF\Db\Db $db, string $goodId): array
    {
        $row = $db->first("SELECT id, slot, level, occupation, sex FROM equipments WHERE id = ?", [$goodId]);
        if (count($row) > 0) {
            return $row;
        }
        $variant = $db->first("SELECT base_id FROM equipment_variants WHERE id = ?", [$goodId]);
        if (count($variant) === 0) {
            return [];
        }
        $baseId = (string) ($variant["base_id"] ?? "");
        if ($baseId === "") {
            return [];
        }
        return $db->first("SELECT id, slot, level, occupation, sex FROM equipments WHERE id = ?", [$baseId]);
    }

    /** @return string 空串 = 可以穿；否则是不允许的中文原因 */
    private static function equipRejectReason(array $meta, int $level, string $occupation, string $sex): string
    {
        $needLevel = (int) ($meta["level"] ?? 1);
        if ($level < $needLevel) {
            return "等级不足：需要 " . $needLevel . " 级";
        }
        // 4 = 全职业 / 3 = 全性别（与 `equipments` 表的哨兵值一致）
        $needOcc = (string) ($meta["occupation"] ?? "4");
        if ($needOcc !== "4" && $needOcc !== "" && $needOcc !== $occupation) {
            return "职业不符";
        }
        $needSex = (string) ($meta["sex"] ?? "3");
        if ($needSex !== "3" && $needSex !== "" && $needSex !== $sex) {
            return "性别不符";
        }
        return "";
    }

    /**
     * 背包内容的多重集指纹（守恒校验用）。
     *
     * 只比「有哪些物品、各多少个」，不比位置 —— 搬运与整理本来就是改位置。
     *
     * @return string 排序后的 `id:count` 串
     */
    private static function bagMultiset(array $bag): string
    {
        $parts = [];
        foreach ($bag as $line) {
            if (!is_array($line)) {
                continue;
            }
            foreach ($line as $cell) {
                if (!is_array($cell)) {
                    continue;
                }
                $id = (string) ($cell["id"] ?? "");
                if ($id === "") {
                    continue;
                }
                $parts[] = $id . ":" . max(1, (int) ($cell["count"] ?? 1));
            }
        }
        sort($parts);
        return implode("|", $parts);
    }

    private static function detailDto(array $row, string $onlineId): array
    {
        $dto = self::listDto($row, $onlineId);
        $raw = (string) ($row["data"] ?? "");
        $decoded = $raw === "" ? [] : json_decode($raw, true);
        $dto["data"] = is_array($decoded) ? $decoded : [];
        return $dto;
    }

    /** @return array 角色存档（JSON 文本解出来）；坏档按空数组处理 */
    private static function decodeRoleData(string $raw): array
    {
        if ($raw === "") {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
