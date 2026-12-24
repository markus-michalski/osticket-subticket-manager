<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ajax/SubticketController.php';

/**
 * Agents only see and change tickets osTicket gives them access to
 *
 * Ticket 1 and 2 are in department 1, ticket 8 and 9 in department 2.
 */
class TicketAccessTest extends TestCase
{
    /** @var \TestableSubticketPlugin */
    private $plugin;

    /** @var \SubticketController */
    private $controller;

    /** @var array<string, mixed> */
    private $server;

    protected function setUp(): void
    {
        parent::setUp();
        \SubticketManager\Config\ConfigCache::resetInstance();
        reset_test_db_queries();
        $this->server = $_SERVER;

        $GLOBALS['__test_tickets'] = [];
        foreach ([1 => 1, 2 => 1, 8 => 2, 9 => 2] as $id => $dept) {
            $GLOBALS['__test_tickets'][$id] = new \Ticket(['ticket_id' => $id, 'dept_id' => $dept]);
        }
        $GLOBALS['__test_ticket_access'] = false;
        $GLOBALS['__test_csrf_token'] = 'token';
        $GLOBALS['__test_staff_permission'] = true;
        $GLOBALS['thisstaff'] = new \Staff([1]);
        $_SESSION = [];
        $_GET = [];

        $this->plugin = new \TestableSubticketPlugin();
        $this->controller = new \SubticketController($this->plugin);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_SESSION = [];
        $_GET = [];
        $GLOBALS['__test_tickets'] = [];
        $GLOBALS['__test_ticket_access'] = true;
        $GLOBALS['__test_csrf_token'] = null;
        $GLOBALS['__test_staff_permission'] = false;
        $GLOBALS['thisstaff'] = new \Staff();
        unset($GLOBALS['__test_ticket_api_result']);
        reset_test_db_queries();
        parent::tearDown();
    }

    /**
     * @param array<int, mixed> $results
     */
    private function mockQueries(array $results): void
    {
        reset_test_db_queries();
        $GLOBALS['__test_mock_results'] = $results;
    }

    private function updateCount(): int
    {
        return count(array_filter(get_test_db_queries(), function ($query) {
            return strpos($query['query'], 'UPDATE') === 0;
        }));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        return [
            'ticket_id' => $id,
            'number' => '10000' . $id,
            'subject' => 'Subject ' . $id,
            'status' => 'Open',
            'created' => '2026-01-01 10:00:00',
        ];
    }

    // --- children -----------------------------------------------------------

    public function testChildrenRequireAccessToTheParent(): void
    {
        $this->mockQueries([[$this->row(9)]]);
        $response = $this->controller->getChildren(8);

        $this->assertFalse($response['success']);
        $this->assertSame([], $response['data']);
        $this->assertSame([], get_test_db_queries());
    }

    public function testChildrenContainAccessibleTicketsOnly(): void
    {
        $this->mockQueries([[$this->row(2), $this->row(9)]]);
        $response = $this->controller->getChildren(1);

        $this->assertTrue($response['success']);
        $this->assertSame([2], array_column($response['data'], 'id'));
        $this->assertSame('Found 1 children', $response['message']);
    }

    // --- queue indicator ----------------------------------------------------

    public function testQueueIndicatorCountsAccessibleTicketsOnly(): void
    {
        $this->mockQueries([[
            ['ticket_id' => 2, 'ticket_pid' => 1],
            ['ticket_id' => 9, 'ticket_pid' => 1],
            ['ticket_id' => 2, 'ticket_pid' => 8],
        ]]);
        $response = $this->controller->getBatchParentStatus('1,8,777');

        $this->assertTrue($response['success']);
        $this->assertSame([
            1 => ['is_parent' => true, 'child_count' => 1],
            8 => ['is_parent' => false, 'child_count' => 0],
            777 => ['is_parent' => false, 'child_count' => 0],
        ], $response['data']);
        $this->assertCount(1, get_test_db_queries());
        $this->assertStringEndsWith('WHERE ticket_pid IN (1,8,777)', get_test_db_queries()[0]['query']);
    }

