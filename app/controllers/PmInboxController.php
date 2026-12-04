<?php
// app/controllers/PmInboxController.php - In-app inbox, alert settings, browser push

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\PmAccess;
use App\Services\PmInput as In;
use App\Services\PmNotifier;
use App\Services\PmWebPush;
use PDO;

class PmInboxController {
    public static function index(): void {
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $where = 'n.user_id = :uid';
        $params = [':uid' => (int)$user['id']];
        if (In::raw('filter') === 'unread') {
            $where .= ' AND n.read_at IS NULL';
        }
        $before = In::int('before_id');
        if ($before > 0) {
            $where .= ' AND n.id < :before';
            $params[':before'] = $before;
        }
        $limit = max(10, min(100, In::int('limit', 40)));
        $stmt = $db->prepare("
            SELECT n.id, n.actor_id, n.type, n.task_id, n.comment_id, n.title, n.body, n.read_at, n.created_at,
                   t.title AS task_title, t.archived_at AS task_archived, l.name AS list_name, s.name AS space_name
            FROM pm_notifications n
            LEFT JOIN pm_tasks t ON t.id = n.task_id
            LEFT JOIN pm_lists l ON l.id = t.list_id
            LEFT JOIN pm_spaces s ON s.id = l.space_id
            WHERE {$where}
            ORDER BY n.id DESC
            LIMIT {$limit}
        ");
        $stmt->execute($params);
        $rows = array_map(function ($r) {
            foreach (['id', 'actor_id', 'task_id', 'comment_id'] as $k) {
                $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            }
            $r['read'] = (bool)$r['read_at'];
            $r['task_archived'] = (bool)$r['task_archived'];
            return $r;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        jsonResponse(['success' => true, 'items' => $rows, 'unread' => self::unreadCount((int)$user['id'])]);
    }

    public static function unreadCount(int $userId): int {
        $stmt = Database::getConnection()->prepare("SELECT COUNT(*) FROM pm_notifications WHERE user_id = :u AND read_at IS NULL");
        $stmt->execute([':u' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    public static function count(): void {
        $user = PmAccess::requireTasksModule();
        jsonResponse(['success' => true, 'unread' => self::unreadCount((int)$user['id'])]);
    }

    public static function markRead(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $db = Database::getConnection();
        $read = In::int('unread') === 1 ? 'NULL' : 'NOW()';
        if (In::int('all') === 1) {
            $db->prepare("UPDATE pm_notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL")->execute([':u' => (int)$user['id']]);
        } else {
            $ids = In::ids('ids');
            if ($ids) {
                $db->prepare("UPDATE pm_notifications SET read_at = {$read} WHERE user_id = :u AND id IN (" . implode(',', $ids) . ")")
                   ->execute([':u' => (int)$user['id']]);
            }
            $taskId = In::int('task_id');
            if ($taskId > 0) {
                $db->prepare("UPDATE pm_notifications SET read_at = NOW() WHERE user_id = :u AND task_id = :t AND read_at IS NULL")
                   ->execute([':u' => (int)$user['id'], ':t' => $taskId]);
            }
        }
        jsonResponse(['success' => true, 'unread' => self::unreadCount((int)$user['id'])]);
    }

    public static function prefs(): void {
        $user = PmAccess::requireTasksModule();
        jsonResponse(['success' => true, 'prefs' => PmNotifier::prefs((int)$user['id'])]);
    }

    public static function savePrefs(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        PmNotifier::savePrefs((int)$user['id'], In::json('prefs'));
        jsonResponse(['success' => true, 'prefs' => PmNotifier::prefs((int)$user['id'])]);
    }

    // ---------------- Browser push ----------------

    public static function pushKey(): void {
        PmAccess::requireTasksModule();
        $key = PmWebPush::publicKey();
        if (!$key) {
            In::fail('Browser alerts are not available on this server (openssl missing).', 503);
        }
        jsonResponse(['success' => true, 'key' => $key]);
    }

    public static function subscribe(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $endpoint = In::str('endpoint', 2000);
        if (!preg_match('#^https://#', $endpoint)) {
            In::fail('Invalid push subscription.');
        }
        $db = Database::getConnection();
        $db->prepare("
            INSERT INTO pm_push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent, created_at)
            VALUES (:u, :e, :h, :p, :a, :ua, NOW())
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent)
        ")->execute([
            ':u'  => (int)$user['id'],
            ':e'  => $endpoint,
            ':h'  => hash('sha256', $endpoint),
            ':p'  => In::str('p256dh', 255) ?: null,
            ':a'  => In::str('auth', 255) ?: null,
            ':ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ]);
        jsonResponse(['success' => true]);
    }

    public static function unsubscribe(): void {
        AuthMiddleware::requireCsrf();
        $user = PmAccess::requireTasksModule();
        $endpoint = In::str('endpoint', 2000);
        Database::getConnection()->prepare("DELETE FROM pm_push_subscriptions WHERE user_id = :u AND endpoint_hash = :h")
            ->execute([':u' => (int)$user['id'], ':h' => hash('sha256', $endpoint)]);
        jsonResponse(['success' => true]);
    }

    /**
     * The service worker calls this after an empty push to know what to show.
     */
    public static function latest(): void {
        $user = AuthMiddleware::user();
        if (!$user) {
            jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }
        $stmt = Database::getConnection()->prepare("
            SELECT id, title, body, task_id FROM pm_notifications
            WHERE user_id = :u AND read_at IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':u' => (int)$user['id']]);
        $n = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$n) {
            jsonResponse(['success' => true, 'item' => null]);
        }
        jsonResponse(['success' => true, 'item' => [
            'id'    => (int)$n['id'],
            'title' => $n['title'],
            'body'  => $n['body'],
            'hash'  => $n['task_id'] ? 'tasks:t' . (int)$n['task_id'] : 'inbox',
        ], 'unread' => self::unreadCount((int)$user['id'])]);
    }
}
