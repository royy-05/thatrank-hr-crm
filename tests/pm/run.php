<?php
// tests/pm/run.php - ThatRank Tasks Phase 1 API and permission tests
//
// Runs against a live copy of the app (never production):
//   php -S 127.0.0.1:8080 -t public   (or any local Apache/XAMPP URL)
//   php tests/pm/run.php http://127.0.0.1:8080
//
// Creates its own test users and a test space, checks every Phase 1 acceptance item,
// then deletes everything it created.

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use App\Config\Database;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$db = Database::getConnection();
$passed = 0;
$failed = 0;
$errors = [];

function check(bool $cond, string $msg): void {
    global $passed, $failed, $errors;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$msg}\n";
    } else {
        $failed++;
        $errors[] = $msg;
        echo "  [FAIL] {$msg}\n";
    }
}

class Client {
    public string $jar;
    public string $csrf = '';
    public int $id = 0;

    public function __construct(public string $base, public string $email, public string $password) {
        $this->jar = tempnam(sys_get_temp_dir(), 'pmjar');
    }

    public function login(): bool {
        $html = $this->raw('GET', '/', null)['body'];
        if (preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $html, $m)) {
            $this->csrf = $m[1];
        }
        $r = $this->post('/api/auth/login', ['email' => $this->email, 'password' => $this->password]);
        if (!empty($r['csrf_token'])) {
            $this->csrf = $r['csrf_token'];
        }
        $this->id = (int)($r['user']['id'] ?? 0);
        return !empty($r['success']);
    }

    public function raw(string $method, string $path, $data, array $headers = [], bool $sendCsrf = true): array {
        $ch = curl_init($this->base . $path);
        $h = array_merge(['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], $headers);
        if ($sendCsrf && $this->csrf) {
            $h[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($data) && !self::hasFile($data) ? http_build_query($data) : $data);
        }
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $body];
    }

    private static function hasFile(array $d): bool {
        foreach ($d as $v) {
            if ($v instanceof CURLFile) {
                return true;
            }
        }
        return false;
    }

    public function get(string $path, array $q = []): array {
        $r = $this->raw('GET', $path . ($q ? '?' . http_build_query($q) : ''), null);
        $j = json_decode($r['body'], true) ?: [];
        $j['_code'] = $r['code'];
        return $j;
    }

    public function post(string $path, array $data = [], bool $sendCsrf = true): array {
        $r = $this->raw('POST', $path, $data, [], $sendCsrf);
        $j = json_decode($r['body'], true) ?: [];
        $j['_code'] = $r['code'];
        return $j;
    }
}

// ---------------- Setup ----------------
echo "=========================================================\n";
echo "  ThatRank Tasks Phase 1 test suite\n";
echo "=========================================================\n";