    public function testQueueIndicatorIsRateLimited(): void
    {
        $_SESSION['subticket_rate_limit'] = ['requests' => array_fill(0, 99, time()), 'blocked_until' => 0];

        $this->assertTrue($this->controller->getBatchParentStatus('1')['success']);
        reset_test_db_queries();
        $this->assertFalse($this->controller->getBatchParentStatus('1')['success']);
        $this->assertGreaterThan(time(), $_SESSION['subticket_rate_limit']['blocked_until']);
        $this->assertSame([], get_test_db_queries());
    }

    public function testExpiredRequestsDoNotCountTowardsTheRateLimit(): void
    {
        $_SESSION['subticket_rate_limit'] = ['requests' => array_fill(0, 100, time() - 61), 'blocked_until' => 0];

        $this->assertTrue($this->controller->getBatchParentStatus('1')['success']);
    }

    /**
     * @dataProvider invalidBatchProvider
     */
    public function testQueueIndicatorRefusesInvalidLists(string $ids, string $message): void
    {
        $this->assertSame($message, $this->controller->getBatchParentStatus($ids)['message']);
        $this->assertSame([], get_test_db_queries());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function invalidBatchProvider(): array
    {
        return [
            'no ids' => ['abc,0', 'No valid ticket IDs provided'],
            'too many' => [implode(',', range(1, 101)), 'Too many ticket IDs (max 100)'],
        ];
    }

    public function testQueueIndicatorReportsFailedQuery(): void
    {
        $this->mockQueries([false]);

        $this->assertSame('Database query failed', $this->controller->getBatchParentStatus('1')['message']);
    }

    /**
     * @dataProvider annotationProvider
     */
    public function testQueueColumnCountsAccessibleTicketsOnly(?\Staff $staff, bool $visibility): void
    {
        $GLOBALS['thisstaff'] = $staff;
        $query = new class {
            /** @var array<string, \MockTicketQuery> */
            public $annotations = [];

            /**
             * @param array<string, \MockTicketQuery> $annotations
             */
            public function annotate(array $annotations): self
            {
                $this->annotations = $annotations;
                return $this;
            }
        };

        \ParentTicketDecoration::annotate($query);
        $children = $query->annotations['_child_count'];
        $filters = $children->filters;

        $this->assertCount(2, $filters);
        $this->assertSame('ticket_id', $filters[0]['ticket_pid']->field);
        $this->assertSame(1, $filters[0]['ticket_pid']->level, 'Has to refer to the ticket of the outer query');
        $this->assertSame(['ticket_id', true], $children->aggregates['count']->args);
        if ($visibility) {
            $this->assertInstanceOf(\MockTicketsVisibility::class, $filters[1]);
        } else {
            $this->assertSame(['ticket_id' => 0], $filters[1]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function annotationProvider(): array
    {
        return ['agent' => [new \Staff([1]), true], 'no agent' => [null, false]];
    }

    public function testVisibleTicketsAreLimitedToTheGivenIds(): void
    {
        $guard = new \SubticketManager\Security\TicketAccessGuard();
        $this->assertSame([1], $guard->filterVisible([1, 9]));

        $GLOBALS['thisstaff'] = null;
        $this->assertSame([], $guard->filterVisible([1]));
    }

    // --- link and unlink ----------------------------------------------------

    public function testAgentLinksTicketsOfOwnDepartment(): void
    {
        $limits = [[['state' => 'open']], [], [], []];
        $this->mockQueries(array_merge([[['ticket_id' => 1]]], $limits, [[['ticket_id' => 2]], [['ticket_id' => 1]], [], true]));
        $response = $this->controller->linkExistingTicket(2, '100001', 'token');

        $this->assertTrue($response['success'], $response['message']);
        $this->assertSame(1, $this->updateCount());
    }

    public function testAgentUnlinksTicketOfOwnDepartment(): void
    {
        $this->mockQueries([true]);

        $this->assertTrue($this->controller->unlinkTicket(2, 'token')['success']);
        $this->assertSame(1, $this->updateCount());
    }

    public function testLinkRequiresAccessToTheParent(): void
    {
        $this->mockQueries([[['ticket_id' => 8]], [['ticket_id' => 2]], [['ticket_id' => 8]], [], true]);
        $denied = $this->controller->linkExistingTicket(2, '100008', 'token');

        $this->assertFalse($denied['success']);
        $this->assertSame(0, $this->updateCount());

        // An unknown number gets the same answer
        $this->mockQueries([[]]);
        $this->assertSame($denied, $this->controller->linkExistingTicket(2, '999999', 'token'));
    }

    public function testLinkAndUnlinkRequireAccessToTheChild(): void
    {
        $this->mockQueries([true, true, true]);

        $this->assertFalse($this->controller->linkExistingTicket(9, '100001', 'token')['success']);
        $this->assertFalse($this->controller->unlinkTicket(9, 'token')['success']);
        $this->assertSame([], get_test_db_queries());
    }

    public function testLinkRequiresTheLinkPermissionForTheParent(): void
    {
        $GLOBALS['thisstaff'] = new \Staff([1, 2], [1 => ['ticket.link'], 2 => ['ticket.create']]);
        $this->mockQueries([[['ticket_id' => 8]], [['ticket_id' => 2]], [['ticket_id' => 8]], [], true]);

        $this->assertFalse($this->controller->linkExistingTicket(2, '100008', 'token')['success']);
        $this->assertSame(0, $this->updateCount());
    }

    public function testLinkAndUnlinkRequireTheLinkPermission(): void
    {
        $GLOBALS['thisstaff'] = new \Staff([1], ['ticket.create']);

        $this->assertFalse($this->controller->linkExistingTicket(2, '100001', 'token')['success']);
        $this->assertFalse($this->controller->unlinkTicket(2, 'token')['success']);
        $this->assertSame([], get_test_db_queries());
    }

    // --- create -------------------------------------------------------------

    /**
     * @dataProvider deniedCreateProvider
     * @param array<int, int> $depts
     * @param array<int, mixed> $perms
     */
    public function testCreateIsRefusedWithoutAccess(array $depts, array $perms, int $parent, int $dept): void
    {
        $GLOBALS['thisstaff'] = new \Staff($depts, $perms);
        $GLOBALS['__test_ticket_api_result'] = ['success' => true, 'ticket_id' => 2, 'ticket_number' => 'X'];

        $response = $this->controller->createSubticket($parent, 'Subject', $dept, 'Message', 'token');

        $this->assertFalse($response['success']);
        $this->assertSame([], get_test_db_queries());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function deniedCreateProvider(): array
    {
        $all = ['ticket.link', 'ticket.create'];

        return [
            'parent in other department' => [[1], $all, 8, 1],
            'target in other department' => [[1], $all, 1, 2],
            'unknown target department' => [[1], $all, 1, 950],
            'no create permission' => [[1], ['ticket.link'], 1, 1],
            'no link permission' => [[1], ['ticket.create'], 1, 1],
            'no link permission in target' => [[1, 2], [1 => $all, 2 => ['ticket.create']], 1, 2],
        ];
    }

    // --- panel --------------------------------------------------------------

    public function testPanelHidesTicketsWithoutAccess(): void
    {
        $this->mockQueries([[$this->row(8)], [$this->row(2), $this->row(9)]]);
        $html = $this->plugin->onTicketView($GLOBALS['__test_tickets'][1]);

        $this->assertStringContainsString('Subject 2', $html);
        foreach (['Subject 8', '100008', 'id=8', 'Subject 9', '100009', 'id=9'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
        $this->assertStringContainsString('Unlink from Parent', $html);
    }

    public function testPanelScriptUrlChangesWithTheFile(): void
    {
        $modified = filemtime(dirname(__DIR__, 2) . '/js/subticket-panel.js');

        $this->assertStringContainsString(
            "subticket-panel.js?v=$modified",
            $this->plugin->onTicketView($GLOBALS['__test_tickets'][1])
        );
    }

    public function testNothingIsRenderedOrLinkedOutsideTheStaffArea(): void
    {
        $script = dirname(__DIR__) . '/fixtures/render-outside-staff-area.php';
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script));

        $this->assertSame(
            ['html' => '', 'queries' => 0, 'indicator' => false],
            json_decode((string)$output, true),
            (string)$output
        );
    }

    public function testNothingIsRenderedWithoutAgent(): void
    {
        $GLOBALS['thisstaff'] = null;

        $this->assertSame('', $this->plugin->onTicketView($GLOBALS['__test_tickets'][1]));
        $this->assertSame([], get_test_db_queries());
    }

    // --- new ticket form ----------------------------------------------------

    /**
     * @dataProvider formProvider
     * @param array<string, mixed> $get
     */
    public function testParentIsStoredForTheStaffFormOnly(string $script, array $get, ?int $expected): void
    {
        $_SERVER['SCRIPT_NAME'] = $script;
        $_GET = $get;

        $handler = new \SubticketManager\Signal\TicketEventHandler(
            new \SubticketManager\Hierarchy\HierarchyService(),
            new \SubticketManager\UI\PanelRenderer('/plugin')
        );
        $handler->storeParentFromUrl();

        $this->assertSame($expected, $_SESSION['subticket_parent'] ?? null);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function formProvider(): array
    {
        $open = ['a' => 'open', 'subticket_parent' => '1'];

        return [
            'staff form' => ['/scp/tickets.php', $open, 1],
            'staff form in subdirectory' => ['/support/scp/tickets.php', $open, 1],
            'client form' => ['/open.php', $open, null],
            'client ticket page' => ['/tickets.php', $open, null],
            'other staff page' => ['/scp/index.php', $open, null],
            'other staff action' => ['/scp/tickets.php', ['subticket_parent' => '1'], null],
            'array value' => ['/scp/tickets.php', ['a' => 'open', 'subticket_parent' => ['1']], null],
            'no integer' => ['/scp/tickets.php', ['a' => 'open', 'subticket_parent' => '1.5'], null],
        ];
    }

    public function testPlainFormForgetsAnEarlierParent(): void
    {
        $handler = new \SubticketManager\Signal\TicketEventHandler(
            new \SubticketManager\Hierarchy\HierarchyService(),
            new \SubticketManager\UI\PanelRenderer('/plugin')
        );
        $_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['a' => 'open', 'subticket_parent' => '1'];
        $handler->storeParentFromUrl();

        // The form is sent to tickets.php?a=open without the parameter
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = ['a' => 'open'];
        $handler->storeParentFromUrl();
        $this->assertSame(1, $_SESSION['subticket_parent']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $handler->storeParentFromUrl();
        $this->assertArrayNotHasKey('subticket_parent', $_SESSION);
    }

    /**
     * @dataProvider deniedAutoLinkProvider
     */
    public function testNewTicketIsNotLinkedWithoutLinkPermission(?\Staff $staff, int $parent, int $child): void
    {
        $GLOBALS['thisstaff'] = $staff;
        $_SESSION['subticket_parent'] = $parent;
        $this->mockQueries([true, true, true, true]);
        $this->plugin->onTicketCreated($GLOBALS['__test_tickets'][$child]);

        $this->assertSame([], get_test_db_queries());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function deniedAutoLinkProvider(): array
    {
        $perms = [1 => ['ticket.link', 'ticket.create'], 2 => ['ticket.create']];

        return [
            'no agent' => [null, 1, 2],
            'not for the parent' => [new \Staff([1, 2], $perms), 8, 2],
            'not for the new ticket' => [new \Staff([1, 2], $perms), 1, 8],
        ];
    }

    public function testNewTicketIsLinkedToAccessibleParent(): void
    {
        $_SESSION['subticket_parent'] = 1;
        $limits = [[['state' => 'open']], [], [], []];
        $this->mockQueries(array_merge($limits, [[['ticket_id' => 2]], [['ticket_id' => 1]], [], true]));
        $this->plugin->onTicketCreated($GLOBALS['__test_tickets'][2]);

        $this->assertSame(1, $this->updateCount());
        $this->assertArrayNotHasKey('subticket_parent', $_SESSION);
    }

    public function testNewTicketIsNotLinkedWithoutAccessToTheParent(): void
    {
        $_SESSION['subticket_parent'] = 8;
        $this->mockQueries([true, true, true, true]);
        $this->plugin->onTicketCreated($GLOBALS['__test_tickets'][2]);

        $this->assertSame([], get_test_db_queries());
        $this->assertArrayNotHasKey('subticket_parent', $_SESSION);
    }
}
