<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The plugin keeps its files in scp/ up to date and removes them again
 */
class PluginLifecycleTest extends TestCase
{
    /** @var string */
    private $osTicketDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->osTicketDir = sys_get_temp_dir() . '/subticket-osticket-' . bin2hex(random_bytes(6));
        mkdir($this->osTicketDir . '/include', 0777, true);
        mkdir($this->osTicketDir . '/scp');
        foreach (['class.app.php', 'class.plugin.php', 'class.queue.php'] as $file) {
            copy(dirname(__DIR__) . '/mocks/' . $file, $this->osTicketDir . '/include/' . $file);
        }

        // State after an update from a version that did not deploy the scripts
        file_put_contents($this->osTicketDir . '/scp/.subticket-deployed-version', '0.0.1');
        file_put_contents($this->osTicketDir . '/scp/subtickets.php', 'outdated');
    }

    protected function tearDown(): void
    {
        foreach (['include', 'scp'] as $dir) {
            foreach ($this->filesIn($dir) as $file) {
                unlink("$this->osTicketDir/$dir/$file");
            }
            rmdir("$this->osTicketDir/$dir");
        }
        rmdir($this->osTicketDir);
        parent::tearDown();
    }

    /**
     * @return array<int, string>
     */
    private function filesIn(string $dir): array
    {
        return array_values(array_diff(scandir("$this->osTicketDir/$dir"), ['.', '..']));
    }

    private function runPlugin(string ...$arguments): string
    {
        $command = array_merge(
            [PHP_BINARY, dirname(__DIR__) . '/fixtures/plugin-lifecycle.php', $this->osTicketDir],
            $arguments
        );

        return (string)shell_exec(implode(' ', array_map('escapeshellarg', $command)));
    }

    public function testUpdateDeploysTheScriptsAndThePanelLoadsThem(): void
    {
        $output = $this->runPlugin('bootstrap');

        $root = dirname(__DIR__, 2);
        $scp = $this->osTicketDir . '/scp';
        $this->assertFileExists("$scp/subticket-panel.js", $output);
        $this->assertFileEquals("$root/js/subticket-panel.js", "$scp/subticket-panel.js");
        $this->assertFileEquals("$root/js/queue-indicator.js", "$scp/subticket-queue-indicator.js");
        $this->assertFileEquals("$root/scp-files/subtickets.php", "$scp/subtickets.php");
        $this->assertSame((include "$root/plugin.php")['version'], file_get_contents("$scp/.subticket-deployed-version"));

        $modified = filemtime("$scp/subticket-panel.js");
        $this->assertStringContainsString("'/support/scp/subticket-panel.js?v=$modified'", $output);
    }

    /**
     * Delete the plugin or an instance, see tests/fixtures/plugin-lifecycle.php
     *
     * @return array{queries: array<int, string>, warnings: array<int, string>}
     */
    private function delete(string $what, string ...$instances): array
    {
        foreach (['ajax-subticket.php', 'subticket-queue-indicator.js', 'tickets.php'] as $file) {
            touch($this->osTicketDir . '/scp/' . $file);
        }

        $output = $this->runPlugin("delete-$what", ...$instances);
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function deletionsThatKeepTheData(): array
    {
        return [
            'plugin' => ['plugin', '1:off'],
            'instance' => ['instance', '1:off'],
            'plugin without an instance' => ['plugin'],
            'plugin next to another plugin' => ['plugin', '1:off', '2:on'],
            'option on in the first instance only' => ['plugin', '1:on', '1:off'],
        ];
    }

    /**
     * @dataProvider deletionsThatKeepTheData
     */
    public function testDeletionRemovesTheFilesAndKeepsTheData(string $what, string ...$instances): void
    {
        $result = $this->delete($what, ...$instances);

        $this->assertSame(['tickets.php'], $this->filesIn('scp'));
        $this->assertSame(['queries' => [], 'warnings' => []], $result);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function deletionsThatRemoveTheData(): array
    {
        return [
            'plugin' => ['plugin', '1:on'],
            'instance' => ['instance', '1:on'],
            'plugin next to another plugin' => ['plugin', '1:on', '2:off'],
        ];
    }

    /**
     * @dataProvider deletionsThatRemoveTheData
     */
    public function testDeletionRemovesTheDataIfTheOptionIsOn(string $what, string ...$instances): void
    {
        $queries = $this->delete($what, ...$instances)['queries'];

        $this->assertSame(['tickets.php'], $this->filesIn('scp'));
        $this->assertContains('DROP TABLE IF EXISTS `ost_ticket_progress`', $queries);
        $this->assertContains('DROP TABLE IF EXISTS `ost_ticket_hierarchy_metadata`', $queries);

        // osTicket may still know the columns of its ticket table from before
        $this->assertSame('FLUSH MODEL CACHE', end($queries));
    }

    public function testAnotherInstanceKeepsTheFilesAndTheData(): void
    {
        $result = $this->delete('instance', '1:on', '1:on');

        $this->assertContains('ajax-subticket.php', $this->filesIn('scp'));
        $this->assertSame([], $result['queries']);
    }

    public function testDeletingAnotherPluginKeepsTheFiles(): void
    {
        $this->delete('other');

        $this->assertContains('ajax-subticket.php', $this->filesIn('scp'));
    }

    public function testFilesThatCannotBeDeletedAreReportedOnce(): void
    {
        // unlink() fails for a directory, whoever runs the test
        mkdir($this->osTicketDir . '/scp/subticket-panel.js');

        try {
            $result = $this->delete('plugin', '1:off');

            $this->assertSame(['subticket-panel.js', 'tickets.php'], $this->filesIn('scp'));
            $this->assertSame(
                ['These files in scp/ could not be deleted, delete them by hand: subticket-panel.js'],
                $result['warnings']
            );
        } finally {
            rmdir($this->osTicketDir . '/scp/subticket-panel.js');
        }
    }

    /**
     * osTicket starts the plugin only if it and its instance are enabled
     */
    public function testThePluginRunsOnceOsTicketHasStartedIt(): void
    {
        $this->assertSame('[false,true]', $this->runPlugin('is-running'));
    }
}
