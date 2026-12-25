<?php
/**
 * PHPUnit bootstrap: loads the plugin on top of the osTicket mocks
 */

// Ensure error reporting is enabled for tests
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Define osTicket paths (mock for testing)
define('OSTSCPINC', dirname(__DIR__) . '/tests/mocks/');
if (!defined('INCLUDE_DIR')) {
    define('INCLUDE_DIR', OSTSCPINC);
}
define('OSTADMININC', true); // Required for some osTicket functionality

// Load Composer autoloader
if (file_exists(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

require_once __DIR__ . '/mocks/osticket.php';

// Global test database query tracker and mock results
$GLOBALS['__test_db_queries'] = array();
$GLOBALS['__test_mock_results'] = array();
$GLOBALS['__test_mock_index'] = 0;
$GLOBALS['__test_csrf_token'] = null;
$GLOBALS['__test_staff_permission'] = false;
$GLOBALS['__test_signals'] = array();
$GLOBALS['__test_ticket_access'] = true; // Default: allow ticket access in tests
$GLOBALS['__test_tickets'] = array(); // ticket id => Ticket, see Ticket::lookup()

$GLOBALS['ost'] = new osTicket();
$GLOBALS['thisstaff'] = new Staff();

/**
 * Reset test database query tracker and mock results
 */
function reset_test_db_queries() {
    $GLOBALS['__test_db_queries'] = array();
    $GLOBALS['__test_mock_results'] = array();
    $GLOBALS['__test_mock_index'] = 0;
}

/**
 * Get all queries executed during test
 */
function get_test_db_queries() {
    return $GLOBALS['__test_db_queries'];
}

/**
 * Reset test signal registry
 */
function reset_test_signals() {
    $GLOBALS['__test_signals'] = array();
}

/**
 * Get all registered signals during test
 *
 * @return array Array of signal_name => callback
 */
function get_test_signals() {
    return $GLOBALS['__test_signals'] ?? array();
}

// Load SubticketPlugin class for testing (after mocks are loaded)
require_once dirname(__DIR__) . '/class.SubticketPlugin.php';

/**
 * The plugin with a way to read what it prints
 */
class TestableSubticketPlugin extends SubticketPlugin {
    /**
     * Panel that onTicketView() prints into the page
     */
    public function renderPanel($object): string {
        ob_start();
        $this->onTicketView($object);

        return (string)ob_get_clean();
    }
}
