<?php

declare(strict_types=1);

use SubticketManager\Database\Table;
use SubticketManager\Security\TicketAccessGuard;

/**
 * Subticket AJAX Controller
 *
 * Handles AJAX requests for subticket operations from the frontend.
 *
 * Phase 3: AJAX Controller Implementation
 * Test-Driven Development: GREEN Phase (minimal implementation)
 */

class SubticketController {
    /**
     * Plugin instance for ticket operations
     */
    private SubticketPlugin $plugin;

    private TicketAccessGuard $accessGuard;

    /**
     * HTTP status that belongs to the last result
     */
    private int $httpStatus = 200;

    /**
     * Rate limiting configuration
     * Max requests per minute per user (DoS protection)
     */
    const RATE_LIMIT_REQUESTS = 100;
    const RATE_LIMIT_WINDOW = 60;  // seconds

    private const ACCESS_DENIED = 'You do not have access to this ticket';

    /**
     * Constructor
     *
     * @param SubticketPlugin $plugin Plugin instance
     */
    public function __construct($plugin) {
        $this->plugin = $plugin;
        $this->accessGuard = new TicketAccessGuard();
    }

    /**
     * HTTP status for the last result: 429 at the request limit, otherwise 200
     */
    public function getHttpStatus(): int {
        return $this->httpStatus;
    }

    /**
     * Check rate limit for current user
     *
     * Implements session-based rate limiting to prevent DoS attacks.
     * Allows up to RATE_LIMIT_REQUESTS requests per RATE_LIMIT_WINDOW seconds.
     *
     * Security: Protects against abuse and automated attacks
     * Performance: Minimal overhead (session check only)
     *
     * @return array{success: bool, message: string, data: array<int|string, mixed>}|null Error response if rate limit exceeded, null if OK
     */
    private function checkRateLimit() {
        $this->httpStatus = 200;

        // Start session if not already started (osTicket might do this already)
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $now = time();
        $key = 'subticket_rate_limit';

        // Initialize rate limit data if not set
        if (!isset($_SESSION[$key])) {
            $_SESSION[$key] = [
                'requests' => [],
                'blocked_until' => 0
            ];
        }

        // Check if user is currently blocked
        if ($now < $_SESSION[$key]['blocked_until']) {
            $remainingTime = $_SESSION[$key]['blocked_until'] - $now;
            subticket_log('Rate limit exceeded', "Blocked for {$remainingTime}s more");

            $this->httpStatus = 429;
            return $this->errorResponse("Too many requests. Please try again in {$remainingTime} seconds.");
        }

        // Remove requests outside the time window
        $_SESSION[$key]['requests'] = array_filter(
            $_SESSION[$key]['requests'],
            function($timestamp) use ($now) {
                return ($now - $timestamp) < self::RATE_LIMIT_WINDOW;
            }
        );

        // Check if limit exceeded
        if (count($_SESSION[$key]['requests']) >= self::RATE_LIMIT_REQUESTS) {
            // Block user for 60 seconds
            $_SESSION[$key]['blocked_until'] = $now + 60;

            subticket_log('Rate limit exceeded', 'Blocking user for 60s');

            $this->httpStatus = 429;
            return $this->errorResponse('Too many requests. Please wait 60 seconds before trying again.');
        }

        // Add current request to tracker
        $_SESSION[$key]['requests'][] = $now;

        subticket_log('Rate limit check passed', count($_SESSION[$key]['requests']) . "/" . self::RATE_LIMIT_REQUESTS);

        return null;  // OK, proceed
    }

    /**
     * Get all children for a parent ticket
     *
     * AJAX endpoint: GET /ajax.php/subticket/children?ticket_id={id}
     *
     * @param int $ticketId Parent ticket ID
     * @return array{success: bool, message: string, data: array<int|string, mixed>} JSON response with structure:
     *   {
     *     "success": true/false,
     *     "message": "Human-readable message",
     *     "data": [array of child tickets]
     *   }
     */
    public function getChildren($ticketId) {
        // Check rate limit (DoS protection)
        if ($rateLimitError = $this->checkRateLimit()) {
            return $rateLimitError;
        }

        // Validate ticket ID
        if (!$this->isValidPositiveInteger($ticketId)) {
            return $this->errorResponse('Invalid ticket ID');
        }

        if (!$this->accessGuard->canView((int)$ticketId)) {
            return $this->errorResponse(self::ACCESS_DENIED);
        }

        $children = array_values(array_filter(
            $this->plugin->getChildren($ticketId),
            function(array $child): bool {
                return $this->accessGuard->canView($child['id']);
            }
        ));

        // Build response
        if (empty($children)) {
            return $this->successResponse('No children found', []);
        }

        return $this->successResponse(
            'Found ' . count($children) . ' children',
            $children
        );
    }

