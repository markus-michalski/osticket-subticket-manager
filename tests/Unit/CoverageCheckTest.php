<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * tests/coverage-check.php, which decides over the coverage job in CI
 *
 * @coversNothing
 */
class CoverageCheckTest extends TestCase
{
    /**
     * @dataProvider reports
     */
    public function testExitStatusFollowsTheTarget(string $report, int $status, string $message): void
    {
        $file = tempnam(sys_get_temp_dir(), 'clover');
        file_put_contents($file, $report);

        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/coverage-check.php')
                . ' ' . escapeshellarg($file) . ' 80 2>&1',
            $output,
            $actual
        );
        unlink($file);

        $this->assertStringContainsString($message, implode("\n", $output));
        $this->assertSame($status, $actual);
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public function reports(): array
    {
        return [
            'target reached' => [self::clover(10, 8), 0, '80.00 %'],
            'just below, not rounded up' => [self::clover(10000, 7999), 1, '79.99 %'],
            'nothing measured' => [self::clover(0, 0), 1, 'No lines'],
            'no report' => ['', 1, 'cannot be read'],
        ];
    }

    private static function clover(int $statements, int $covered): string
    {
        return '<?xml version="1.0"?><coverage><project><file name="a.php"><metrics statements="1" coveredstatements="0"/>'
            . "</file><metrics statements=\"$statements\" coveredstatements=\"$covered\"/></project></coverage>";
    }
}
