<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * What the plugin sets up when it is enabled: files in scp/, the pages that
 * load them, the queue column and the database
 *
 * @coversNothing
 */
final class PluginFilesSmokeTest extends SmokeTestCase
{
    public function testAgentsCanLoadTheScripts(): void
    {
        $scripts = [
            'subticket-panel.js' => 'js/subticket-panel.js',
            'subticket-queue-indicator.js' => 'js/queue-indicator.js',
        ];

        foreach ($scripts as $name => $source) {
            $response = self::agent('linker')->get("/scp/$name");
            $this->assertSame(200, $response->status, $name);
            $this->assertStringEqualsFile(dirname(__DIR__, 2) . "/$source", $response->body);
        }
    }

    public function testTheQueueLoadsItsScriptInsideHead(): void
    {
        $page = self::agent('linker')->get('/scp/tickets.php')->body;

        $this->assertStringStartsWith('<!DOCTYPE HTML', $page);
        $this->assertStringContainsString('subticket-queue-indicator.js', substr($page, 0, (int)strpos($page, '</head>')));
    }

    public function testTheQueueColumnCountsTheTicketsTheAgentMaySee(): void
    {
        [$parent, $child] = [self::number(), self::number()];
        $parentId = self::ticket($parent);
        $childId = self::ticket($child);
        $this->assertTrue(self::link('linker', $childId, $parent)->result()['success']);

        $ids = [(string)$parentId, (string)$childId];
        $this->assertEquals([$parentId => 1, $childId => 0], self::helpdesk('queue-counts', 'linker', ...$ids));
        $this->assertEquals([$parentId => 0, $childId => 0], self::helpdesk('queue-counts', 'outsider', ...$ids));
    }

    public function testTheDatabaseIsSetUp(): void
    {
        foreach (['ost_ticket_hierarchy_metadata', 'ost_ticket_progress'] as $table) {
            $this->assertSame($table, self::value("SHOW TABLES LIKE '$table'"));
        }
        $this->assertSame('version', self::value("SHOW COLUMNS FROM ost_ticket LIKE 'version'"));
        foreach (['idx_ticket_pid', 'idx_ticket_hierarchy'] as $index) {
            $this->assertSame('ost_ticket', self::value("SHOW INDEX FROM ost_ticket WHERE Key_name = '$index'"), $index);
        }
    }

    public function testTheOverviewShowsOnlyTicketsTheAgentMaySee(): void
    {
        [$parent, $child] = [self::number(), self::number()];
        self::ticket($parent);
        $childId = self::ticket($child);
        $this->assertTrue(self::link('linker', $childId, $parent)->result()['success']);

        $own = self::agent('linker')->get('/scp/subtickets.php');
        $this->assertSame(200, $own->status);
        $this->assertStringContainsString("#$parent", preg_replace('/\s+/', '', $own->body) ?? '');
        $this->assertStringContainsString("#$child", preg_replace('/\s+/', '', $own->body) ?? '');

        $foreign = self::agent('outsider')->get('/scp/subtickets.php');
        $this->assertSame(200, $foreign->status);
        $this->assertStringNotContainsString($parent, $foreign->body);
        $this->assertStringNotContainsString($child, $foreign->body);
    }

    public function testTheClientPortalShowsNoPanel(): void
    {
        $number = self::number();
        self::ticket($number);

        $client = new Session();
        $client->post('/login.php', [
            '__CSRFToken__' => $client->get('/view.php')->csrfToken(),
            'lemail' => 'client@example.com',
            'lticket' => $number,
        ]);
        $page = $client->get('/tickets.php')->body;

        $this->assertStringContainsString("Subject of $number", $page);
        $this->assertStringNotContainsStringIgnoringCase('subticket', $page);
    }
}
