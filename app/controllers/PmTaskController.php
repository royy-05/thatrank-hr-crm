<?php
// app/controllers/PmTaskController.php - Tasks, subtasks, checklists, attachments, bulk actions

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\PmTask;
use App\Services\PmAccess;
use App\Services\PmInput as In;
use PDO;

class PmTaskController {
    public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    public const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'zip', 'mp4', 'mov', 'mp3', 'svg'];

    private static function storageDir(): string {
        return dirname(__DIR__, 2) . '/storage/pm_files';
    }

    public static function deleteStoredFile(string $storedName): void {
        $path = self::storageDir() . '/' . $storedName;
        if (strpos($storedName, '..') === false && is_file($path)) {
            @unlink($path);
        }
    }

    // ---------------- Reading ----------------

    /**
     * Tasks of one list, or of every visible list (scope=everything).
     */
    public static function index(): void {
        $user = PmAccess::requireTasksModule();
        [$where, $params] = self::scopeWhere($user);
        $where .= ' AND t.archived_at IS NULL';
        if (In::int('include_done', 1) === 0) {
            $where .= " AND (st.type IS NULL OR st.type <> 'done')";
        }
        $q = In::str('q', 100);
        if ($q !== '') {
            $where .= ' AND t.title LIKE :q';
            $params[':q'] = '%' . $q . '%';
        }
        $assignee = In::raw('assignee');
        if ($assignee === 'me') {
            $assignee = (int)$user['id'];
        }
        if (is_numeric($assignee) && (int)$assignee > 0) {
            $where .= ' AND EXISTS (SELECT 1 FROM pm_task_assignees a2 WHERE a2.task_id = t.id AND a2.user_id = :asg)';
            $params[':asg'] = (int)$assignee;
        }
        $tasks = PmTask::rows($where, $params, 't.position ASC, t.id ASC', 3000);
        jsonResponse(['success' => true, 'tasks' => $tasks, 'server_time' => date('Y-m-d H:i:s')]);
    }

    /**
     * Rows changed since a time, for live refresh every 20 seconds. Archived rows are included so screens drop them.
     */
    public static function changes(): void {
        $user = PmAccess::requireTasksModule();
        [$where, $params] = self::scopeWhere($user);
        $since = In::str('since', 19);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
            In::fail('Bad since value.');
        }
        $where .= ' AND t.updated_at >= :since';
        $params[':since'] = $since;
        $tasks = PmTask::rows($where, $params, 't.updated_at ASC', 500);
        jsonResponse(['success' => true, 'tasks' => $tasks, 'server_time' => date('Y-m-d H:i:s')]);
    }

    private static function scopeWhere(array $user): array {
        if (In::raw('scope') === 'everything') {
            $ids = PmAccess::visibleListIds($user);
            if (empty($ids)) {
                jsonResponse(['success' => true, 'tasks' => [], 'server_time' => date('Y-m-d H:i:s')]);
            }
            return ['t.list_id IN (' . implode(',', $ids) . ')', []];
        }
        $list = PmAccess::loadList($user, In::int('list_id'), true);
        return ['t.list_id = :lid', [':lid' => (int)$list['id']]];
    }

    /**
     * Everything the task panel needs in one call.
     */
    public static function get(): void {
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'));
        $id = (int)$task['id'];
        $row = PmTask::rows('t.id = :id', [':id' => $id])[0];
        $row['description'] = $task['description'];
        $row['archived'] = (bool)$task['archived_at'];
        $list = ['id' => $task['list_id'], 'space_id' => $task['space_id'], 'is_private' => $task['list_private']];
        $watchers = PmTask::watcherIds($id);
        jsonResponse([
            'success'     => true,
            'task'        => $row,
            'statuses'    => PmTask::statuses((int)$task['list_id']),
            'subtasks'    => PmTask::rows('t.parent_id = :id AND t.archived_at IS NULL', [':id' => $id]),
            'checklists'  => PmTask::checklists($id),
            'attachments' => PmTask::attachments($id),
            'watcher_ids' => $watchers,
            'is_watching' => in_array((int)$user['id'], $watchers, true),
            'people'      => PmAccess::listUserIds($list),
            'can_edit'    => PmAccess::canEditTask($user, $task),
            'can_manage'  => PmAccess::canManageSpace($user, (int)$task['space_id']),
        ]);
    }

    /**
     * Tasks assigned to me: everything open, plus what I finished in the last 7 days.
     */
    public static function my(): void {
        $user = PmAccess::requireTasksModule();
        $ids = PmAccess::visibleListIds($user);
        if (empty($ids)) {
            jsonResponse(['success' => true, 'tasks' => [], 'today' => date('Y-m-d')]);
        }
        $where = 't.list_id IN (' . implode(',', $ids) . ') AND t.archived_at IS NULL
            AND EXISTS (SELECT 1 FROM pm_task_assignees a2 WHERE a2.task_id = t.id AND a2.user_id = :me)
            AND (st.type IS NULL OR st.type <> \'done\' OR t.completed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))';
        $tasks = PmTask::rows($where, [':me' => (int)$user['id']], 'ISNULL(t.due_date), t.due_date ASC, t.priority = 0, t.priority ASC, t.id ASC', 1000);
        jsonResponse(['success' => true, 'tasks' => $tasks, 'today' => date('Y-m-d')]);
    }

    // ---------------- Writing ----------------

    public static function create(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $list = PmAccess::loadList($user, In::int('list_id'));
        $title = In::str('title', 255);
        if ($title === '') {
            In::fail('Give the task a name.');
        }
        $parentId = In::int('parent_id') ?: null;
        if ($parentId) {
            $parent = PmAccess::loadTask($user, $parentId, false);
            if ((int)$parent['list_id'] !== (int)$list['id']) {
                In::fail('A subtask must be in the same list as its parent.');
            }
            if (!empty($parent['parent_id'])) {
                In::fail('Subtasks cannot have their own subtasks.');
            }
        }
        $due = In::date('due_date');
        $start = In::date('start_date');
        if ($due === false || $start === false) {
            In::fail('Dates must look like 2026-12-31.');
        }
        if ($start && $due && $start > $due) {
            In::fail('Start date is after the due date.');
        }
        $id = PmTask::create($list, [
            'title'        => $title,
            'parent_id'    => $parentId,
            'status_id'    => In::int('status_id') ?: null,
            'priority'     => In::int('priority'),
            'due_date'     => $due,
            'start_date'   => $start,
            'description'  => In::str('description', 60000) ?: null,
            'assignee_ids' => In::ids('assignee_ids'),
        ], $user);
        $row = PmTask::rows('t.id = :id', [':id' => $id])[0];
        jsonResponse(['success' => true, 'id' => $id, 'task' => $row]);
    }

    /**
     * Update any of: title, description, priority, start_date, due_date, status_id, list_id.
     */
    public static function update(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'), false);
        PmAccess::requireEditTask($user, $task);
        $id = (int)$task['id'];
        $db = Database::getConnection();
        $sets = [];
        $params = [':id' => $id];

        if (In::has('title')) {
            $title = In::str('title', 255);
            if ($title === '') {
                In::fail('A task needs a name.');
            }
            if ($title !== $task['title']) {
                $sets[] = 'title = :title';
                $params[':title'] = $title;
                PmTask::log($id, (int)$user['id'], 'updated', 'title', $task['title'], $title);
            }
        }
        if (In::has('description')) {
            $desc = In::str('description', 60000);
            if ($desc !== (string)$task['description']) {
                $sets[] = 'description = :descr';
                $params[':descr'] = $desc === '' ? null : $desc;
                PmTask::log($id, (int)$user['id'], 'updated', 'description', null, null);
            }
        }
        if (In::has('priority')) {
            $p = In::int('priority');
            if (!isset(PmTask::PRIORITIES[$p])) {
                In::fail('Unknown priority.');
            }
            if ($p !== (int)$task['priority']) {
                $sets[] = 'priority = :prio';
                $params[':prio'] = $p;
                PmTask::log($id, (int)$user['id'], 'updated', 'priority', PmTask::PRIORITIES[(int)$task['priority']], PmTask::PRIORITIES[$p]);
            }
        }
        $start = $task['start_date'];
        $due = $task['due_date'];
        foreach (['start_date', 'due_date'] as $f) {
            if (In::has($f)) {
                $v = In::date($f);
                if ($v === false) {
                    In::fail('Dates must look like 2026-12-31.');
                }
                if ($v !== $task[$f]) {
                    $sets[] = "{$f} = :{$f}";
                    $params[":{$f}"] = $v;
                    PmTask::log($id, (int)$user['id'], 'updated', $f, $task[$f], $v);
                }
                if ($f === 'start_date') {
                    $start = $v;
                } else {
                    $due = $v;
                }
            }
        }
        if ($start && $due && $start > $due) {
            In::fail('Start date is after the due date.');
        }

        if ($sets) {
            $db->prepare("UPDATE pm_tasks SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = :id")->execute($params);
        }

        if (In::has('list_id') && In::int('list_id') !== (int)$task['list_id']) {
            self::moveToList($user, $task, In::int('list_id'));
            $task = PmAccess::loadTask($user, $id);
        }
        if (In::has('status_id') && In::int('status_id') !== (int)$task['status_id']) {
            if (!PmTask::applyStatus($task, In::int('status_id'), $user)) {
                In::fail('That status does not belong to this list.');
            }
        }
        $row = PmTask::rows('t.id = :id', [':id' => $id])[0];
        jsonResponse(['success' => true, 'task' => $row]);
    }

    private static function moveToList(array $user, array $task, int $targetListId): void {
        if (!empty($task['parent_id'])) {
            In::fail('Move the parent task; its subtasks move with it.');
        }
        $target = PmAccess::loadList($user, $targetListId);
        $db = Database::getConnection();
        $oldStatus = $task['status_id'] ? PmTask::status((int)$task['status_id']) : null;
        $targetStatuses = PmTask::statuses((int)$target['id']);
        $newStatusId = null;
        foreach ($targetStatuses as $s) {
            if ($oldStatus && mb_strtolower($s['name']) === mb_strtolower($oldStatus['name'])) {
                $newStatusId = $s['id'];
                break;
            }
        }
        if (!$newStatusId && $oldStatus) {
            foreach ($targetStatuses as $s) {
                if ($s['type'] === $oldStatus['type']) {
                    $newStatusId = $s['id'];
                    break;
                }
            }
        }
        $newStatusId = $newStatusId ?: PmTask::defaultStatusId((int)$target['id']);
        $ids = array_merge([(int)$task['id']], array_map('intval', $db->query("SELECT id FROM pm_tasks WHERE parent_id = " . (int)$task['id'])->fetchAll(PDO::FETCH_COLUMN)));
        $in = implode(',', $ids);
        $db->prepare("UPDATE pm_tasks SET list_id = :l, status_id = :s, updated_at = NOW() WHERE id IN ({$in})")
           ->execute([':l' => (int)$target['id'], ':s' => $newStatusId]);
        // Assignees who cannot see the new list are removed
        $allowed = PmAccess::listUserIds($target);
        if ($allowed) {
            $db->exec("DELETE FROM pm_task_assignees WHERE task_id IN ({$in}) AND user_id NOT IN (" . implode(',', $allowed) . ")");
        }
        PmTask::log((int)$task['id'], (int)$user['id'], 'moved', 'list', $task['list_name'], $target['name']);
    }

    public static function assignees(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'), false);
        PmAccess::requireEditTask($user, $task);
        $result = PmTask::setAssignees($task, In::ids('user_ids'), (int)$user['id']);
        jsonResponse(['success' => true, 'assignee_ids' => PmTask::assigneeIds((int)$task['id'])] + $result);
    }

    public static function watch(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'));
        if (In::int('watch', 1) === 1) {
            PmTask::addWatchers((int)$task['id'], [(int)$user['id']]);
        } else {
            PmTask::removeWatcher((int)$task['id'], (int)$user['id']);
        }
        jsonResponse(['success' => true, 'watcher_ids' => PmTask::watcherIds((int)$task['id'])]);
    }

    /**
     * Drag and drop: new status and place between two neighbours (before_id / after_id).
     */
    public static function move(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'), false);
        PmAccess::requireEditTask($user, $task);
        $db = Database::getConnection();
        $pos = function (int $id) use ($db, $task) {
            if ($id <= 0) {
                return null;
            }
            $stmt = $db->prepare("SELECT position FROM pm_tasks WHERE id = :id AND list_id = :l");
            $stmt->execute([':id' => $id, ':l' => (int)$task['list_id']]);
            $v = $stmt->fetchColumn();
            return $v === false ? null : (float)$v;
        };
        $prev = $pos(In::int('after_id'));   // the card above
        $next = $pos(In::int('before_id'));  // the card below
        if ($prev !== null && $next !== null) {
            $newPos = ($prev + $next) / 2;
        } elseif ($prev !== null) {
            $newPos = $prev + 1024;
        } elseif ($next !== null) {
            $newPos = $next - 1024;
        } else {
            $newPos = (float)$task['position'];
        }
        $db->prepare("UPDATE pm_tasks SET position = :p, updated_at = NOW() WHERE id = :id")->execute([':p' => $newPos, ':id' => (int)$task['id']]);
        if (In::int('status_id') > 0 && In::int('status_id') !== (int)$task['status_id']) {
            if (!PmTask::applyStatus($task, In::int('status_id'), $user)) {
                In::fail('That status does not belong to this list.');
            }
        }
        $row = PmTask::rows('t.id = :id', [':id' => (int)$task['id']])[0];
        jsonResponse(['success' => true, 'task' => $row]);
    }

    /**
     * Bulk change. action: status | assign | unassign | due_date | priority | move | archive
     * Tasks the user may not edit are skipped and counted.
     */
    public static function bulk(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $ids = In::ids('ids');
        $action = In::str('action', 20);
        if (empty($ids)) {
            In::fail('Pick at least one task.');
        }
        if (count($ids) > 500) {
            In::fail('Up to 500 tasks at a time.');
        }
        $db = Database::getConnection();
        $done = 0;
        $skipped = 0;
        $statusName = null;
        if ($action === 'status') {
            $st = PmTask::status(In::int('value'));
            $statusName = $st['name'] ?? null;
        }
        foreach ($ids as $tid) {
            $stmt = $db->prepare("SELECT t.*, l.space_id, l.name AS list_name, l.is_private AS list_private, s.name AS space_name, f.name AS folder_name
                FROM pm_tasks t JOIN pm_lists l ON l.id = t.list_id JOIN pm_spaces s ON s.id = l.space_id LEFT JOIN pm_folders f ON f.id = l.folder_id WHERE t.id = :id");
            $stmt->execute([':id' => $tid]);
            $task = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$task || $task['archived_at']
                || !PmAccess::canSeeList($user, ['id' => $task['list_id'], 'space_id' => $task['space_id'], 'is_private' => $task['list_private']])
                || !PmAccess::canEditTask($user, $task)) {
                $skipped++;
                continue;
            }
            $ok = true;
            switch ($action) {
                case 'status':
                    // Bulk status works by status name so it spans lists with matching statuses
                    $target = null;
                    foreach (PmTask::statuses((int)$task['list_id']) as $s) {
                        if ($statusName !== null && mb_strtolower($s['name']) === mb_strtolower($statusName)) {
                            $target = $s['id'];
                        }
                    }
                    $ok = $target ? PmTask::applyStatus($task, $target, $user) : false;
                    break;
                case 'assign':
                    $cur = PmTask::assigneeIds($tid);
                    PmTask::setAssignees($task, array_merge($cur, [In::int('value')]), (int)$user['id']);
                    break;
                case 'unassign':
                    $cur = PmTask::assigneeIds($tid);
                    PmTask::setAssignees($task, array_diff($cur, [In::int('value')]), (int)$user['id']);
                    break;
                case 'due_date':
                    $v = In::date('value');
                    if ($v === false) {
                        In::fail('Dates must look like 2026-12-31.');
                    }
                    $db->prepare("UPDATE pm_tasks SET due_date = :d, updated_at = NOW() WHERE id = :id")->execute([':d' => $v, ':id' => $tid]);
                    PmTask::log($tid, (int)$user['id'], 'updated', 'due_date', $task['due_date'], $v);
                    break;
                case 'priority':
                    $p = In::int('value');
                    if (!isset(PmTask::PRIORITIES[$p])) {
                        In::fail('Unknown priority.');
                    }
                    $db->prepare("UPDATE pm_tasks SET priority = :p, updated_at = NOW() WHERE id = :id")->execute([':p' => $p, ':id' => $tid]);
                    PmTask::log($tid, (int)$user['id'], 'updated', 'priority', PmTask::PRIORITIES[(int)$task['priority']], PmTask::PRIORITIES[$p]);
                    break;
                case 'move':
                    if (!empty($task['parent_id'])) {
                        $ok = false;
                        break;
                    }
                    self::moveToList($user, $task, In::int('value'));
                    break;
                case 'archive':
                    $db->prepare("UPDATE pm_tasks SET archived_at = NOW(), updated_at = NOW() WHERE id = :id OR parent_id = :id2")->execute([':id' => $tid, ':id2' => $tid]);
                    PmTask::log($tid, (int)$user['id'], 'archived');
                    break;
                default:
                    In::fail('Unknown bulk action.');
            }
            $ok ? $done++ : $skipped++;
        }
        jsonResponse(['success' => true, 'updated' => $done, 'skipped' => $skipped]);
    }

    public static function archive(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('id'));
        PmAccess::requireEditTask($user, $task);
        $archived = In::int('archived', 1) === 1;
        $db = Database::getConnection();
        $db->prepare("UPDATE pm_tasks SET archived_at = " . ($archived ? 'NOW()' : 'NULL') . ", updated_at = NOW() WHERE id = :id OR parent_id = :id2")
           ->execute([':id' => (int)$task['id'], ':id2' => (int)$task['id']]);
        PmTask::log((int)$task['id'], (int)$user['id'], $archived ? 'archived' : 'restored');
        jsonResponse(['success' => true]);
    }

    // ---------------- Checklists ----------------

    private static function checklistTask(array $user, int $checklistId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT task_id FROM pm_checklists WHERE id = :id");
        $stmt->execute([':id' => $checklistId]);
        $taskId = (int)$stmt->fetchColumn();
        if (!$taskId) {
            In::fail('Checklist not found.', 404);
        }
        return PmAccess::loadTask($user, $taskId, false);
    }

    public static function saveChecklist(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $name = In::str('name', 120) ?: 'Checklist';
        $id = In::int('id');
        if ($id > 0) {
            $task = self::checklistTask($user, $id);
            $db->prepare("UPDATE pm_checklists SET name = :n WHERE id = :id")->execute([':n' => $name, ':id' => $id]);
        } else {
            $task = PmAccess::loadTask($user, In::int('task_id'), false);
            $pos = $db->prepare("SELECT COALESCE(MAX(position), 0) + 1 FROM pm_checklists WHERE task_id = :t");
            $pos->execute([':t' => (int)$task['id']]);
            $db->prepare("INSERT INTO pm_checklists (task_id, name, position, created_at) VALUES (:t, :n, :p, NOW())")
               ->execute([':t' => (int)$task['id'], ':n' => $name, ':p' => (int)$pos->fetchColumn()]);
            $id = (int)$db->lastInsertId();
            PmTask::log((int)$task['id'], (int)$user['id'], 'checklist_added', 'checklist', null, $name);
        }
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'id' => $id, 'checklists' => PmTask::checklists((int)$task['id'])]);
    }

    public static function deleteChecklist(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $id = In::int('id');
        $task = self::checklistTask($user, $id);
        PmAccess::requireEditTask($user, $task);
        $db = Database::getConnection();
        $db->prepare("DELETE FROM pm_checklists WHERE id = :id")->execute([':id' => $id]);
        PmTask::log((int)$task['id'], (int)$user['id'], 'checklist_removed', 'checklist');
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'checklists' => PmTask::checklists((int)$task['id'])]);
    }

    public static function saveItem(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $content = In::str('content', 500);
        if ($content === '') {
            In::fail('Write something for the item.');
        }
        $id = In::int('id');
        if ($id > 0) {
            $stmt = $db->prepare("SELECT checklist_id FROM pm_checklist_items WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $task = self::checklistTask($user, (int)$stmt->fetchColumn());
            $db->prepare("UPDATE pm_checklist_items SET content = :c WHERE id = :id")->execute([':c' => $content, ':id' => $id]);
        } else {
            $checklistId = In::int('checklist_id');
            $task = self::checklistTask($user, $checklistId);
            $pos = $db->prepare("SELECT COALESCE(MAX(position), 0) + 1 FROM pm_checklist_items WHERE checklist_id = :c");
            $pos->execute([':c' => $checklistId]);
            $db->prepare("INSERT INTO pm_checklist_items (checklist_id, content, position, created_at) VALUES (:c, :t, :p, NOW())")
               ->execute([':c' => $checklistId, ':t' => $content, ':p' => (int)$pos->fetchColumn()]);
            $id = (int)$db->lastInsertId();
        }
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'id' => $id, 'checklists' => PmTask::checklists((int)$task['id'])]);
    }

    public static function toggleItem(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $id = In::int('id');
        $stmt = $db->prepare("SELECT checklist_id, content FROM pm_checklist_items WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            In::fail('Item not found.', 404);
        }
        $task = self::checklistTask($user, (int)$item['checklist_id']);
        $done = In::int('done', 1) === 1;
        $db->prepare("UPDATE pm_checklist_items SET is_done = :d, done_by = :u, done_at = " . ($done ? 'NOW()' : 'NULL') . " WHERE id = :id")
           ->execute([':d' => $done ? 1 : 0, ':u' => $done ? (int)$user['id'] : null, ':id' => $id]);
        PmTask::log((int)$task['id'], (int)$user['id'], $done ? 'checklist_checked' : 'checklist_unchecked', 'checklist', null, $item['content']);
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'checklists' => PmTask::checklists((int)$task['id'])]);
    }

    public static function deleteItem(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $id = In::int('id');
        $stmt = $db->prepare("SELECT checklist_id FROM pm_checklist_items WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $task = self::checklistTask($user, (int)$stmt->fetchColumn());
        PmAccess::requireEditTask($user, $task);
        $db->prepare("DELETE FROM pm_checklist_items WHERE id = :id")->execute([':id' => $id]);
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'checklists' => PmTask::checklists((int)$task['id'])]);
    }

    // ---------------- Attachments ----------------

    public static function upload(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        // A body bigger than post_max_size arrives with $_POST and $_FILES empty
        if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            In::fail('Files can be up to 10 MB.');
        }
        $task = PmAccess::loadTask($user, In::int('task_id'), false);
        $file = $_FILES['file'] ?? null;
        if (!$file || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
            In::fail($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE ? 'Files can be up to 10 MB.' : 'No file received.');
        }
        if ((int)$file['size'] > self::MAX_UPLOAD_BYTES) {
            In::fail('Files can be up to 10 MB.');
        }
        $original = basename(str_replace('\\', '/', (string)$file['name']));
        $original = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $original), 0, 200) ?: 'file';
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXT, true)) {
            In::fail('That file type is not allowed. Use images, PDF, Office files, CSV, TXT, ZIP, MP4, MOV or MP3.');
        }
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
        $mime = $finfo ? (finfo_file($finfo, $file['tmp_name']) ?: 'application/octet-stream') : 'application/octet-stream';
        if (in_array($mime, ['text/html', 'application/x-httpd-php', 'text/x-php', 'application/x-php'], true)) {
            In::fail('That file type is not allowed.');
        }

        $sub = date('Y/m');
        $dir = self::storageDir() . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            In::fail('Upload folder is not writable on the server.', 500);
        }
        $stored = $sub . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], self::storageDir() . '/' . $stored)) {
            In::fail('Could not save the file.', 500);
        }
        $db = Database::getConnection();
        $db->prepare("INSERT INTO pm_attachments (task_id, original_name, stored_name, mime_type, size_bytes, uploaded_by, created_at) VALUES (:t, :o, :s, :m, :b, :u, NOW())")
           ->execute([':t' => (int)$task['id'], ':o' => $original, ':s' => $stored, ':m' => $mime, ':b' => (int)$file['size'], ':u' => (int)$user['id']]);
        PmTask::log((int)$task['id'], (int)$user['id'], 'attachment_added', 'attachments', null, $original);
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'attachments' => PmTask::attachments((int)$task['id'])]);
    }

    public static function download(): void {
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM pm_attachments WHERE id = :id");
        $stmt->execute([':id' => In::int('id')]);
        $att = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$att) {
            In::fail('File not found.', 404);
        }
        PmAccess::loadTask($user, (int)$att['task_id']);
        $path = self::storageDir() . '/' . $att['stored_name'];
        if (strpos($att['stored_name'], '..') !== false || !is_file($path)) {
            In::fail('File is missing on the server.', 404);
        }
        $inline = In::int('inline') === 1 && preg_match('#^image/(png|jpeg|gif|webp)$#', $att['mime_type']);
        $safeName = str_replace(['"', "\r", "\n"], '', $att['original_name']);
        header('Content-Type: ' . ($inline ? $att['mime_type'] : 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($att['original_name']));
        header('Cache-Control: private, max-age=0');
        readfile($path);
        exit;
    }

    public static function deleteAttachment(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM pm_attachments WHERE id = :id");
        $stmt->execute([':id' => In::int('id')]);
        $att = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$att) {
            In::fail('File not found.', 404);
        }
        $task = PmAccess::loadTask($user, (int)$att['task_id']);
        if ((int)$att['uploaded_by'] !== (int)$user['id'] && !PmAccess::canEditTask($user, $task)) {
            In::fail('Only the uploader or someone who can edit the task can remove this file.', 403);
        }
        $db->prepare("DELETE FROM pm_attachments WHERE id = :id")->execute([':id' => (int)$att['id']]);
        self::deleteStoredFile($att['stored_name']);
        PmTask::log((int)$task['id'], (int)$user['id'], 'attachment_removed', 'attachments', $att['original_name'], null);
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true, 'attachments' => PmTask::attachments((int)$task['id'])]);
    }
}
