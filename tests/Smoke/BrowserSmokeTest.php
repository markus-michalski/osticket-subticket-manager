<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * The buttons of the panel in a real browser
 *
 * @coversNothing
 */
final class BrowserSmokeTest extends SmokeTestCase
{
    private Browser $browser;

    protected function setUp(): void
    {
        $this->browser = new Browser();
        $this->browser->open('/scp/login.php');
        $this->browser->type('input[name=userid]', 'linker');
        $this->browser->type('input[name=passwd]', Session::PASSWORD);
        $this->browser->click('button[type=submit], input[type=submit]');
        $this->browser->waitFor('document.querySelector("a[href*=\'logout.php\']")');
    }

    protected function tearDown(): void
    {
        $this->browser->close();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function dialogInputs(): array
    {
        return [
            'leading zeros' => ['000456', '000456'],
            'letters and a dash' => ['SUP-78', 'SUP-78'],
            'spaces around the number' => ['SUP-79', '  SUP-79 '],
        ];
    }

    /**
     * @dataProvider dialogInputs
     */
    public function testLinkToParentAndUnlink(string $number, string $input): void
    {
        $parentId = self::ticket($number);
        $childId = self::ticket(self::number());

        $this->browser->open("/scp/tickets.php?id=$childId");
        $this->waitForPanel();
        $this->browser->click('[data-action=link-parent]');
        $this->assertSame('Enter parent ticket number:', $this->browser->acceptDialog($input));
        $this->assertStringContainsString("Successfully linked to parent ticket #$number", $this->browser->acceptDialog());

        $this->browser->waitFor("document.querySelector('.parent-info a[href=\"tickets.php?id=$parentId\"]')");
        $this->assertSame($parentId, self::parentOf($childId));

        $this->waitForPanel();
        $this->browser->click('[data-action=unlink-parent]');
        $this->assertSame('Remove parent relationship?', $this->browser->acceptDialog());
        $this->assertStringContainsString('Successfully unlinked from parent', $this->browser->acceptDialog());

        $this->browser->waitFor("document.querySelector('[data-action=link-parent]')");
        $this->assertNull(self::parentOf($childId));
    }

    /**
     * The panel loads its script after the page. osTicket scrolls to the last
     * thread entry with an animation, until it ends a click can miss the button.
     */
    private function waitForPanel(): void
    {
        $this->browser->waitFor('document.readyState === "complete" && window.jQuery && ((jQuery._data(document, "events") || {}).click || []).some('
            . 'function (handler) { return handler.namespace === "subticket"; })'
            . ' && jQuery(":animated").length === 0');
    }
}
