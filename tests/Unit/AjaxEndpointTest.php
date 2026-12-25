<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * scp-files/ajax-subticket.php in PHP's built-in web server: it finds the
 * plugin and sends the result of the controller
 *
 * @coversNothing
 */
class AjaxEndpointTest extends TestCase
{
    /** @var string */
    private $includeDir;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->includeDir = sys_get_temp_dir() . '/subticket_endpoint_' . uniqid();
        mkdir($this->includeDir . '/plugins', 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        array_map('unlink', glob($this->includeDir . '/plugins/*') ?: []);
        array_map('unlink', glob($this->includeDir . '/sess_*') ?: []);
        rmdir($this->includeDir . '/plugins');
        rmdir($this->includeDir);
        parent::tearDown();
    }

    /**
     * Start the web server for an osTicket with the plugin in these directories
     *
     * @return string Base URL
     */
    private function serve(string ...$pluginDirs): string
    {
        $root = dirname(__DIR__, 2);
        foreach ($pluginDirs as $dir) {
            symlink($root, $this->includeDir . '/plugins/' . $dir);
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->server = proc_open(
            [
                PHP_BINARY,
                '-d', 'include_path=' . $root . '/tests/fixtures/scp',
                '-d', 'session.save_path=' . $this->includeDir,
                '-S', $address,
                $root . '/scp-files/ajax-subticket.php',
            ],
            [1 => ['null'], 2 => ['null']],
            $pipes,
            null,
            ['SUBTICKET_TEST_INCLUDE_DIR' => $this->includeDir] + getenv()
        );

        for ($i = 0; $i < 100 && !($up = @stream_socket_client('tcp://' . $address)); $i++) {
            usleep(50000);
        }
        $this->assertNotFalse($up, 'The web server did not start');
        fclose($up);

        return "http://$address/";
    }

    /**
     * @return array<string, array{string}>
     */
    public function directoryNames(): array
    {
        return [
            'release ZIP' => ['subticket-manager'],
            'git clone' => ['osticket-subticket-manager'],
            'any other name' => ['my.plugin 2'],
        ];
    }

    /**
     * @dataProvider directoryNames
     */
    public function testThePluginIsFoundInAnyDirectory(string $dir): void
    {
        $response = $this->request($this->serve($dir) . '?action=children&tid=abc');

        $this->assertSame(200, $response['status']);
        $this->assertSame('application/json; charset=UTF-8', $response['type']);
        $this->assertSame(['success' => false, 'message' => 'Invalid ticket ID', 'data' => []], json_decode($response['body'], true));
    }

    public function testAMissingPluginIsReported(): void
    {
        $response = $this->request($this->serve() . '?action=children&tid=1');

        $this->assertSame([500, 'SubticketPlugin not found'], [$response['status'], $response['body']]);
    }

    public function testTwoCopiesOfThePluginAreReported(): void
    {
        $response = $this->request($this->serve('one', 'two') . '?action=children&tid=1');

        $this->assertSame(500, $response['status']);
        $this->assertSame('Multiple SubticketPlugin installations detected', $response['body']);
    }

    public function testInvalidRequestsAreAnsweredWithStatus400(): void
    {
        $url = $this->serve('subticket-manager');

        foreach (['children' => 'Missing ticket ID', 'create' => 'Invalid action', '' => 'Invalid action'] as $action => $error) {
            $response = $this->request("$url?action=$action");

            $this->assertSame(400, $response['status'], $action);
            $this->assertSame(['error' => $error], json_decode($response['body'], true), $action);
        }
    }

    public function testEveryActionSendsStatus429AtTheLimit(): void
    {
        $url = $this->serve('subticket-manager');

        foreach (['children&tid=1', 'link', 'unlink', 'batch_parent_status&ticket_ids=1'] as $action) {
            $response = $this->request("$url?limit=1&action=$action");
            $body = json_decode($response['body'], true);

            $this->assertSame(429, $response['status'], $action);
            $this->assertSame('application/json; charset=UTF-8', $response['type'], $action);
            $this->assertFalse($body['success'], $action);
            $this->assertStringContainsString('Too many requests', $body['message'], $action);
            $this->assertSame([], $body['data'], $action);
        }
    }

    public function testEveryActionIsRefusedWhileThePluginIsDisabled(): void
    {
        $url = $this->serve('subticket-manager');

        foreach (['children&tid=1', 'link', 'unlink', 'batch_parent_status&ticket_ids=1', ''] as $action) {
            $response = $this->request("$url?disabled=1&action=$action");

            $this->assertSame(403, $response['status'], $action);
            $this->assertSame('application/json; charset=UTF-8', $response['type'], $action);
            $this->assertSame(
                ['success' => false, 'message' => 'Subticket Manager is disabled', 'data' => []],
                json_decode($response['body'], true),
                $action
            );
        }
    }

    /**
     * @return array{status: int, type: string|null, body: string}
     */
    private function request(string $url): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $stream = fopen($url, 'r', false, $context);
        $this->assertNotFalse($stream);

        $headers = stream_get_meta_data($stream)['wrapper_data'];
        $body = stream_get_contents($stream);
        fclose($stream);

        $type = null;
        foreach ($headers as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                $type = trim(substr($header, 13));
            }
        }

        return [
            'status' => (int)explode(' ', $headers[0])[1],
            'type' => $type,
            'body' => (string)$body,
        ];
    }
}
