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

    private function runPlugin(string $action): string
    {
        $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/plugin-lifecycle.php', $this->osTicketDir, $action];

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

    public function testUninstallRemovesTheDeployedFiles(): void
    {
        foreach (['ajax-subticket.php', 'subticket-panel.js', 'subticket-queue-indicator.js', 'tickets.php'] as $file) {
            touch($this->osTicketDir . '/scp/' . $file);
        }

        $output = $this->runPlugin('uninstall');

        $this->assertSame(['tickets.php'], $this->filesIn('scp'), $output);
    }
}
