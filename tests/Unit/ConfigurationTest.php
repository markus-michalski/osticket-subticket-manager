<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SubticketManager\Config\ConfigCache;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ajax/SubticketController.php';

/**
 * The options in the plugin configuration are validated and take effect
 */
class ConfigurationTest extends TestCase
{
    /** @var \TestableSubticketPlugin */
    private $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        reset_test_db_queries();
        ConfigCache::getInstance()->clear();
        $_SESSION = [];
        $this->plugin = new \TestableSubticketPlugin();
    }

    protected function tearDown(): void
    {
        reset_test_db_queries();
        ConfigCache::getInstance()->clear();
        $GLOBALS['__test_csrf_token'] = null;
        $GLOBALS['__test_staff_permission'] = false;
        $_SESSION = [];
        parent::tearDown();
    }

    /**
     * Results of the limit check for a link below ticket 1
     *
     * @param array<int, int> $siblings Children ticket 1 already has
     * @param int $above Number of parents above ticket 1
     * @param int $below Number of levels below the linked ticket
     */
    private function mockHierarchy(string $state, array $siblings, int $above, int $below): void
    {
        reset_test_db_queries();

        $results = [];
        if (ConfigCache::getInstance()->get('require_parent_open', true)) {
            $results[] = [['state' => $state]];
        }

        $results[] = array_map(function (int $id): array {
            return ['ticket_id' => $id];
        }, $siblings);

        $maxDepth = ConfigCache::getInstance()->get('allow_nested_subtickets', true)
            ? ConfigCache::getInstance()->get('max_depth', 3)
            : 1;

        for ($i = 0; $i < min($above, $maxDepth + 1); $i++) {
            $results[] = [['ticket_pid' => 100 + $i]];
        }
        if ($above <= $maxDepth) {
            $results[] = [['ticket_pid' => null]];
        }

        for ($i = 0; $i < $below; $i++) {
            $results[] = [['ticket_id' => 200 + $i]];
        }

        $GLOBALS['__test_mock_results'] = $results;
    }

    // --- limits -------------------------------------------------------------

    /**
     * @dataProvider limitProvider
     * @param array<string, mixed> $config
     * @param array<int, int> $siblings
     */
    public function testLimits(array $config, string $state, array $siblings, int $above, int $below, ?string $message): void
    {
        ConfigCache::getInstance()->populate($config);
        $this->mockHierarchy($state, $siblings, $above, $below);

        $refusal = $this->plugin->getLinkRefusal(2, 1);

        if ($message === null) {
            $this->assertNull($refusal);
        } else {
            $this->assertStringContainsString($message, (string)$refusal);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function limitProvider(): array
    {
        $flat = ['allow_nested_subtickets' => false, 'max_depth' => 5];

        return [
            'defaults allow a simple link' => [[], 'open', [], 0, 0, null],
            'closed parent' => [[], 'closed', [], 0, 0, 'not open'],
            'archived parent' => [[], 'archived', [], 0, 0, 'not open'],
            'closed parent allowed' => [['require_parent_open' => false], 'closed', [], 0, 0, null],
            'one place left' => [['max_children' => 3], 'open', [5, 6], 0, 0, null],
            'no place left' => [['max_children' => 3], 'open', [5, 6, 7], 0, 0, '(3)'],
            'ticket is already one of the children' => [['max_children' => 3], 'open', [5, 6, 2], 0, 0, null],
            'depth reached' => [['max_depth' => 3], 'open', [], 2, 0, null],
            'depth exceeded by the parents' => [['max_depth' => 3], 'open', [], 3, 0, 'depth (3)'],
            'depth reached with children' => [['max_depth' => 3], 'open', [], 1, 1, null],
            'depth exceeded by the children' => [['max_depth' => 3], 'open', [], 1, 2, 'depth (3)'],
            'children alone exceed the depth' => [['max_depth' => 3], 'open', [], 0, 3, 'depth (3)'],
            'endless parent chain' => [['max_depth' => 3], 'open', [], 99, 0, 'depth (3)'],
            'endless child chain' => [['max_depth' => 3], 'open', [], 0, 99, 'depth (3)'],
            'nesting off, simple link' => [$flat, 'open', [], 0, 0, null],
            'nesting off, parent is a subticket' => [$flat, 'open', [], 1, 0, 'of their own'],
            'nesting off, child has children' => [$flat, 'open', [], 0, 1, 'of their own'],
        ];
    }

    public function testLimitsDoNotApplyToLinkTicket(): void
    {
        ConfigCache::getInstance()->populate(['max_children' => 1, 'max_depth' => 1]);
        $GLOBALS['__test_mock_results'] = [
            [['ticket_id' => 2]],
            [['ticket_id' => 1]],
            [['ticket_pid' => 7]],
            [['ticket_pid' => null]],
            true,
        ];

        $this->assertTrue($this->plugin->linkTicket(2, 1));
        $this->assertCount(5, get_test_db_queries());
    }

    public function testAgentGetsTheReasonAndNothingIsLinked(): void
    {
        $GLOBALS['__test_csrf_token'] = 'token';
        $GLOBALS['__test_staff_permission'] = true;
        $GLOBALS['__test_mock_results'] = [[['ticket_id' => 1]], [['state' => 'closed']]];

        $response = (new \SubticketController($this->plugin))->linkExistingTicket(2, '100001', 'token');

        $this->assertFalse($response['success']);
        $this->assertSame('The parent ticket is not open', $response['message']);
        $this->assertCount(2, get_test_db_queries());
    }

    public function testNewTicketIsNotLinkedBeyondTheLimits(): void
    {
        $GLOBALS['__test_staff_permission'] = true;
        $GLOBALS['__test_mock_results'] = [[['state' => 'closed']]];
        $server = $_SERVER;
        $_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['do' => 'create', 'a' => 'open', 'subticket_parent' => '1'];

        try {
            $this->plugin->onTicketCreated(new \Ticket(['ticket_id' => 2, 'dept_id' => 1]));
        } finally {
            $_SERVER = $server;
            $_POST = [];
        }

        $this->assertCount(1, get_test_db_queries());
    }

    // --- form ---------------------------------------------------------------

    public function testMissingNumbersBecomeTheDefaults(): void
    {
        $values = ['max_depth' => ''];
        $errors = [];

        $this->assertTrue((new \SubticketPluginConfig())->pre_save($values, $errors));
        $this->assertSame(['max_depth' => '3', 'max_children' => '50'], $values);
        $this->assertSame([], $errors);
    }

    /**
     * @dataProvider invalidNumberProvider
     */
    public function testInvalidNumbersAreRefused(string $key, string $value): void
    {
        $values = array_merge(['max_depth' => ' 10 ', 'max_children' => '1000'], [$key => $value]);
        $errors = [];

        $this->assertFalse((new \SubticketPluginConfig())->pre_save($values, $errors));
        $this->assertSame(['err'], array_keys($errors));
        $this->assertStringContainsString($key === 'max_depth' ? 'Depth' : 'Children', $errors['err']);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function invalidNumberProvider(): array
    {
        return [
            'depth zero' => ['max_depth', '0'],
            'depth above the maximum' => ['max_depth', '11'],
            'negative depth' => ['max_depth', '-1'],
            'depth as text' => ['max_depth', 'three'],
            'no children' => ['max_children', '0'],
            'children above the maximum' => ['max_children', '1001'],
        ];
    }

    public function testInstanceCreatedOnEnableHasTheDefaults(): void
    {
        $values = \SubticketPlugin::getDefaultInstanceVars('Subticket Manager');
        $errors = [];

        $this->assertTrue((new \SubticketPluginConfig())->pre_save($values, $errors));
        $this->assertSame('3', $values['max_depth']);
        $this->assertSame('50', $values['max_children']);
        $this->assertSame(1, $values['isactive']);
        $this->assertSame('1', $values['require_parent_open']);
        $this->assertSame('1', $values['allow_nested_subtickets']);
    }

    // --- instances of earlier versions --------------------------------------

    /**
     * @dataProvider storedConfigProvider
     * @param array<string, string> $stored
     * @param array<string, mixed> $expected
     */
    public function testStoredValuesAreUsed(array $stored, array $expected, bool $saved): void
    {
        $config = new class($stored) extends \SubticketPluginConfig {
            /** @var array<string, string> */
            public $values;

            /** @var bool */
            public $saved = false;

            /** @param array<string, string> $values */
            public function __construct(array $values)
            {
                $this->values = $values;
            }

            public function get($key, $default = null)
            {
                return $this->values[$key] ?? $default;
            }

            public function set($key, $value)
            {
                $this->values[$key] = $value;
                $this->saved = true;
                return $value;
            }
        };

        $plugin = new class($config) extends \SubticketPlugin {
            /** @var \SubticketPluginConfig */
            private $testConfig;

            public function __construct(\SubticketPluginConfig $config)
            {
                $this->testConfig = $config;
            }

            public function getConfig(?\PluginInstance $instance = null, $defaults = [])
            {
                return $this->testConfig;
            }
        };

        $method = new \ReflectionMethod(\SubticketPlugin::class, 'populateConfigCache');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke($plugin);

        $this->assertEquals($expected, ConfigCache::getInstance()->all());
        $this->assertSame($saved, $config->saved);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function storedConfigProvider(): array
    {
        $defaults = [
            'max_depth' => 3,
            'max_children' => 50,
            'require_parent_open' => true,
            'allow_nested_subtickets' => true,
        ];
        $off = ['require_parent_open' => '0', 'allow_nested_subtickets' => '0'];

        return [
            'nothing stored' => [[], $defaults, false],
            'created by an earlier enable()' => [['max_depth' => '', 'max_children' => ''] + $off, $defaults, true],
            'set by an administrator' => [
                ['max_depth' => '5', 'max_children' => '10'] + $off,
                ['max_depth' => 5, 'max_children' => 10, 'require_parent_open' => false, 'allow_nested_subtickets' => false],
                false,
            ],
            'numbers out of range' => [['max_depth' => '0', 'max_children' => 'many'], $defaults, false],
        ];
    }
}
