<?php

declare(strict_types=1);

namespace SubticketManager\Signal;

use SubticketManager\Hierarchy\HierarchyService;
use SubticketManager\Security\TicketAccessGuard;
use SubticketManager\UI\PanelRenderer;

/**
 * TicketEventHandler - Handles osTicket signal events
 *
 * Manages:
 * - object.view signal (UI injection)
 * - model.created signal (auto-linking)
 * - model.updated signal (status changes)
 *
 * @package SubticketManager
 */
final class TicketEventHandler
{
    private HierarchyService $hierarchyService;
    private PanelRenderer $panelRenderer;
    private TicketAccessGuard $accessGuard;

    public function __construct(HierarchyService $hierarchyService, PanelRenderer $panelRenderer)
    {
        $this->hierarchyService = $hierarchyService;
        $this->panelRenderer = $panelRenderer;
        $this->accessGuard = new TicketAccessGuard();
    }

    /**
     * Handle object.view signal - inject subticket panel into ticket view
     *
     * osTicket sends this signal in the client portal as well. The panel
     * belongs to the staff panel only and shows no details of tickets the
     * agent cannot open.
     *
     * @param mixed $object The object being viewed
     * @param string $csrfToken CSRF token for AJAX
     * @return string HTML output
     */
    public function onTicketView($object, string $csrfToken): string
    {
        $this->log('onTicketView() called', 'Object: ' . (is_object($object) ? get_class($object) : 'NULL'));

        if (!$this->accessGuard->isStaffRequest()) {
            return '';
        }

        if (!$object) {
            $this->log('Object is null', 'Returning empty');
            return '';
        }

        $className = get_class($object);
        $this->log('Object class', $className);

        if ($className !== 'Ticket' && !is_subclass_of($object, 'Ticket')) {
            $this->log('Not a Ticket object', 'Skipping');
            return '';
        }

        $ticketId = $object->getId();
        $this->log('Ticket ID', (string)$ticketId);

        if (!$ticketId) {
            $this->log('No ticket ID', 'Returning empty');
            return '';
        }

        $parent = $this->hierarchyService->getParent($ticketId);
        $children = $this->hierarchyService->getChildren($ticketId);

        if ($parent && !$this->accessGuard->canView((int)$parent['ticket_id'])) {
            $parent = ['restricted' => true];
        }

        $children = array_values(array_filter($children, function (array $child): bool {
            return $this->accessGuard->canView($child['id']);
        }));

        $mergeRoles = $this->hierarchyService->getMergeRoles(
            array_merge([(int)$ticketId], array_column($children, 'id'))
        );

        $this->log('Parent ticket', $parent ? 'found' : 'none');
        $this->log('Children count', (string)count($children));

        $html = $this->panelRenderer->render($ticketId, $parent, $children, $csrfToken, $mergeRoles);
        $this->log('Rendered HTML length', strlen($html) . ' bytes');

        return $html;
    }

    /**
     * Handle model.created signal - auto-link new ticket to parent
     *
     * @param mixed $object The created object
     */
    public function onTicketCreated($object): void
    {
        $this->log('onTicketCreated() called', 'Object: ' . (is_object($object) ? get_class($object) : 'NULL'));

        if (!$object || get_class($object) !== 'Ticket') {
            return;
        }

        // Parent ID stored when the agent opened the new ticket form
        $parentId = $_SESSION['subticket_parent'] ?? null;
        unset($_SESSION['subticket_parent']);

        if (
            !is_int($parentId)
            || !$this->accessGuard->canLinkIn((int)$object->getDeptId())
            || !$this->accessGuard->canLink($parentId)
        ) {
            $this->log('No usable parent ID in session', 'Skipping auto-link');
            return;
        }

        $childId = (int)$object->getId();

        $violation = $this->hierarchyService->getLimitViolation($childId, $parentId);
        if ($violation !== null) {
            $this->log('Auto-link refused', $violation);

            // The ticket exists already, tell the agent why it has no parent
            if (class_exists('Messages')) {
                \Messages::warning('The ticket was not linked as a subticket. ' . $violation . '.');
            }
            return;
        }

        $linked = $this->hierarchyService->linkTicket($childId, $parentId);

        $this->log($linked ? 'Auto-link successful' : 'Auto-link failed', "Child: $childId, Parent: $parentId");
    }

    /**
     * Handle model.updated signal - process ticket status changes
     *
     * @param mixed $model The updated model
     * @param array<string, mixed> $changes Changed fields
     */
    public function onTicketStatusChanged($model, ?array $changes = null): void
    {
        // TODO: Phase 4 Cycle 8 - implement auto-close logic
    }

    /**
     * Store subticket parent in session from URL parameter
     *
     * Accepted for the new ticket form in the staff panel only. Opening the
     * form without the parameter clears an earlier value. The agent is not
     * known yet during bootstrap, onTicketCreated() checks the access.
     */
    public function storeParentFromUrl(): void
    {
        if (!$this->isStaffTicketForm()) {
            return;
        }

        unset($_SESSION['subticket_parent']);

        if (!isset($_GET['subticket_parent'])) {
            return;
        }

        $parentId = filter_var($_GET['subticket_parent'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($parentId === false) {
            $this->log('Invalid subticket_parent parameter');
            return;
        }

        $_SESSION['subticket_parent'] = $parentId;
        $this->log('Stored subticket_parent in session', (string)$parentId);
    }

    /**
     * Check if the request opens the new ticket form (GET scp/tickets.php?a=open)
     */
    private function isStaffTicketForm(): bool
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';

        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'
            && basename($script) === 'tickets.php'
            && basename(dirname($script)) === 'scp'
            && ($_GET['a'] ?? '') === 'open';
    }

    /**
     * Check if we should load queue indicator script
     */
    public function shouldLoadQueueIndicator(): bool
    {
        $scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $queuePages = ['tickets.php', 'open.php', 'closed.php', 'answered.php', 'overdue.php', 'assigned.php'];

        if (!in_array($scriptName, $queuePages, true)) {
            $this->log('Skipping queue indicator', "Not on queue page (current: $scriptName)");
            return false;
        }

        return true;
    }

    /**
     * Check if the queue indicator may be added to the finished response
     *
     * Call this when the page is finished. OSTSCPINC, which is set for staff
     * pages only, and the content type are not available during bootstrap.
     * Responses with a fixed length must keep their size.
     *
     * @param array<int, string> $headers Response headers, see headers_list()
     */
    public function acceptsQueueIndicator(array $headers): bool
    {
        if (!defined('OSTSCPINC')) {
            return false;
        }

        foreach ($headers as $header) {
            if (stripos($header, 'Content-Length:') === 0) {
                return false;
            }

            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Log message
     */
    private function log(string $title, string $message = ''): void
    {
        if (function_exists('subticket_log')) {
            subticket_log($title, $message);
        }
    }
}
