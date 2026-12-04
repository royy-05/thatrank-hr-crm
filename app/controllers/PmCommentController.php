<?php
// app/controllers/PmCommentController.php - Comments, mentions, assigned comments, activity

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\PmTask;
use App\Services\PmAccess;
use App\Services\PmInput as In;
use App\Services\PmNotifier;
use PDO;

class PmCommentController {
    public static function index(): void {
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('task_id'));
        $db = Database::getConnection();
        $stmt = $db->prepare("
            SELECT c.id, c.user_id, c.body, c.assigned_to, c.resolved_at, c.edited_at, c.created_at,
                   (SELECT GROUP_CONCAT(m.user_id) FROM pm_comment_mentions m WHERE m.comment_id = c.id) AS mention_csv
            FROM pm_comments c
            WHERE c.task_id = :t AND c.deleted_at IS NULL
            ORDER BY c.created_at ASC, c.id ASC
        ");
        $stmt->execute([':t' => (int)$task['id']]);
        $canManage = PmAccess::canManageSpace($user, (int)$task['space_id']);
        $canEditTask = PmAccess::canEditTask($user, $task);
        $comments = array_map(function ($c) use ($user, $canManage, $canEditTask) {
            $mine = (int)$c['user_id'] === (int)$user['id'];
            return [
                'id'          => (int)$c['id'],
                'user_id'     => $c['user_id'] === null ? null : (int)$c['user_id'],
                'body'        => $c['body'],
                'assigned_to' => $c['assigned_to'] === null ? null : (int)$c['assigned_to'],
                'resolved'    => (bool)$c['resolved_at'],
                'edited'      => (bool)$c['edited_at'],
                'created_at'  => $c['created_at'],
                'mentions'    => $c['mention_csv'] ? array_map('intval', explode(',', $c['mention_csv'])) : [],
                'can_edit'    => $mine,
                'can_delete'  => $mine || $canManage,
                'can_resolve' => $mine || $canEditTask || (int)$c['assigned_to'] === (int)$user['id'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        jsonResponse(['success' => true, 'comments' => $comments, 'activity' => PmTask::activity((int)$task['id'])]);
    }

    public static function create(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $task = PmAccess::loadTask($user, In::int('task_id'), false);
        $body = In::str('body', 10000);
        if ($body === '') {
            In::fail('Write a comment first.');
        }
        $list = ['id' => $task['list_id'], 'space_id' => $task['space_id'], 'is_private' => $task['list_private']];
        $people = PmAccess::listUserIds($list);
        $mentions = array_values(array_intersect(In::ids('mention_ids'), $people));
        $assignedTo = In::int('assigned_to');
        if ($assignedTo && !in_array($assignedTo, $people, true)) {
            In::fail('That person cannot see this task.');
        }

        $db = Database::getConnection();
        $db->prepare("INSERT INTO pm_comments (task_id, user_id, body, assigned_to, created_at) VALUES (:t, :u, :b, :a, NOW())")
           ->execute([':t' => (int)$task['id'], ':u' => (int)$user['id'], ':b' => $body, ':a' => $assignedTo ?: null]);
        $commentId = (int)$db->lastInsertId();
        if ($mentions) {
            $ins = $db->prepare("INSERT IGNORE INTO pm_comment_mentions (comment_id, user_id) VALUES (:c, :u)");
            foreach ($mentions as $uid) {
                $ins->execute([':c' => $commentId, ':u' => $uid]);
            }
        }
        PmTask::addWatchers((int)$task['id'], [(int)$user['id']]);
        PmTask::touch([(int)$task['id']]);

        $snippet = mb_strimwidth(preg_replace('/\s+/', ' ', $body), 0, 160, '...');
        $actor = (string)$user['name'];
        $notified = [];
        if ($assignedTo) {
            PmNotifier::notify([$assignedTo], 'comment_assigned', (int)$user['id'], (int)$task['id'], $commentId,
                $actor . ' assigned you a comment on "' . $task['title'] . '"', $snippet);
            $notified[] = $assignedTo;
        }
        $mentionTargets = array_values(array_diff($mentions, $notified));
        if ($mentionTargets) {
            PmNotifier::notify($mentionTargets, 'mentioned', (int)$user['id'], (int)$task['id'], $commentId,
                $actor . ' mentioned you on "' . $task['title'] . '"', $snippet);
            $notified = array_merge($notified, $mentionTargets);
        }
        $followers = array_values(array_diff(PmTask::followerIds($task), $notified));
        if ($followers) {
            PmNotifier::notify($followers, 'comment_added', (int)$user['id'], (int)$task['id'], $commentId,
                $actor . ' commented on "' . $task['title'] . '"', $snippet);
        }
        jsonResponse(['success' => true, 'id' => $commentId]);
    }

    private static function load(array $user): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM pm_comments WHERE id = :id AND deleted_at IS NULL");
        $stmt->execute([':id' => In::int('id')]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            In::fail('Comment not found.', 404);
        }
        $task = PmAccess::loadTask($user, (int)$c['task_id']);
        return [$c, $task];
    }

    public static function update(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        [$c, $task] = self::load($user);
        if ((int)$c['user_id'] !== (int)$user['id']) {
            In::fail('You can only edit your own comments.', 403);
        }
        $body = In::str('body', 10000);
        if ($body === '') {
            In::fail('A comment cannot be empty.');
        }
        Database::getConnection()->prepare("UPDATE pm_comments SET body = :b, edited_at = NOW() WHERE id = :id")
            ->execute([':b' => $body, ':id' => (int)$c['id']]);
        jsonResponse(['success' => true]);
    }

    public static function delete(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        [$c, $task] = self::load($user);
        if ((int)$c['user_id'] !== (int)$user['id'] && !PmAccess::canManageSpace($user, (int)$task['space_id'])) {
            In::fail('You can only delete your own comments.', 403);
        }
        Database::getConnection()->prepare("UPDATE pm_comments SET deleted_at = NOW() WHERE id = :id")->execute([':id' => (int)$c['id']]);
        PmTask::touch([(int)$task['id']]);
        jsonResponse(['success' => true]);
    }

    public static function resolve(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        [$c, $task] = self::load($user);
        $allowed = (int)$c['user_id'] === (int)$user['id'] || (int)$c['assigned_to'] === (int)$user['id'] || PmAccess::canEditTask($user, $task);
        if (!$allowed) {
            In::fail('You cannot resolve this comment.', 403);
        }
        $resolved = In::int('resolved', 1) === 1;
        Database::getConnection()->prepare("UPDATE pm_comments SET resolved_at = " . ($resolved ? 'NOW()' : 'NULL') . " WHERE id = :id")
            ->execute([':id' => (int)$c['id']]);
        jsonResponse(['success' => true]);
    }
}
