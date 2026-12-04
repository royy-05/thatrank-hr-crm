<?php
// app/models/PmTask.php - ThatRank Tasks: task data, statuses, assignees, activity

namespace App\Models;

use App\Config\Database;
use App\Services\PmAccess;
use App\Services\PmNotifier;
use PDO;

class PmTask {
    public const PRIORITIES = [0 => 'None', 1 => 'Urgent', 2 => 'High', 3 => 'Normal', 4 => 'Low'];

    public const DEFAULT_STATUSES = [
        ['name' => 'To do',       'color' => '#94a3b8', 'type' => 'open'],
        ['name' => 'In progress', 'color' => '#2b56f0', 'type' => 'active'],
        ['name' => 'Review',      'color' => '#b4600a', 'type' => 'active'],
        ['name' => 'Done',        'color' => '#157f3f', 'type' => 'done'],
    ];

    // ---------------- Statuses ----------------

    public static function statuses(int $listId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT id, name, color, type, position FROM pm_statuses WHERE list_id = :lid ORDER BY position ASC, id ASC");
        $stmt->execute([':lid' => $listId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['position'] = (int)$r['position'];
        }
        return $rows;
    }

    public static function createDefaultStatuses(int $listId, ?array $template = null): void {
        $db = Database::getConnection();
        $stmt = $db->prepare("INSERT INTO pm_statuses (list_id, name, color, type, position) VALUES (:lid, :n, :c, :t, :p)");
        foreach (($template ?: self::DEFAULT_STATUSES) as $i => $s) {
            $stmt->execute([':lid' => $listId, ':n' => $s['name'], ':c' => $s['color'], ':t' => $s['type'], ':p' => $i]);
        }
    }

    public static function defaultStatusId(int $listId): ?int {
        $statuses = self::statuses($listId);
        foreach ($statuses as $s) {
            if ($s['type'] === 'open') {
                return $s['id'];
            }
        }
        return $statuses[0]['id'] ?? null;
    }

    public static function status(int $statusId): ?array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM pm_statuses WHERE id = :id");
        $stmt->execute([':id' => $statusId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // ---------------- Activity ----------------

    public static function log(int $taskId, ?int $userId, string $action, ?string $field = null, $old = null, $new = null): void {
        $db = Database::getConnection();
        $stmt = $db->prepare("
            INSERT INTO pm_activity (task_id, user_id, action, field, old_value, new_value, created_at)
            VALUES (:t, :u, :a, :f, :o, :n, NOW())
        ");
        $stmt->execute([
            ':t' => $taskId,
            ':u' => $userId,
            ':a' => $action,
            ':f' => $field,
            ':o' => $old === null ? null : mb_substr((string)$old, 0, 500),
            ':n' => $new === null ? null : mb_substr((string)$new, 0, 500),
        ]);
    }

    public static function touch(array $taskIds): void {
        $taskIds = array_values(array_filter(array_map('intval', $taskIds)));
        if (empty($taskIds)) {
            return;
        }
        $db = Database::getConnection();
        $db->exec("UPDATE pm_tasks SET updated_at = NOW() WHERE id IN (" . implode(',', $taskIds) . ")");
    }

    public static function userNames(array $ids): array {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }
        $db = Database::getConnection();
        return $db->query("SELECT id, name FROM users WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    // ---------------- People on a task ----------------

    public static function assigneeIds(int $taskId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT user_id FROM pm_task_assignees WHERE task_id = :t ORDER BY assigned_at ASC");
        $stmt->execute([':t' => $taskId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function watcherIds(int $taskId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT user_id FROM pm_task_watchers WHERE task_id = :t");
        $stmt->execute([':t' => $taskId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function addWatchers(int $taskId, array $userIds): void {
        $db = Database::getConnection();
        $stmt = $db->prepare("INSERT IGNORE INTO pm_task_watchers (task_id, user_id, added_at) VALUES (:t, :u, NOW())");
        foreach (array_unique(array_map('intval', $userIds)) as $uid) {
            if ($uid > 0) {
                $stmt->execute([':t' => $taskId, ':u' => $uid]);
            }
        }
    }

    public static function removeWatcher(int $taskId, int $userId): void {
        $db = Database::getConnection();
        $db->prepare("DELETE FROM pm_task_watchers WHERE task_id = :t AND user_id = :u")->execute([':t' => $taskId, ':u' => $userId]);
    }

    /**
     * People who follow a task: assignees, watchers and the creator.
     */
    public static function followerIds(array $task): array {
        $ids = array_merge(self::assigneeIds((int)$task['id']), self::watcherIds((int)$task['id']));
        if (!empty($task['created_by'])) {
            $ids[] = (int)$task['created_by'];
        }
        return array_values(array_unique($ids));
    }

    /**
     * Replace the assignees of a task. Only users who can see the list are kept.
     * Returns ['added' => [...], 'removed' => [...]].
     */
    public static function setAssignees(array $task, array $userIds, int $actorId, bool $notify = true): array {
        $db = Database::getConnection();
        $allowed = PmAccess::listUserIds(['id' => $task['list_id'], 'space_id' => $task['space_id'], 'is_private' => $task['list_private'] ?? 0]);
        $userIds = array_values(array_intersect(array_unique(array_map('intval', $userIds)), $allowed));
        $current = self::assigneeIds((int)$task['id']);
        $added = array_values(array_diff($userIds, $current));
        $removed = array_values(array_diff($current, $userIds));

        if ($removed) {
            $db->exec("DELETE FROM pm_task_assignees WHERE task_id = " . (int)$task['id'] . " AND user_id IN (" . implode(',', $removed) . ")");
        }
        if ($added) {
            $ins = $db->prepare("INSERT IGNORE INTO pm_task_assignees (task_id, user_id, assigned_at) VALUES (:t, :u, NOW())");
            foreach ($added as $uid) {
                $ins->execute([':t' => (int)$task['id'], ':u' => $uid]);
            }
        }
        if ($added || $removed) {
            $names = self::userNames(array_merge($added, $removed));
            foreach ($added as $uid) {
                self::log((int)$task['id'], $actorId, 'assignee_added', 'assignees', null, $names[$uid] ?? ('User ' . $uid));
            }
            foreach ($removed as $uid) {
                self::log((int)$task['id'], $actorId, 'assignee_removed', 'assignees', $names[$uid] ?? ('User ' . $uid), null);
            }
            self::touch([(int)$task['id']]);
            if ($notify && $added) {
                $actorName = self::userNames([$actorId])[$actorId] ?? 'Someone';
                PmNotifier::notify($added, 'task_assigned', $actorId, (int)$task['id'], null,
                    $actorName . ' assigned you: ' . $task['title'],
                    self::where($task));
            }
        }
        return ['added' => $added, 'removed' => $removed];
    }

    public static function where(array $task): string {
        $parts = array_filter([$task['space_name'] ?? null, $task['folder_name'] ?? null, $task['list_name'] ?? null]);
        return implode(' / ', $parts);
    }

    // ---------------- Create / status ----------------

    /**
     * Create a task (or a subtask when parent_id is given). $list comes from PmAccess::loadList.
     */
    public static function create(array $list, array $data, array $actor): int {
        $db = Database::getConnection();
        $statusId = !empty($data['status_id']) ? (int)$data['status_id'] : self::defaultStatusId((int)$list['id']);
        if ($statusId) {
            $st = self::status($statusId);
            if (!$st || (int)$st['list_id'] !== (int)$list['id']) {
                $statusId = self::defaultStatusId((int)$list['id']);
            }
        }
        $st = $statusId ? self::status($statusId) : null;

        $posStmt = $db->prepare("SELECT COALESCE(MAX(position), 0) FROM pm_tasks WHERE list_id = :lid");
        $posStmt->execute([':lid' => (int)$list['id']]);
        $position = (float)$posStmt->fetchColumn() + 1024;

        $stmt = $db->prepare("
            INSERT INTO pm_tasks (list_id, parent_id, status_id, title, description, priority, start_date, due_date, position, created_by, completed_at, external_ref, created_at, updated_at)
            VALUES (:lid, :pid, :sid, :title, :descr, :prio, :start, :due, :pos, :by, :done, :ext, NOW(), NOW())
        ");
        $stmt->execute([
            ':lid'   => (int)$list['id'],
            ':pid'   => !empty($data['parent_id']) ? (int)$data['parent_id'] : null,
            ':sid'   => $statusId,
            ':title' => mb_substr(trim((string)$data['title']), 0, 255),
            ':descr' => $data['description'] ?? null,
            ':prio'  => isset($data['priority']) && isset(self::PRIORITIES[(int)$data['priority']]) ? (int)$data['priority'] : 0,
            ':start' => $data['start_date'] ?? null,
            ':due'   => $data['due_date'] ?? null,
            ':pos'   => $position,
            ':by'    => (int)$actor['id'],
            ':done'  => ($st && $st['type'] === 'done') ? date('Y-m-d H:i:s') : null,
            ':ext'   => $data['external_ref'] ?? null,
        ]);
        $id = (int)$db->lastInsertId();

        self::log($id, (int)$actor['id'], !empty($data['parent_id']) ? 'subtask_created' : 'created', null, null, $data['title']);
        if (!empty($data['parent_id'])) {
            self::log((int)$data['parent_id'], (int)$actor['id'], 'subtask_added', 'subtasks', null, $data['title']);
            self::touch([(int)$data['parent_id']]);
        }
        self::addWatchers($id, [(int)$actor['id']]);

        if (!empty($data['assignee_ids'])) {
            $task = [
                'id' => $id, 'title' => $data['title'], 'list_id' => $list['id'], 'space_id' => $list['space_id'],
                'list_private' => $list['is_private'], 'space_name' => $list['space_name'] ?? null,
                'folder_name' => $list['folder_name'] ?? null, 'list_name' => $list['name'] ?? null,
            ];
            self::setAssignees($task, $data['assignee_ids'], (int)$actor['id'], empty($data['silent']));
        }
        return $id;
    }

    /**
     * Change a task's status. Sets or clears completed_at by status type and alerts followers.
     */
    public static function applyStatus(array $task, int $statusId, array $actor, bool $notify = true): bool {
        $st = self::status($statusId);
        if (!$st || (int)$st['list_id'] !== (int)$task['list_id']) {
            return false;
        }
        if ((int)$task['status_id'] === $statusId) {
            return true;
        }
        $old = $task['status_id'] ? self::status((int)$task['status_id']) : null;
        $db = Database::getConnection();
        $done = $st['type'] === 'done';
        $stmt = $db->prepare("
            UPDATE pm_tasks SET status_id = :sid,
                completed_at = CASE WHEN :done1 = 1 THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([':sid' => $statusId, ':done1' => $done ? 1 : 0, ':id' => (int)$task['id']]);
        self::log((int)$task['id'], (int)$actor['id'], 'updated', 'status', $old['name'] ?? null, $st['name']);
        if ($notify) {
            PmNotifier::notify(self::followerIds($task), 'status_changed', (int)$actor['id'], (int)$task['id'], null,
                $actor['name'] . ' moved "' . $task['title'] . '" to ' . $st['name'],
                self::where($task));
        }
        return true;
    }

    // ---------------- Reading ----------------

    /**
     * Rows for list, board and My work views.
     */
    public static function rows(string $where, array $params, string $order = 't.position ASC, t.id ASC', int $limit = 2000): array {
        $db = Database::getConnection();
        $sql = "
            SELECT t.id, t.list_id, t.parent_id, t.status_id, t.title, t.priority, t.start_date, t.due_date, t.position,
                   t.created_by, t.completed_at, t.archived_at, t.created_at, t.updated_at,
                   l.name AS list_name, l.space_id, l.folder_id, s.name AS space_name, s.color AS space_color, f.name AS folder_name,
                   st.name AS status_name, st.color AS status_color, st.type AS status_type,
                   p.title AS parent_title,
                   (SELECT GROUP_CONCAT(a.user_id ORDER BY a.assigned_at) FROM pm_task_assignees a WHERE a.task_id = t.id) AS assignee_csv,
                   (SELECT COUNT(*) FROM pm_tasks c WHERE c.parent_id = t.id AND c.archived_at IS NULL) AS subtask_count,
                   (SELECT COUNT(*) FROM pm_tasks c JOIN pm_statuses cs ON cs.id = c.status_id
                     WHERE c.parent_id = t.id AND c.archived_at IS NULL AND cs.type = 'done') AS subtask_done,
                   (SELECT COUNT(*) FROM pm_checklist_items ci JOIN pm_checklists cl ON cl.id = ci.checklist_id WHERE cl.task_id = t.id) AS check_total,
                   (SELECT COALESCE(SUM(ci.is_done), 0) FROM pm_checklist_items ci JOIN pm_checklists cl ON cl.id = ci.checklist_id WHERE cl.task_id = t.id) AS check_done,
                   (SELECT COUNT(*) FROM pm_comments cm WHERE cm.task_id = t.id AND cm.deleted_at IS NULL) AS comment_count,
                   (SELECT COUNT(*) FROM pm_attachments at2 WHERE at2.task_id = t.id) AS attachment_count
            FROM pm_tasks t
            JOIN pm_lists l ON l.id = t.list_id
            JOIN pm_spaces s ON s.id = l.space_id
            LEFT JOIN pm_folders f ON f.id = l.folder_id
            LEFT JOIN pm_statuses st ON st.id = t.status_id
            LEFT JOIN pm_tasks p ON p.id = t.parent_id
            WHERE {$where}
            ORDER BY {$order}
            LIMIT " . (int)$limit;
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            foreach (['id', 'list_id', 'parent_id', 'status_id', 'priority', 'created_by', 'space_id', 'folder_id',
                      'subtask_count', 'subtask_done', 'check_total', 'check_done', 'comment_count', 'attachment_count'] as $k) {
                $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            }
            $r['position'] = (float)$r['position'];
            $r['assignee_ids'] = $r['assignee_csv'] ? array_map('intval', explode(',', $r['assignee_csv'])) : [];
            unset($r['assignee_csv']);
        }
        return $rows;
    }

    public static function checklists(int $taskId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT id, name, position FROM pm_checklists WHERE task_id = :t ORDER BY position ASC, id ASC");
        $stmt->execute([':t' => $taskId]);
        $lists = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = $db->prepare("SELECT id, content, is_done, position, done_by, done_at FROM pm_checklist_items WHERE checklist_id = :c ORDER BY position ASC, id ASC");
        foreach ($lists as &$cl) {
            $cl['id'] = (int)$cl['id'];
            $items->execute([':c' => $cl['id']]);
            $cl['items'] = array_map(function ($i) {
                $i['id'] = (int)$i['id'];
                $i['is_done'] = (int)$i['is_done'] === 1;
                $i['done_by'] = $i['done_by'] === null ? null : (int)$i['done_by'];
                return $i;
            }, $items->fetchAll(PDO::FETCH_ASSOC));
        }
        return $lists;
    }

    public static function attachments(int $taskId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT id, original_name, mime_type, size_bytes, uploaded_by, created_at FROM pm_attachments WHERE task_id = :t ORDER BY created_at DESC");
        $stmt->execute([':t' => $taskId]);
        return array_map(function ($a) {
            $a['id'] = (int)$a['id'];
            $a['size_bytes'] = (int)$a['size_bytes'];
            $a['uploaded_by'] = $a['uploaded_by'] === null ? null : (int)$a['uploaded_by'];
            return $a;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function activity(int $taskId, int $limit = 300): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT id, user_id, action, field, old_value, new_value, created_at FROM pm_activity WHERE task_id = :t ORDER BY id DESC LIMIT " . (int)$limit);
        $stmt->execute([':t' => $taskId]);
        return array_map(function ($a) {
            $a['id'] = (int)$a['id'];
            $a['user_id'] = $a['user_id'] === null ? null : (int)$a['user_id'];
            return $a;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
