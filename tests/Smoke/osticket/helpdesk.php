<?php

/**
 * Prepares data in the smoke test's osTicket with osTicket's own classes.
 * Prints the result as JSON.
 *
 * Run inside the osticket container as www-data:
 *   php include/plugins/osticket-subticket-manager/tests/Smoke/osticket/helpdesk.php <action> [argument ...]
 *
 * Actions:
 *   agents                 create the agents and the second department
 *   ticket DEPT NUMBER     create a ticket in the department "support" or
 *                          "other" and give it the number
 *   close NUMBER           close the ticket
 *   merge PARENT CHILD     merge the ticket with the number CHILD into PARENT
 *   queue-counts AGENT ID...  subtickets the queue column counts for the agent
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
chdir('/var/www/html');
require '/var/www/html/main.inc.php';
/** @var OsticketConfig $cfg */
require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.staff.php';

const OTHER_DEPARTMENT = 'Smoke test: other department';

/**
 * @param mixed $details
 */
function fail(string $message, $details = null): void
{
    fwrite(STDERR, $message . ' ' . json_encode($details) . "\n");
    exit(1);
}

function departmentId(string $name): int
{
    global $cfg;

    return $name === 'other'
        ? (int)Dept::getIdByName(OTHER_DEPARTMENT)
        : (int)$cfg->getDefaultDeptId();
}

/**
 * @param array<int, string> $permissions
 */
function createAgent(string $username, int $deptId, array $permissions): void
{
    $errors = [];
    $role = Role::create();
    if (!$role->update(['id' => 0, 'name' => "Smoke test: $username", 'perms' => $permissions, 'notes' => ''], $errors)) {
        fail("Role of $username not saved", $errors);
    }

    $staff = Staff::create();
    $staff->username = $username;
    $staff->firstname = 'Smoke';
    $staff->lastname = $username;
    $staff->email = "$username@example.com";
    $staff->dept_id = $deptId;
    $staff->role_id = $role->getId();
    $staff->isactive = 1;
    $staff->isadmin = 0;
    $staff->isvisible = 1;
    $staff->setPassword('Smoke-Test-Passw0rd!');
    if (!$staff->save()) {
        fail("Agent $username not saved");
    }
}

[, $action] = $argv + [1 => ''];
$arguments = array_slice($argv, 2);
$result = null;

switch ($action) {
    case 'agents':
        $department = Dept::create(['name' => OTHER_DEPARTMENT, 'flags' => Dept::FLAG_ACTIVE, 'ispublic' => 1, 'signature' => '']);
        if (!$department->save()) {
            fail('Department not saved');
        }
        // osTicket looks up the departments of an agent by this path
        $department->path = $department->getFullPath();
        if (!$department->save()) {
            fail('Path of the department not saved');
        }

        // None of them is an administrator
        $all = [Ticket::PERM_CREATE, Ticket::PERM_EDIT, Ticket::PERM_REPLY, Ticket::PERM_LINK];
        createAgent('linker', departmentId('support'), $all);
        createAgent('reader', departmentId('support'), [Ticket::PERM_CREATE, Ticket::PERM_REPLY]);
        createAgent('outsider', (int)$department->getId(), $all);

        // Clients open a ticket with its number and their address
        $cfg->set('client_verify_email', 0);
        break;

    case 'ticket':
        [$department, $number] = $arguments;
        $errors = [];
        $ticket = Ticket::create([
            'name' => 'Smoke Client',
            'email' => 'client@example.com',
            'subject' => "Subject of $number",
            'message' => 'Created by the smoke test.',
            'deptId' => departmentId($department),
            'topicId' => (int)Topic::objects()->order_by('topic_id')->values_flat('topic_id')->first()[0],
            'source' => 'Other',
        ], $errors, 'staff', false, false);
        if (!$ticket) {
            fail('Ticket not created', $errors);
        }
        $ticket->number = $number;
        if (!$ticket->save()) {
            fail('Number not saved');
        }
        $result = (int)$ticket->getId();
        break;

    case 'close':
        $ticket = Ticket::lookupByNumber($arguments[0]);
        $ticket->status_id = TicketStatus::objects()->filter(['state' => 'closed'])->first()->getId();
        if (!$ticket->save()) {
            fail('Ticket not closed');
        }
        break;

    case 'merge':
        $thisstaff = Staff::lookup('smokeadmin');
        $merged = Ticket::merge([
            'title' => 'merge',
            'tids' => $arguments,
            'combine' => 1,
            'participants' => 'user',
            'childStatusId' => (int)TicketStatus::objects()->filter(['state' => 'closed'])->first()->getId(),
            'parentStatusId' => 0,
            'delete-child' => false,
            'move-tasks' => false,
        ]);
        if (!$merged) {
            fail('Tickets not merged');
        }
        break;

    case 'queue-counts':
        $thisstaff = Staff::lookup(array_shift($arguments));
        $tickets = Ticket::objects()->filter(['ticket_id__in' => $arguments])->values('ticket_id');
        $result = [];
        foreach (ParentTicketDecoration::annotate($tickets) as $row) {
            $result[$row['ticket_id']] = (int)$row['_child_count'];
        }
        break;

    default:
        fail("Unknown action '$action'");
}

echo json_encode($result);
