<?php
// cron/pm_reminders.php - ThatRank Tasks due-soon and overdue alerts
// Runs every 15 minutes via Hostinger hPanel cron: */15 * * * *
// Sends at most one "due soon" and one "overdue" alert per task and assignee per day,
// and only between 09:00 and 20:00 India time so nobody is pinged at night.

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Config\Database;
use App\Services\PmNotifier;

$hour = (int)date('G');
$force = in_array('--force', $argv ?? [], true);
if (!$force && ($hour < 9 || $hour >= 20)) {
    echo "[" . date('Y-m-d H:i:s') . "] Outside 09:00 to 20:00, nothing sent.\n";
    exit(0);
}

$db = Database::getConnection();

$alreadySent = $db->prepare("
    SELECT 1 FROM pm_notifications
    WHERE user_id = :u AND task_id = :t AND type = :type AND created_at >= CURDATE()
    LIMIT 1
");

$rows = $db->query("
    SELECT t.id, t.title, t.due_date, a.user_id, l.name AS list_name, s.name AS space_name
    FROM pm_tasks t
    JOIN pm_task_assignees a ON a.task_id = t.id
    JOIN pm_lists l ON l.id = t.list_id AND l.archived_at IS NULL
    JOIN pm_spaces s ON s.id = l.space_id AND s.archived_at IS NULL
    LEFT JOIN pm_folders f ON f.id = l.folder_id
    LEFT JOIN pm_statuses st ON st.id = t.status_id
    JOIN users u ON u.id = a.user_id AND u.status = 'active'
    WHERE t.archived_at IS NULL
      AND (f.id IS NULL OR f.archived_at IS NULL)
      AND t.due_date IS NOT NULL
      AND t.due_date <= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND (st.type IS NULL OR st.type <> 'done')
")->fetchAll(PDO::FETCH_ASSOC);

$today = date('Y-m-d');
$sent = 0;
foreach ($rows as $r) {
    $type = $r['due_date'] < $today ? 'overdue' : 'due_soon';
    $alreadySent->execute([':u' => (int)$r['user_id'], ':t' => (int)$r['id'], ':type' => $type]);
    if ($alreadySent->fetchColumn()) {
        continue;
    }
    if ($type === 'overdue') {
        $days = (int)((strtotime($today) - strtotime($r['due_date'])) / 86400);
        $title = 'Overdue by ' . $days . ' day' . ($days === 1 ? '' : 's') . ': ' . $r['title'];
    } else {
        $title = ($r['due_date'] === $today ? 'Due today: ' : 'Due tomorrow: ') . $r['title'];
    }
    $sent += PmNotifier::notify([(int)$r['user_id']], $type, null, (int)$r['id'], null, $title, $r['space_name'] . ' / ' . $r['list_name']);
}

echo "[" . date('Y-m-d H:i:s') . "] Reminders queued: {$sent}\n";
