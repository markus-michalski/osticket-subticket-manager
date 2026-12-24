<?php

declare(strict_types=1);

namespace SubticketManager\Hierarchy;

use SubticketManager\Config\ConfigCache;
use SubticketManager\Database\Table;

/**
 * HierarchyService - Manages ticket parent-child relationships
 *
 * Handles:
 * - Linking/unlinking tickets
 * - Getting parent/children
 * - Circular dependency detection
 * - Configured limits
 * - Tickets merged by osTicket
 * - Ticket number to ID resolution
 *
 * @package SubticketManager
 */
final class HierarchyService
{
    public const MERGE_PARENT = 'parent';
    public const MERGE_CHILD = 'child';

    /**
     * Get all children for a parent ticket
     *
     * @param int $parentId Parent ticket ID
     * @return array<int, array{id: int, number: string, subject: string, status: string, created: string}>
     */
    public function getChildren(int $parentId): array
    {
        $this->log('getChildren() called', "parentId: $parentId");

        if ($parentId < 1) {
            $this->log('Invalid parent ID', 'Not numeric or < 1');
            return [];
        }

        $parentId_escaped = db_input($parentId);

        $sql = "SELECT t.ticket_id, t.number,
                       cdata.subject as subject,
                       s.name as status,
                       t.created
                FROM " . Table::name('ticket') . " t
                LEFT JOIN " . Table::name('ticket__cdata') . " cdata ON t.ticket_id = cdata.ticket_id
                LEFT JOIN " . Table::name('ticket_status') . " s ON t.status_id = s.id
                WHERE t.ticket_pid = $parentId_escaped
                ORDER BY t.created ASC";

        $this->log('SQL query', $sql);

        $result = db_query($sql);
        $children = [];

        if (!$result) {
            $error = db_error();
            $this->log('Query failed', "Error: $error | SQL: $sql");
            return [];
        }

        while ($row = db_fetch_array($result)) {
            $this->log('Found child ticket', 'ID: ' . $row['ticket_id']);

            $children[] = [
                'id' => (int)$row['ticket_id'],
                'number' => $row['number'],
                'subject' => $row['subject'] ?? '',
                'status' => $row['status'] ?? 'Unknown',
                'created' => $row['created'],
            ];
        }

        $this->log('Total children found', (string)count($children));

        return $children;
    }

    /**
     * Get parent ticket for a child
     *
     * @param int $childId Child ticket ID
     * @return array{ticket_id: int, number: string, subject: string, status: string}|null
     */
    public function getParent(int $childId): ?array
    {
        if ($childId < 1) {
            return null;
        }

        $childId_escaped = db_input($childId);

        $sql = "SELECT p.ticket_id, p.number,
                       cdata.subject as subject,
                       s.name as status
                FROM " . Table::name('ticket') . " t
                INNER JOIN " . Table::name('ticket') . " p ON t.ticket_pid = p.ticket_id
                LEFT JOIN " . Table::name('ticket__cdata') . " cdata ON p.ticket_id = cdata.ticket_id
                LEFT JOIN " . Table::name('ticket_status') . " s ON p.status_id = s.id
                WHERE t.ticket_id = $childId_escaped";

        $result = db_query($sql);
        $row = db_fetch_array($result);

        return $row ?: null;
    }

    /**
     * Get ticket ID from ticket number
     *
     * osTicket ticket numbers can be alphanumeric (e.g., "ABC-123-456")
     * or purely numeric depending on the system configuration.
     *
     * @param string|int $number Ticket number
     * @return int|null Ticket ID or null
     */
    public function getTicketIdByNumber($number): ?int
    {
        // Convert to string and trim
        $number = trim((string)$number);

        if ($number === '') {
            $this->log('getTicketIdByNumber: number is empty after trim');
            return null;
        }

        // Always compare as string: db_input() leaves plain numbers unquoted,
        // and the column would then match numbers such as 0123 for 123
        $number_escaped = db_input($number, false);
        $sql = "SELECT ticket_id FROM " . Table::name('ticket') . " WHERE number = '$number_escaped'";

        $this->log('getTicketIdByNumber SQL', $sql);

        $result = db_query($sql);

        if ($result && db_num_rows($result) > 0) {
            $row = db_fetch_array($result);
            $this->log('getTicketIdByNumber: found ticket', "number=$number, id=" . $row['ticket_id']);
            return (int)$row['ticket_id'];
        }

        $this->log('getTicketIdByNumber: ticket not found', "number=$number");
        return null;
    }

