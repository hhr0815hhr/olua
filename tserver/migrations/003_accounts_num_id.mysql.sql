-- 账号的数值代理 id（`num_id`）
--
-- 为什么需要：TSF 网关的会话身份是 **int uid**（`SessionManager::fdOf(int)`、踢号按 uid 索引），
-- 而 `accounts.id` 是 UUID 字符串（沿用参考端形状，客户端也按字符串处理）。
-- 两者都要成立，就在账号上加一列自增整数做「网关身份」，UUID 仍是业务主键。
--
-- 只加不改：已有行由 MySQL 自动补号（顺序不保证，但只需稳定且唯一）。
ALTER TABLE `accounts`
  ADD COLUMN `num_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE FIRST;
