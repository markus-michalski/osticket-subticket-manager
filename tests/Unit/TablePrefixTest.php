<?php
/**
 * Tests that every query respects osTicket's configurable table prefix
 *
 * osTicket's installer lets the operator choose TABLE_PREFIX (default
 * "ost_"). The plugin used to hardcode "ost_ticket" and friends, so its queries failed
 * with any other prefix.
 */

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SubticketManager\Database\Table;

require_once dirname(__DIR__) . '/bootstrap.php';

class TablePrefixTest extends TestCase
{
    public function testTableNameFallsBackToTheDefaultPrefix(): void
    {
        // The tests run without osTicket, so TABLE_PREFIX is not defined here
        $this->assertSame('ost_ticket', Table::name('ticket'));
        $this->assertSame('ost_ticket__cdata', Table::name('ticket__cdata'));
    }

    /**
     * No production file may spell out an "ost_" table name any more.
     *
     * Comment lines are skipped; everything else counts.
     */
    public function testNoHardcodedTableNamesRemainInProductionCode(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/*.php') ?: [],
            glob($root . '/ajax/*.php') ?: [],
            glob($root . '/scp-files/*.php') ?: [],
            glob($root . '/src/*/*.php') ?: []
        );

        $this->assertNotEmpty($files);

        $hits = [];
        foreach ($files as $file) {
            foreach (file($file) as $lineNo => $line) {
                if (preg_match('~^\s*(\*|//|/\*)~', $line)) {
                    continue;
                }
                if (preg_match('/\bost_(?!version\b)[a-z_]+/', $line)) {
                    $hits[] = substr($file, strlen($root) + 1) . ':' . ($lineNo + 1) . ': ' . trim($line);
                }
            }
        }

        $this->assertSame([], $hits, "Hardcoded table names:\n" . implode("\n", $hits));
    }

    /**
     * Run the hierarchy queries in a fresh PHP process with TABLE_PREFIX set
     * to something other than "ost_" and check the SQL that comes out.
     */
    public function testQueriesUseADifferentPrefixWhenConfigured(): void
    {
        $root = str_replace('\\', '/', dirname(__DIR__, 2));

        $script = <<<'PHP'
define('TABLE_PREFIX', 'acme_');
require $argv[1] . '/tests/bootstrap.php';
require_once $argv[1] . '/ajax/SubticketController.php';

$service = new SubticketManager\Hierarchy\HierarchyService();
$GLOBALS['__test_mock_results'] = [[['ticket_id' => 1]], [['ticket_id' => 2]], [['ticket_id' => 1]]];
$GLOBALS['__test_mock_index'] = 0;
$service->getTicketIdByNumber('100001');
$service->getParent(2);
$service->getChildren(1);
$service->linkTicket(2, 1);
$service->unlinkTicket(2);

$GLOBALS['__test_mock_results'] = [[['state' => 'open']]];
$GLOBALS['__test_mock_index'] = 0;
$service->getLinkRefusal(2, 1);

$db = new SubticketManager\Database\DatabaseService();
$db->initialize();

// The column and both indexes exist, so removeAll() drops them
$GLOBALS['__test_mock_results'] = [true, true, [['x' => 1]], true, [['x' => 1]], true, [['x' => 1]], true];
$GLOBALS['__test_mock_index'] = 0;
$db->removeAll();

$GLOBALS['__test_csrf_token'] = 'tok';
$GLOBALS['__test_staff_permission'] = true;
$GLOBALS['__test_ticket_access'] = true; // batch status only counts visible tickets
$controller = new SubticketController(new TestableSubticketPlugin());
$controller->getBatchParentStatus('1,2');

$plugin = new TestableSubticketPlugin();
$plugin->isCompatible();

foreach (get_test_db_queries() as $q) {
    echo preg_replace('/\s+/', ' ', trim($q['query'])), "\n";
}
PHP;

        $scriptFile = tempnam(sys_get_temp_dir(), 'subticket-prefix-');
        file_put_contents($scriptFile, "<?php\n" . $script);

        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($scriptFile) . ' ' . escapeshellarg($root) . ' 2>&1';
            exec($cmd, $output, $exitCode);
        } finally {
            @unlink($scriptFile);
        }

        $sql = implode("\n", $output);

        $this->assertSame(0, $exitCode, "subprocess failed:\n$sql");
        $this->assertStringContainsString('acme_ticket', $sql);
        $this->assertStringContainsString('acme_ticket__cdata', $sql);
        $this->assertStringContainsString('acme_ticket_status', $sql);
        $this->assertStringContainsString('acme_ticket_hierarchy_metadata', $sql);
        $this->assertStringContainsString('acme_ticket_progress', $sql);
        foreach ([
            'UPDATE acme_ticket SET ticket_pid = NULL',
            'SELECT s.state FROM acme_ticket t INNER JOIN acme_ticket_status s',
            'SELECT ticket_id FROM acme_ticket WHERE ticket_pid IN (1)',
            'SELECT ticket_pid FROM acme_ticket WHERE ticket_id = 1',
            'DROP TABLE IF EXISTS `acme_ticket_progress`',
            'ALTER TABLE `acme_ticket` DROP COLUMN `version`',
            'DROP INDEX `idx_ticket_pid` ON `acme_ticket`',
            'DROP INDEX `idx_ticket_hierarchy` ON `acme_ticket`',
        ] as $query) {
            $this->assertStringContainsString($query, $sql);
        }
        $this->assertStringNotContainsString('ost_', $sql, "default prefix leaked into SQL:\n$sql");
    }
}
