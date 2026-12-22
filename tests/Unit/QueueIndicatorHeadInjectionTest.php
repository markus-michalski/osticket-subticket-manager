<?php
/**
 * Queue indicator loader must end up inside <head>, never in front of the doctype.
 *
 * Regression test for the quirks-mode bug: bootstrap() runs before osTicket
 * prints <!DOCTYPE html>. Echoing the loader there switches the browser into
 * quirks mode and breaks the positioning of osTicket's dialogs.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SubticketManager\UI\PanelRenderer;

class QueueIndicatorHeadInjectionTest extends TestCase
{
    private const DOCUMENT = "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<title>Tickets</title>\n</head>\n<body>\n<p>queue</p>\n</body>\n</html>\n";

    /** @var string|null */
    private $previousScriptName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousScriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
        $GLOBALS['__test_is_staff_area'] = true;
        reset_test_signals();
    }

    protected function tearDown(): void
    {
        if ($this->previousScriptName === null) {
            unset($_SERVER['SCRIPT_NAME']);
        } else {
            $_SERVER['SCRIPT_NAME'] = $this->previousScriptName;
        }
        parent::tearDown();
    }

    /**
     * Runs a queue page request: bootstrap(), then the page prints its output
     */
    private function renderPage(string $page, ?SubticketPlugin $plugin = null): string
    {
        ob_start();
        $level = ob_get_level();
        ($plugin ?? new TestableSubticketPlugin())->bootstrap();
        $printed = ob_get_level() > $level;
        echo $page;
        while (ob_get_level() > $level) {
            ob_end_flush();
        }

        $this->assertTrue($printed, 'bootstrap() has to start the output buffer');

        return (string)ob_get_clean();
    }

    public function testQueuePageContainsTheLoaderInHead()
    {
        $result = $this->renderPage(self::DOCUMENT);

        $this->assertSame(0, strpos($result, '<!DOCTYPE html>'));
        $this->assertSame(1, substr_count($result, '<script>'), 'Loader must be injected exactly once');
        $this->assertLessThan(strpos($result, '</head>'), strpos($result, 'queue-indicator.js'));
    }

    public function testOtherContentTypesStayUnchanged()
    {
        // PHP returns no headers on the command line
        $plugin = new class extends TestableSubticketPlugin {
            protected function getResponseHeaders(): array
            {
                return ['Content-Type: text/csv'];
            }
        };

        $this->assertSame(self::DOCUMENT, $this->renderPage(self::DOCUMENT, $plugin));
    }

    /**
     * @dataProvider responseProvider
     * @param array<int, string> $headers
     */
    public function testLoaderIsAddedToHtmlPagesOnly(array $headers, bool $expected)
    {
        $handler = new SubticketManager\Signal\TicketEventHandler(
            new SubticketManager\Hierarchy\HierarchyService(),
            new PanelRenderer('/plugin')
        );

        $this->assertSame($expected, $handler->acceptsQueueIndicator($headers));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function responseProvider(): array
    {
        return [
            'no headers' => [[], true],
            'html' => [['X-Test: 1', 'Content-Type: text/html; charset=UTF-8'], true],
            'lower case' => [['content-type:text/html'], true],
            'pdf' => [['Content-Type: application/pdf'], false],
            'csv' => [['content-type: text/csv; charset=UTF-8'], false],
            'json' => [['Content-type: application/json'], false],
            'fixed length' => [['Content-Type: text/html', 'Content-Length: 12'], false],
        ];
    }

    public function testSnippetIsInsertedBeforeClosingHead()
    {
        $snippet = '<script>/* loader */</script>';

        $result = PanelRenderer::insertBeforeHeadEnd(self::DOCUMENT, $snippet);

        $this->assertSame(0, strpos($result, '<!DOCTYPE html>'),
            'Doctype must remain the very first byte of the document');
        $this->assertSame(1, substr_count($result, $snippet));
        $this->assertLessThan(strpos($result, '</head>'), strpos($result, $snippet),
            'Snippet must sit inside <head>');
        $this->assertGreaterThan(strpos($result, '<head>'), strpos($result, $snippet));
    }

    public function testClosingHeadIsMatchedCaseInsensitively()
    {
        $document = str_replace('</head>', '</HEAD>', self::DOCUMENT);
        $snippet = '<script>/* loader */</script>';

        $result = PanelRenderer::insertBeforeHeadEnd($document, $snippet);

        $this->assertStringContainsString($snippet . "\n</HEAD>", $result);
    }

    public function testDocumentWithoutHeadIsReturnedUnchanged()
    {
        $csv = "number,subject\n100001,Example\n";
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";

        $this->assertSame($csv, PanelRenderer::insertBeforeHeadEnd($csv, '<script></script>'));
        $this->assertSame($pdf, PanelRenderer::insertBeforeHeadEnd($pdf, '<script></script>'));
        $this->assertSame('', PanelRenderer::insertBeforeHeadEnd('', '<script></script>'));
    }

    public function testEmptySnippetLeavesDocumentUnchanged()
    {
        $this->assertSame(self::DOCUMENT, PanelRenderer::insertBeforeHeadEnd(self::DOCUMENT, ''));
    }

    public function testPjaxFragmentStartsWithTheLoader()
    {
        $fragment = "<div id=\"content\">queue rows</div>\n";
        $_SERVER['HTTP_X_PJAX'] = 'true';

        try {
            $result = $this->renderPage($fragment);
        } finally {
            unset($_SERVER['HTTP_X_PJAX']);
        }

        $this->assertSame(0, strpos($result, '<script>'),
            'PJAX fragment has no <head>; loader must be prepended');
        $this->assertStringContainsString('queue-indicator.js', $result);
        $this->assertStringContainsString($fragment, $result);
    }
}