    /**
     * Link a ticket as child to a parent (by ticket number)
     *
     * @param int $childId Child ticket ID
     * @param string|int $parentNumber Parent ticket number
     * @return bool Success
     */
    public function linkTicketByNumber(int $childId, $parentNumber): bool
    {
        $parentId = $this->getTicketIdByNumber($parentNumber);

        if ($parentId === null) {
            error_log("[SUBTICKET-PLUGIN] linkTicketByNumber failed: Parent ticket #$parentNumber not found");
            return false;
        }

        $this->log('Ticket number resolved', "Ticket #$parentNumber to ID $parentId");

        return $this->linkTicket($childId, $parentId);
    }

    /**
     * Link a ticket as child to a parent
     *
     * @param int $childId Child ticket ID
     * @param int $parentId Parent ticket ID
     * @return bool Success
     */
    public function linkTicket(int $childId, int $parentId): bool
    {
        // Validate inputs
        if ($childId < 1) {
            error_log('[SUBTICKET-PLUGIN] linkTicket failed: Invalid child ID');
            return false;
        }
        if ($parentId < 1) {
            error_log('[SUBTICKET-PLUGIN] linkTicket failed: Invalid parent ID');
            return false;
        }

        // Prevent self-linking
        if ($childId === $parentId) {
            error_log("[SUBTICKET-PLUGIN] linkTicket failed: Cannot link ticket to itself (child: $childId, parent: $parentId)");
            return false;
        }

        // osTicket keeps merged tickets under their original parent
        if ($this->getMergeRoles([$childId, $parentId])) {
            error_log("[SUBTICKET-PLUGIN] linkTicket failed: Ticket is merged (child: $childId, parent: $parentId)");
            return false;
        }

        // Validate tickets exist
        $childId_escaped = db_input($childId);
        $parentId_escaped = db_input($parentId);

        $child = db_query("SELECT ticket_id FROM " . Table::name('ticket') . " WHERE ticket_id = $childId_escaped");
        $parent = db_query("SELECT ticket_id FROM " . Table::name('ticket') . " WHERE ticket_id = $parentId_escaped");

        if (!db_num_rows($child) || !db_num_rows($parent)) {
            error_log("[SUBTICKET-PLUGIN] linkTicket failed: Ticket not found (child: $childId, parent: $parentId)");
            return false;
        }

        // Prevent circular dependency
        if ($this->isDescendant($parentId, $childId)) {
            error_log('[SUBTICKET-PLUGIN] linkTicket failed: Circular dependency detected');
            return false;
        }

        // Update ticket_pid
        $sql = "UPDATE " . Table::name('ticket') . " SET ticket_pid = $parentId_escaped WHERE ticket_id = $childId_escaped";
        $result = db_query($sql);

        if ($result) {
            return true;
        }

        error_log('[SUBTICKET-PLUGIN] linkTicket failed: Database error');
        return false;
    }

    /**
     * Check if an agent may create a new link
     *
     * The configured limits are not part of linkTicket(), because other
     * plugins call that method too. Merged tickets are refused there as well.
     *
     * @param int $childId Child ticket ID
     * @param int $parentId Parent ticket ID
     * @return string|null Reason for the agent, null if the link is allowed
     */
    public function getLinkRefusal(int $childId, int $parentId): ?string
    {
        if ($this->getMergeRoles([$childId, $parentId])) {
            return 'Merged tickets cannot be linked';
        }

        $config = ConfigCache::getInstance();

        if ($config->get('require_parent_open', true) && !$this->isOpen($parentId)) {
            return 'The parent ticket is not open';
        }

        $maxChildren = (int)$config->get('max_children', 50);
        $siblings = array_diff($this->getChildIds([$parentId]), [$childId]);
        if (count($siblings) >= $maxChildren) {
            return "The parent ticket already has the maximum number of subtickets ($maxChildren)";
        }

        $nested = (bool)$config->get('allow_nested_subtickets', true);
        $maxDepth = $nested ? (int)$config->get('max_depth', 3) : 1;
        $depth = $this->countLevelsAbove($parentId, $maxDepth) + 1 + $this->countLevelsBelow($childId, $maxDepth);
        if ($depth > $maxDepth) {
            return $nested
                ? "The link would exceed the maximum hierarchy depth ($maxDepth)"
                : 'Subtickets cannot have subtickets of their own';
        }

        return null;
    }

    /**
     * Count the parents above a ticket, up to one more than $limit
     */
    private function countLevelsAbove(int $ticketId, int $limit): int
    {
        for ($levels = 0; $levels <= $limit; $levels++) {
            $ticketId_escaped = db_input($ticketId);
            $row = db_fetch_array(db_query("SELECT ticket_pid FROM " . Table::name('ticket') . " WHERE ticket_id = $ticketId_escaped"));

            if (!$row || !$row['ticket_pid']) {
                return $levels;
            }

            $ticketId = (int)$row['ticket_pid'];
        }

        return $levels;
    }

