-- ============================================================================
-- AegisGuard Telegram Group & Channel Helper Bot - MySQL 8.0+ / MariaDB Schema
-- Charset: utf8mb4 / utf8mb4_unicode_ci (Full Arabic, CJK, Cyrillic, Korean, Emoji)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `chats` (
  `chat_id` BIGINT NOT NULL,
  `type` ENUM('private', 'group', 'supergroup', 'channel') NOT NULL DEFAULT 'supergroup',
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `username` VARCHAR(128) NULL DEFAULT NULL,
  `language` VARCHAR(10) NOT NULL DEFAULT 'en',
  `linked_channel_id` BIGINT NULL DEFAULT NULL,
  `log_channel_id` BIGINT NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `bot_is_admin` TINYINT(1) NOT NULL DEFAULT 0,
  `member_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `rules_text` TEXT NULL,
  `about_text` TEXT NULL,
  `invite_link` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`),
  KEY `idx_chats_username` (`username`),
  KEY `idx_chats_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stores all ~300 modular feature toggles & numeric/string configs per chat in JSON + indexed core flags
CREATE TABLE IF NOT EXISTS `chat_settings` (
  `chat_id` BIGINT NOT NULL,
  `features_json` JSON NOT NULL,
  `warn_limit` TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `warn_mode` ENUM('ban', 'kick', 'mute', 'tmute', 'tban', 'softban') NOT NULL DEFAULT 'mute',
  `warn_duration_sec` INT UNSIGNED NOT NULL DEFAULT 3600,
  `flood_limit` TINYINT UNSIGNED NOT NULL DEFAULT 5,
  `flood_window_sec` TINYINT UNSIGNED NOT NULL DEFAULT 5,
  `flood_mode` ENUM('mute', 'tmute', 'ban', 'tban', 'kick', 'warn') NOT NULL DEFAULT 'tmute',
  `flood_duration_sec` INT UNSIGNED NOT NULL DEFAULT 600,
  `captcha_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `captcha_mode` ENUM('button', 'math', 'emoji', 'rules', 'quiz', 'join_request') NOT NULL DEFAULT 'button',
  `captcha_timeout_sec` INT UNSIGNED NOT NULL DEFAULT 120,
  `captcha_fail_action` ENUM('kick', 'ban', 'mute') NOT NULL DEFAULT 'kick',
  `antiraid_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `antiraid_threshold` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  `antiraid_window_sec` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  `antiraid_duration_sec` INT UNSIGNED NOT NULL DEFAULT 1800,
  `night_mode_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `night_start_hour` TINYINT UNSIGNED NOT NULL DEFAULT 23,
  `night_end_hour` TINYINT UNSIGNED NOT NULL DEFAULT 7,
  `night_timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC',
  `slow_mode_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
  `max_message_length` INT UNSIGNED NOT NULL DEFAULT 4096,
  `min_account_age_days` INT UNSIGNED NOT NULL DEFAULT 0,
  `clean_service_messages` TINYINT(1) NOT NULL DEFAULT 1,
  `clean_commands` TINYINT(1) NOT NULL DEFAULT 0,
  `delete_bot_replies_sec` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`),
  CONSTRAINT `fk_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Granular 40+ content/action locks per chat
CREATE TABLE IF NOT EXISTS `chat_locks` (
  `chat_id` BIGINT NOT NULL,
  `lock_key` VARCHAR(64) NOT NULL,
  `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
  `action_mode` ENUM('delete', 'warn', 'mute', 'kick', 'ban') NOT NULL DEFAULT 'delete',
  `updated_by` BIGINT NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`, `lock_key`),
  CONSTRAINT `fk_locks_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Whitelisted domains, channels, bots, and command permissions
CREATE TABLE IF NOT EXISTS `chat_allowlist` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `allow_type` ENUM('domain', 'channel', 'user', 'bot', 'command', 'word') NOT NULL,
  `allow_value` VARCHAR(255) NOT NULL,
  `added_by` BIGINT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_allowlist` (`chat_id`, `allow_type`, `allow_value`),
  CONSTRAINT `fk_allowlist_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Force-subscribe channels required before chatting in a group
CREATE TABLE IF NOT EXISTS `force_channels` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `channel_id` BIGINT NOT NULL,
  `channel_username` VARCHAR(128) NULL DEFAULT NULL,
  `channel_title` VARCHAR(255) NOT NULL DEFAULT '',
  `invite_link` VARCHAR(255) NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_force_channel` (`chat_id`, `channel_id`),
  CONSTRAINT `fk_force_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global user registry
CREATE TABLE IF NOT EXISTS `users` (
  `user_id` BIGINT NOT NULL,
  `username` VARCHAR(128) NULL DEFAULT NULL,
  `first_name` VARCHAR(255) NOT NULL DEFAULT '',
  `last_name` VARCHAR(255) NULL DEFAULT NULL,
  `language_code` VARCHAR(10) NOT NULL DEFAULT 'en',
  `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
  `is_global_sudo` TINYINT(1) NOT NULL DEFAULT 0,
  `afk_reason` VARCHAR(512) NULL DEFAULT NULL,
  `afk_since` TIMESTAMP NULL DEFAULT NULL,
  `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `idx_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-chat membership, local roles, reputation, XP, and message counts
