-- ThatRank HR Database Migration 009
-- ThatRank Tasks (project management module), Phase 1: core
-- Spaces, folders, lists, statuses, tasks, subtasks, checklists, attachments,
-- comments, mentions, activity log, in-app inbox, alert preferences, browser push.
-- Safe to run more than once (IF NOT EXISTS everywhere).

-- 1. Spaces (top level, e.g. "SEO & DM")
CREATE TABLE IF NOT EXISTS `pm_spaces` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(120) NOT NULL,
  `color` VARCHAR(20) NOT NULL DEFAULT '#2b56f0',
  `description` VARCHAR(500) NULL DEFAULT NULL,
  `is_private` TINYINT(1) NOT NULL DEFAULT 1,
  `position` INT NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `archived_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pm_spaces_archived` (`archived_at`),
  CONSTRAINT `fk_pm_spaces_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Space members. role = manager can create folders, lists, statuses and manage members.
CREATE TABLE IF NOT EXISTS `pm_space_members` (
  `space_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `role` ENUM('member', 'manager') NOT NULL DEFAULT 'member',
  `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`space_id`, `user_id`),
  INDEX `idx_pm_space_members_user` (`user_id`),
  CONSTRAINT `fk_pm_sm_space` FOREIGN KEY (`space_id`) REFERENCES `pm_spaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_sm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Folders (usually one per client)
CREATE TABLE IF NOT EXISTS `pm_folders` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `space_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `position` INT NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `archived_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pm_folders_space` (`space_id`, `archived_at`),
  CONSTRAINT `fk_pm_folders_space` FOREIGN KEY (`space_id`) REFERENCES `pm_spaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_folders_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Lists (usually one per service, e.g. SEO, SMM, Off Page). folder_id NULL = list directly in the space.
CREATE TABLE IF NOT EXISTS `pm_lists` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `space_id` INT UNSIGNED NOT NULL,
  `folder_id` INT UNSIGNED NULL DEFAULT NULL,
  `name` VARCHAR(120) NOT NULL,
  `is_private` TINYINT(1) NOT NULL DEFAULT 0,
  `position` INT NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `archived_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pm_lists_space` (`space_id`, `archived_at`),
  INDEX `idx_pm_lists_folder` (`folder_id`),
  CONSTRAINT `fk_pm_lists_space` FOREIGN KEY (`space_id`) REFERENCES `pm_spaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_lists_folder` FOREIGN KEY (`folder_id`) REFERENCES `pm_folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_lists_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Members of private lists (must also be space members)
CREATE TABLE IF NOT EXISTS `pm_list_members` (
  `list_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`list_id`, `user_id`),
  INDEX `idx_pm_list_members_user` (`user_id`),
  CONSTRAINT `fk_pm_lm_list` FOREIGN KEY (`list_id`) REFERENCES `pm_lists` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_lm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Statuses per list. type: open (not started), active (in progress), done (complete)
CREATE TABLE IF NOT EXISTS `pm_statuses` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `list_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `color` VARCHAR(20) NOT NULL DEFAULT '#94a3b8',
  `type` ENUM('open', 'active', 'done') NOT NULL DEFAULT 'open',
  `position` INT NOT NULL DEFAULT 0,
  INDEX `idx_pm_statuses_list` (`list_id`, `position`),
  CONSTRAINT `fk_pm_statuses_list` FOREIGN KEY (`list_id`) REFERENCES `pm_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Tasks. parent_id set = subtask. priority: 0 none, 1 urgent, 2 high, 3 normal, 4 low
