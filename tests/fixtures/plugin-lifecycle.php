<?php
/**
 * Runs bootstrap() or uninstall() of the plugin against the osTicket directory
 * given as argument, for an osTicket in the web directory /support/. After
 * bootstrap() the panel of a ticket is printed.
 */

[, $osTicketDir, $action] = $argv;

define('INCLUDE_DIR', $osTicketDir . '/include/');
define('ROOT_PATH', '/support/');
require dirname(__DIR__) . '/bootstrap.php';

$plugin = new TestableSubticketPlugin();

if ($action === 'uninstall') {
    $errors = [];
    $plugin->uninstall($errors);
    exit;
}

$__test_staff_permission = true;
$plugin->bootstrap();
echo $plugin->onTicketView(new Ticket(['ticket_id' => 1, 'dept_id' => 1]));
