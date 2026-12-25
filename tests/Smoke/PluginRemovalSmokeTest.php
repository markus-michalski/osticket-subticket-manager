<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * Disabling and deleting the plugin in the admin panel. Runs last.
 *
 * @coversNothing
 */
final class PluginRemovalSmokeTest extends SmokeTestCase
{
    public function testADisabledPluginShowsNoPanel(): void
    {
        $ticketId = self::ticket(self::number());
        $path = "/scp/tickets.php?id=$ticketId";
        $this->assertStringContainsString('subticket-panel', self::agent('linker')->get($path)->body);

        self::pluginAction('disable');
        try {
            $page = self::agent('linker')->get($path);
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('subticket-panel', $page->body);
        } finally {
            self::pluginAction('enable');
        }

        $this->assertStringContainsString('subticket-panel', self::agent('linker')->get($path)->body);
    }

    public function testOsTicketWorksAfterThePluginIsDeleted(): void
    {
        $number = self::number();
        $parentId = self::ticket($number);
        $childId = self::ticket(self::number());
        $this->assertTrue(self::link('linker', $childId, $number)->result()['success']);

        self::pluginAction('delete');

        $this->assertNull(self::value('SELECT id FROM ost_plugin'));
        $page = self::agent('linker')->get("/scp/tickets.php?id=$childId");
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('subticket-panel', $page->body);

        // The links belong to osTicket and stay
        $this->assertSame($parentId, self::parentOf($childId));
    }
}
