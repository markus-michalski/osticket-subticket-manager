<?php
/**
 * Runs the ticket handlers in a process without OSTSCPINC, as osTicket does
 * for every page outside scp/. Prints the panel HTML, the query count and
 * whether the queue indicator would be added.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/mocks/osticket.php';

function subticket_log(string $msg, string $details = ''): void
{
}

$__test_db_queries = [];
$__test_ticket_access = true;
$__test_staff_permission = true;
$thisstaff = new Staff();
$ticket = new Ticket(['ticket_id' => 2, 'dept_id' => 1]);
$_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['do' => 'create', 'a' => 'open', 'subticket_parent' => '1'];

$handler = new SubticketManager\Signal\TicketEventHandler(
    new SubticketManager\Hierarchy\HierarchyService(),
    new SubticketManager\UI\PanelRenderer('/scp', __DIR__)
);

$html = $handler->onTicketView($ticket, 'token');
$handler->onTicketCreated($ticket);

echo json_encode([
    'html' => $html,
    'queries' => count($__test_db_queries),
    'indicator' => $handler->acceptsQueueIndicator([]),
]);