CREATE TABLE IF NOT EXISTS `pm_tasks` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `list_id` INT UNSIGNED NOT NULL,
  `parent_id` INT UNSIGNED NULL DEFAULT NULL,
  `status_id` INT UNSIGNED NULL DEFAULT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` MEDIUMTEXT NULL,
  `priority` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `start_date` DATE NULL DEFAULT NULL,
  `due_date` DATE NULL DEFAULT NULL,
  `position` DOUBLE NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `completed_at` DATETIME NULL DEFAULT NULL,
  `archived_at` DATETIME NULL DEFAULT NULL,
  `external_ref` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pm_tasks_list` (`list_id`, `archived_at`, `status_id`, `position`),
  INDEX `idx_pm_tasks_parent` (`parent_id`),
  INDEX `idx_pm_tasks_due` (`due_date`),
  INDEX `idx_pm_tasks_updated` (`updated_at`),
  CONSTRAINT `fk_pm_tasks_list` FOREIGN KEY (`list_id`) REFERENCES `pm_lists` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_tasks_parent` FOREIGN KEY (`parent_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_tasks_status` FOREIGN KEY (`status_id`) REFERENCES `pm_statuses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_tasks_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pm_task_assignees` (
  `task_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`task_id`, `user_id`),
  INDEX `idx_pm_assignees_user` (`user_id`),
  CONSTRAINT `fk_pm_ta_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_ta_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pm_task_watchers` (
  `task_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`task_id`, `user_id`),
  INDEX `idx_pm_watchers_user` (`user_id`),
  CONSTRAINT `fk_pm_tw_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_tw_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Checklists
CREATE TABLE IF NOT EXISTS `pm_checklists` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `task_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(120) NOT NULL DEFAULT 'Checklist',
  `position` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_checklists_task` (`task_id`),
  CONSTRAINT `fk_pm_cl_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pm_checklist_items` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `checklist_id` INT UNSIGNED NOT NULL,
  `content` VARCHAR(500) NOT NULL,
  `is_done` TINYINT(1) NOT NULL DEFAULT 0,
  `position` INT NOT NULL DEFAULT 0,
  `done_by` INT UNSIGNED NULL DEFAULT NULL,
  `done_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_cli_checklist` (`checklist_id`, `position`),
  CONSTRAINT `fk_pm_cli_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_cli_doneby` FOREIGN KEY (`done_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Comments, assigned comments and mentions
CREATE TABLE IF NOT EXISTS `pm_comments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `task_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NULL DEFAULT NULL,
  `body` TEXT NOT NULL,
  `assigned_to` INT UNSIGNED NULL DEFAULT NULL,
  `resolved_at` DATETIME NULL DEFAULT NULL,
  `edited_at` DATETIME NULL DEFAULT NULL,
  `deleted_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_comments_task` (`task_id`, `created_at`),
  INDEX `idx_pm_comments_assigned` (`assigned_to`, `resolved_at`),
  CONSTRAINT `fk_pm_comments_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_comments_assigned` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pm_comment_mentions` (
  `comment_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`comment_id`, `user_id`),
  CONSTRAINT `fk_pm_cm_comment` FOREIGN KEY (`comment_id`) REFERENCES `pm_comments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_cm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Attachments (files stored in storage/pm_files, outside the public folder)
CREATE TABLE IF NOT EXISTS `pm_attachments` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `task_id` INT UNSIGNED NOT NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `stored_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NOT NULL,
  `size_bytes` INT UNSIGNED NOT NULL,
  `uploaded_by` INT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_attachments_task` (`task_id`),
  CONSTRAINT `fk_pm_att_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Per-task activity log (every field change, who and when)
CREATE TABLE IF NOT EXISTS `pm_activity` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `task_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NULL DEFAULT NULL,
  `action` VARCHAR(40) NOT NULL,
  `field` VARCHAR(40) NULL DEFAULT NULL,
  `old_value` VARCHAR(500) NULL DEFAULT NULL,
  `new_value` VARCHAR(500) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_activity_task` (`task_id`, `created_at`),
  CONSTRAINT `fk_pm_act_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_act_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. In-app inbox
CREATE TABLE IF NOT EXISTS `pm_notifications` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `actor_id` INT UNSIGNED NULL DEFAULT NULL,
  `type` VARCHAR(40) NOT NULL,
  `task_id` INT UNSIGNED NULL DEFAULT NULL,
  `comment_id` INT UNSIGNED NULL DEFAULT NULL,
  `title` VARCHAR(255) NOT NULL,
  `body` VARCHAR(500) NULL DEFAULT NULL,
  `read_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pm_notif_user` (`user_id`, `read_at`, `created_at`),
  INDEX `idx_pm_notif_task` (`task_id`, `type`),
  CONSTRAINT `fk_pm_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_notif_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_notif_task` FOREIGN KEY (`task_id`) REFERENCES `pm_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Email / push switches per alert type (missing row = both on)
CREATE TABLE IF NOT EXISTS `pm_notification_prefs` (
  `user_id` INT UNSIGNED NOT NULL,
  `type` VARCHAR(40) NOT NULL,
  `email` TINYINT(1) NOT NULL DEFAULT 1,
  `push` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`user_id`, `type`),
  CONSTRAINT `fk_pm_np_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Browser push subscriptions (free Web Push, no paid service)
CREATE TABLE IF NOT EXISTS `pm_push_subscriptions` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NOT NULL,
  `endpoint` TEXT NOT NULL,
  `endpoint_hash` CHAR(64) NOT NULL,
  `p256dh` VARCHAR(255) NULL DEFAULT NULL,
  `auth` VARCHAR(255) NULL DEFAULT NULL,
  `user_agent` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` DATETIME NULL DEFAULT NULL,
  UNIQUE KEY `uniq_pm_push_endpoint` (`endpoint_hash`),
  INDEX `idx_pm_push_user` (`user_id`),
  CONSTRAINT `fk_pm_push_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Module permission (Roles screen can switch the Tasks module off per role)
INSERT INTO `role_permissions` (`role`, `permission_key`, `granted`, `created_at`, `updated_at`)
VALUES ('manager', 'view_tasks', 1, NOW(), NOW()), ('employee', 'view_tasks', 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE `permission_key` = `permission_key`;
