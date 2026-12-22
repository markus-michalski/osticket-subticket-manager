<?php

declare(strict_types=1);

namespace SubticketManager\Security;

/**
 * TicketAccessGuard - What the current agent may do with a ticket
 *
 * Uses osTicket's own rules (Ticket::checkStaffPerm), so department access,
 * assignment, referral and role permissions count as in the core. This also
 * applies to administrators.
 *
 * @package SubticketManager
 */
final class TicketAccessGuard
{
    /**
     * Check if an agent is working in the staff panel
     *
     * OSTSCPINC is set for pages below scp/ only. STAFFINC_DIR is no
     * indicator, osTicket defines it for every request. Do not call this
     * during plugin bootstrap, neither value is available yet.
     */
    public function isStaffRequest(): bool
    {
        global $thisstaff;

        return defined('OSTSCPINC')
            && $thisstaff instanceof \Staff
            && $thisstaff->isStaff();
    }

    /**
     * Check if the agent may see a ticket
     */
    public function canView(int $ticketId): bool
    {
        return $this->check($ticketId, null);
    }

    /**
     * Reduce a list of ticket IDs to those the agent sees in ticket lists
     *
     * One query for all tickets, with the rule of osTicket's queues.
     *
     * @param array<int, int> $ticketIds
     * @return array<int, int>
     */
    public function filterVisible(array $ticketIds): array
    {
        global $thisstaff;

        if (!$ticketIds || !$this->isStaffRequest()) {
            return [];
        }

        $tickets = \Ticket::objects()
            ->filter(['ticket_id__in' => $ticketIds])
            ->filter($thisstaff->getTicketsVisibility())
            ->distinct('ticket_id')
            ->values_flat('ticket_id');

        $visible = [];
        foreach ($tickets as $row) {
            $visible[] = (int)$row[0];
        }

        return $visible;
    }

    /**
     * Check if the agent may link a ticket to others or unlink it
     */
    public function canLink(int $ticketId): bool
    {
        return $this->check($ticketId, \Ticket::PERM_LINK);
    }

    /**
     * Check if the agent may create tickets in a department
     */
    public function canCreateIn(int $deptId): bool
    {
        global $thisstaff;

        if (!$this->isStaffRequest()) {
            return false;
        }

        $dept = \Dept::lookup($deptId);
        if (!$dept || !$thisstaff->canAccessDept($dept)) {
            return false;
        }

        $role = $thisstaff->getRole($dept);

        return $role && $role->hasPerm(\Ticket::PERM_CREATE);
    }

    /**
     * Check if the agent's role in a department allows linking
     *
     * For tickets that are still being created: checkStaffPerm() needs the
     * ticket thread, which does not exist at that point.
     */
    public function canLinkIn(int $deptId): bool
    {
        global $thisstaff;

        if (!$this->isStaffRequest()) {
            return false;
        }

        $dept = \Dept::lookup($deptId);
        $role = $dept ? $thisstaff->getRole($dept) : null;

        return $role && $role->hasPerm(\Ticket::PERM_LINK);
    }

    private function check(int $ticketId, ?string $permission): bool
    {
        global $thisstaff;

        if ($ticketId < 1 || !$this->isStaffRequest()) {
            return false;
        }

        $ticket = \Ticket::lookup($ticketId);

        return $ticket && $ticket->checkStaffPerm($thisstaff, $permission);
    }
}
