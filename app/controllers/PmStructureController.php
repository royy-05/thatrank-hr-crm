<?php
// app/controllers/PmStructureController.php - Spaces, folders, lists, statuses, members

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\PmTask;
use App\Services\AuditService;
use App\Services\PmAccess;
use App\Services\PmInput as In;
use PDO;

class PmStructureController {
    /**
     * Sidebar tree, people for pickers and what the user may do.
     */
    public static function tree(): void {
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $spaceIds = PmAccess::visibleSpaceIds($user);
        $listIds = PmAccess::visibleListIds($user);

        $spaces = [];
        $folders = [];
        $lists = [];
        if ($spaceIds) {
            $in = implode(',', $spaceIds);
            foreach ($db->query("SELECT id, name, color, description, is_private, position FROM pm_spaces WHERE id IN ({$in}) ORDER BY position ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $role = PmAccess::spaceRole($user, (int)$s['id']);
                $spaces[] = [
                    'id' => (int)$s['id'], 'name' => $s['name'], 'color' => $s['color'], 'description' => $s['description'],
                    'is_private' => (int)$s['is_private'] === 1, 'my_role' => $role,
                    'can_manage' => $role === 'admin' || $role === 'manager',
                ];
            }
            foreach ($db->query("SELECT id, space_id, name, position FROM pm_folders WHERE space_id IN ({$in}) AND archived_at IS NULL ORDER BY position ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $folders[] = ['id' => (int)$f['id'], 'space_id' => (int)$f['space_id'], 'name' => $f['name'], 'position' => (int)$f['position']];
            }
        }
        if ($listIds) {
            $in = implode(',', $listIds);
            $stmt = $db->query("
                SELECT l.id, l.space_id, l.folder_id, l.name, l.is_private, l.position,
                       (SELECT COUNT(*) FROM pm_tasks t LEFT JOIN pm_statuses st ON st.id = t.status_id
                         WHERE t.list_id = l.id AND t.archived_at IS NULL AND t.parent_id IS NULL AND (st.type IS NULL OR st.type <> 'done')) AS open_count
                FROM pm_lists l WHERE l.id IN ({$in}) ORDER BY l.position ASC, l.name ASC
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $lists[] = [
                    'id' => (int)$l['id'], 'space_id' => (int)$l['space_id'], 'folder_id' => $l['folder_id'] === null ? null : (int)$l['folder_id'],
                    'name' => $l['name'], 'is_private' => (int)$l['is_private'] === 1, 'position' => (int)$l['position'], 'open_count' => (int)$l['open_count'],
                ];
            }
        }

        $users = $db->query("SELECT id, name, email, role, job_title, avatar_initials, avatar_color FROM users WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$u) {
            $u['id'] = (int)$u['id'];
        }

        jsonResponse([
            'success' => true,
            'me' => ['id' => (int)$user['id'], 'name' => $user['name'], 'role' => $user['role']],
            'can_create_space' => in_array($user['role'], ['admin', 'manager'], true),
            'spaces' => $spaces,
            'folders' => $folders,
            'lists' => $lists,
            'users' => $users,
            'priorities' => PmTask::PRIORITIES,
            'server_time' => date('Y-m-d H:i:s'),
        ]);
    }

    // ---------------- Spaces ----------------

    public static function saveSpace(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $id = In::int('id');
        $name = In::str('name', 120);
        if ($name === '') {
            In::fail('Give the space a name.');
        }
        $color = In::color('color');
        $desc = In::str('description', 500);
        $private = In::has('is_private') ? (In::int('is_private') === 1 ? 1 : 0) : 1;

        if ($id > 0) {
            PmAccess::requireManageSpace($user, $id);
            $stmt = $db->prepare("UPDATE pm_spaces SET name = :n, color = :c, description = :d, is_private = :p WHERE id = :id");
            $stmt->execute([':n' => $name, ':c' => $color, ':d' => $desc ?: null, ':p' => $private, ':id' => $id]);
            AuditService::log((int)$user['id'], 'pm_space_update', 'pm_space', $id, null, ['name' => $name, 'is_private' => $private]);
        } else {
            if (!in_array($user['role'], ['admin', 'manager'], true)) {
                In::fail('Only managers and admins can create spaces.', 403);
            }
            $pos = (int)$db->query("SELECT COALESCE(MAX(position), 0) + 1 FROM pm_spaces")->fetchColumn();
            $stmt = $db->prepare("INSERT INTO pm_spaces (name, color, description, is_private, position, created_by, created_at) VALUES (:n, :c, :d, :p, :pos, :by, NOW())");
            $stmt->execute([':n' => $name, ':c' => $color, ':d' => $desc ?: null, ':p' => $private, ':pos' => $pos, ':by' => (int)$user['id']]);
            $id = (int)$db->lastInsertId();
            $db->prepare("INSERT INTO pm_space_members (space_id, user_id, role, added_at) VALUES (:s, :u, 'manager', NOW())")
               ->execute([':s' => $id, ':u' => (int)$user['id']]);
            AuditService::log((int)$user['id'], 'pm_space_create', 'pm_space', $id, null, ['name' => $name, 'is_private' => $private]);
        }
        PmAccess::clearCache();
        jsonResponse(['success' => true, 'id' => $id]);
    }

    public static function archiveSpace(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        if (!PmAccess::isAdmin($user)) {
            In::fail('Only admins can archive or restore spaces.', 403);
        }
        $id = In::int('id');
        $archived = In::int('archived', 1) === 1;
        $db = Database::getConnection();
        $stmt = $db->prepare("UPDATE pm_spaces SET archived_at = " . ($archived ? 'NOW()' : 'NULL') . " WHERE id = :id");
        $stmt->execute([':id' => $id]);
        AuditService::log((int)$user['id'], $archived ? 'pm_space_archive' : 'pm_space_restore', 'pm_space', $id);
        jsonResponse(['success' => true]);
    }

    public static function deleteSpace(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        if (!PmAccess::isAdmin($user)) {
            In::fail('Only admins can delete spaces.', 403);
        }
        $id = In::int('id');
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT name, archived_at FROM pm_spaces WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $space = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$space) {
            In::fail('Space not found.', 404);
        }
        if (!$space['archived_at']) {
            In::fail('Archive the space first, then delete it.', 409);
        }
        // Remove stored files of every task in the space
        $files = $db->prepare("SELECT a.stored_name FROM pm_attachments a JOIN pm_tasks t ON t.id = a.task_id JOIN pm_lists l ON l.id = t.list_id WHERE l.space_id = :id");
        $files->execute([':id' => $id]);
        foreach ($files->fetchAll(PDO::FETCH_COLUMN) as $f) {
            PmTaskController::deleteStoredFile($f);
        }
        self::purgeSpace($id);
        AuditService::log((int)$user['id'], 'pm_space_delete', 'pm_space', $id, ['name' => $space['name']], null);
        jsonResponse(['success' => true]);
    }

    /**
     * Hard-delete a space. Rows go in child-first order because InnoDB cannot cascade
     * through tasks, statuses and lists in one statement (two cascade paths meet on pm_tasks).
     */
    public static function purgeSpace(int $spaceId): void {
        $db = Database::getConnection();
        $db->beginTransaction();
        $p = [':s' => $spaceId];
        $db->prepare("DELETE t FROM pm_tasks t JOIN pm_lists l ON l.id = t.list_id WHERE l.space_id = :s AND t.parent_id IS NOT NULL")->execute($p);
        $db->prepare("DELETE t FROM pm_tasks t JOIN pm_lists l ON l.id = t.list_id WHERE l.space_id = :s")->execute($p);
        $db->prepare("DELETE FROM pm_lists WHERE space_id = :s")->execute($p);
        $db->prepare("DELETE FROM pm_folders WHERE space_id = :s")->execute($p);
        $db->prepare("DELETE FROM pm_spaces WHERE id = :s")->execute($p);
        $db->commit();
    }

    public static function members(): void {
        $user = PmAccess::requireTasksModule();
        $spaceId = In::int('space_id');
        if (PmAccess::spaceRole($user, $spaceId) === null) {
            In::fail('Space not found.', 404);
        }
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT m.user_id, m.role, u.name FROM pm_space_members m JOIN users u ON u.id = m.user_id WHERE m.space_id = :s ORDER BY u.name");
        $stmt->execute([':s' => $spaceId]);
        $rows = array_map(function ($r) {
            return ['user_id' => (int)$r['user_id'], 'role' => $r['role'], 'name' => $r['name']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        jsonResponse(['success' => true, 'members' => $rows, 'can_manage' => PmAccess::canManageSpace($user, $spaceId)]);
    }

    /**
     * Replace the member list. members = JSON [{user_id, role}]
     */
    public static function saveMembers(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $spaceId = In::int('space_id');
        PmAccess::requireManageSpace($user, $spaceId);
        $members = In::json('members');
        $db = Database::getConnection();
        $valid = array_map('intval', $db->query("SELECT id FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN));

        $clean = [];
        foreach ($members as $m) {
            $uid = (int)($m['user_id'] ?? 0);
            if (in_array($uid, $valid, true)) {
                $clean[$uid] = (($m['role'] ?? 'member') === 'manager') ? 'manager' : 'member';
            }
        }
        // A non-admin manager cannot remove their own manager rights by accident
        if (!PmAccess::isAdmin($user) && ($clean[(int)$user['id']] ?? null) !== 'manager') {
            $clean[(int)$user['id']] = 'manager';
        }

        $db->beginTransaction();
        $db->prepare("DELETE FROM pm_space_members WHERE space_id = :s")->execute([':s' => $spaceId]);
        $ins = $db->prepare("INSERT INTO pm_space_members (space_id, user_id, role, added_at) VALUES (:s, :u, :r, NOW())");
        foreach ($clean as $uid => $role) {
            $ins->execute([':s' => $spaceId, ':u' => $uid, ':r' => $role]);
        }
        $db->commit();
        PmAccess::clearCache();
        AuditService::log((int)$user['id'], 'pm_space_members', 'pm_space', $spaceId, null, $clean);
        jsonResponse(['success' => true, 'count' => count($clean)]);
    }

    // ---------------- Folders ----------------

    public static function saveFolder(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $id = In::int('id');
        $name = In::str('name', 120);
        if ($name === '') {
            In::fail('Give the folder a name.');
        }
        if ($id > 0) {
            $stmt = $db->prepare("SELECT space_id FROM pm_folders WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $spaceId = (int)$stmt->fetchColumn();
            PmAccess::requireManageSpace($user, $spaceId);
            $db->prepare("UPDATE pm_folders SET name = :n WHERE id = :id")->execute([':n' => $name, ':id' => $id]);
        } else {
            $spaceId = In::int('space_id');
            PmAccess::requireManageSpace($user, $spaceId);
            $pos = $db->prepare("SELECT COALESCE(MAX(position), 0) + 1 FROM pm_folders WHERE space_id = :s");
            $pos->execute([':s' => $spaceId]);
            $db->prepare("INSERT INTO pm_folders (space_id, name, position, created_by, created_at) VALUES (:s, :n, :p, :by, NOW())")
               ->execute([':s' => $spaceId, ':n' => $name, ':p' => (int)$pos->fetchColumn(), ':by' => (int)$user['id']]);
            $id = (int)$db->lastInsertId();
        }
        jsonResponse(['success' => true, 'id' => $id]);
    }

    public static function archiveFolder(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $id = In::int('id');
        $archived = In::int('archived', 1) === 1;
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT space_id FROM pm_folders WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $spaceId = (int)$stmt->fetchColumn();
        PmAccess::requireManageSpace($user, $spaceId);
        $db->prepare("UPDATE pm_folders SET archived_at = " . ($archived ? 'NOW()' : 'NULL') . " WHERE id = :id")->execute([':id' => $id]);
        AuditService::log((int)$user['id'], $archived ? 'pm_folder_archive' : 'pm_folder_restore', 'pm_folder', $id);
        jsonResponse(['success' => true]);
    }

    // ---------------- Lists ----------------

    public static function getList(): void {
        $user = PmAccess::requireTasksModule();
        $list = PmAccess::loadList($user, In::int('id'), true);
        $db = Database::getConnection();
        $members = [];
        if ((int)$list['is_private'] === 1) {
            $stmt = $db->prepare("SELECT user_id FROM pm_list_members WHERE list_id = :l");
            $stmt->execute([':l' => (int)$list['id']]);
            $members = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        jsonResponse([
            'success' => true,
            'list' => [
                'id' => (int)$list['id'], 'name' => $list['name'], 'space_id' => (int)$list['space_id'],
                'folder_id' => $list['folder_id'] === null ? null : (int)$list['folder_id'],
                'space_name' => $list['space_name'], 'space_color' => $list['space_color'], 'folder_name' => $list['folder_name'],
                'is_private' => (int)$list['is_private'] === 1, 'archived' => (bool)$list['archived_at'],
            ],
            'statuses' => PmTask::statuses((int)$list['id']),
            'members' => $members,
            'people' => PmAccess::listUserIds($list),
            'can_manage' => PmAccess::canManageSpace($user, (int)$list['space_id']),
        ]);
    }

    public static function saveList(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $id = In::int('id');
        $name = In::str('name', 120);
        if ($name === '') {
            In::fail('Give the list a name.');
        }
        $private = In::int('is_private') === 1 ? 1 : 0;

        if ($id > 0) {
            $stmt = $db->prepare("SELECT * FROM pm_lists WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $list = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$list) {
                In::fail('List not found.', 404);
            }
            PmAccess::requireManageSpace($user, (int)$list['space_id']);
            $db->prepare("UPDATE pm_lists SET name = :n, is_private = :p WHERE id = :id")->execute([':n' => $name, ':p' => $private, ':id' => $id]);
            $spaceId = (int)$list['space_id'];
        } else {
            $spaceId = In::int('space_id');
            $folderId = In::int('folder_id') ?: null;
            PmAccess::requireManageSpace($user, $spaceId);
            if ($folderId) {
                $f = $db->prepare("SELECT space_id FROM pm_folders WHERE id = :id");
                $f->execute([':id' => $folderId]);
                if ((int)$f->fetchColumn() !== $spaceId) {
                    In::fail('That folder is not in this space.');
                }
            }
            $pos = $db->prepare("SELECT COALESCE(MAX(position), 0) + 1 FROM pm_lists WHERE space_id = :s");
            $pos->execute([':s' => $spaceId]);
            $db->prepare("INSERT INTO pm_lists (space_id, folder_id, name, is_private, position, created_by, created_at) VALUES (:s, :f, :n, :p, :pos, :by, NOW())")
               ->execute([':s' => $spaceId, ':f' => $folderId, ':n' => $name, ':p' => $private, ':pos' => (int)$pos->fetchColumn(), ':by' => (int)$user['id']]);
            $id = (int)$db->lastInsertId();

            // Copy statuses from another list the user can see, or use the defaults
            $template = null;
            $copyFrom = In::int('copy_statuses_from');
            if ($copyFrom > 0) {
                $src = PmAccess::loadList($user, $copyFrom, true);
                $template = array_map(function ($s) {
                    return ['name' => $s['name'], 'color' => $s['color'], 'type' => $s['type']];
                }, PmTask::statuses((int)$src['id']));
            }
            PmTask::createDefaultStatuses($id, $template ?: null);
        }

        if ($private) {
            $memberIds = In::ids('member_ids');
            $db->prepare("DELETE FROM pm_list_members WHERE list_id = :l")->execute([':l' => $id]);
            $ins = $db->prepare("INSERT IGNORE INTO pm_list_members (list_id, user_id, added_at) VALUES (:l, :u, NOW())");
            foreach (array_unique(array_merge($memberIds, [(int)$user['id']])) as $uid) {
                $ins->execute([':l' => $id, ':u' => $uid]);
            }
        }
        jsonResponse(['success' => true, 'id' => $id]);
    }

    public static function archiveList(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $id = In::int('id');
        $archived = In::int('archived', 1) === 1;
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT space_id FROM pm_lists WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $spaceId = (int)$stmt->fetchColumn();
        PmAccess::requireManageSpace($user, $spaceId);
        $db->prepare("UPDATE pm_lists SET archived_at = " . ($archived ? 'NOW()' : 'NULL') . " WHERE id = :id")->execute([':id' => $id]);
        AuditService::log((int)$user['id'], $archived ? 'pm_list_archive' : 'pm_list_restore', 'pm_list', $id);
        jsonResponse(['success' => true]);
    }

    /**
     * Replace the statuses of a list. statuses = JSON [{id?, name, color, type}] in display order.
     * Tasks in a removed status move to the first remaining "open" status.
     */
    public static function saveStatuses(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $list = PmAccess::loadList($user, In::int('list_id'), true);
        PmAccess::requireManageSpace($user, (int)$list['space_id']);
        $input = In::json('statuses');
        $clean = [];
        foreach ($input as $s) {
            $name = mb_substr(trim((string)($s['name'] ?? '')), 0, 60);
            if ($name === '') {
                continue;
            }
            $type = in_array($s['type'] ?? '', ['open', 'active', 'done'], true) ? $s['type'] : 'active';
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($s['color'] ?? '')) ? strtolower($s['color']) : '#94a3b8';
            $clean[] = ['id' => (int)($s['id'] ?? 0), 'name' => $name, 'type' => $type, 'color' => $color];
        }
        if (empty($clean)) {
            In::fail('A list needs at least one status.');
        }
        if (count($clean) > 20) {
            In::fail('Keep it to 20 statuses or fewer.');
        }

        $db = Database::getConnection();
        $existing = array_column(PmTask::statuses((int)$list['id']), null, 'id');
        $db->beginTransaction();
        $keep = [];
        $upd = $db->prepare("UPDATE pm_statuses SET name = :n, color = :c, type = :t, position = :p WHERE id = :id AND list_id = :l");
        $ins = $db->prepare("INSERT INTO pm_statuses (list_id, name, color, type, position) VALUES (:l, :n, :c, :t, :p)");
        foreach ($clean as $i => $s) {
            if ($s['id'] && isset($existing[$s['id']])) {
                $upd->execute([':n' => $s['name'], ':c' => $s['color'], ':t' => $s['type'], ':p' => $i, ':id' => $s['id'], ':l' => (int)$list['id']]);
                $keep[] = $s['id'];
            } else {
                $ins->execute([':l' => (int)$list['id'], ':n' => $s['name'], ':c' => $s['color'], ':t' => $s['type'], ':p' => $i]);
                $keep[] = (int)$db->lastInsertId();
            }
        }
        $removed = array_diff(array_keys($existing), $keep);
        if ($removed) {
            $fallback = null;
            foreach ($clean as $i => $s) {
                if ($s['type'] === 'open') {
                    $fallback = $keep[$i];
                    break;
                }
            }
            $fallback = $fallback ?: $keep[0];
            $in = implode(',', array_map('intval', $removed));
            $db->prepare("UPDATE pm_tasks SET status_id = :f, updated_at = NOW() WHERE list_id = :l AND status_id IN ({$in})")
               ->execute([':f' => $fallback, ':l' => (int)$list['id']]);
            $db->exec("DELETE FROM pm_statuses WHERE id IN ({$in})");
        }
        // Keep completed_at in step with the status types
        $db->prepare("
            UPDATE pm_tasks t JOIN pm_statuses s ON s.id = t.status_id
            SET t.completed_at = CASE WHEN s.type = 'done' THEN COALESCE(t.completed_at, NOW()) ELSE NULL END
            WHERE t.list_id = :l
        ")->execute([':l' => (int)$list['id']]);
        $db->commit();
        jsonResponse(['success' => true, 'statuses' => PmTask::statuses((int)$list['id'])]);
    }

    /**
     * Archived items the user can restore.
     */
    public static function archived(): void {
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $out = ['spaces' => [], 'folders' => [], 'lists' => [], 'tasks' => []];
        if (PmAccess::isAdmin($user)) {
            $out['spaces'] = $db->query("SELECT id, name, archived_at FROM pm_spaces WHERE archived_at IS NOT NULL ORDER BY archived_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        }
        $spaceIds = array_values(array_filter(PmAccess::visibleSpaceIds($user), function ($sid) use ($user) {
            return PmAccess::canManageSpace($user, $sid);
        }));
        if ($spaceIds) {
            $in = implode(',', $spaceIds);
            $out['folders'] = $db->query("SELECT f.id, f.name, f.archived_at, s.name AS space_name FROM pm_folders f JOIN pm_spaces s ON s.id = f.space_id WHERE f.space_id IN ({$in}) AND f.archived_at IS NOT NULL ORDER BY f.archived_at DESC")->fetchAll(PDO::FETCH_ASSOC);
            $out['lists'] = $db->query("SELECT l.id, l.name, l.archived_at, s.name AS space_name FROM pm_lists l JOIN pm_spaces s ON s.id = l.space_id WHERE l.space_id IN ({$in}) AND l.archived_at IS NOT NULL ORDER BY l.archived_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        }
        $listIds = PmAccess::visibleListIds($user);
        if ($listIds) {
            $out['tasks'] = PmTask::rows('t.list_id IN (' . implode(',', $listIds) . ') AND t.archived_at IS NOT NULL', [], 't.archived_at DESC', 200);
        }
        jsonResponse(['success' => true] + $out);
    }
}
