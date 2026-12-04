<?php
// app/services/PmNotifier.php - ThatRank Tasks alerts
//
// Every alert lands in the in-app inbox (pm_notifications) at once.
// Email (Hostinger SMTP) and browser push go through notifications_queue
// and are sent by cron/dispatch_notifications.php within a minute.

namespace App\Services;

use App\Config\Database;
use PDO;

class PmNotifier {
    public const TYPES = [
        'task_assigned'    => 'Assigned to me',
        'mentioned'        => 'Mentions',
        'comment_added'    => 'Comments on my tasks',
        'comment_assigned' => 'Comments assigned to me',
        'status_changed'   => 'Status changes on my tasks',
        'due_soon'         => 'Due today or tomorrow',
        'overdue'          => 'Overdue tasks',
    ];

    public static function appUrl(): string {
        $url = trim($_ENV['APP_URL'] ?? '');
        if ($url === '' || str_contains($url, 'localhost')) {
            return 'https://team.thatrank.com';
        }
        return rtrim($url, '/');
    }

    public static function taskUrl(int $taskId): string {
        return self::appUrl() . '/#tasks:t' . $taskId;
    }

    /**
     * Channel switches for a user. Missing rows mean email and push are on.
     */
    public static function prefs(int $userId): array {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT type, email, push FROM pm_notification_prefs WHERE user_id = :uid");
        $stmt->execute([':uid' => $userId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[$r['type']] = ['email' => (int)$r['email'] === 1, 'push' => (int)$r['push'] === 1];
        }
        $out = [];
        foreach (self::TYPES as $type => $label) {
            $out[$type] = [
                'label' => $label,
                'email' => $rows[$type]['email'] ?? true,
                'push'  => $rows[$type]['push'] ?? true,
            ];
        }
        return $out;
    }

    public static function savePrefs(int $userId, array $prefs): void {
        $db = Database::getConnection();
        $stmt = $db->prepare("
            INSERT INTO pm_notification_prefs (user_id, type, email, push) VALUES (:uid, :t, :e, :p)
            ON DUPLICATE KEY UPDATE email = VALUES(email), push = VALUES(push)
        ");
        foreach ($prefs as $type => $p) {
            if (!isset(self::TYPES[$type]) || !is_array($p)) {
                continue;
            }
            $stmt->execute([
                ':uid' => $userId,
                ':t'   => $type,
                ':e'   => !empty($p['email']) ? 1 : 0,
                ':p'   => !empty($p['push']) ? 1 : 0,
            ]);
        }
    }

    /**
     * Notify users. The actor never gets their own alert.
     * Returns the number of inbox rows written.
     */
    public static function notify(array $userIds, string $type, ?int $actorId, ?int $taskId, ?int $commentId, string $title, ?string $body = null): int {
        if (!isset(self::TYPES[$type])) {
            return 0;
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($actorId) {
            $userIds = array_values(array_diff($userIds, [(int)$actorId]));
        }
        if (empty($userIds)) {
            return 0;
        }
        $db = Database::getConnection();
        $in = implode(',', $userIds);
        $active = array_map('intval', $db->query("SELECT id FROM users WHERE status = 'active' AND id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));

        $title = mb_substr($title, 0, 255);
        $body = $body !== null ? mb_substr($body, 0, 500) : null;

        $ins = $db->prepare("
            INSERT INTO pm_notifications (user_id, actor_id, type, task_id, comment_id, title, body, created_at)
            VALUES (:uid, :actor, :type, :task, :comment, :title, :body, NOW())
        ");
        $count = 0;
        foreach ($active as $uid) {
            $ins->execute([
                ':uid'     => $uid,
                ':actor'   => $actorId ?: null,
                ':type'    => $type,
                ':task'    => $taskId ?: null,
                ':comment' => $commentId ?: null,
                ':title'   => $title,
                ':body'    => $body,
            ]);
            $notifId = (int)$db->lastInsertId();
            $count++;

            $p = self::prefs($uid)[$type];
            if ($p['email'] || $p['push']) {
                AlertService::enqueue('pm_alert', $uid, [
                    'notification_id' => $notifId,
                    'type'            => $type,
                    'title'           => $title,
                    'body'            => $body,
                    'task_id'         => $taskId,
                    'url'             => $taskId ? self::taskUrl($taskId) : self::appUrl() . '/#inbox',
                    'email'           => $p['email'],
                    'push'            => $p['push'],
                ]);
            }
        }
        return $count;
    }

    /**
     * Called by cron/dispatch_notifications.php for event 'pm_alert'.
     * Returns null on success or an error message.
     */
    public static function deliver(array $item, array $payload): ?string {
        $error = null;
        $local = ($_ENV['APP_ENV'] ?? 'production') === 'local';

        // Skip if the user already read it in the app before the cron ran
        if (!empty($payload['notification_id'])) {
            $db = Database::getConnection();
            $stmt = $db->prepare("SELECT read_at FROM pm_notifications WHERE id = :id");
            $stmt->execute([':id' => (int)$payload['notification_id']]);
            $readAt = $stmt->fetchColumn();
            if ($readAt) {
                return null;
            }
        }

        if (!empty($payload['email']) && !empty($item['user_email'])) {
            $rows = [];
            if (!empty($payload['body'])) {
                $rows['Details'] = $payload['body'];
            }
            $label = self::TYPES[$payload['type'] ?? ''] ?? 'Update';
            $html = MailService::buildHtmlTemplate('Tasks', '#2b56f0', (string)$payload['title'], $rows ?: ['Alert' => $label], $payload['url'] ?? null, 'Open in ThatRank Tasks');
            if ($local) {
                error_log('[Local Mail] To: ' . $item['user_email'] . ' | Subject: ' . $payload['title']);
            } elseif (!MailService::send($item['user_email'], 'ThatRank Tasks: ' . $payload['title'], $html)) {
                $error = 'Email could not be sent.';
            }
        }

        if (!empty($payload['push']) && !empty($item['user_id']) && !$local) {
            try {
                PmWebPush::sendToUser((int)$item['user_id']);
            } catch (\Throwable $e) {
                // Push is best effort; never fail the queue item for it
                error_log('[PmWebPush] ' . $e->getMessage());
            }
        }

        return $error;
    }
}
