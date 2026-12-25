<?php
/**
 * Stands for osTicket's scp/staff.inc.php when PHP's built-in web server runs
 * scp-files/ajax-subticket.php. The request limit is used up with ?limit=1,
 * the plugin is disabled with ?disabled=1.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

define('INCLUDE_DIR', getenv('SUBTICKET_TEST_INCLUDE_DIR') . '/');

require dirname(__DIR__, 2) . '/mocks/osticket.php';

class SubticketPlugin {
    public static function isRunning(): bool {
        return !isset($_GET['disabled']);
    }
}

function subticket_log(string $msg, string $details = ''): void {
}

$__test_staff_permission = true;
$thisstaff = new Staff();

session_start();
if (isset($_GET['limit'])) {
    $_SESSION['subticket_rate_limit'] = ['requests' => array_fill(0, 100, time()), 'blocked_until' => 0];
}
