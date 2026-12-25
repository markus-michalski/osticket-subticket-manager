<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ajax/SubticketController.php';

/**
 * Tickets merged by osTicket keep the relation osTicket gave them
 *
 * Tickets 1 and 2 are not merged. Ticket 3 is the parent of a merge, ticket 4
 * and 5 are children of merges with separate and combined threads. Ticket 6 is
 * linked by osTicket's own link function.
 */
class MergedTicketTest extends TestCase
{
    /** @var \TestableSubticketPlugin */
    private $plugin;

    /** @var \SubticketController */
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        \SubticketManager\Config\ConfigCache::resetInstance();
        reset_test_db_queries();

        $flags = [
            1 => 0,
            2 => 0,
            3 => \Ticket::FLAG_SEPARATE_THREADS | \Ticket::FLAG_PARENT,
            4 => \Ticket::FLAG_SEPARATE_THREADS,
            5 => \Ticket::FLAG_COMBINE_THREADS,
            6 => \Ticket::FLAG_LINKED,
        ];
        $GLOBALS['__test_tickets'] = [];
        foreach ($flags as $id => $flag) {
            $GLOBALS['__test_tickets'][$id] = new \Ticket(['ticket_id' => $id, 'dept_id' => 1, 'flags' => $flag]);
        }
        $GLOBALS['__test_csrf_token'] = 'token';
        $GLOBALS['__test_staff_permission'] = true;
        $GLOBALS['thisstaff'] = new \Staff([1]);
        $_SESSION = [];

        $this->plugin = new \TestableSubticketPlugin();
        $this->controller = new \SubticketController($this->plugin);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $GLOBALS['__test_tickets'] = [];
        $GLOBALS['__test_csrf_token'] = null;
        $GLOBALS['__test_staff_permission'] = false;
        $GLOBALS['thisstaff'] = new \Staff();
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

    // --- unlink -------------------------------------------------------------

    /**
     * @dataProvider mergedChildProvider
     */
    public function testMergedChildCannotBeUnlinked(int $ticketId): void
    {
        $this->mockQueries([true]);
        $response = $this->controller->unlinkTicket($ticketId, 'token');

        $this->assertFalse($response['success']);
        $this->assertSame('Merged tickets cannot be unlinked', $response['message']);
        $this->assertFalse($this->plugin->unlinkTicket($ticketId));
        $this->assertSame(0, $this->updateCount());
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function mergedChildProvider(): array
    {
        return ['separate threads' => [4], 'combined threads' => [5]];
    }

    /**
     * A merge parent keeps its own thread, so releasing it loses nothing
     *
     * @dataProvider unlinkableProvider
     */
    public function testOtherTicketsCanBeUnlinked(int $ticketId): void
    {
        $this->mockQueries([true]);

        $this->assertTrue($this->controller->unlinkTicket($ticketId, 'token')['success']);
        $this->assertSame(1, $this->updateCount());
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function unlinkableProvider(): array
    {
        return ['linked by the plugin' => [2], 'linked by osTicket' => [6], 'merge parent' => [3]];
    }

    public function testPanelOffersNoUnlinkForMergedChildren(): void
    {
        $this->mockQueries([[], [$this->row(2), $this->row(4), $this->row(6)]]);
        $html = $this->plugin->onTicketView($GLOBALS['__test_tickets'][3]);

        $this->assertStringContainsString('#100004:', $html);
        $this->assertStringNotContainsString('data-child-id="4"', $html);
        $this->assertStringContainsString('data-child-id="2"', $html);
        $this->assertStringContainsString('data-child-id="6"', $html);
    }

    /**
     * @dataProvider parentSectionProvider
     */
    public function testPanelOffersUnlinkFromParent(int $ticketId, bool $parentAccess, bool $offered): void
    {
        if (!$parentAccess) {
            unset($GLOBALS['__test_tickets'][1]);
            $GLOBALS['__test_ticket_access'] = false;
        }

        try {
            $this->mockQueries([[$this->row(1)], []]);
            $html = $this->plugin->onTicketView($GLOBALS['__test_tickets'][$ticketId]);
        } finally {
            $GLOBALS['__test_ticket_access'] = true;
        }

        $this->assertSame($offered, strpos($html, 'data-action="unlink-parent"') !== false);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function parentSectionProvider(): array
    {
        return [
            'linked ticket' => [2, true, true],
            'merged child' => [4, true, false],
            'merged child, no access to the parent' => [4, false, false],
            'merge parent' => [3, true, true],
        ];
    }
}
