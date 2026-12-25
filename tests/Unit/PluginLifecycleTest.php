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
     * Delete the plugin instance, as osTicket does when the plugin is deleted
     *
     * @return array{events: array<int, string>, queries: array<int, array<string, mixed>>}
     */
    private function deleteInstance(bool $removeData, int $instancesLeft = 0): array
    {
        foreach (['ajax-subticket.php', 'subticket-panel.js', 'subticket-queue-indicator.js', 'tickets.php'] as $file) {
            touch($this->osTicketDir . '/scp/' . $file);
        }

        $output = $this->runPlugin('delete', (string)(int)$removeData, (string)$instancesLeft);
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function testDeletingThePluginRemovesTheFilesAndKeepsTheData(): void
    {
        $result = $this->deleteInstance(false);

        $this->assertSame(['tickets.php'], $this->filesIn('scp'));
        $this->assertSame([], $result['queries']);
        $this->assertSame(['options deleted', 'instance deleted'], $result['events']);
    }

    public function testDeletingThePluginRemovesTheDataIfTheOptionIsOn(): void
    {
        $result = $this->deleteInstance(true);

        $this->assertSame(['tickets.php'], $this->filesIn('scp'));
        $queries = implode("\n", array_column($result['queries'], 'query'));
        $this->assertStringContainsString('DROP TABLE IF EXISTS `ost_ticket_progress`', $queries);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `ost_ticket_hierarchy_metadata`', $queries);

        // osTicket may still know the columns of its ticket table from before
        $this->assertSame('model cache flushed', end($result['events']));
    }

    public function testAnotherInstanceKeepsTheFilesAndTheData(): void
    {
        $result = $this->deleteInstance(true, 1);

        $this->assertContains('subticket-panel.js', $this->filesIn('scp'));
        $this->assertSame([], $result['queries']);
    }

    /**
     * osTicket starts the plugin only if it and its instance are enabled
     */
    public function testThePluginRunsOnceOsTicketHasStartedIt(): void
    {
        $this->assertSame('[false,true]', $this->runPlugin('is-running'));
    }
}
