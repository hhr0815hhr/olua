<?php

namespace Shared\Infra\Db;

use TSF\Db\Migrator;

/**
 * 迁移执行器（`tsf migrate` 的落地实现）。
 *
 * 迁移文件在仓库根的 `tserver/migrations/`（三个服务共用同一套 schema），
 * 命名 `001_xxx.mysql.sql`：Migrator 按数字前缀排版本、按 `.mysql` 后缀选方言。
 *
 * 调用方式（AOT 下没有 argv 便利，走环境变量，见各工程 main.php）：
 *   OLUA_MIGRATE=1 ./login        # 跑迁移后退出
 *   OLUA_MIGRATE=status ./login   # 只看状态
 */
final class Migrate
{
    /** @return int 进程退出码（AOT 里 exit(n) 恒为 0，必须用 Bootstrap::exitWith） */
    public static function run(string $projectDir): int
    {
        $db = DbFactory::make();
        $migrator = new Migrator($db, $projectDir . "/../migrations");
        $result = $migrator->up();

        $executed = $result["executed"] ?? [];
        $skipped = (int) ($result["skipped"] ?? 0);
        $failed = $result["failed"] ?? [];
        $shards = (int) ($result["shards"] ?? 0);

        echo "[migrate] 分片 " . $shards . "，执行 " . count($executed) . " 个，跳过 " . $skipped . "\n";
        foreach ($executed as $item) {
            echo "[migrate]   OK  " . (string) $item . "\n";
        }
        if (count($failed) > 0) {
            foreach ($failed as $item) {
                echo "[migrate]   FAIL " . (string) $item . "\n";
            }
            echo "[migrate] 失败原因: " . $migrator->lastError . "\n";
            return 1;
        }
        return 0;
    }

    public static function status(string $projectDir): int
    {
        $db = DbFactory::make();
        $migrator = new Migrator($db, $projectDir . "/../migrations");
        // 行结构由框架定义（version / name / applied / checksum 是否一致），直接整体打印，
        // 免得这里猜键名（猜错了会打印一串 null，看起来像"没有迁移"）
        foreach ($migrator->status() as $row) {
            $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            echo "[migrate] " . (is_string($json) ? $json : "?") . "\n";
        }
        return 0;
    }
}
