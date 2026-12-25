<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * Output of the queue column "Parent Ticket Icon"
 *
 * @covers \ParentTicketDecoration
 */
class ParentTicketDecorationTest extends TestCase
{
    public function testParentTicketsGetAnIconWithTheCount(): void
    {
        $decoration = new \ParentTicketDecoration();
        $row = ['_child_count' => 2];

        $this->assertTrue($decoration->isVisible($row));
        $html = $decoration->getDecoration($row, '');
        $this->assertStringContainsString('icon-code-fork', $html);
        $this->assertStringContainsString('title="2 sub-ticket(s)"', $html);
        $this->assertStringContainsString('>2</small>', $html);
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public function rowsWithoutChildren(): array
    {
        return ['count 0' => [['_child_count' => 0]], 'no count' => [[]]];
    }

    /**
     * @dataProvider rowsWithoutChildren
     * @param array<string, int> $row
     */
    public function testOtherTicketsGetNothing(array $row): void
    {
        $decoration = new \ParentTicketDecoration();

        $this->assertFalse($decoration->isVisible($row));
        $this->assertSame('', $decoration->getDecoration($row, 'text'));
    }
}
