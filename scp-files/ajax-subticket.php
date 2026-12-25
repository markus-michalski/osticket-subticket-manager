<?php
/**
 * Subticket AJAX Handler
 *
 * Standalone AJAX endpoint for subticket operations.
 * Deployed to scp/ajax-subticket.php (avoids core file modifications).
 *
 * Usage:
 * - GET  /scp/ajax-subticket.php?action=children&tid=123
 * - POST /scp/ajax-subticket.php?action=link
 * - POST /scp/ajax-subticket.php?action=unlink
 *
 * @package SubticketManager
 * @author  Claude Code
 * @license GPL-2.0-or-later
 */

define('AJAX_REQUEST', 1);
require('staff.inc.php');

/** @var Staff|null $thisstaff Set by staff.inc.php */

// Clean house
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

if (!defined('INCLUDE_DIR')) {
    Http::response(500, 'Server configuration error');
}

// Check staff access
if (!$thisstaff || !$thisstaff->isStaff()) {
    Http::response(403, 'Access denied');
}

// Resolve plugin directory dynamically -- fixes hardcoded 'subticket-manager' dir name
// (Issue #3: glob finds the plugin regardless of the installed directory name)
$_pluginMatches = glob(INCLUDE_DIR . 'plugins/*/class.SubticketPlugin.php') ?: [];
if (count($_pluginMatches) === 0) {
    Http::response(500, 'SubticketPlugin not found');
}
if (count($_pluginMatches) > 1) {
    error_log('[SUBTICKET-AJAX] Multiple SubticketPlugin installations detected: ' . implode(', ', $_pluginMatches));
    Http::response(500, 'Multiple SubticketPlugin installations detected');
}
$pluginDir = dirname($_pluginMatches[0]);
unset($_pluginMatches);

// Load controller
$controllerFile = $pluginDir . '/ajax/SubticketController.php';
if (!file_exists($controllerFile)) {
    Http::response(500, 'Controller not found');
}

require_once($controllerFile);

// Get plugin instance
$pluginFile = $pluginDir . '/class.SubticketPlugin.php';

if (!class_exists('SubticketPlugin')) {
    require_once($pluginFile);
}

if (!SubticketPlugin::isRunning()) {
    Http::response(
        403,
        (string)json_encode(['success' => false, 'message' => 'Subticket Manager is disabled', 'data' => []]),
        'application/json'
    );
}

$plugin = new SubticketPlugin();

$controller = new SubticketController($plugin);

// Http::response() does not know 429 before osTicket 1.18.5 and sends 500 instead
$sendSubticketResult = static function (array $result) use ($controller): void {
    http_response_code($controller->getHttpStatus());
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result);
    exit;
};

// Get action
$action = $_REQUEST['action'] ?? '';

// Route to controller method
try {
    switch ($action) {
        case 'children':
            // GET /scp/ajax-subticket.php?action=children&tid=123
            $tid = $_GET['tid'] ?? null;
            if (!$tid) {
                Http::response(400, json_encode(array('error' => 'Missing ticket ID')));
            }
            $result = $controller->getChildren($tid);
            break;

        case 'link':
            // POST /scp/ajax-subticket.php?action=link
            $parentId = $_POST['parent_id'] ?? null;
            $childId = $_POST['child_id'] ?? null;
            $csrfToken = $_POST['__CSRFToken__'] ?? $_POST['csrf_token'] ?? null;

            $result = $controller->linkExistingTicket($childId, $parentId, $csrfToken);
            break;

        case 'unlink':
            // POST /scp/ajax-subticket.php?action=unlink
            $childId = $_POST['child_id'] ?? null;
            $csrfToken = $_POST['__CSRFToken__'] ?? $_POST['csrf_token'] ?? null;

            $result = $controller->unlinkTicket($childId, $csrfToken);
            break;

        case 'batch_parent_status':
            // GET /scp/ajax-subticket.php?action=batch_parent_status&ticket_ids=1,2,3
            $ticketIds = $_GET['ticket_ids'] ?? '';
            $result = $controller->getBatchParentStatus($ticketIds);
            break;

        default:
            Http::response(400, json_encode(array('error' => 'Invalid action')));
            exit;
    }

    $sendSubticketResult($result);
} catch (Exception $e) {
    error_log('[SUBTICKET-AJAX] Exception: ' . $e->getMessage());
    Http::response(500, json_encode(array('error' => $e->getMessage())));
}
