-- 出厂区服：一个 open 区（注册时落在它，玩家可再 POST /zones/select 切换）
--
-- 只插不改：`INSERT IGNORE` 让重跑安全（已有同 id 行就跳过），不会覆盖运营改过的名字。
INSERT IGNORE INTO `zones` (`id`, `name`, `status`, `sort`, `opened_at`, `recommended`, `note`, `merged_into`, `created_at`, `updated_at`)
VALUES (1, '起源一区', 'open', 1, UNIX_TIMESTAMP() * 1000, 1, '', NULL, UNIX_TIMESTAMP() * 1000, UNIX_TIMESTAMP() * 1000);
