<?php
// app/services/PmAccess.php - ThatRank Tasks access rules
//
// Rules (see SCOPE of ThatRank Tasks):
// - Admin sees and changes everything.
// - A space is visible to its members. A space with is_private = 0 is visible to every active user.
// - A private list is visible to admins, space managers and the list's own members.
// - Space managers (pm_space_members.role = 'manager') create folders, lists and statuses,
//   manage members and edit or archive any task in the space.
// - Everyone else can create tasks, subtasks, checklists and comments in lists they can see,
//   and edit or archive tasks they created or are assigned to.

namespace App\Services;

use App\Config\Database;
use PDO;

class PmAccess {
    private static array $spaceRoleCache = [];

    public static function isAdmin(array $user): bool {
        return ($user['role'] ?? '') === 'admin';
    }

    public static function requireTasksModule(): array {
        $user = \App\Middleware\AuthMiddleware::requireLogin();
        if (!self::isAdmin($user) && !\App\Models\RolePermission::canUser($user, 'view_tasks')) {
            jsonResponse(['success' => false, 'error' => 'Tasks is switched off for your role.'], 403);
        }
        return $user;
    }

    /**
     * Role of the user in a space: 'admin', 'manager', 'member' or null (no access).
     */
    public static function spaceRole(array $user, int $spaceId): ?string {
        $key = (int)$user['id'] . ':' . $spaceId;
        if (array_key_exists($key, self::$spaceRoleCache)) {
            return self::$spaceRoleCache[$key];
        }
        $db = Database::getConnection();
        $stmt = $db->prepare("
            SELECT s.is_private, s.archived_at, m.role AS member_role
            FROM pm_spaces s
            LEFT JOIN pm_space_members m ON m.space_id = s.id AND m.user_id = :uid
            WHERE s.id = :sid LIMIT 1
        ");
        $stmt->execute([':uid' => (int)$user['id'], ':sid' => $spaceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $role = null;
        if ($row) {
            if (self::isAdmin($user)) {
                $role = 'admin';
            } elseif ($row['member_role'] === 'manager') {
                $role = 'manager';
            } elseif ($row['member_role'] === 'member' || (int)$row['is_private'] === 0) {
                $role = 'member';
            }
        }
        self::$spaceRoleCache[$key] = $role;
        return $role;
    }

    public static function clearCache(): void {
        self::$spaceRoleCache = [];
    }

    public static function canManageSpace(array $user, int $spaceId): bool {
        $role = self::spaceRole($user, $spaceId);
        return $role === 'admin' || $role === 'manager';
    }

    /**
     * IDs of spaces the user can see (not archived unless asked).
     */
    public static function visibleSpaceIds(array $user, bool $includeArchived = false): array {
        $db = Database::getConnection();
        $arch = $includeArchived ? '' : 'AND s.archived_at IS NULL';
        if (self::isAdmin($user)) {
            $stmt = $db->query("SELECT s.id FROM pm_spaces s WHERE 1=1 {$arch}");
            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = $db->prepare("
            SELECT s.id FROM pm_spaces s
            LEFT JOIN pm_space_members m ON m.space_id = s.id AND m.user_id = :uid
            WHERE (s.is_private = 0 OR m.user_id IS NOT NULL) {$arch}
        ");
        $stmt->execute([':uid' => (int)$user['id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * IDs of lists the user can see.
     */
    public static function visibleListIds(array $user, bool $includeArchived = false): array {
        $spaceIds = self::visibleSpaceIds($user, $includeArchived);
        if (empty($spaceIds)) {
            return [];
        }
        $db = Database::getConnection();
        $in = implode(',', array_map('intval', $spaceIds));
        $arch = $includeArchived ? '' : 'AND l.archived_at IS NULL AND (f.id IS NULL OR f.archived_at IS NULL)';
        if (self::isAdmin($user)) {
            $stmt = $db->query("
                SELECT l.id FROM pm_lists l LEFT JOIN pm_folders f ON f.id = l.folder_id
                WHERE l.space_id IN ({$in}) {$arch}
            ");
            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = $db->prepare("
            SELECT l.id FROM pm_lists l
            LEFT JOIN pm_folders f ON f.id = l.folder_id
            LEFT JOIN pm_space_members sm ON sm.space_id = l.space_id AND sm.user_id = :uid1
            LEFT JOIN pm_list_members lm ON lm.list_id = l.id AND lm.user_id = :uid2
            WHERE l.space_id IN ({$in}) {$arch}
              AND (l.is_private = 0 OR sm.role = 'manager' OR lm.user_id IS NOT NULL)
        ");
        $stmt->execute([':uid1' => (int)$user['id'], ':uid2' => (int)$user['id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function canSeeList(array $user, array $list): bool {
        $role = self::spaceRole($user, (int)$list['space_id']);
        if ($role === null) {
            return false;
        }
        if ($role === 'admin' || $role === 'manager' || (int)$list['is_private'] === 0) {
            return true;
        }
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT 1 FROM pm_list_members WHERE list_id = :lid AND user_id = :uid LIMIT 1");
        $stmt->execute([':lid' => (int)$list['id'], ':uid' => (int)$user['id']]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Every active user who can see the list (used to validate mentions and assignees).
     */
    public static function listUserIds(array $list): array {
        $db = Database::getConnection();
        $space = $db->prepare("SELECT is_private FROM pm_spaces WHERE id = :id");
        $space->execute([':id' => (int)$list['space_id']]);
        $spacePrivate = (int)$space->fetchColumn() === 1;

        $admins = array_map('intval', $db->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN));

        if (!$spacePrivate) {
            $base = array_map('intval', $db->query("SELECT id FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $stmt = $db->prepare("SELECT m.user_id FROM pm_space_members m JOIN users u ON u.id = m.user_id WHERE m.space_id = :sid AND u.status = 'active'");
            $stmt->execute([':sid' => (int)$list['space_id']]);
            $base = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        if ((int)$list['is_private'] === 1) {
            $stmt = $db->prepare("
                SELECT user_id FROM pm_space_members WHERE space_id = :sid AND role = 'manager'
                UNION SELECT user_id FROM pm_list_members WHERE list_id = :lid
            ");
            $stmt->execute([':sid' => (int)$list['space_id'], ':lid' => (int)$list['id']]);
            $allowed = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $base = array_values(array_intersect($base, $allowed));
        }

        return array_values(array_unique(array_merge($base, $admins)));
    }

    public static function canEditTask(array $user, array $task): bool {
        if (self::canManageSpace($user, (int)$task['space_id'])) {
            return true;
        }
        if ((int)($task['created_by'] ?? 0) === (int)$user['id']) {
            return true;
        }
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT 1 FROM pm_task_assignees WHERE task_id = :tid AND user_id = :uid LIMIT 1");
        $stmt->execute([':tid' => (int)$task['id'], ':uid' => (int)$user['id']]);
        if ($stmt->fetchColumn()) {
            return true;
        }
        // An assignee of the parent task can edit its subtasks
        if (!empty($task['parent_id'])) {
            $stmt->execute([':tid' => (int)$task['parent_id'], ':uid' => (int)$user['id']]);
            return (bool)$stmt->fetchColumn();
        }
        return false;
    }

    // ---------- Loaders that stop the request when access is missing ----------

    public static function loadList(array $user, int $listId, bool $allowArchived = false): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("
            SELECT l.*, s.name AS space_name, s.color AS space_color, f.name AS folder_name, f.archived_at AS folder_archived_at,
                   s.archived_at AS space_archived_at
            FROM pm_lists l
            JOIN pm_spaces s ON s.id = l.space_id
            LEFT JOIN pm_folders f ON f.id = l.folder_id
            WHERE l.id = :id LIMIT 1
        ");
        $stmt->execute([':id' => $listId]);
        $list = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$list || !self::canSeeList($user, $list)) {
            jsonResponse(['success' => false, 'error' => 'List not found.'], 404);
        }
        if (!$allowArchived && ($list['archived_at'] || $list['folder_archived_at'] || $list['space_archived_at'])) {
            jsonResponse(['success' => false, 'error' => 'This list is archived.'], 409);
        }
        return $list;
    }

    public static function loadTask(array $user, int $taskId, bool $allowArchived = true): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("
            SELECT t.*, l.space_id, l.name AS list_name, l.is_private AS list_private, l.folder_id,
                   s.name AS space_name, f.name AS folder_name
            FROM pm_tasks t
            JOIN pm_lists l ON l.id = t.list_id
            JOIN pm_spaces s ON s.id = l.space_id
            LEFT JOIN pm_folders f ON f.id = l.folder_id
            WHERE t.id = :id LIMIT 1
        ");
        $stmt->execute([':id' => $taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            jsonResponse(['success' => false, 'error' => 'Task not found.'], 404);
        }
        $list = ['id' => $task['list_id'], 'space_id' => $task['space_id'], 'is_private' => $task['list_private']];
        if (!self::canSeeList($user, $list)) {
            jsonResponse(['success' => false, 'error' => 'Task not found.'], 404);
        }
        if (!$allowArchived && $task['archived_at']) {
            jsonResponse(['success' => false, 'error' => 'This task is archived.'], 409);
        }
        return $task;
    }

    public static function requireEditTask(array $user, array $task): void {
        if (!self::canEditTask($user, $task)) {
            jsonResponse(['success' => false, 'error' => 'You can edit tasks you created or are assigned to. Ask a space manager for others.'], 403);
        }
    }

    public static function requireManageSpace(array $user, int $spaceId): void {
        if (!self::canManageSpace($user, $spaceId)) {
            jsonResponse(['success' => false, 'error' => 'Only space managers and admins can do this.'], 403);
        }
    }
}