    /**
     * Unlink a child ticket from its parent
     *
     * AJAX endpoint: POST /ajax.php/subticket/unlink
     *
     * @param int $childId Child ticket ID to unlink
     * @param string|null $csrfToken CSRF token for security validation
     * @return array{success: bool, message: string, data: array<int|string, mixed>} JSON response with structure:
     *   {
     *     "success": true/false,
     *     "message": "Human-readable message",
     *     "data": []
     *   }
     */
    public function unlinkTicket($childId, $csrfToken = null) {
        // Check rate limit (DoS protection)
        if ($rateLimitError = $this->checkRateLimit()) {
            return $rateLimitError;
        }

        // 1. Validate child ticket ID
        if (!$this->isValidPositiveInteger($childId)) {
            return $this->errorResponse('Invalid child ticket ID');
        }

        // 2. Validate CSRF token and permissions
        $securityCheck = $this->validateSecurityRequirements($csrfToken);
        if ($securityCheck !== true) {
            return $securityCheck; // Return error response
        }

        // 3. Access to the child is enough, as in osTicket's own unlink
        if (!$this->accessGuard->canLink((int)$childId)) {
            return $this->errorResponse(self::ACCESS_DENIED);
        }

        // 4. A merged ticket would lose the connection to its messages
        if ($this->plugin->isMergedChild($childId)) {
            return $this->errorResponse('Merged tickets cannot be unlinked');
        }

        // 5. Execute unlinkTicket operation
        $result = $this->plugin->unlinkTicket($childId);

        // 6. Return response based on result
        if ($result) {
            return $this->successResponse('Ticket successfully unlinked');
        } else {
            return $this->errorResponse('Failed to unlink ticket');
        }
    }

    /**
     * Link an existing ticket as child to a parent ticket
     *
     * AJAX endpoint: POST /ajax.php/subticket/link
     *
     * @param int $childId Child ticket ID to link
     * @param string|int $parentId Parent ticket number, not the internal ID
     * @param string|null $csrfToken CSRF token for security validation
     * @return array{success: bool, message: string, data: array<int|string, mixed>} JSON response with structure:
     *   {
     *     "success": true/false,
     *     "message": "Human-readable message",
     *     "data": []
     *   }
     */
    public function linkExistingTicket($childId, $parentId, $csrfToken = null) {
        subticket_log('linkExistingTicket called');

        // Check rate limit (DoS protection)
        if ($rateLimitError = $this->checkRateLimit()) {
            return $rateLimitError;
        }

        // 1. Validate child ticket ID
        if (!$this->isValidPositiveInteger($childId)) {
            subticket_log('Invalid child ticket ID', "childId=$childId");
            return $this->errorResponse('Invalid child ticket ID');
        }

        // 2. Validate parent ticket number
        if (!$this->isValidTicketNumber($parentId)) {
            return $this->errorResponse('Invalid parent ticket number');
        }

        // 3. Validate CSRF token and permissions
        $securityCheck = $this->validateSecurityRequirements($csrfToken);
        if ($securityCheck !== true) {
            subticket_log('Security check failed');
            return $securityCheck; // Return error response
        }

        // 4. Validate access to both tickets. Unknown parent numbers get the
        // same answer as parents without access.
        if (!$this->accessGuard->canLink((int)$childId)) {
            return $this->errorResponse(self::ACCESS_DENIED);
        }

        $resolvedParentId = $this->plugin->getTicketIdByNumber($parentId);
        if ($resolvedParentId === null || !$this->accessGuard->canLink($resolvedParentId)) {
            return $this->errorResponse('Parent ticket not found or not accessible');
        }

        // 5. Check the configured limits and refuse merged tickets
        $refusal = $this->plugin->getLinkRefusal($childId, $resolvedParentId);
        if ($refusal !== null) {
            return $this->errorResponse($refusal);
        }

        // 6. Link the tickets (checks existence, self-link and loops)
        $result = $this->plugin->linkTicket($childId, $resolvedParentId);

        // 7. Return response based on result
        if ($result) {
            subticket_log('Link successful');
            return $this->successResponse('Tickets successfully linked');
        } else {
            subticket_log('Link failed');
            return $this->errorResponse('Failed to link tickets');
        }
    }

