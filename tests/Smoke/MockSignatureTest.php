<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * The mocks of the unit tests (tests/mocks) have the methods, parameters and
 * constants of osTicket
 *
 * @coversNothing
 */
final class MockSignatureTest extends TestCase
{
    /**
     * @return array{classes: array<string, mixed>, functions: array<string, mixed>}
     */
    private function signatures(string $side, string $input = ''): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/mock-signatures.php', $side],
            [['pipe', 'r'], ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string)stream_get_contents($pipes[1]);
        proc_close($process);

        $signatures = json_decode($output, true);
        $this->assertIsArray($signatures['classes'] ?? null, $output);
        $this->assertIsArray($signatures['functions'] ?? null, $output);

        return ['classes' => $signatures['classes'], 'functions' => $signatures['functions']];
    }

    public function testMocksMatchOsTicket(): void
    {
        $mocks = $this->signatures('mocks');
        $this->assertArrayHasKey('Ticket', $mocks['classes']);
        $this->assertArrayHasKey('db_query', $mocks['functions']);

        $osTicket = $this->signatures('osticket', (string)json_encode($mocks));

        // Methods osTicket answers with __callStatic() have no signature
        foreach ($osTicket['classes'] as $class => $description) {
            foreach ($description['methods'] ?? [] as $method => $signature) {
                if ($signature === '__callStatic') {
                    $this->assertTrue($mocks['classes'][$class]['methods'][$method]['static'], "$class::$method");
                    unset($osTicket['classes'][$class]['methods'][$method]);
                    unset($mocks['classes'][$class]['methods'][$method]);
                }
            }
        }

        $expected = $this->flatten($osTicket);
        $actual = $this->flatten($mocks);
        $this->assertSame(array_diff_assoc($expected, $actual), array_diff_assoc($actual, $expected));
    }

    /**
     * One line per class, method, constant and function, so that a failure
     * shows only what differs
     *
     * @param array{classes: array<string, mixed>, functions: array<string, mixed>} $signatures
     * @return array<string, string>
     */
    private function flatten(array $signatures): array
    {
        $lines = [];
        foreach ($signatures['classes'] as $class => $description) {
            $lines[$class] = $description === null ? 'missing' : 'class';
            foreach ($description ?? [] as $members) {
                foreach ($members as $name => $value) {
                    $lines["$class::$name"] = (string)json_encode($value);
                }
            }
        }
        foreach ($signatures['functions'] as $name => $value) {
            $lines["$name()"] = (string)json_encode($value);
        }

        return $lines;
    }
}