    /**
     * Count the levels of subtickets below a ticket, up to one more than $limit
     */
    private function countLevelsBelow(int $ticketId, int $limit): int
    {
        $ids = [$ticketId];

        for ($levels = 0; $levels <= $limit; $levels++) {
            $ids = $this->getChildIds($ids);

            if (!$ids) {
                return $levels;
            }
        }

        return $levels;
    }

    /**
     * Get the IDs of all direct children of the given tickets
     *
     * @param array<int, int> $parentIds
     * @return array<int, int>
     */
    private function getChildIds(array $parentIds): array
    {
        $idList = implode(',', array_map('intval', $parentIds));
        $result = db_query("SELECT ticket_id FROM " . Table::name('ticket') . " WHERE ticket_pid IN ($idList)");

        $ids = [];
        while ($row = db_fetch_array($result)) {
            $ids[] = (int)$row['ticket_id'];
        }

        return $ids;
    }

    /**
     * Check if a ticket has an open status
     */
    private function isOpen(int $ticketId): bool
    {
        $ticketId_escaped = db_input($ticketId);
        $row = db_fetch_array(db_query("SELECT s.state
                FROM " . Table::name('ticket') . " t
                INNER JOIN " . Table::name('ticket_status') . " s ON t.status_id = s.id
                WHERE t.ticket_id = $ticketId_escaped"));

        return $row && $row['state'] === 'open';
    }

    /**
     * Get the tickets osTicket has merged, with their role in the merge
     *
     * Linked tickets are not part of the result. Reads the flags only:
     * Ticket::lookup() would cache a ticket that is still being created.
     *
     * @param array<int, int> $ticketIds
     * @return array<int, string> Ticket ID => MERGE_PARENT or MERGE_CHILD
     */
    public function getMergeRoles(array $ticketIds): array
    {
        if (!$ticketIds) {
            return [];
        }

        $rows = \Ticket::objects()
            ->filter(['ticket_id__in' => $ticketIds])
            ->values_flat('ticket_id', 'flags');

        $roles = [];
        foreach ($rows as [$ticketId, $flags]) {
            if (\Ticket::getMergeTypeByFlag($flags) !== 'visual') {
                $roles[(int)$ticketId] = \Ticket::isParentStatic($flags) ? self::MERGE_PARENT : self::MERGE_CHILD;
            }
        }

        return $roles;
    }

    /**
     * Check if osTicket has merged a ticket into another one
     *
     * The messages of such a ticket are shown through its parent only.
     */
    public function isMergedChild(int $ticketId): bool
    {
        return ($this->getMergeRoles([$ticketId])[$ticketId] ?? null) === self::MERGE_CHILD;
    }

    /**
     * Unlink a ticket from its parent
     *
     * @param int $childId Child ticket ID
     * @return bool Success
     */
    public function unlinkTicket(int $childId): bool
    {
        if ($childId < 1) {
            error_log('[SUBTICKET-PLUGIN] unlinkTicket failed: Invalid child ID');
            return false;
        }

        if ($this->isMergedChild($childId)) {
            error_log("[SUBTICKET-PLUGIN] unlinkTicket failed: Ticket is merged (child: $childId)");
            return false;
        }

        $childId_escaped = db_input($childId);
        $sql = "UPDATE " . Table::name('ticket') . " SET ticket_pid = NULL WHERE ticket_id = $childId_escaped";
        $result = db_query($sql);

        if ($result) {
            return true;
        }

        error_log('[SUBTICKET-PLUGIN] unlinkTicket failed: Database error');
        return false;
    }

    /**
     * Check if ticket A is a descendant of ticket B
     *
     * Follows the parents up to the root, however long the chain is. Tickets
     * already visited end the search, so an existing loop cannot hang it.
     *
     * @param int $ticketId Ticket to check
     * @param int $ancestorId Potential ancestor
     * @return bool True if ticketId is descendant of ancestorId
     */
    public function isDescendant(int $ticketId, int $ancestorId): bool
    {
        $currentId = $ticketId;
        $visited = [];

        while (!isset($visited[$currentId])) {
            $visited[$currentId] = true;

            $currentId_escaped = db_input($currentId);
            $sql = "SELECT ticket_pid FROM " . Table::name('ticket') . " WHERE ticket_id = $currentId_escaped";
            $result = db_query($sql);
            $row = db_fetch_array($result);

            if (!$row || !$row['ticket_pid']) {
                return false;
            }

            $currentId = (int)$row['ticket_pid'];

            if ($currentId === $ancestorId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Log message, see class.SubticketPlugin.php
     */
    private function log(string $title, string $message = ''): void
    {
        subticket_log($title, $message);
    }
}
