<?php
/**
 * Stands for osTicket's scp/staff.inc.php when PHP's built-in web server runs
 * scp-files/ajax-subticket.php. The request limit is used up with ?limit=1.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

define('INCLUDE_DIR', getenv('SUBTICKET_TEST_INCLUDE_DIR') . '/');

class Http {
    public static function response($code, $content = false, $contentType = 'text/html', $charset = 'UTF-8') {
        http_response_code($code);
        header("Content-Type: $contentType; charset=$charset");
        print $content;
        exit;
    }
}

class SubticketPlugin {
}

function subticket_log(string $msg, string $details = ''): void {
}

$thisstaff = new class {
    public function isStaff(): bool {
        return true;
    }
};

session_start();
if (isset($_GET['limit'])) {
    $_SESSION['subticket_rate_limit'] = ['requests' => array_fill(0, 100, time()), 'blocked_until' => 0];
}