CREATE TABLE IF NOT EXISTS `chat_members` (
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `role` ENUM('creator', 'admin', 'moderator', 'vip', 'member', 'muted', 'banned') NOT NULL DEFAULT 'member',
  `custom_title` VARCHAR(64) NULL DEFAULT NULL,
  `is_whitelisted` TINYINT(1) NOT NULL DEFAULT 0,
  `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `reputation` INT NOT NULL DEFAULT 0,
  `xp` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `level` INT UNSIGNED NOT NULL DEFAULT 1,
  `messages_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_message_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`chat_id`, `user_id`),
  KEY `idx_member_xp` (`chat_id`, `xp`),
  KEY `idx_member_rep` (`chat_id`, `reputation`),
  CONSTRAINT `fk_members_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private chat <-> Group admin connection session (/connect + /admin in PM)
CREATE TABLE IF NOT EXISTS `admin_connections` (
  `user_id` BIGINT NOT NULL,
  `connected_chat_id` BIGINT NOT NULL,
  `active_menu` VARCHAR(64) NOT NULL DEFAULT 'main',
  `pending_input_action` VARCHAR(64) NULL DEFAULT NULL,
  `pending_input_meta` JSON NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User warnings log
CREATE TABLE IF NOT EXISTS `warnings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `issued_by` BIGINT NOT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_warnings_chat_user` (`chat_id`, `user_id`, `is_active`),
  CONSTRAINT `fk_warnings_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Active and historical bans / mutes / kicks
