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
    /** Field of osTicket's new ticket form, see include/staff/ticket-open.inc.php */
    private const FORM_ACTION_FIELD = '<input type="hidden" name="a" value="open">';

    private HierarchyService $hierarchyService;
    private PanelRenderer $panelRenderer;
    private TicketAccessGuard $accessGuard;
    private bool $parentUsed = false;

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

        // One form creates one ticket
        $parentId = $this->parentUsed ? null : $this->getSubmittedParent();
        $this->parentUsed = $this->parentUsed || $parentId !== null;

        if (
            $parentId === null
            || !$this->accessGuard->canLinkIn((int)$object->getDeptId())
            || !$this->accessGuard->canLink($parentId)
        ) {
            $this->log('No usable parent ID in the request', 'Skipping auto-link');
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
     * Add the parent to osTicket's new ticket form
     *
     * The form is sent to a fixed address. A hidden field ties the parent to
     * this one form, so other forms and abandoned ones are not affected. After
     * an input error the form is shown again, then the parent comes from the
     * submitted fields.
     *
     * @param string $document Response body
     */
    public function addParentField(string $document): string
    {
        $parentId = $this->isPost() ? $this->getSubmittedParent() : $this->getParentFrom($_GET);

        if ($parentId === null) {
            return $document;
        }

        $position = strpos($document, self::FORM_ACTION_FIELD);
        if ($position === false) {
            $this->log('New ticket form not found', 'Parent field not added');
            return $document;
        }

        $field = '<input type="hidden" name="subticket_parent" value="' . $parentId . '">';

        return substr_replace($document, $field, $position + strlen(self::FORM_ACTION_FIELD), 0);
    }

    /**
     * Get the parent sent with the new ticket form
     */
    private function getSubmittedParent(): ?int
    {
        return $this->isPost() && ($_POST['do'] ?? '') === 'create' ? $this->getParentFrom($_POST) : null;
    }

    /**
     * Get the parent from the parameters of the new ticket form in the staff panel
     *
     * The access is checked when the ticket is created.
     *
     * @param array<string, mixed> $params
     */
    private function getParentFrom(array $params): ?int
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';

        if (
            basename($script) !== 'tickets.php'
            || basename(dirname($script)) !== 'scp'
            || ($params['a'] ?? '') !== 'open'
        ) {
            return null;
        }

        $parentId = filter_var(
            $params['subticket_parent'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        return $parentId === false ? null : $parentId;
    }

    private function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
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
