<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

use mysqli;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Base of the smoke tests, which use the osTicket of the container started by
 * tests/Smoke/run.sh through its web pages, and look into its database.
 */
abstract class SmokeTestCase extends TestCase
{
    protected const PLUGIN = 'osticket-subticket-manager';

    private static ?mysqli $database = null;
    private static bool $prepared = false;
    private static ?Throwable $setUpError = null;

    /** @var array<string, Session> */
    private static array $sessions = [];

    public static function setUpBeforeClass(): void
    {
        // Without the agents and the plugin every test fails, with the same reason
        if (self::$setUpError !== null) {
            throw self::$setUpError;
        }
        if (self::$prepared) {
            return;
        }

        try {
            self::prepare();
            self::$prepared = true;
        } catch (Throwable $error) {
            self::$setUpError = $error;
            throw $error;
        }
    }

    private static function prepare(): void
    {
        self::helpdesk('agents');

        self::installPlugin();
    }

    /**
     * Install and enable the plugin in the admin panel
     */
    protected static function installPlugin(): void
    {
        $admin = self::agent('smokeadmin');
        $token = $admin->get('/scp/plugins.php')->csrfToken();
        $admin->post('/scp/plugins.php', [
            '__CSRFToken__' => $token,
            'do' => 'install',
            'install_path' => 'plugins/' . self::PLUGIN,
        ]);
        self::pluginAction('enable');
        self::assertSame('1', self::value('SELECT isactive FROM ost_plugin'), 'The plugin is not enabled');
    }

    /**
     * Select the plugin in the plugin list and choose an action
     */
    protected static function pluginAction(string $action): void
    {
        $admin = self::agent('smokeadmin');
        $admin->post('/scp/plugins.php', [
            '__CSRFToken__' => $admin->get('/scp/plugins.php')->csrfToken(),
            'do' => 'mass_process',
            'a' => $action,
            'ids' => [self::value('SELECT id FROM ost_plugin')],
        ]);
    }

    /**
     * Session of an agent, see tests/Smoke/osticket/helpdesk.php:
     *
     * - smokeadmin: administrator
     * - linker: may link tickets of the department "support"
     * - reader: same department, role without the permission to link
     * - outsider: may link tickets of the department "other" only
     */
    protected static function agent(string $username): Session
    {
        return self::$sessions[$username] ??= Session::forAgent($username);
    }

    /**
     * Run an action of tests/Smoke/osticket/helpdesk.php
     *
     * @return mixed
     */
    protected static function helpdesk(string ...$arguments)
    {
        $command = array_merge([PHP_BINARY, __DIR__ . '/osticket/helpdesk.php'], $arguments);
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return json_decode((string)end($output), true);
    }

    /**
     * Create a ticket and return its internal ID
     */
    protected static function ticket(string $number, string $department = 'support'): int
    {
        $id = self::helpdesk('ticket', $department, $number);
        self::assertIsInt($id);

        return $id;
    }

    /**
     * A ticket number no other test uses
     */
    protected static function number(): string
    {
        return 'T-' . bin2hex(random_bytes(5));
    }

    /**
     * Read the first column of the first row
     */
    protected static function value(string $sql): ?string
    {
        $result = self::database()->query($sql);
        self::assertIsObject($result, $sql);
        $row = $result->fetch_row();

        return isset($row[0]) ? (string)$row[0] : null;
    }

    protected static function execute(string $sql): void
    {
        self::assertTrue(self::database()->query($sql), $sql);
    }

    private static function database(): mysqli
    {
        return self::$database ??= new mysqli(
            (string)getenv('SMOKE_DB_HOST'),
            (string)getenv('SMOKE_DB_USER'),
            (string)getenv('SMOKE_DB_PASSWORD'),
            (string)getenv('SMOKE_DB_NAME')
        );
    }

    protected static function parentOf(int $ticketId): ?int
    {
        $parent = self::value("SELECT ticket_pid FROM ost_ticket WHERE ticket_id = $ticketId");

        return $parent === null ? null : (int)$parent;
    }

    protected static function link(string $agent, int $childId, string $parentNumber): Response
    {
        return self::agent($agent)->panelAction('link', ['child_id' => $childId, 'parent_id' => $parentNumber]);
    }

    /**
     * Fill in and send the form of the plugin instance
     *
     * @param array<int, string> $checked Checkboxes that are set
     */
    protected static function saveSettings(string $maxDepth, string $maxChildren, array $checked): Response
    {
        $plugin = self::value('SELECT id FROM ost_plugin');
        $instance = self::value('SELECT id FROM ost_plugin_instance');
        $path = "/scp/plugins.php?id=$plugin&xid=$instance";
        $page = self::agent('smokeadmin')->get($path);

        return self::agent('smokeadmin')->post($path, [
            '__CSRFToken__' => $page->csrfToken(),
            'do' => 'update-instance',
            'id' => $plugin,
            'xid' => $instance,
            'name' => 'Subticket Manager',
            'isactive' => '1',
            self::fieldName($page, 'Maximum Hierarchy Depth') => $maxDepth,
            self::fieldName($page, 'Maximum Children per Parent') => $maxChildren,
            '_field-checkboxes' => $checked,
        ]);
    }

    /**
     * osTicket gives the fields random names, only the label is known
     */
    protected static function fieldName(Response $page, string $label): string
    {
        $found = preg_match('/' . preg_quote($label, '/') . ':.*?<input[^>]*\sname="([^"]+)"/s', $page->body, $match);
        self::assertSame(1, $found, "No field '$label'");

        return $match[1];
    }

    protected static function setting(string $key): ?string
    {
        return self::value("SELECT value FROM ost_config WHERE namespace LIKE 'plugin.%' AND `key` = '$key'");
    }
}
