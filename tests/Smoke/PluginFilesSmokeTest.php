<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * The files the plugin copies to scp/ and the pages that load them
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
