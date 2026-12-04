<?php
// app/controllers/PmRouter.php - Routes for /api/pm/* (ThatRank Tasks)
//
// Every write route is POST only, so the CSRF check in AuthMiddleware::requireCsrf always runs.

namespace App\Controllers;

class PmRouter {
    private const GET = [
        'tree'               => [PmStructureController::class, 'tree'],
        'spaces/members'     => [PmStructureController::class, 'members'],
        'lists/get'          => [PmStructureController::class, 'getList'],
        'archived'           => [PmStructureController::class, 'archived'],
        'tasks'              => [PmTaskController::class, 'index'],
        'tasks/changes'      => [PmTaskController::class, 'changes'],
        'tasks/get'          => [PmTaskController::class, 'get'],
        'my'                 => [PmTaskController::class, 'my'],
        'attachments/download' => [PmTaskController::class, 'download'],
        'comments'           => [PmCommentController::class, 'index'],
        'inbox'              => [PmInboxController::class, 'index'],
        'inbox/count'        => [PmInboxController::class, 'count'],
        'prefs'              => [PmInboxController::class, 'prefs'],
        'push/key'           => [PmInboxController::class, 'pushKey'],
        'push/latest'        => [PmInboxController::class, 'latest'],
    ];

    private const POST = [
        'spaces/save'           => [PmStructureController::class, 'saveSpace'],
        'spaces/archive'        => [PmStructureController::class, 'archiveSpace'],
        'spaces/delete'         => [PmStructureController::class, 'deleteSpace'],
        'spaces/members/save'   => [PmStructureController::class, 'saveMembers'],
        'folders/save'          => [PmStructureController::class, 'saveFolder'],
        'folders/archive'       => [PmStructureController::class, 'archiveFolder'],
        'lists/save'            => [PmStructureController::class, 'saveList'],
        'lists/archive'         => [PmStructureController::class, 'archiveList'],
        'statuses/save'         => [PmStructureController::class, 'saveStatuses'],
        'tasks/create'          => [PmTaskController::class, 'create'],
        'tasks/update'          => [PmTaskController::class, 'update'],
        'tasks/assignees'       => [PmTaskController::class, 'assignees'],
        'tasks/watch'           => [PmTaskController::class, 'watch'],
        'tasks/move'            => [PmTaskController::class, 'move'],
        'tasks/bulk'            => [PmTaskController::class, 'bulk'],
        'tasks/archive'         => [PmTaskController::class, 'archive'],
        'checklists/save'       => [PmTaskController::class, 'saveChecklist'],
        'checklists/delete'     => [PmTaskController::class, 'deleteChecklist'],
        'checklist-items/save'  => [PmTaskController::class, 'saveItem'],
        'checklist-items/toggle'=> [PmTaskController::class, 'toggleItem'],
        'checklist-items/delete'=> [PmTaskController::class, 'deleteItem'],
        'attachments/upload'    => [PmTaskController::class, 'upload'],
        'attachments/delete'    => [PmTaskController::class, 'deleteAttachment'],
        'comments/create'       => [PmCommentController::class, 'create'],
        'comments/update'       => [PmCommentController::class, 'update'],
        'comments/delete'       => [PmCommentController::class, 'delete'],
        'comments/resolve'      => [PmCommentController::class, 'resolve'],
        'inbox/read'            => [PmInboxController::class, 'markRead'],
        'prefs/save'            => [PmInboxController::class, 'savePrefs'],
        'push/subscribe'        => [PmInboxController::class, 'subscribe'],
        'push/unsubscribe'      => [PmInboxController::class, 'unsubscribe'],
    ];

    public static function dispatch(string $route): void {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $route = trim($route, '/');
        if ($method === 'POST' && isset(self::POST[$route])) {
            call_user_func(self::POST[$route]);
            return;
        }
        if ($method === 'GET' && isset(self::GET[$route])) {
            call_user_func(self::GET[$route]);
            return;
        }
        if (isset(self::POST[$route]) || isset(self::GET[$route])) {
            jsonResponse(['success' => false, 'error' => 'Method not allowed.'], 405);
        }
        jsonResponse(['success' => false, 'error' => 'API endpoint not found.'], 404);
    }
}
