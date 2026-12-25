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
    private const SCP = '/var/www/html/scp/';
    private const FILES = [
        'ajax-subticket.php',
        'subtickets.php',
        'subticket-panel.js',
        'subticket-queue-indicator.js',
        '.subticket-deployed-version',
    ];
    private const DATA = [
        "SHOW TABLES LIKE 'ost_ticket_hierarchy_metadata'",
        "SHOW TABLES LIKE 'ost_ticket_progress'",
        "SHOW COLUMNS FROM ost_ticket LIKE 'version'",
        "SHOW INDEX FROM ost_ticket WHERE Key_name = 'idx_ticket_pid'",
        "SHOW INDEX FROM ost_ticket WHERE Key_name = 'idx_ticket_hierarchy'",
    ];

    public function testADisabledPluginShowsNoPanelAndAnswersNoRequests(): void
    {
        $ticketId = self::ticket(self::number());
        $this->assertPluginAnswers($ticketId);

        self::pluginAction('disable');
        try {
            $this->assertPluginRefuses($ticketId);
        } finally {
            self::pluginAction('enable');
        }

        $this->assertPluginAnswers($ticketId);
    }

    public function testADisabledInstanceShowsNoPanelAndAnswersNoRequests(): void
    {
        $ticketId = self::ticket(self::number());

        self::instanceAction('disable');
        try {
            $this->assertPluginRefuses($ticketId);
        } finally {
            self::instanceAction('enable');
        }

        $this->assertPluginAnswers($ticketId);
    }

    public function testDeletingThePluginRemovesItsFilesAndKeepsTheData(): void
    {
        $number = self::number();
        $parentId = self::ticket($number);
        $childId = self::ticket(self::number());
        $this->assertTrue(self::link('linker', $childId, $number)->result()['success']);
        $this->assertSame(self::FILES, self::deployedFiles());
        $this->assertSame(self::DATA, self::remainingData());

        self::pluginAction('delete');

        $this->assertNull(self::value('SELECT id FROM ost_plugin'));
        $page = self::agent('linker')->get("/scp/tickets.php?id=$childId");
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('subticket-panel', $page->body);

        $this->assertSame([], self::deployedFiles());
        $this->assertSame(self::DATA, self::remainingData());

        // The links belong to osTicket and stay
        $this->assertSame($parentId, self::parentOf($childId));
    }

    /**
     * @return array<string, array{bool}>
     */
    public function pluginStates(): array
    {
        return ['enabled plugin' => [true], 'disabled plugin' => [false]];
    }

    /**
     * @dataProvider pluginStates
     */
    public function testDeletingThePluginRemovesTheDataIfTheOptionIsOn(bool $enabled): void
    {
        self::installPlugin();
        self::saveSettings('3', '50', ['require_parent_open', 'allow_nested_subtickets', 'remove_data_on_uninstall']);
        $this->assertSame('1', self::setting('remove_data_on_uninstall'));

        $number = self::number();
        $parentId = self::ticket($number);
        $childId = self::ticket(self::number());
        $this->assertTrue(self::link('linker', $childId, $number)->result()['success']);
        $this->assertSame(self::FILES, self::deployedFiles());
        $this->assertSame(self::DATA, self::remainingData());

        if (!$enabled) {
            self::pluginAction('disable');
        }
        self::pluginAction('delete');

        $this->assertNull(self::value('SELECT id FROM ost_plugin'));
        $this->assertSame([], self::deployedFiles());
        $this->assertSame([], self::remainingData());

        $this->assertSame(200, self::agent('linker')->get("/scp/tickets.php?id=$childId")->status);
        $this->assertSame($parentId, self::parentOf($childId));
    }

    public function testDeletingOnlyTheInstanceCleansUpAsWell(): void
    {
        self::installPlugin();
        self::saveSettings('3', '50', ['require_parent_open', 'allow_nested_subtickets', 'remove_data_on_uninstall']);
        $ticketId = self::ticket(self::number());

        try {
            $page = self::instanceAction('delete');

            $this->assertSame(200, $page->status);
            $this->assertNull(self::value('SELECT id FROM ost_plugin_instance'));
            $this->assertSame('1', self::value('SELECT isactive FROM ost_plugin'));
            $this->assertSame([], self::deployedFiles());
            $this->assertSame([], self::remainingData());

            // The plugin is still active, but nothing sets it up again
            $this->assertSame(200, self::agent('linker')->get("/scp/tickets.php?id=$ticketId")->status);
            $this->assertSame([], self::deployedFiles());
            $this->assertSame([], self::remainingData());
        } finally {
            self::pluginAction('delete');
        }
    }

    /**
     * Up to 2.1.1 nothing was removed when the instance was deleted
     */
    public function testDeletingAPluginWithoutAnInstanceRemovesItsFiles(): void
    {
        self::installPlugin();
        self::agent('linker')->get('/scp/tickets.php');
        $this->assertSame(self::FILES, self::deployedFiles());
        self::execute('DELETE FROM ost_plugin_instance');

        self::pluginAction('delete');

        $this->assertNull(self::value('SELECT id FROM ost_plugin'));
        $this->assertSame([], self::deployedFiles());
    }

    /**
     * The web server may not be allowed to delete files in scp/
     */
    public function testFilesLeftBehindAnswerNoRequests(): void
    {
        $this->assertNull(self::value('SELECT id FROM ost_plugin'), 'The plugin is still installed');
        $ticketId = self::ticket(self::number());
        $files = ['ajax-subticket.php', 'subtickets.php'];

        try {
            foreach ($files as $file) {
                $this->assertTrue(copy(dirname(__DIR__, 2) . "/scp-files/$file", self::SCP . $file));
            }
            $this->assertPluginRefuses($ticketId);
        } finally {
            foreach ($files as $file) {
                @unlink(self::SCP . $file);
            }
        }
    }

    private function assertPluginAnswers(int $ticketId): void
    {
        $agent = self::agent('linker');
        $this->assertStringContainsString('subticket-panel', $agent->get("/scp/tickets.php?id=$ticketId")->body);
        $this->assertTrue($agent->get("/scp/ajax-subticket.php?action=children&tid=$ticketId")->result()['success']);
        $this->assertSame(200, $agent->get('/scp/subtickets.php')->status);
    }

    private function assertPluginRefuses(int $ticketId): void
    {
        $agent = self::agent('linker');
        $page = $agent->get("/scp/tickets.php?id=$ticketId");
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('subticket-panel', $page->body);

        $response = $agent->get("/scp/ajax-subticket.php?action=children&tid=$ticketId");
        $this->assertSame(403, $response->status);
        $this->assertSame('Subticket Manager is disabled', $response->result()['message']);

        $overview = $agent->get('/scp/subtickets.php');
        $this->assertSame(403, $overview->status);
        $this->assertSame('Subticket Manager is disabled', $overview->body);
    }

    /**
     * Select the instance on the page of the plugin and choose an action
     */
    private static function instanceAction(string $action): Response
    {
        $path = '/scp/plugins.php?id=' . self::value('SELECT id FROM ost_plugin');
        $admin = self::agent('smokeadmin');

        return $admin->post($path, [
            '__CSRFToken__' => $admin->get($path)->csrfToken(),
            'do' => 'instances-actions',
            'a' => $action,
            'ids' => [self::value('SELECT id FROM ost_plugin_instance')],
        ]);
    }

    /**
     * @return array<int, string> Files of the plugin in scp/
     */
    private static function deployedFiles(): array
    {
        clearstatcache();

        return array_values(array_filter(self::FILES, function (string $file): bool {
            return file_exists(self::SCP . $file);
        }));
    }

    /**
     * @return array<int, string> Queries that still find something of the plugin
     */
    private static function remainingData(): array
    {
        return array_values(array_filter(self::DATA, function (string $sql): bool {
            return self::value($sql) !== null;
        }));
    }
}
