-- 由 tserver/tools/extract-schema.mjs 生成，**不要手改**
-- 来源: server/src/database/database.service.ts（77 张表）
-- 方言: MySQL 8 / utf8mb4
--
-- 与 SQLite 原库的刻意差异（都是方言必需，不是业务选择）：
--   1. TEXT PRIMARY KEY → VARCHAR(191)（MySQL 索引长度）；
--   2. 被索引的 TEXT → VARCHAR(191)；JSON 大列 → LONGTEXT；
--   3. TEXT/BLOB 的 DEFAULT 被剥掉（MySQL 8 不允许），写入方必须显式赋值；
--   4. CREATE INDEX IF NOT EXISTS 并入建表语句；partial index 降级为普通索引；
--   5. 函数索引（如 LOWER(email)）退化为列索引。

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `accounts` (
  `id` VARCHAR(191) PRIMARY KEY,
  `username` VARCHAR(191) NOT NULL,
  `password` LONGTEXT NOT NULL,
  `email` VARCHAR(191),
  `status` VARCHAR(191) NOT NULL DEFAULT 'active',
  `online_role_id` VARCHAR(191),
  `online_heartbeat_at` BIGINT,
  `token_version` BIGINT NOT NULL DEFAULT 0,
  `ban_reason` LONGTEXT,
  `ban_until` BIGINT,
  `banned_by` LONGTEXT,
  `banned_at` BIGINT,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  `last_login_at` BIGINT,
  `active_zone_id` BIGINT NOT NULL DEFAULT 1,
  UNIQUE KEY `uq_accounts_username` (`username`),
  UNIQUE KEY `idx_accounts_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `roles` (
  `id` VARCHAR(191) PRIMARY KEY,
  `account_id` VARCHAR(191) NOT NULL,
  `zone_id` BIGINT NOT NULL DEFAULT 1,
  `name` VARCHAR(191) NOT NULL,
  `occupation` VARCHAR(191) NOT NULL DEFAULT '',
  `sex` VARCHAR(191) NOT NULL DEFAULT '',
  `level` BIGINT NOT NULL DEFAULT 1,
  `kills` BIGINT NOT NULL DEFAULT 0,
  `data` LONGTEXT NOT NULL,
  `revision` BIGINT NOT NULL DEFAULT 1,
  `corrupted` BIGINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  KEY `idx_roles_account` (`account_id`),
  KEY `idx_roles_zone` (`zone_id`),
  UNIQUE KEY `idx_roles_account_zone_name` (`account_id`, `zone_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `admins` (
  `id` VARCHAR(191) PRIMARY KEY,
  `username` VARCHAR(191) NOT NULL,
  `password` LONGTEXT NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'active',
  `role` LONGTEXT NOT NULL,
  `token_version` BIGINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  `last_login_at` BIGINT,
  `last_zone_id` BIGINT,
  UNIQUE KEY `uq_admins_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` VARCHAR(191) PRIMARY KEY,
  `actor_id` VARCHAR(191),
  `actor_name` VARCHAR(191),
  `actor_role` LONGTEXT,
  `action` LONGTEXT NOT NULL,
  `target_type` VARCHAR(191),
  `target_id` VARCHAR(191),
  `detail` LONGTEXT,
  `ip` LONGTEXT,
  `method` LONGTEXT,
  `path` VARCHAR(191),
  `zone_id` BIGINT,
  `status_code` BIGINT,
  `success` BIGINT NOT NULL DEFAULT 1,
  `error_code` BIGINT,
  `error_message` LONGTEXT,
  `created_at` BIGINT NOT NULL,
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_actor` (`actor_id`),
  KEY `idx_audit_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `event_logs` (
  `id` VARCHAR(191) PRIMARY KEY,
  `type` VARCHAR(191) NOT NULL,
  `account_id` VARCHAR(191),
  `role_id` VARCHAR(191),
  `role_name` VARCHAR(191),
  `zone_id` BIGINT,
  `map_id` VARCHAR(191),
  `target` LONGTEXT,
  `amount` BIGINT,
  `detail` LONGTEXT,
  `ip` LONGTEXT,
  `success` BIGINT NOT NULL DEFAULT 1,
  `created_at` BIGINT NOT NULL,
  KEY `idx_event_created` (`created_at`),
  KEY `idx_event_role` (`role_id`, `created_at`),
  KEY `idx_event_type` (`type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` VARCHAR(191) PRIMARY KEY,
  `title` VARCHAR(191) NOT NULL,
  `content` LONGTEXT NOT NULL,
  `level` LONGTEXT NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `starts_at` BIGINT,
  `ends_at` BIGINT,
  `zone_id` BIGINT,
  `created_by` LONGTEXT,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  KEY `idx_announcements_window` (`enabled`, `starts_at`, `ends_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mail_queue` (
  `id` VARCHAR(191) PRIMARY KEY,
  `to_email` VARCHAR(191) NOT NULL,
  `account_id` VARCHAR(191),
  `template_key` VARCHAR(191) NOT NULL,
  `subject` LONGTEXT NOT NULL,
  `body` LONGTEXT NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'pending',
  `attempts` BIGINT NOT NULL DEFAULT 0,
  `next_retry_at` BIGINT,
  `last_error` LONGTEXT,
  `created_by` LONGTEXT,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  `sent_at` BIGINT,
  KEY `idx_mail_queue_due` (`status`, `next_retry_at`),
  KEY `idx_mail_queue_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `world_monsters` (
  `instance_id` VARCHAR(191) PRIMARY KEY,
  `map_id` VARCHAR(191) NOT NULL,
  `zone_id` BIGINT NOT NULL DEFAULT 1,
  `slot` VARCHAR(191) NOT NULL DEFAULT '0',
  `monster_key` VARCHAR(191) NOT NULL,
  `area_id` BIGINT,
  `x` DOUBLE NOT NULL,
  `y` DOUBLE NOT NULL,
  `hp` DOUBLE NOT NULL,
  `max_hp` DOUBLE NOT NULL,
  `alive` BIGINT NOT NULL DEFAULT 1,
  `killed_at` BIGINT,
  `respawn_at` BIGINT,
  `updated_at` BIGINT NOT NULL,
  KEY `idx_world_monsters_map` (`map_id`),
  KEY `idx_world_monsters_zone` (`zone_id`, `map_id`),
  KEY `idx_world_monsters_room` (`zone_id`, `map_id`, `slot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `world_reload_requests` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `slot` VARCHAR(191) NOT NULL DEFAULT '0',
  `mode` VARCHAR(191) NOT NULL,
  `requested_by` LONGTEXT NOT NULL,
  `requested_at` BIGINT NOT NULL,
  `force_at` BIGINT NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'pending',
  `done_at` BIGINT,
  `detail` LONGTEXT,
  KEY `idx_world_reload_pending` (`status`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_instances` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `slot` VARCHAR(191) NOT NULL,
  `origin_map_id` VARCHAR(191) NOT NULL,
  `owner_role_ids` LONGTEXT NOT NULL,
  `max_players` BIGINT NOT NULL,
  `ttl_ms` BIGINT NOT NULL,
  `created_at` BIGINT NOT NULL,
  `expires_at` BIGINT NOT NULL,
  `started_at` BIGINT,
  `closed_at` BIGINT,
  `close_reason` LONGTEXT,
  `created_by` LONGTEXT,
  UNIQUE KEY `idx_map_instances_slot` (`zone_id`, `map_id`, `slot`),
  KEY `idx_map_instances_open` (`closed_at`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_monitor_state` (
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `slot` VARCHAR(191) NOT NULL DEFAULT '0',
  `payload` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  PRIMARY KEY (zone_id, map_id, slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_monitor_events` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `at` BIGINT NOT NULL,
  `kind` VARCHAR(191) NOT NULL,
  `payload` LONGTEXT NOT NULL,
  KEY `idx_map_monitor_events_map` (`zone_id`, `map_id`, `id`),
  KEY `idx_map_monitor_events_at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `world_drops` (
  `drop_id` VARCHAR(191) PRIMARY KEY,
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `good_id` VARCHAR(191) NOT NULL,
  `count` BIGINT NOT NULL,
  `bound` TINYINT(1) NOT NULL DEFAULT 0,
  `x` DOUBLE NOT NULL,
  `y` DOUBLE NOT NULL,
  `owner_account_id` VARCHAR(191) NOT NULL,
  `owner_role_id` VARCHAR(191) NOT NULL,
  `owner_name` VARCHAR(191) NOT NULL,
  `party_id` VARCHAR(191),
  `monster_key` VARCHAR(191) NOT NULL,
  `monster_label` VARCHAR(191),
  `monster_instance_id` VARCHAR(191) NOT NULL,
  `origin_role` LONGTEXT,
  `origin_at` BIGINT,
  `created_at` BIGINT NOT NULL,
  `expire_at` BIGINT NOT NULL,
  `protect_until` BIGINT NOT NULL,
  KEY `idx_world_drops_map` (`zone_id`, `map_id`, `created_at`),
  KEY `idx_world_drops_expire` (`expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `drop_records` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `drop_id` VARCHAR(191) NOT NULL,
  `zone_id` BIGINT NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `good_id` VARCHAR(191) NOT NULL,
  `good_type` VARCHAR(191),
  `good_label` VARCHAR(191),
  `count` BIGINT NOT NULL,
  `bound` TINYINT(1) NOT NULL DEFAULT 0,
  `monster_key` VARCHAR(191) NOT NULL,
  `monster_label` VARCHAR(191),
  `monster_instance_id` VARCHAR(191) NOT NULL,
  `owner_account_id` VARCHAR(191) NOT NULL,
  `owner_role_id` VARCHAR(191) NOT NULL,
  `owner_name` VARCHAR(191) NOT NULL,
  `result` VARCHAR(191) NOT NULL,
  `reason` LONGTEXT,
  `picked_account_id` VARCHAR(191),
  `picked_role_id` VARCHAR(191),
  `picked_name` VARCHAR(191),
  `created_at` BIGINT NOT NULL,
  `resolved_at` BIGINT NOT NULL,
  `lived_ms` BIGINT NOT NULL,
  KEY `idx_drop_records_time` (`created_at`),
  KEY `idx_drop_records_map` (`zone_id`, `map_id`, `created_at`),
  KEY `idx_drop_records_owner` (`owner_name`, `created_at`),
  KEY `idx_drop_records_result` (`result`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `drop_clear_requests` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `zone_id` VARCHAR(191) NOT NULL,
  `map_id` VARCHAR(191) NOT NULL,
  `requested_at` BIGINT NOT NULL,
  `done_at` BIGINT,
  `cleared` BIGINT NOT NULL DEFAULT 0,
  KEY `idx_drop_clear_pending` (`done_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_positions` (
  `role_id` VARCHAR(191) PRIMARY KEY,
  `map_id` VARCHAR(191) NOT NULL,
  `x` DOUBLE NOT NULL,
  `y` DOUBLE NOT NULL,
  `updated_at` BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_spawn_areas` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `map_id` VARCHAR(191) NOT NULL,
  `name` VARCHAR(191) NOT NULL,
  `monster_key` VARCHAR(191) NOT NULL,
  `min` BIGINT NOT NULL DEFAULT 0,
  `max` BIGINT NOT NULL DEFAULT 0,
  `cx` DOUBLE NOT NULL,
  `cy` DOUBLE NOT NULL,
  `w` DOUBLE NOT NULL,
  `h` DOUBLE NOT NULL,
  `density_peak` DOUBLE,
  `density_off` DOUBLE,
  `peak_hours` LONGTEXT,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY `idx_map_spawn_areas_natural` (`map_id`, `name`),
  KEY `idx_map_spawn_areas_map` (`map_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_npcs` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `map_id` VARCHAR(191) NOT NULL,
  `npc_id` VARCHAR(191) NOT NULL,
  `cx` DOUBLE NOT NULL,
  `cy` DOUBLE NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY `idx_map_npcs_natural` (`map_id`, `npc_id`),
  KEY `idx_map_npcs_map` (`map_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_collisions` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `map_id` VARCHAR(191) NOT NULL,
  `points` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  KEY `idx_map_collisions_map` (`map_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `maps` (
  `map_id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `type` VARCHAR(191) NOT NULL DEFAULT '0',
  `level` BIGINT NOT NULL DEFAULT 0,
  `grid_cols` BIGINT NOT NULL DEFAULT 0,
  `grid_rows` BIGINT NOT NULL DEFAULT 0,
  `tile_width` BIGINT NOT NULL DEFAULT 128,
  `tile_height` BIGINT NOT NULL DEFAULT 128,
  `pixel_width` BIGINT NOT NULL DEFAULT 0,
  `pixel_height` BIGINT NOT NULL DEFAULT 0,
  `content` LONGTEXT NOT NULL,
  `revive_cx` DOUBLE,
  `revive_cy` DOUBLE,
  `updated_by` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `map_rules` (
  `map_id` VARCHAR(191) PRIMARY KEY,
  `exp_rate` DOUBLE NOT NULL DEFAULT 1.0,
  `drop_rate` DOUBLE NOT NULL DEFAULT 1.0,
  `money_rate` DOUBLE NOT NULL DEFAULT 1.0,
  `allow_pk` BIGINT NOT NULL DEFAULT 0,
  `allow_auto_battle` BIGINT NOT NULL DEFAULT 1,
  `allow_recall` BIGINT NOT NULL DEFAULT 1,
  `allow_drop` BIGINT NOT NULL DEFAULT 1,
  `max_players_per_room` BIGINT NOT NULL DEFAULT 30,
  `max_channels` BIGINT NOT NULL DEFAULT 1,
  `transfer_cost_money` BIGINT NOT NULL DEFAULT 0,
  `transfer_cooldown_ms` BIGINT NOT NULL DEFAULT 0,
  `deny_transfer_in_combat` BIGINT NOT NULL DEFAULT 0,
  `respawn_ms_override` BIGINT,
  `simulate_when_empty` TINYINT(1) NOT NULL DEFAULT 0,
  `updated_by` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `ui_effects` (
  `effect_key` VARCHAR(191) PRIMARY KEY,
  `offset_x` BIGINT NOT NULL DEFAULT 0,
  `offset_y` BIGINT NOT NULL DEFAULT 0,
  `scale_x` DOUBLE NOT NULL DEFAULT 1,
  `scale_y` DOUBLE NOT NULL DEFAULT 1,
  `rotate` BIGINT NOT NULL DEFAULT 0,
  `duration_ms` BIGINT NOT NULL DEFAULT 1000,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `audio_settings` (
  `audio_key` VARCHAR(191) PRIMARY KEY,
  `file_path` VARCHAR(191) NOT NULL DEFAULT '',
  `volume` BIGINT NOT NULL DEFAULT 100,
  `loop` TINYINT(1) NOT NULL DEFAULT 0,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `zones` (
  `id` BIGINT PRIMARY KEY AUTO_INCREMENT,
  `name` VARCHAR(191) NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'open',
  `sort` BIGINT NOT NULL DEFAULT 0,
  `opened_at` BIGINT NOT NULL DEFAULT 0,
  `recommended` TINYINT(1) NOT NULL DEFAULT 0,
  `note` VARCHAR(191),
  `merged_into` BIGINT,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  UNIQUE KEY `uq_zones_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `world_meta` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `epoch` BIGINT NOT NULL DEFAULT 0,
  `coord_origin` LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equip_aligns` (
  `id` VARCHAR(191) PRIMARY KEY,
  `out_scale` DOUBLE NOT NULL DEFAULT 1,
  `out_positions` LONGTEXT NOT NULL,
  `out_manual` BIGINT NOT NULL DEFAULT 0,
  `updated_by` LONGTEXT,
  `updated_at` BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equip_in_aligns` (
  `id` VARCHAR(191) PRIMARY KEY,
  `in_scale_x` DOUBLE NOT NULL DEFAULT 1,
  `in_scale_y` DOUBLE NOT NULL DEFAULT 1,
  `in_x` DOUBLE NOT NULL DEFAULT 0,
  `in_y` DOUBLE NOT NULL DEFAULT 0,
  `in_manual` BIGINT NOT NULL DEFAULT 0,
  `updated_by` LONGTEXT,
  `updated_at` BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `titles` (
  `level` BIGINT PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `animation` LONGTEXT NOT NULL,
  `animation_frame_rate` BIGINT NOT NULL DEFAULT 10,
  `bind_gold` BIGINT NOT NULL DEFAULT 0,
  `acquire_channel` VARCHAR(191) NOT NULL DEFAULT 'unavailable',
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `upgrade_order` BIGINT,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY `idx_titles_upgrade_order` (`upgrade_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `souls` (
  `level` BIGINT PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `animation` LONGTEXT NOT NULL,
  `animation_frame_rate` BIGINT NOT NULL DEFAULT 10,
  `bind_gold` BIGINT NOT NULL DEFAULT 0,
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `upgrade_order` BIGINT,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY `idx_souls_upgrade_order` (`upgrade_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_level_curves` (
  `curve` VARCHAR(191) NOT NULL,
  `seq` BIGINT NOT NULL,
  `from_level` BIGINT NOT NULL,
  `to_level` BIGINT NOT NULL,
  `start_value` BIGINT NOT NULL DEFAULT 0,
  `per_level` BIGINT NOT NULL DEFAULT 0,
  `accel` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (curve, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equipment_variants` (
  `id` VARCHAR(191) PRIMARY KEY,
  `base_id` VARCHAR(191) NOT NULL,
  `prefix` BIGINT NOT NULL DEFAULT 0,
  `suffix` BIGINT NOT NULL DEFAULT 0,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `level` BIGINT NOT NULL DEFAULT 1,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  KEY `idx_equipment_variants_base` (`base_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `growth_scalars` (
  `key` VARCHAR(191) PRIMARY KEY,
  `value` DOUBLE NOT NULL,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `ranks` (
  `level` BIGINT PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL,
  `tier` LONGTEXT NOT NULL,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `bind_gold` BIGINT NOT NULL DEFAULT 0,
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equipments` (
  `id` VARCHAR(191) PRIMARY KEY,
  `slot` VARCHAR(191) NOT NULL,
  `level` BIGINT NOT NULL DEFAULT 1,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `occupation` VARCHAR(191) NOT NULL DEFAULT '4',
  `sex` VARCHAR(191) NOT NULL DEFAULT '3',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `in_atlas` LONGTEXT NOT NULL,
  `out_atlas` LONGTEXT NOT NULL,
  `tags` LONGTEXT NOT NULL,
  `in_pos_x` DOUBLE NOT NULL DEFAULT 0,
  `in_pos_y` DOUBLE NOT NULL DEFAULT 0,
  `in_scale_x` DOUBLE NOT NULL DEFAULT 1,
  `in_scale_y` DOUBLE NOT NULL DEFAULT 1,
  `in_rotate` DOUBLE NOT NULL DEFAULT 0,
  `out_scale` DOUBLE NOT NULL DEFAULT 1,
  `out_positions` LONGTEXT NOT NULL,
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_on_drop` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equipment_slots` (
  `key` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `image_src` VARCHAR(191) NOT NULL DEFAULT '',
  `position` LONGTEXT NOT NULL,
  `sort_order` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equipment_meta` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `prefix_rates` LONGTEXT NOT NULL,
  `suffix_rates` LONGTEXT NOT NULL,
  `prefix_labels` LONGTEXT NOT NULL,
  `suffix_labels` LONGTEXT NOT NULL,
  `prefix_colors` LONGTEXT NOT NULL,
  `suffix_colors` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `drugs` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `level` BIGINT NOT NULL DEFAULT 1,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `max_stack` BIGINT NOT NULL DEFAULT 99,
  `cooldown` BIGINT NOT NULL DEFAULT 0,
  `effect_hp` BIGINT NOT NULL DEFAULT 0,
  `effect_mp` BIGINT NOT NULL DEFAULT 0,
  `effect_hp_percent` BIGINT NOT NULL DEFAULT 0,
  `effect_mp_percent` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_on_drop` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `items` (
  `id` VARCHAR(191) PRIMARY KEY,
  `type` VARCHAR(191) NOT NULL DEFAULT 'material',
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `level` BIGINT NOT NULL DEFAULT 1,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `max_stack` BIGINT NOT NULL DEFAULT 99,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_on_drop` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `money_items` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `currency` LONGTEXT NOT NULL,
  `amount` BIGINT NOT NULL DEFAULT 0,
  `max_stack` BIGINT NOT NULL DEFAULT 999,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_on_drop` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `level_scrolls` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `min_level` BIGINT NOT NULL DEFAULT 1,
  `max_level` BIGINT NOT NULL DEFAULT 1,
  `max_stack` BIGINT NOT NULL DEFAULT 999,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_on_drop` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `monsters` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `tier` LONGTEXT NOT NULL,
  `level` BIGINT NOT NULL DEFAULT 1,
  `max_hp` BIGINT NOT NULL DEFAULT 1,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `monster_presentation` (
  `id` VARCHAR(191) PRIMARY KEY,
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `out` LONGTEXT NOT NULL,
  `out_offset_x` BIGINT NOT NULL DEFAULT 0,
  `out_offset_y` BIGINT NOT NULL DEFAULT 0,
  `content_width` BIGINT NOT NULL DEFAULT 0,
  `content_height` BIGINT NOT NULL DEFAULT 0,
  `move_speed` DOUBLE NOT NULL DEFAULT 0,
  `aggressive` BIGINT NOT NULL DEFAULT 0,
  `detect_range` BIGINT NOT NULL DEFAULT 0,
  `speed_rate` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `npcs` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `dialog` LONGTEXT NOT NULL,
  `src` VARCHAR(191) NOT NULL DEFAULT '',
  `scale_x` DOUBLE NOT NULL DEFAULT 1,
  `scale_y` DOUBLE NOT NULL DEFAULT 1,
  `pos_x` DOUBLE NOT NULL DEFAULT 0,
  `pos_y` DOUBLE NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mall_categories` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `sort_order` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mall_goods` (
  `id` VARCHAR(191) PRIMARY KEY,
  `category_id` VARCHAR(191) NOT NULL,
  `price` BIGINT NOT NULL DEFAULT 0,
  `required_level` BIGINT NOT NULL DEFAULT 0,
  `daily_limit` BIGINT NOT NULL DEFAULT 0,
  `stock` BIGINT NOT NULL DEFAULT -1,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mall_sales` (
  `role_id` VARCHAR(191) NOT NULL,
  `good_id` VARCHAR(191) NOT NULL,
  `day` BIGINT NOT NULL,
  `count` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, good_id, day),
  KEY `idx_mall_sales_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mall_stock` (
  `good_id` VARCHAR(191) PRIMARY KEY,
  `sold` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `fashions` (
  `id` VARCHAR(191) PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `in_res` LONGTEXT NOT NULL,
  `out_res` LONGTEXT NOT NULL,
  `sell_price` BIGINT NOT NULL DEFAULT 0,
  `acquire_channel` VARCHAR(191) NOT NULL DEFAULT 'unavailable',
  `max_hp` BIGINT NOT NULL DEFAULT 0,
  `hp_recover` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_min` BIGINT NOT NULL DEFAULT 0,
  `physical_attack_max` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_min` BIGINT NOT NULL DEFAULT 0,
  `magic_attack_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_attack_max` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_min` BIGINT NOT NULL DEFAULT 0,
  `physical_defense_max` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_min` BIGINT NOT NULL DEFAULT 0,
  `magic_defense_max` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_min` BIGINT NOT NULL DEFAULT 0,
  `taoist_defense_max` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `drop_tables` (
  `id` VARCHAR(191) PRIMARY KEY,
  `picks` LONGTEXT NOT NULL,
  `entries` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `monster_drops` (
  `monster_key` VARCHAR(191) PRIMARY KEY,
  `source` LONGTEXT NOT NULL,
  `table_id` VARCHAR(191),
  `picks` LONGTEXT,
  `entries` LONGTEXT,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `bind_drops` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `skills` (
  `id` VARCHAR(191) PRIMARY KEY,
  `owner` LONGTEXT NOT NULL,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `category` LONGTEXT NOT NULL,
  `target_type` VARCHAR(191) NOT NULL DEFAULT 'single',
  `action` LONGTEXT NOT NULL,
  `effect` LONGTEXT NOT NULL,
  `effect_on_self` BIGINT NOT NULL DEFAULT 0,
  `cooldown` DOUBLE NOT NULL DEFAULT 1,
  `mp_cost` BIGINT NOT NULL DEFAULT 0,
  `distance` DOUBLE NOT NULL DEFAULT 0,
  `level_req` BIGINT NOT NULL DEFAULT 1,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `damage_coefficients` LONGTEXT NOT NULL,
  `status_id` VARCHAR(191) NOT NULL DEFAULT '',
  `cast_lock_ms` BIGINT NOT NULL DEFAULT 0,
  `require_target` BIGINT NOT NULL DEFAULT 1,
  `can_auto` BIGINT NOT NULL DEFAULT 0,
  `occupation` VARCHAR(191) NOT NULL DEFAULT '4',
  `push_distance` DOUBLE NOT NULL DEFAULT 0,
  `push_chance` DOUBLE NOT NULL DEFAULT 1,
  `crit_rate` DOUBLE NOT NULL DEFAULT 0,
  `crit_damage` DOUBLE NOT NULL DEFAULT 0,
  `def_ignore` DOUBLE NOT NULL DEFAULT 0,
  `second_hit_ratio` DOUBLE NOT NULL DEFAULT 0,
  `pull_distance` DOUBLE NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `behavior` LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `statuses` (
  `id` VARCHAR(191) PRIMARY KEY,
  `owner` LONGTEXT NOT NULL,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `icon` VARCHAR(191) NOT NULL DEFAULT '',
  `duration` DOUBLE NOT NULL DEFAULT 0,
  `source` LONGTEXT NOT NULL,
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `effect` LONGTEXT NOT NULL,
  `effect_hold_last` BIGINT NOT NULL DEFAULT 0,
  `combat` LONGTEXT NOT NULL,
  `kind` VARCHAR(191) NOT NULL DEFAULT 'buff',
  `max_stacks` BIGINT NOT NULL DEFAULT 1,
  `tick_ms` BIGINT NOT NULL DEFAULT 0,
  `tick_effect` LONGTEXT NOT NULL,
  `control_flags` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `monster_skills` (
  `monster_key` VARCHAR(191) NOT NULL,
  `skill_id` VARCHAR(191) NOT NULL,
  `priority` BIGINT NOT NULL DEFAULT 0,
  `cooldown` DOUBLE,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (monster_key, skill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `guilds` (
  `id` VARCHAR(191) PRIMARY KEY,
  `zone_id` BIGINT NOT NULL DEFAULT 1,
  `name` VARCHAR(191) NOT NULL,
  `notice` LONGTEXT NOT NULL,
  `leader_id` VARCHAR(191) NOT NULL,
  `level` BIGINT NOT NULL DEFAULT 1,
  `funds` BIGINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  UNIQUE KEY `uq_guilds_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `guild_members` (
  `guild_id` VARCHAR(191) NOT NULL,
  `role_id` VARCHAR(191) NOT NULL,
  `rank` LONGTEXT NOT NULL,
  `joined_at` BIGINT NOT NULL,
  PRIMARY KEY (guild_id, role_id),
  UNIQUE KEY `idx_guild_members_role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `guild_applications` (
  `guild_id` VARCHAR(191) NOT NULL,
  `role_id` VARCHAR(191) NOT NULL,
  `message` LONGTEXT NOT NULL,
  `created_at` BIGINT NOT NULL,
  PRIMARY KEY (guild_id, role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_friends` (
  `role_id` VARCHAR(191) NOT NULL,
  `friend_id` VARCHAR(191) NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'pending',
  `requested_by` LONGTEXT NOT NULL,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  PRIMARY KEY (role_id, friend_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_enemies` (
  `role_id` VARCHAR(191) NOT NULL,
  `enemy_id` VARCHAR(191) NOT NULL,
  `created_at` BIGINT NOT NULL,
  PRIMARY KEY (role_id, enemy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_blocks` (
  `role_id` VARCHAR(191) NOT NULL,
  `blocked_role_id` VARCHAR(191) NOT NULL,
  `created_at` BIGINT NOT NULL,
  PRIMARY KEY (role_id, blocked_role_id),
  KEY `idx_role_blocks_blocked` (`blocked_role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_reports` (
  `id` VARCHAR(191) PRIMARY KEY,
  `role_id` VARCHAR(191) NOT NULL,
  `target_role_id` VARCHAR(191) NOT NULL,
  `category` LONGTEXT NOT NULL,
  `reason` LONGTEXT NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'pending',
  `created_at` BIGINT NOT NULL,
  KEY `idx_role_reports_created` (`created_at`),
  KEY `idx_role_reports_pair` (`role_id`, `target_role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `parties` (
  `id` VARCHAR(191) PRIMARY KEY,
  `leader_role_id` VARCHAR(191) NOT NULL,
  `created_at` BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `party_members` (
  `party_id` VARCHAR(191) NOT NULL,
  `role_id` VARCHAR(191) NOT NULL,
  `joined_at` BIGINT NOT NULL,
  PRIMARY KEY (party_id, role_id),
  UNIQUE KEY `uq_party_members_role_id` (`role_id`),
  KEY `idx_party_members_party` (`party_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `quests` (
  `id` VARCHAR(191) PRIMARY KEY,
  `kind` VARCHAR(191) NOT NULL DEFAULT 'main',
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `prev_quest_id` VARCHAR(191) NOT NULL DEFAULT '',
  `min_level` BIGINT NOT NULL DEFAULT 1,
  `npc_id` VARCHAR(191) NOT NULL DEFAULT '',
  `objective_type` VARCHAR(191) NOT NULL DEFAULT 'kill',
  `objective_target` LONGTEXT NOT NULL,
  `objective_count` BIGINT NOT NULL DEFAULT 1,
  `reward_bind_gold` BIGINT NOT NULL DEFAULT 0,
  `reward_exp` BIGINT NOT NULL DEFAULT 0,
  `reward_items` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `quest_progress` (
  `role_id` VARCHAR(191) NOT NULL,
  `quest_id` VARCHAR(191) NOT NULL,
  `status` VARCHAR(191) NOT NULL DEFAULT 'accepted',
  `progress` BIGINT NOT NULL DEFAULT 0,
  `claimed_at` BIGINT,
  `reset_day` BIGINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  PRIMARY KEY (role_id, quest_id),
  KEY `idx_quest_progress_quest` (`quest_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `achievements` (
  `id` VARCHAR(191) PRIMARY KEY,
  `category` LONGTEXT NOT NULL,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `description` VARCHAR(191) NOT NULL DEFAULT '',
  `condition_type` VARCHAR(191) NOT NULL DEFAULT 'kill',
  `condition_target` LONGTEXT NOT NULL,
  `condition_count` BIGINT NOT NULL DEFAULT 1,
  `reward_bind_gold` BIGINT NOT NULL DEFAULT 0,
  `reward_exp` BIGINT NOT NULL DEFAULT 0,
  `reward_items` LONGTEXT NOT NULL,
  `sort_order` BIGINT NOT NULL DEFAULT 0,
  `hidden` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_achievements` (
  `role_id` VARCHAR(191) NOT NULL,
  `achievement_id` VARCHAR(191) NOT NULL,
  `progress` BIGINT NOT NULL DEFAULT 0,
  `achieved_at` BIGINT,
  `claimed_at` BIGINT,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, achievement_id),
  KEY `idx_role_achievements_achievement` (`achievement_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_mails` (
  `id` VARCHAR(191) PRIMARY KEY,
  `role_id` VARCHAR(191) NOT NULL,
  `channel` VARCHAR(191) NOT NULL DEFAULT 'system',
  `kind` VARCHAR(191) NOT NULL DEFAULT 'system',
  `title` VARCHAR(191) NOT NULL DEFAULT '',
  `body` LONGTEXT NOT NULL,
  `bind_gold` BIGINT NOT NULL DEFAULT 0,
  `exp` BIGINT NOT NULL DEFAULT 0,
  `attachments` LONGTEXT NOT NULL,
  `read_at` BIGINT,
  `claimed_at` BIGINT,
  `expires_at` BIGINT,
  `auto_claimed_at` BIGINT NOT NULL DEFAULT 0,
  `auto_attempts` BIGINT NOT NULL DEFAULT 0,
  `created_at` BIGINT NOT NULL DEFAULT 0,
  `batch_id` VARCHAR(191),
  KEY `idx_role_mails_box` (`role_id`, `created_at`),
  KEY `idx_role_mails_unclaimed` (`role_id`, `claimed_at`),
  KEY `idx_role_mails_auto` (`expires_at`),
  KEY `idx_role_mails_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `mail_broadcasts` (
  `id` VARCHAR(191) PRIMARY KEY,
  `channel` VARCHAR(191) NOT NULL,
  `kind` VARCHAR(191) NOT NULL DEFAULT 'admin-broadcast',
  `title` VARCHAR(191) NOT NULL DEFAULT '',
  `body` LONGTEXT NOT NULL,
  `bind_gold` BIGINT NOT NULL DEFAULT 0,
  `exp` BIGINT NOT NULL DEFAULT 0,
  `attachments` LONGTEXT NOT NULL,
  `filter` LONGTEXT NOT NULL,
  `target_count` BIGINT NOT NULL DEFAULT 0,
  `sent_count` BIGINT NOT NULL DEFAULT 0,
  `operator_id` VARCHAR(191) NOT NULL DEFAULT '',
  `operator_name` VARCHAR(191) NOT NULL DEFAULT '',
  `created_at` BIGINT NOT NULL DEFAULT 0,
  `finished_at` BIGINT,
  KEY `idx_mail_broadcasts_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `runtime_params` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `drop_params` LONGTEXT NOT NULL,
  `auto_battle` LONGTEXT NOT NULL,
  `guild_rules` LONGTEXT NOT NULL,
  `monster_ai` LONGTEXT NOT NULL,
  `movement` LONGTEXT NOT NULL,
  `cast_range` LONGTEXT NOT NULL,
  `aoi` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `combat_weights` (
  `key` VARCHAR(191) PRIMARY KEY,
  `weight` DOUBLE NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `guide_settings` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `steps` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `equipment_appearance` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `borders` LONGTEXT NOT NULL,
  `backgrounds` LONGTEXT NOT NULL,
  `custom_borders` LONGTEXT NOT NULL,
  `custom_backgrounds` LONGTEXT NOT NULL,
  `border_items` LONGTEXT NOT NULL,
  `background_items` LONGTEXT NOT NULL,
  `updated_at` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `role_status` (
  `role_id` VARCHAR(191) NOT NULL,
  `status_id` VARCHAR(191) NOT NULL,
  `stacks` BIGINT NOT NULL DEFAULT 1,
  `expire_at` BIGINT NOT NULL,
  `source_skill` LONGTEXT NOT NULL,
  `ticked_at` BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, status_id),
  KEY `idx_role_status_expire` (`expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `zone_world_meta` (
  `zone_id` BIGINT PRIMARY KEY,
  `epoch` BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `config_version` (
  `id` BIGINT PRIMARY KEY CHECK (id = 1),
  `version` BIGINT NOT NULL DEFAULT 0,
  `updated_at` BIGINT NOT NULL DEFAULT 0,
  `updated_by` LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `config_revisions` (
  `version` BIGINT PRIMARY KEY,
  `label` VARCHAR(191) NOT NULL DEFAULT '',
  `payload` LONGTEXT NOT NULL,
  `byte_size` BIGINT NOT NULL DEFAULT 0,
  `table_count` BIGINT NOT NULL DEFAULT 0,
  `row_count` BIGINT NOT NULL DEFAULT 0,
  `created_by` LONGTEXT NOT NULL,
  `created_at` BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `config_meta` (
  `key` VARCHAR(191) PRIMARY KEY,
  `value` LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 剥掉默认值的列：
--   admins.role, announcements.level, map_instances.owner_role_ids, maps.content, maps.updated_by, map_rules.updated_by, ui_effects.updated_by, audio_settings.updated_by, world_meta.coord_origin, titles.animation, souls.animation, ranks.tier, equipments.in_atlas, equipments.out_atlas, equipments.tags, equipments.out_positions, equipment_slots.position, equipment_meta.prefix_rates, equipment_meta.suffix_rates, equipment_meta.prefix_labels, equipment_meta.suffix_labels, equipment_meta.prefix_colors, equipment_meta.suffix_colors, money_items.currency, monsters.tier, monster_presentation.out, monster_presentation.speed_rate, npcs.dialog, fashions.in_res, fashions.out_res, drop_tables.picks, drop_tables.entries, monster_drops.source, skills.owner, skills.category, skills.action, skills.effect, skills.damage_coefficients, skills.behavior, statuses.owner, statuses.source, statuses.effect, statuses.combat, statuses.tick_effect, statuses.control_flags, guilds.notice, guild_members.rank, guild_applications.message, role_reports.category, role_reports.reason, quests.objective_target, quests.reward_items, achievements.category, achievements.condition_target, achievements.reward_items, role_mails.body, role_mails.attachments, mail_broadcasts.body, mail_broadcasts.attachments, mail_broadcasts.filter, runtime_params.drop_params, runtime_params.auto_battle, runtime_params.guild_rules, runtime_params.monster_ai, runtime_params.movement, runtime_params.cast_range, runtime_params.aoi, guide_settings.steps, equipment_appearance.borders, equipment_appearance.backgrounds, equipment_appearance.custom_borders, equipment_appearance.custom_backgrounds, equipment_appearance.border_items, equipment_appearance.background_items, role_status.source_skill, config_version.updated_by, config_revisions.created_by, config_meta.value
-- partial index 降级为普通索引：
--   idx_accounts_email ON accounts WHERE email IS NOT NULL
--   idx_titles_upgrade_order ON titles WHERE upgrade_order IS NOT NULL
--   idx_souls_upgrade_order ON souls WHERE upgrade_order IS NOT NULL
--   idx_role_mails_auto ON role_mails WHERE claimed_at IS NULL
--   idx_role_mails_batch ON role_mails WHERE batch_id IS NOT NULL")

SET FOREIGN_KEY_CHECKS = 1;