$pw = 'PmTest#' . bin2hex(random_bytes(4));
$hash = password_hash($pw, PASSWORD_BCRYPT);
$tag = 'pmtest_' . bin2hex(random_bytes(3));
$mkUser = function (string $name, string $role) use ($db, $hash, $tag): string {
    $email = $tag . '_' . strtolower(str_replace(' ', '', $name)) . '@example.com';
    $db->prepare("INSERT INTO users (name, email, password_hash, role, job_title, joined_date, status, consent_accepted_at, created_at, updated_at)
                  VALUES (:n, :e, :h, :r, 'Tester', CURDATE(), 'active', NOW(), NOW(), NOW())")
       ->execute([':n' => $name, ':e' => $email, ':h' => $hash, ':r' => $role]);
    return $email;
};
$adminEmail = $mkUser('Test Admin', 'admin');
$mgrEmail = $mkUser('Test Manager', 'manager');
$e1Email = $mkUser('Test Emp One', 'employee');
$e2Email = $mkUser('Test Emp Two', 'employee');
$e3Email = $mkUser('Test Outsider', 'employee');

$admin = new Client($base, $adminEmail, $pw);
$mgr = new Client($base, $mgrEmail, $pw);
$e1 = new Client($base, $e1Email, $pw);
$e2 = new Client($base, $e2Email, $pw);
$e3 = new Client($base, $e3Email, $pw);
$spaceId = 0;

try {
    echo "\n[1] Sign in\n";
    foreach (['admin' => $admin, 'manager' => $mgr, 'employee 1' => $e1, 'employee 2' => $e2, 'outsider' => $e3] as $label => $c) {
        check($c->login(), "{$label} signs in");
    }

    echo "\n[2] Security basics\n";
    $r = $admin->post('/api/pm/spaces/save', ['name' => 'No token'], false);
    check($r['_code'] === 403, 'POST without CSRF token is refused (403)');
    $r = $admin->get('/api/pm/tasks/create');
    check($r['_code'] === 405, 'GET on a write route is refused (405)');
    $anon = new Client($base, 'x', 'y');
    $r = $anon->get('/api/pm/tree');
    check($r['_code'] === 401, 'Signed-out request is refused (401)');

    echo "\n[3] Module 1: spaces, folders, lists\n";
    $r = $e1->post('/api/pm/spaces/save', ['name' => 'Employee space']);
    check($r['_code'] === 403, 'Employee cannot create a space');
    $r = $admin->post('/api/pm/spaces/save', ['name' => 'Test SEO & DM ' . $tag, 'color' => '#2b56f0', 'is_private' => 1]);
    $spaceId = (int)($r['id'] ?? 0);
    check($spaceId > 0, 'Admin creates a private space');
    $r = $admin->post('/api/pm/spaces/members/save', ['space_id' => $spaceId, 'members' => json_encode([
        ['user_id' => $mgr->id, 'role' => 'manager'], ['user_id' => $e1->id, 'role' => 'member'], ['user_id' => $e2->id, 'role' => 'member'],
    ])]);
    check(!empty($r['success']), 'Admin adds a space manager and two members');
    $tree = $e3->get('/api/pm/tree');
    check(!in_array($spaceId, array_column($tree['spaces'] ?? [], 'id'), true), 'Outsider does not see the private space');
    $tree = $e1->get('/api/pm/tree');
    check(in_array($spaceId, array_column($tree['spaces'] ?? [], 'id'), true), 'Member sees the space');

    $folderIds = [];
    foreach (range(1, 16) as $i) {
        $r = $mgr->post('/api/pm/folders/save', ['space_id' => $spaceId, 'name' => 'Client ' . $i]);
        $folderIds[] = (int)($r['id'] ?? 0);
    }
    check(count(array_filter($folderIds)) === 16, 'Space manager creates 16 client folders');
    $r = $e1->post('/api/pm/folders/save', ['space_id' => $spaceId, 'name' => 'Nope']);
    check($r['_code'] === 403, 'Member cannot create folders');
    $r = $mgr->post('/api/pm/lists/save', ['space_id' => $spaceId, 'folder_id' => $folderIds[0], 'name' => 'SEO']);
    $listId = (int)($r['id'] ?? 0);
    check($listId > 0, 'Space manager creates a list inside a folder');
    $listInfo = $e1->get('/api/pm/lists/get', ['id' => $listId]);
    $statuses = $listInfo['statuses'] ?? [];
    check(count($statuses) === 4, 'New list gets 4 default statuses');
    $tree = $e1->get('/api/pm/tree');
    check(count(array_filter($tree['folders'] ?? [], fn($f) => $f['space_id'] === $spaceId)) === 16, 'Sidebar tree lists all 16 folders');
    $r = $mgr->post('/api/pm/lists/save', ['space_id' => $spaceId, 'name' => 'Private plan', 'is_private' => 1, 'member_ids' => (string)$e1->id]);
    $privList = (int)($r['id'] ?? 0);
    $r = $e2->get('/api/pm/lists/get', ['id' => $privList]);
    check($r['_code'] === 404, 'Private list is hidden from a space member who is not on it');
    $r = $e1->get('/api/pm/lists/get', ['id' => $privList]);
    check(!empty($r['success']), 'Private list is visible to its member');

    echo "\n[4] Module 2: tasks with assignees, subtasks, checklist, statuses\n";
    $r = $e1->post('/api/pm/tasks/create', ['list_id' => $listId, 'title' => 'Monthly SEO report', 'assignee_ids' => $e1->id . ',' . $e2->id, 'priority' => 2, 'due_date' => date('Y-m-d')]);
    $taskId = (int)($r['id'] ?? 0);
    $got = $r['task']['assignee_ids'] ?? [];
    sort($got);
    check($taskId > 0 && $got == [$e1->id, $e2->id], 'Task created with 2 assignees');
    $r = $e3->get('/api/pm/tasks/get', ['id' => $taskId]);
    check($r['_code'] === 404, 'Outsider cannot open the task');
    $subs = 0;
    foreach (['Keyword check', 'Backlink audit', 'Write summary'] as $s) {
        $r = $e1->post('/api/pm/tasks/create', ['list_id' => $listId, 'parent_id' => $taskId, 'title' => $s]);
        $subs += !empty($r['success']) ? 1 : 0;
    }
    check($subs === 3, '3 subtasks created');
    $sub1 = (int)$db->query("SELECT id FROM pm_tasks WHERE parent_id = {$taskId} ORDER BY id LIMIT 1")->fetchColumn();
    $r = $e1->post('/api/pm/tasks/create', ['list_id' => $listId, 'parent_id' => $sub1, 'title' => 'Too deep']);
    check($r['_code'] === 400, 'Subtasks cannot have subtasks');
    $r = $e1->post('/api/pm/checklists/save', ['task_id' => $taskId, 'name' => 'Before sending']);
    $clId = (int)($r['id'] ?? 0);
    $e1->post('/api/pm/checklist-items/save', ['checklist_id' => $clId, 'content' => 'Check numbers']);
    $r = $e1->post('/api/pm/checklist-items/save', ['checklist_id' => $clId, 'content' => 'Attach PDF']);
    $itemId = (int)($r['id'] ?? 0);
    $r = $e2->post('/api/pm/checklist-items/toggle', ['id' => $itemId, 'done' => 1]);
    check(($r['checklists'][0]['items'][1]['is_done'] ?? false) === true, 'Checklist with 2 items; an assignee ticks one');
    $moved = 0;
    foreach ($statuses as $st) {
        $r = $e2->post('/api/pm/tasks/update', ['id' => $taskId, 'status_id' => $st['id']]);
        $moved += (($r['task']['status_id'] ?? 0) === $st['id']) ? 1 : 0;
    }
    check($moved === 4, 'Task moves through every status of its list');
    $done = $e1->get('/api/pm/tasks/get', ['id' => $taskId]);
    check(!empty($done['task']['completed_at']), 'Done status stamps completed_at');
    $e2->post('/api/pm/tasks/update', ['id' => $taskId, 'status_id' => $statuses[0]['id']]);
    $done = $e1->get('/api/pm/tasks/get', ['id' => $taskId]);
    check(empty($done['task']['completed_at']), 'Reopening clears completed_at');
    $r = $e1->post('/api/pm/tasks/update', ['id' => $taskId, 'start_date' => '2030-01-02', 'due_date' => '2030-01-01']);
    check($r['_code'] === 400, 'Start date after due date is refused');

    echo "\n[5] Edit rights\n";
    $r = $mgr->post('/api/pm/tasks/create', ['list_id' => $listId, 'title' => 'Manager only task']);
    $mgrTask = (int)($r['id'] ?? 0);
    $r = $e2->post('/api/pm/tasks/update', ['id' => $mgrTask, 'title' => 'Hijack']);
    check($r['_code'] === 403, 'Member cannot edit a task they neither created nor are assigned to');
    $r = $mgr->post('/api/pm/tasks/update', ['id' => $taskId, 'priority' => 1]);
    check(!empty($r['success']), 'Space manager can edit any task in the space');
    $r = $e2->post('/api/pm/comments/create', ['task_id' => $mgrTask, 'body' => 'Can I help?']);
    check(!empty($r['success']), 'Member can still comment on a task they cannot edit');

    echo "\n[6] Module 3: bulk change of 20 tasks\n";
    $ids = [];
    foreach (range(1, 20) as $i) {
        $r = $e1->post('/api/pm/tasks/create', ['list_id' => $listId, 'title' => 'Bulk task ' . $i]);
        $ids[] = (int)($r['id'] ?? 0);
    }
    $r = $e1->post('/api/pm/tasks/bulk', ['ids' => implode(',', $ids), 'action' => 'status', 'value' => $statuses[1]['id']]);
    check(($r['updated'] ?? 0) === 20, '20 tasks change status in one bulk action');
    $r = $e1->post('/api/pm/tasks/bulk', ['ids' => implode(',', $ids), 'action' => 'due_date', 'value' => '2026-12-31']);
    check(($r['updated'] ?? 0) === 20, 'Bulk due date on 20 tasks');
    $r = $e2->post('/api/pm/tasks/bulk', ['ids' => implode(',', $ids), 'action' => 'priority', 'value' => 1]);
    check(($r['skipped'] ?? 0) === 20, 'Bulk skips tasks the user cannot edit');
    $r = $e1->post('/api/pm/tasks/bulk', ['ids' => implode(',', array_slice($ids, 0, 5)), 'action' => 'archive']);
    $list = $e1->get('/api/pm/tasks', ['list_id' => $listId]);
    $visible = array_column($list['tasks'] ?? [], 'id');
    check(($r['updated'] ?? 0) === 5 && !array_intersect(array_slice($ids, 0, 5), $visible), 'Archived tasks leave the list');

    echo "\n[7] Module 4: board drag and live refresh\n";
    $since = date('Y-m-d H:i:s', time() - 1);
    $a = $ids[5]; $b = $ids[6]; $c = $ids[7];
    $r = $e1->post('/api/pm/tasks/move', ['id' => $c, 'status_id' => $statuses[2]['id'], 'after_id' => $a, 'before_id' => $b]);
    $pos = $db->query("SELECT id, position FROM pm_tasks WHERE id IN ({$a},{$b},{$c})")->fetchAll(PDO::FETCH_KEY_PAIR);
    check(!empty($r['success']) && $pos[$c] > $pos[$a] && $pos[$c] < $pos[$b], 'Dragged card lands between its new neighbours');
    check(($r['task']['status_id'] ?? 0) === $statuses[2]['id'], 'Dragged card takes the column status');
    $ch = $e2->get('/api/pm/tasks/changes', ['list_id' => $listId, 'since' => $since]);
    check(in_array($c, array_column($ch['tasks'] ?? [], 'id'), true), 'Another user sees the change in the live refresh feed');

    echo "\n[8] Module 5: alerts, inbox, My work\n";
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE task_id = {$taskId} AND type = 'task_assigned' AND user_id = {$e2->id}")->fetchColumn();
    check($n === 1, 'Assignee gets an in-app alert');
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE task_id = {$taskId} AND type = 'task_assigned' AND user_id = {$e1->id}")->fetchColumn();
    check($n === 0, 'The person who assigned does not alert themselves');
    $q = (int)$db->query("SELECT COUNT(*) FROM notifications_queue WHERE event = 'pm_alert' AND user_id = {$e2->id} AND status = 'pending'")->fetchColumn();
    check($q > 0, 'Email and push are queued for the dispatcher');
    $inbox = $e2->get('/api/pm/inbox');
    check(($inbox['unread'] ?? 0) > 0 && !empty($inbox['items']), 'Inbox lists unread alerts');
    $r = $e2->post('/api/pm/inbox/read', ['all' => 1]);
    check(($r['unread'] ?? -1) === 0, 'Mark all read clears the badge');
    $my = $e2->get('/api/pm/my');
    check(in_array($taskId, array_column($my['tasks'] ?? [], 'id'), true), 'My work shows tasks assigned to me');
    $r = $e2->post('/api/pm/prefs/save', ['prefs' => json_encode(['task_assigned' => ['email' => 0, 'push' => 1]])]);
    check(($r['prefs']['task_assigned']['email'] ?? true) === false, 'User switches off email for one alert type');
    $e1->post('/api/pm/tasks/create', ['list_id' => $listId, 'title' => 'Pref check', 'assignee_ids' => (string)$e2->id]);
    $payload = json_decode((string)$db->query("SELECT payload FROM notifications_queue WHERE event = 'pm_alert' AND user_id = {$e2->id} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    check(($payload['email'] ?? true) === false && ($payload['push'] ?? false) === true, 'Queued alert respects the switch');

    echo "\n[9] Module 6: comments, mentions, assigned comments, activity\n";
    $r = $e1->post('/api/pm/comments/create', ['task_id' => $taskId, 'body' => '@Test Manager please review', 'mention_ids' => (string)$mgr->id]);
    $cid = (int)($r['id'] ?? 0);
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE comment_id = {$cid} AND type = 'mentioned' AND user_id = {$mgr->id}")->fetchColumn();
    check($n === 1, 'Mentioned person gets a mention alert');
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE comment_id = {$cid} AND type = 'comment_added' AND user_id = {$e2->id}")->fetchColumn();
    check($n === 1, 'Other assignee gets a comment alert');
    $r = $e1->post('/api/pm/comments/create', ['task_id' => $taskId, 'body' => 'Send the PDF', 'assigned_to' => $e2->id]);
    $acid = (int)($r['id'] ?? 0);
    $r = $e2->post('/api/pm/comments/resolve', ['id' => $acid, 'resolved' => 1]);
    check(!empty($r['success']), 'Assigned person resolves the comment');
    $r = $e2->post('/api/pm/comments/update', ['id' => $cid, 'body' => 'changed']);
    check($r['_code'] === 403, 'Nobody edits another person\'s comment');
    $r = $e1->post('/api/pm/comments/create', ['task_id' => $taskId, 'body' => 'x', 'mention_ids' => (string)$e3->id]);
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE user_id = {$e3->id}")->fetchColumn();
    check($n === 0, 'Mentions of people who cannot see the task are dropped');
    $cm = $e2->get('/api/pm/comments', ['task_id' => $taskId]);
    $fields = array_column($cm['activity'] ?? [], 'field');
    check(in_array('status', $fields, true) && in_array('priority', $fields, true) && in_array('assignees', $fields, true), 'Activity log records status, priority and assignee changes');
    $who = array_filter($cm['activity'] ?? [], fn($a) => $a['field'] === 'priority');
    check(!empty($who) && (int)array_values($who)[0]['user_id'] === $mgr->id && !empty(array_values($who)[0]['created_at']), 'Each change records who and when');

    echo "\n[10] Attachments\n";
    $tmp = tempnam(sys_get_temp_dir(), 'pmf');
    file_put_contents($tmp, "hello report\n");
    $r = $e1->post('/api/pm/attachments/upload', ['task_id' => $taskId, 'file' => new CURLFile($tmp, 'text/plain', 'notes.txt')]);
    $attId = (int)($r['attachments'][0]['id'] ?? 0);
    check($attId > 0, 'Upload a small file');
    $dl = $e2->raw('GET', '/api/pm/attachments/download?id=' . $attId, null);
    check($dl['code'] === 200 && $dl['body'] === "hello report\n", 'Team member downloads it');
    $dl = $e3->raw('GET', '/api/pm/attachments/download?id=' . $attId, null);
    check($dl['code'] === 404, 'Outsider cannot download it');
    file_put_contents($tmp, '<?php echo 1;');
    $r = $e1->post('/api/pm/attachments/upload', ['task_id' => $taskId, 'file' => new CURLFile($tmp, 'text/plain', 'shell.php')]);
    check($r['_code'] === 400, 'PHP files are refused');
    $big = tempnam(sys_get_temp_dir(), 'pmbig');
    $fh = fopen($big, 'w');
    fseek($fh, 11 * 1024 * 1024);
    fwrite($fh, 'x');
    fclose($fh);
    $r = $e1->post('/api/pm/attachments/upload', ['task_id' => $taskId, 'file' => new CURLFile($big, 'application/pdf', 'big.pdf')]);
    check($r['_code'] === 400, 'Files over 10 MB are refused');
    @unlink($tmp);
    @unlink($big);

    echo "\n[11] Status editing\n";
    $newStatuses = [
        ['id' => $statuses[0]['id'], 'name' => 'Backlog', 'color' => '#94a3b8', 'type' => 'open'],
        ['id' => $statuses[1]['id'], 'name' => 'Doing', 'color' => '#2b56f0', 'type' => 'active'],
        ['id' => $statuses[3]['id'], 'name' => 'Shipped', 'color' => '#157f3f', 'type' => 'done'],
    ];
    $r = $e1->post('/api/pm/statuses/save', ['list_id' => $listId, 'statuses' => json_encode($newStatuses)]);
    check($r['_code'] === 403, 'Member cannot change statuses');
    $r = $mgr->post('/api/pm/statuses/save', ['list_id' => $listId, 'statuses' => json_encode($newStatuses)]);
    check(count($r['statuses'] ?? []) === 3, 'Manager renames and removes a status');
    $left = (int)$db->query("SELECT COUNT(*) FROM pm_tasks WHERE status_id = " . (int)$statuses[2]['id'])->fetchColumn();
    check($left === 0, 'Tasks in a removed status move to the first open status');

    echo "\n[12] Reminders and push signing\n";
    $db->exec("DELETE FROM pm_notifications WHERE task_id = {$taskId} AND type IN ('due_soon','overdue')");
    $db->prepare("UPDATE pm_tasks SET due_date = CURDATE() WHERE id = :id")->execute([':id' => $taskId]);
    exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/cron/pm_reminders.php') . ' --force', $out);
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE task_id = {$taskId} AND type = 'due_soon'")->fetchColumn();
    check($n === 2, 'Due-today task alerts both assignees once');
    exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/cron/pm_reminders.php') . ' --force', $out);
    $n = (int)$db->query("SELECT COUNT(*) FROM pm_notifications WHERE task_id = {$taskId} AND type = 'due_soon'")->fetchColumn();
    check($n === 2, 'Running again the same day sends nothing new');

    $jwt = \App\Services\PmWebPush::vapidJwt('https://fcm.googleapis.com');
    [$h, $c, $s] = explode('.', (string)$jwt);
    $raw = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    $der = function (string $i): string {
        $i = ltrim($i, "\0");
        if (ord($i[0]) & 0x80) {
            $i = "\0" . $i;
        }
        return "\x02" . chr(strlen($i)) . $i;
    };
    $seq = $der(substr($raw, 0, 32)) . $der(substr($raw, 32, 32));
    $sigDer = "\x30" . chr(strlen($seq)) . $seq;
    $keys = \App\Services\PmWebPush::keys();
    $pub = openssl_pkey_get_details(openssl_pkey_get_private($keys['private_pem']))['key'];
    check(strlen($raw) === 64 && openssl_verify($h . '.' . $c, $sigDer, $pub, OPENSSL_ALGO_SHA256) === 1, 'Browser push VAPID signature verifies');
    $k = $e1->get('/api/pm/push/key');
    check(strlen(base64_decode(strtr($k['key'] ?? '', '-_', '+/') . '=')) === 65, 'Push public key is served for browsers');

    echo "\n[13] Dispatcher (local mode, no real email)\n";
    exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/cron/dispatch_notifications.php') . ' 2>&1', $out2);
    $pending = (int)$db->query("SELECT COUNT(*) FROM notifications_queue q JOIN users u ON u.id = q.user_id WHERE q.event = 'pm_alert' AND q.status = 'pending' AND u.email LIKE '{$tag}%'")->fetchColumn();
    check($pending === 0, 'Dispatcher sends every queued Tasks alert');
} catch (\Throwable $e) {
    check(false, 'Unexpected error: ' . $e->getMessage());
} finally {
    // ---------------- Clean up ----------------
    if ($spaceId) {
        \App\Controllers\PmStructureController::purgeSpace($spaceId);
    }
    $uids = $db->query("SELECT id FROM users WHERE email LIKE '{$tag}%'")->fetchAll(PDO::FETCH_COLUMN);
    if ($uids) {
        $in = implode(',', array_map('intval', $uids));
        foreach ($db->query("SELECT id FROM pm_spaces WHERE created_by IN ({$in})")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            \App\Controllers\PmStructureController::purgeSpace((int)$sid);
        }
        $db->exec("DELETE FROM notifications_queue WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM user_sessions WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM audit_log WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM users WHERE id IN ({$in})");
    }
}

echo "\n=========================================================\n";
echo "  Passed: {$passed}   Failed: {$failed}\n";
if ($failed) {
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
exit(0);