    // ============================================================
    // Private Helper Methods for Validation, Security, and Response Building
    // ============================================================

    /**
     * Validate if value is a positive integer
     *
     * Checks if the value is numeric, greater than 0, and a valid integer.
     * Used for ticket ID validation.
     *
     * @param mixed $value Value to validate
     * @return bool True if valid positive integer, false otherwise
     */
    private function isValidPositiveInteger($value) {
        return $value && is_numeric($value) && $value > 0;
    }

    /**
     * Check if a value can be a ticket number
     *
     * The format is configurable in osTicket and may contain letters. The
     * database column holds 20 characters.
     *
     * @param mixed $value
     */
    private function isValidTicketNumber($value): bool {
        if (!is_string($value) && !is_int($value)) {
            return false;
        }

        $length = mb_strlen(trim((string)$value));

        return $length > 0 && $length <= 20;
    }

    /**
     * Validate security requirements (CSRF token + staff permissions)
     *
     * Validates both CSRF token and staff permissions in a single check.
     * Reduces code duplication across AJAX endpoints.
     *
     * @param string|null $csrfToken CSRF token from request
     * @return true|array{success: bool, message: string, data: array<int|string, mixed>} Returns true if valid, error response array if invalid
     */
    private function validateSecurityRequirements($csrfToken) {
        // Validate CSRF token presence
        if (!$csrfToken) {
            return $this->errorResponse('Missing CSRF token');
        }

        // Validate CSRF token value using osTicket's built-in validation
        // Note: We use global $ost object which is available in staff context
        global $ost;
        if (!$ost || !$ost->validateCSRFToken($csrfToken)) {
            return $this->errorResponse('Invalid CSRF token');
        }

        // Check staff permissions (global $thisstaff is set in staff.inc.php)
        global $thisstaff;
        if (!$thisstaff || !$thisstaff->isStaff()) {
            return $this->errorResponse('Permission denied');
        }

        // All security checks passed
        return true;
    }

    /**
     * Build success response
     *
     * @param string $message Success message
     * @param array<int|string, mixed> $data Optional response data
     * @return array{success: bool, message: string, data: array<int|string, mixed>} JSON response structure
     */
    private function successResponse($message, $data = []) {
        return [
            'success' => true,
            'message' => $message,
            'data' => $data
        ];
    }

    /**
     * Build error response
     *
     * @param string $message Error message
     * @param array<int|string, mixed> $data Optional error data
     * @return array{success: bool, message: string, data: array<int|string, mixed>} JSON response structure
     */
    private function errorResponse($message, $data = []) {
        return [
            'success' => false,
            'message' => $message,
            'data' => $data
        ];
    }

    /**
     * Get batch parent status for multiple tickets
     *
     * Returns parent status (is_parent, child_count) for multiple ticket IDs.
     * Used by queue-indicator.js to show parent icons in ticket lists.
     * Counts the tickets the agent sees in ticket lists.
     *
     * @param string $ticketIds Comma-separated list of ticket IDs
     * @return array{success: bool, message: string, data: array<int|string, mixed>} Success response with parent status data
     */
    public function getBatchParentStatus($ticketIds) {
        if ($rateLimitError = $this->checkRateLimit()) {
            return $rateLimitError;
        }

        // Parse ticket IDs
        $ids = array_filter(array_map('intval', explode(',', $ticketIds)));

        if (empty($ids)) {
            return $this->errorResponse('No valid ticket IDs provided');
        }

        // Limit to max 100 tickets per request (prevent abuse)
        if (count($ids) > 100) {
            return $this->errorResponse('Too many ticket IDs (max 100)');
        }

        $data = array_fill_keys($ids, ['is_parent' => false, 'child_count' => 0]);

        $idsList = implode(',', $ids);
        $result = db_query("SELECT ticket_id, ticket_pid FROM " . Table::name('ticket') . " WHERE ticket_pid IN ($idsList)");

        if (!$result) {
            return $this->errorResponse('Database query failed');
        }

        $children = [];
        while ($row = db_fetch_array($result)) {
            $children[(int)$row['ticket_pid']][] = (int)$row['ticket_id'];
        }

        $visible = $this->accessGuard->filterVisible(
            array_values(array_unique(array_merge(array_keys($children), ...array_values($children))))
        );

        foreach (array_intersect(array_keys($children), $visible) as $parentId) {
            $count = count(array_intersect($children[$parentId], $visible));
            $data[$parentId] = ['is_parent' => $count > 0, 'child_count' => $count];
        }

        return $this->successResponse('Parent status retrieved', $data);
    }
}
