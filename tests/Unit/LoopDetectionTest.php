<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SubticketManager\Hierarchy\HierarchyService;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * A link must never close a loop, however long the ticket chain is
 */
class LoopDetectionTest extends TestCase
{
    /** @var HierarchyService */
    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        reset_test_db_queries();
        $this->service = new HierarchyService();
    }

    protected function tearDown(): void
    {
        reset_test_db_queries();
        parent::tearDown();
    }

    /**
     * Results of linkTicket(): both tickets exist, then one parent per step
     *
     * @param array<int, int|null> $parents
     */
    private function mockParentChain(array $parents): void
    {
        $results = [[['ticket_id' => 1]], [['ticket_id' => 1]]];
        foreach ($parents as $parent) {
            $results[] = [['ticket_pid' => $parent]];
        }
        $results[] = true;

        $GLOBALS['__test_mock_results'] = $results;
    }

    private function updateCount(): int
    {
        return count(array_filter(get_test_db_queries(), function ($query) {
            return strpos($query['query'], 'UPDATE') === 0;
        }));
    }

    /**
     * Tickets 1 to $length, each one the parent of the next. Ticket 1 is to
     * be linked below the last one.
     *
     * @dataProvider chainLengthProvider
     */
    public function testLinkingTheFirstTicketBelowTheLastIsRefused(int $length): void
    {
        $this->mockParentChain(range($length - 1, 1));

        $this->assertFalse($this->service->linkTicket(1, $length));
        $this->assertSame(0, $this->updateCount());
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function chainLengthProvider(): array
    {
        return [
            'two tickets' => [2],
            'ten levels' => [11],
            'eleven levels' => [12],
            'thirteen tickets' => [13],
            'fifty tickets' => [50],
        ];
    }

    public function testUnrelatedTicketCanJoinALongChain(): void
    {
        $this->mockParentChain(array_merge(range(12, 1), [null]));

        $this->assertTrue($this->service->linkTicket(99, 13));
        $this->assertSame(1, $this->updateCount());
    }

    public function testExistingLoopDoesNotHangTheCheck(): void
    {
        // 5 -> 6 -> 7 -> 5, ticket 1 is not part of it
        $GLOBALS['__test_mock_results'] = [
            [['ticket_pid' => 6]],
            [['ticket_pid' => 7]],
            [['ticket_pid' => 5]],
            [['ticket_pid' => 6]],
        ];

        $this->assertFalse($this->service->isDescendant(5, 1));
        $this->assertCount(3, get_test_db_queries());
    }
}
