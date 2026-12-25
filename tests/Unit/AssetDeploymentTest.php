<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SubticketManager\Asset\AssetDeployer;
use SubticketManager\UI\PanelRenderer;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * osTicket denies web access to include/, so browsers get the scripts from scp/
 */
class AssetDeploymentTest extends TestCase
{
    private const FILES = [
        'scp-files/subtickets.php' => 'subtickets.php',
        'scp-files/ajax-subticket.php' => 'ajax-subticket.php',
        'js/subticket-panel.js' => 'subticket-panel.js',
        'js/queue-indicator.js' => 'subticket-queue-indicator.js',
    ];

    /** @var string */
    private $scpDir;

    /** @var AssetDeployer */
    private $deployer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scpDir = sys_get_temp_dir() . '/subticket-scp-' . bin2hex(random_bytes(6));
        mkdir($this->scpDir);
        $this->deployer = new AssetDeployer(dirname(__DIR__, 2), $this->scpDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->filesInScp() as $file) {
            unlink($this->scpDir . '/' . $file);
        }
        rmdir($this->scpDir);
        parent::tearDown();
    }

    /**
     * @return array<int, string>
     */
    private function filesInScp(): array
    {
        return array_values(array_diff(scandir($this->scpDir), ['.', '..']));
    }

    private function deploy(): void
    {
        $errors = [];
        $this->assertTrue($this->deployer->deployAll($errors), implode("\n", $errors));
        $this->assertTrue($this->deployer->updateVersionMarker('1.0.0'));
    }

    public function testAllFilesAreCopied(): void
    {
        $this->deploy();

        foreach (self::FILES as $source => $target) {
            $this->assertFileExists($this->scpDir . '/' . $target);
            $this->assertFileEquals(dirname(__DIR__, 2) . '/' . $source, $this->scpDir . '/' . $target);
        }
    }

    public function testRemoveAllLeavesOnlyForeignFiles(): void
    {
        foreach (array_merge(self::FILES, ['apps.php', 'tickets.php', '.subticket-deployed-version']) as $file) {
            touch($this->scpDir . '/' . $file);
        }

        $this->assertSame([], $this->deployer->removeAll());
        $this->assertSame(['tickets.php'], $this->filesInScp());
    }

    public function testDeploymentDependsOnTheVersion(): void
    {
        $this->assertTrue($this->deployer->isDeploymentNeeded('1.0.0'));

        $this->deploy();

        $this->assertFalse($this->deployer->isDeploymentNeeded('1.0.0'));
        $this->assertTrue($this->deployer->isDeploymentNeeded('1.0.1'));
    }

    /**
     * @dataProvider targetProvider
     */
    public function testMissingFileIsDeployedAgain(string $target): void
    {
        $this->deploy();
        @unlink($this->scpDir . '/' . $target);

        $this->assertTrue($this->deployer->isDeploymentNeeded('1.0.0'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function targetProvider(): array
    {
        $cases = [];
        foreach (self::FILES as $target) {
            $cases[$target] = [$target];
        }

        return $cases;
    }

    public function testOneFailedCopyDoesNotStopTheOthers(): void
    {
        mkdir($this->scpDir . '/subtickets.php');

        $errors = [];
        $result = $this->deployer->deployAll($errors);
        rmdir($this->scpDir . '/subtickets.php');

        $this->assertFalse($result);
        $this->assertSame(['Failed to deploy file to scp/subtickets.php'], $errors);
        $this->assertSame(
            ['ajax-subticket.php', 'subticket-panel.js', 'subticket-queue-indicator.js'],
            $this->filesInScp()
        );
    }

    /**
     * Git installations change files without a new version
     *
     * @dataProvider changedCopyProvider
     */
    public function testChangedSourceIsDeployedAgain(string $copy, int $age, bool $expected): void
    {
        $this->deploy();
        $source = dirname(__DIR__, 2) . '/js/subticket-panel.js';
        $target = $this->scpDir . '/subticket-panel.js';
        if ($copy !== '') {
            file_put_contents($target, $copy);
        }
        touch($target, filemtime($source) - $age);
        clearstatcache();

        $this->assertSame($expected, $this->deployer->isDeploymentNeeded('1.0.0'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function changedCopyProvider(): array
    {
        return [
            'older copy with other content' => ['old', 60, true],
            'older copy with the same content' => ['', 60, false],
            'newer copy, changed by the administrator' => ['own', -60, false],
        ];
    }

    public function testScriptUrlsPointToTheDeployedCopies(): void
    {
        $this->deploy();
        touch($this->scpDir . '/subticket-panel.js', 1000);
        touch($this->scpDir . '/subticket-queue-indicator.js', 2000);
        clearstatcache();

        $renderer = new PanelRenderer('/support/scp/', $this->scpDir);

        $this->assertStringContainsString(
            "'/support/scp/subticket-panel.js?v=1000'",
            $renderer->getJavaScript()
        );
        $this->assertStringContainsString(
            "'/support/scp/subticket-queue-indicator.js?v=2000'",
            $renderer->getQueueIndicatorJavaScript()
        );
    }
}
