<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * The settings form in the admin panel and the limits it sets
 *
 * @coversNothing
 */
final class SettingsSmokeTest extends SmokeTestCase
{
    private const CHECKED = ['require_parent_open', 'allow_nested_subtickets'];

    protected function tearDown(): void
    {
        self::saveSettings('3', '50', self::CHECKED);
    }

    public function testTheMaximumOfChildrenIsEnforced(): void
    {
        self::saveSettings('3', '1', self::CHECKED);
        $this->assertSame('1', self::setting('max_children'));

        $parent = self::number();
        self::ticket($parent);
        $this->assertTrue(self::link('linker', self::ticket(self::number()), $parent)->result()['success']);
        $this->assertStringContainsString(
            'maximum number of subtickets (1)',
            self::link('linker', self::ticket(self::number()), $parent)->result()['message']
        );
    }

    /**
     * @return array<string, array{string, array<int, string>, string}>
     */
    public function depthSettings(): array
    {
        return [
            'nesting off' => ['3', ['require_parent_open'], 'Subtickets cannot have subtickets of their own'],
            'one level' => ['1', self::CHECKED, 'exceed the maximum hierarchy depth (1)'],
        ];
    }

    /**
     * @dataProvider depthSettings
     * @param array<int, string> $checked
     */
    public function testAThirdLevelIsRefused(string $maxDepth, array $checked, string $message): void
    {
        self::saveSettings($maxDepth, '50', $checked);
        [$top, $middle] = [self::number(), self::number()];
        self::ticket($top);
        $middleId = self::ticket($middle);
        $this->assertTrue(self::link('linker', $middleId, $top)->result()['success']);

        $lowestId = self::ticket(self::number());
        $this->assertStringContainsString($message, self::link('linker', $lowestId, $middle)->result()['message']);
        $this->assertNull(self::parentOf($lowestId));
    }

    public function testAClosedParentIsRefusedUnlessTheOptionIsOff(): void
    {
        $parent = self::number();
        $parentId = self::ticket($parent);
        self::helpdesk('close', $parent);
        $childId = self::ticket(self::number());

        self::saveSettings('3', '50', self::CHECKED);
        $this->assertSame('The parent ticket is not open', self::link('linker', $childId, $parent)->result()['message']);
        $this->assertNull(self::parentOf($childId));

        self::saveSettings('3', '50', ['allow_nested_subtickets']);
        $this->assertTrue(self::link('linker', $childId, $parent)->result()['success']);
        $this->assertSame($parentId, self::parentOf($childId));
    }

    public function testAnInvalidLimitIsNotSaved(): void
    {
        $page = self::saveSettings('3', '1001', self::CHECKED);

        $this->assertStringContainsString('Maximum Children per Parent: enter a whole number from 1 to 1000.', $page->body);
        $this->assertSame('50', self::setting('max_children'));
    }

    /**
     * Fill in and send the form of the plugin instance
     *
     * @param array<int, string> $checked Checkboxes that are set
     */
    private static function saveSettings(string $maxDepth, string $maxChildren, array $checked): Response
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
    private static function fieldName(Response $page, string $label): string
    {
        $found = preg_match('/' . preg_quote($label, '/') . ':.*?<input[^>]*\sname="([^"]+)"/s', $page->body, $match);
        self::assertSame(1, $found, "No field '$label'");

        return $match[1];
    }

    private static function setting(string $key): ?string
    {
        return self::value("SELECT value FROM ost_config WHERE namespace LIKE 'plugin.%' AND `key` = '$key'");
    }
}
