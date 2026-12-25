<?php
/**
 * Runs the ticket handlers in a process without OSTSCPINC, as osTicket does
 * for every page outside scp/. Prints the panel HTML, the query count and
 * whether the queue indicator would be added.
 */

define('PHPUNIT_RUNNING', true);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

class Ticket
{
    const PERM_LINK = 'ticket.link';

    public function getId()
    {
        return 2;
    }

    public function getDeptId()
    {
        return 1;
    }

    public static function lookup($id)
    {
        return new self();
    }

    public function checkStaffPerm($staff, $perm = null)
    {
        return true;
    }
}

class Staff
{
    public function isStaff()
    {
        return true;
    }
}

$queries = 0;
function db_input($value)
{
    return $value;
}
function db_query($sql)
{
    global $queries;
    $queries++;
    return true;
}
function db_num_rows($result)
{
    return 1;
}
function db_fetch_array($result)
{
    return null;
}

$thisstaff = new Staff();
$_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['do' => 'create', 'a' => 'open', 'subticket_parent' => '1'];

$handler = new SubticketManager\Signal\TicketEventHandler(
    new SubticketManager\Hierarchy\HierarchyService(),
    new SubticketManager\UI\PanelRenderer('/scp', __DIR__)
);

$html = $handler->onTicketView(new Ticket(), 'token');
$handler->onTicketCreated(new Ticket());

echo json_encode([
    'html' => $html,
    'queries' => $queries,
    'indicator' => $handler->acceptsQueueIndicator([]),
]);