CREATE TABLE IF NOT EXISTS `moderation_actions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `actor_id` BIGINT NOT NULL,
  `action_type` ENUM('ban', 'tban', 'unban', 'kick', 'softban', 'mute', 'tmute', 'unmute', 'warn', 'unwarn', 'purge', 'fban') NOT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `expires_at` TIMESTAMP NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mod_chat_user` (`chat_id`, `user_id`, `action_type`, `is_active`),
  KEY `idx_mod_expires` (`expires_at`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global Bot Bans (GBAN)
CREATE TABLE IF NOT EXISTS `global_bans` (
  `user_id` BIGINT NOT NULL,
  `banned_by` BIGINT NOT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom Filters / #Extras / Auto-responders
CREATE TABLE IF NOT EXISTS `filters` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `trigger_keyword` VARCHAR(255) NOT NULL,
  `match_type` ENUM('exact', 'contains', 'prefix', 'regex') NOT NULL DEFAULT 'contains',
  `reply_text` TEXT NOT NULL,
  `media_type` VARCHAR(32) NULL DEFAULT NULL,
  `media_file_id` VARCHAR(255) NULL DEFAULT NULL,
  `buttons_json` JSON NULL,
  `is_admin_only` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_filter` (`chat_id`, `trigger_keyword`),
  CONSTRAINT `fk_filters_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Word & Regex Blacklists
CREATE TABLE IF NOT EXISTS `blacklists` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `pattern` VARCHAR(255) NOT NULL,
  `is_regex` TINYINT(1) NOT NULL DEFAULT 0,
  `action_mode` ENUM('delete', 'warn', 'mute', 'kick', 'ban') NOT NULL DEFAULT 'delete',
  `created_by` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_blacklist` (`chat_id`, `pattern`),
  CONSTRAINT `fk_blacklists_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saved Group Notes (#note / /get note)
CREATE TABLE IF NOT EXISTS `notes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `note_name` VARCHAR(128) NOT NULL,
  `content` TEXT NOT NULL,
  `media_type` VARCHAR(32) NULL DEFAULT NULL,
  `media_file_id` VARCHAR(255) NULL DEFAULT NULL,
  `buttons_json` JSON NULL,
  `private_only` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` BIGINT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_note` (`chat_id`, `note_name`),
  CONSTRAINT `fk_notes_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welcome & Goodbye Configs
CREATE TABLE IF NOT EXISTS `welcomes` (
  `chat_id` BIGINT NOT NULL,
  `welcome_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `welcome_text` TEXT NULL,
  `welcome_media_type` VARCHAR(32) NULL DEFAULT NULL,
  `welcome_media_id` VARCHAR(255) NULL DEFAULT NULL,
  `welcome_buttons_json` JSON NULL,
  `goodbye_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `goodbye_text` TEXT NULL,
  `delete_last_welcome` TINYINT(1) NOT NULL DEFAULT 1,
  `last_welcome_msg_id` BIGINT NULL DEFAULT NULL,
  `auto_delete_sec` INT UNSIGNED NOT NULL DEFAULT 0,
  `send_rules_button` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`),
  CONSTRAINT `fk_welcomes_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending CAPTCHA challenges
CREATE TABLE IF NOT EXISTS `captcha_challenges` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `message_id` BIGINT NULL DEFAULT NULL,
  `challenge_type` VARCHAR(32) NOT NULL DEFAULT 'button',
  `expected_answer` VARCHAR(64) NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` TIMESTAMP NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_captcha_user` (`chat_id`, `user_id`),
  KEY `idx_captcha_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Federations (Multi-Group Unified Ban Networks)
CREATE TABLE IF NOT EXISTS `federations` (
  `fed_id` VARCHAR(64) NOT NULL,
  `fed_name` VARCHAR(255) NOT NULL,
  `owner_id` BIGINT NOT NULL,
  `log_chat_id` BIGINT NULL DEFAULT NULL,
  `is_quiet` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`fed_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fed_chats` (
  `fed_id` VARCHAR(64) NOT NULL,
  `chat_id` BIGINT NOT NULL,
  `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`),
  KEY `idx_fed_chats_fed` (`fed_id`),
  CONSTRAINT `fk_fed_chats_fed` FOREIGN KEY (`fed_id`) REFERENCES `federations` (`fed_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fed_admins` (
  `fed_id` VARCHAR(64) NOT NULL,
  `user_id` BIGINT NOT NULL,
  `promoted_by` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`fed_id`, `user_id`),
  CONSTRAINT `fk_fed_admins_fed` FOREIGN KEY (`fed_id`) REFERENCES `federations` (`fed_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fed_bans` (
  `fed_id` VARCHAR(64) NOT NULL,
  `user_id` BIGINT NOT NULL,
  `banned_by` BIGINT NOT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`fed_id`, `user_id`),
  CONSTRAINT `fk_fed_bans_fed` FOREIGN KEY (`fed_id`) REFERENCES `federations` (`fed_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Channel Protection, Auto-Footer, Stolen/Duplicate Media Hash Guard
CREATE TABLE IF NOT EXISTS `channel_guards` (
  `channel_id` BIGINT NOT NULL,
  `owner_id` BIGINT NOT NULL DEFAULT 0,
  `auto_footer_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `footer_text` VARCHAR(512) NULL DEFAULT NULL,
  `anti_duplicate_media` TINYINT(1) NOT NULL DEFAULT 1,
  `anti_external_forward` TINYINT(1) NOT NULL DEFAULT 1,
  `anti_unauthorized_edit` TINYINT(1) NOT NULL DEFAULT 1,
  `auto_sign_author` TINYINT(1) NOT NULL DEFAULT 0,
  `auto_delete_after_sec` INT UNSIGNED NOT NULL DEFAULT 0,
  `protected_content` TINYINT(1) NOT NULL DEFAULT 0,
  `anti_admin_deletion` TINYINT(1) NOT NULL DEFAULT 1,
  `anti_unauth_promote` TINYINT(1) NOT NULL DEFAULT 1,
  `anti_admin_nuke` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`channel_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `channel_media_hashes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id` BIGINT NOT NULL,
  `file_unique_id` VARCHAR(128) NOT NULL,
  `media_type` VARCHAR(32) NOT NULL,
  `message_id` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_channel_media` (`channel_id`, `file_unique_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Flood & Raid sliding window counters
CREATE TABLE IF NOT EXISTS `flood_counters` (
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `msg_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `window_start` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`chat_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `raid_events` (
  `chat_id` BIGINT NOT NULL,
  `join_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `window_start` INT UNSIGNED NOT NULL,
  `raid_active_until` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Scheduled recurring broadcasts / reminders
CREATE TABLE IF NOT EXISTS `scheduled_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `message_text` TEXT NOT NULL,
  `interval_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
  `last_sent_at` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sched_active` (`is_active`, `last_sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User Reports & Support Tickets
CREATE TABLE IF NOT EXISTS `tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `reporter_id` BIGINT NOT NULL,
  `target_user_id` BIGINT NULL DEFAULT NULL,
  `target_message_id` BIGINT NULL DEFAULT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `status` ENUM('open', 'resolved', 'dismissed') NOT NULL DEFAULT 'open',
  `handled_by` BIGINT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tickets_chat` (`chat_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit Trail for all Admin & Bot Moderation actions
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `actor_id` BIGINT NOT NULL,
  `event_type` VARCHAR(64) NOT NULL,
  `details_json` JSON NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_chat` (`chat_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bot polling offset state
CREATE TABLE IF NOT EXISTS `bot_state` (
  `state_key` VARCHAR(64) NOT NULL,
  `state_value` TEXT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`state_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mandatory Admin Registration & Assignment Registry
CREATE TABLE IF NOT EXISTS `admin_registrations` (
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `assigned_by` BIGINT NOT NULL,
  `role_label` ENUM('creator', 'admin', 'moderator') NOT NULL DEFAULT 'admin',
  `notes` VARCHAR(255) NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `registered_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`, `user_id`),
  KEY `idx_adm_reg_active` (`chat_id`, `is_active`),
  CONSTRAINT `fk_adm_reg_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Timed Administrator Message Restrictions (silence an admin for X hours or X days)
CREATE TABLE IF NOT EXISTS `admin_restrictions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `restricted_by` BIGINT NOT NULL,
  `reason` VARCHAR(512) NULL DEFAULT NULL,
  `expires_at` TIMESTAMP NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_admin_restrict` (`chat_id`, `user_id`),
  KEY `idx_admin_restrict_exp` (`expires_at`, `is_active`),
  CONSTRAINT `fk_adm_rest_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin Permission Snapshots & Pending Auto-Restore for Channel/Group Anti-Admin-Deletion
CREATE TABLE IF NOT EXISTS `admin_snapshots` (
  `chat_id` BIGINT NOT NULL,
  `user_id` BIGINT NOT NULL,
  `role_status` VARCHAR(32) NOT NULL DEFAULT 'administrator',
  `permissions_json` JSON NOT NULL,
  `pending_restore` TINYINT(1) NOT NULL DEFAULT 0,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`chat_id`, `user_id`),
  CONSTRAINT `fk_adm_snap_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom Channel & Group Automatic Interaction Rules (User & Admin Message Triggers)
CREATE TABLE IF NOT EXISTS `auto_interactions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chat_id` BIGINT NOT NULL,
  `target_sender` ENUM('all', 'users', 'admins') NOT NULL DEFAULT 'all',
  `trigger_pattern` VARCHAR(255) NOT NULL DEFAULT '*',
  `reply_text` TEXT NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` BIGINT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auto_int_chat` (`chat_id`, `is_active`),
  CONSTRAINT `fk_auto_int_chat` FOREIGN KEY (`chat_id`) REFERENCES `chats` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tracked Group/Channel Command Notices Deleted When User Opens Private Chat
CREATE TABLE IF NOT EXISTS `pending_group_notices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT NOT NULL,
  `chat_id` BIGINT NOT NULL,
  `notice_message_id` BIGINT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pending_notice_user` (`user_id`),
  KEY `idx_pending_notice_chat` (`chat_id`, `notice_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
