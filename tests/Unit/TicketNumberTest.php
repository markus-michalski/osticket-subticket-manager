<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ajax/SubticketController.php';

/**
 * osTicket allows ticket numbers with leading zeros, letters and separators
 */
class TicketNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \SubticketManager\Config\ConfigCache::getInstance()->clear();
        reset_test_db_queries();
        $_SESSION = [];
        $GLOBALS['__test_csrf_token'] = 'token';
        $GLOBALS['__test_staff_permission'] = true;
        $GLOBALS['thisstaff'] = new \Staff();
    }

    protected function tearDown(): void
    {
        $GLOBALS['__test_csrf_token'] = null;
        $GLOBALS['__test_staff_permission'] = false;
        reset_test_db_queries();
        parent::tearDown();
    }

    /**
     * @dataProvider numberProvider
     */
    public function testTicketIsLinkedByNumber(string $number, string $literal): void
    {
        $GLOBALS['__test_mock_results'] = [
            [['ticket_id' => 1]],
            [['state' => 'open']], [], [], [], // Limits
            [['ticket_id' => 2]], [['ticket_id' => 1]], [], true,
        ];
        $controller = new \SubticketController(new \TestableSubticketPlugin());
        $response = $controller->linkExistingTicket('2', $number, 'token');

        $this->assertTrue($response['success'], $response['message']);
        $this->assertStringEndsWith("WHERE number = $literal", get_test_db_queries()[0]['query']);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function numberProvider(): array
    {
        return [
            'digits' => ['100001', "'100001'"],
            'leading zeros' => ['000123', "'000123'"],
            'letters' => ['SUP-77', "'SUP-77'"],
            'zero' => ['0', "'0'"],
            'full length' => [str_repeat('1', 20), "'" . str_repeat('1', 20) . "'"],
            'full length with umlauts' => ['MÜNCHEN-FÖRDERUNG-12', "'MÜNCHEN-FÖRDERUNG-12'"],
            'surrounding spaces' => [' 100001 ', "'100001'"],
            'quote' => ["A'1", "'A\\'1'"],
        ];
    }

    /**
     * @dataProvider invalidNumberProvider
     * @param mixed $number
     */
    public function testInvalidNumberIsRefused($number): void
    {
        $controller = new \SubticketController(new \TestableSubticketPlugin());

        $this->assertFalse($controller->linkExistingTicket('2', $number, 'token')['success']);
        $this->assertSame([], get_test_db_queries());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function invalidNumberProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [' '],
            'array' => [['1']],
            'longer than the column' => [str_repeat('1', 21)],
        ];
    }
}
