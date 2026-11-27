# tserver —— PHP(AOT) 游戏服务端

用 [TSF](https://github.com/hhr0815hhr/tsf)（TypePHP AOT + Swoole）实现的传奇类服务端，
与 `client/`（Cocos Creator 3.8.7）配对。三个进程，职责严格分开：

| 进程 | 端口 | 职责 |
|:--|:--|:--|
| `login` | 3200 | 账号鉴权、角色 CRUD、区服、配置快照、签发 WS 入场票 |
| `game` | 3201 | 世界与在场、怪物 AI、战斗结算、掉落与拾取、经验升级 |
| `admin` | — | 管理侧只读/运维接口（当前为骨架） |

**玩家侧接口前缀统一 `/api`**；WS 走 `game`，进场用一次性 ticket（`POST /api/realtime/ticket`）。

## 目录（按 TSF 0.17 分层骨架）

分层不是风格问题，是**依赖方向**问题：`Domain` 不许 import 任何东西（连 TSF 都不行），
这样规则可以毫秒级单测；`Infra` 才知道数据库长什么样；`App` 只做编排。

```
shared/src/                 两个进程共用的库（各自的 project.json 把它挂进 sources）
  Protocol/   MsgId 等协议常量
  Domain/     纯规则：RoleAuthority / Attributes / ExpSettlement / LevelCurve /
              NavGrid / RoomKey / Bag / InitialRole
  Infra/      外部世界：Db/（仓储与连接）· Auth/（JWT、密码）· Config/（快照）
  Support/    Http/（Envelope 统一响应壳 + HttpServer 装配）
login/src/App/Handlers/      Auth / Role / Zone / GameConfig（HTTP handler）
game/src/App/                World（在场与 AI）/ Combat / Drop
tests/run.php                Domain 单测入口（不编译、不起服务）
tests/unit/                  BagTest / RoomKeyTest …
tools/                       冒烟与数据脚本（Node，直连库与 WS）
migrations/                  SQL 迁移（`001_x.mysql.sql`，由 TSF Migrator 执行）
```

跑单测（**不需要编译，也不需要数据库**）：

```bash
php85 tests/run.php
```

### 还没搬完的部分

- `game/src/App/` 目前还是**静态类**（`World::tick()` 之类），不是骨架里的 Service actor。
  转成 Service 要改状态归属与调用方式（`spawn()` + 内部消息），属于行为性改动，单独一轮做。
- `Domain/` 里 `Attributes` / `LevelCurve` / `ExpSettlement` / `NavGrid` 仍然接 `Db` 参数，
  还没做到"零依赖"。要做到得先把曲线、碰撞这些配置在 `Infra` 读成数组再注入。

## 本地跑

```bash
# 依赖
composer install

# 编译（每个进程各自编译）
php85 vendor/bin/tsf build login
php85 vendor/bin/tsf build game

# 迁移（容器里没有 PHP CLI 时用环境变量入口）
OLUA_MIGRATE=1 ./login/login
OLUA_MIGRATE=status ./login/login

# 起服务（容器内）
cd login && ./login
cd game  && ./game
```

数据库连接在 `*/config/tsf.json` 的 `db` 段。

## 冒烟（改完必跑）

```bash
node tools/http-smoke.mjs     # 账号 / 角色 / 存档 / 权威边界 / 药品 / 技能 / 加点 / 背包
node tools/ws-smoke.mjs       # WS 握手与心跳
node tools/world-smoke.mjs    # 进图与在场广播
node tools/ai-smoke.mjs       # 怪物追击、普攻、脱战
node tools/nav-smoke.mjs      # 碰撞寻路（不穿墙）
node tools/notice-smoke.mjs   # boss 掉落全服公告
node tools/combat-smoke.mjs   # 战斗结算、冷却/距离/蓝耗、掉落、拾取、经验升级
node tools/verify-snapshot.mjs # 客户端快照与库内数据一致
```

各冒烟只校验**契约与状态机**，不锁数值（数值是配置的事）。

## 配置与凭据

`*/config/tsf.json` 里现在是**本地开发值**（`login.secret` 是 `change-me` 占位、
`db.pass` 是本地容器密码）。**上线前必须改成环境注入**，不要把生产口令写进仓库。

## 与参考实现的关系

玩法口径（权威边界、经验公式、属性合成、掉落保护、压制/暴击顺序）对齐
`server/`（NestJS 参考实现）；本目录是同一套规则的 PHP 落地，两边**不共享代码**，
共享的是规则与协议。
