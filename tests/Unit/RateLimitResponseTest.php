<?php

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ajax/SubticketController.php';

/**
 * Requests over the limit are answered with HTTP status 429
 */
class RateLimitResponseTest extends TestCase
{
    /** @var \SubticketController */
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        reset_test_db_queries();
        unset($_SESSION['subticket_rate_limit']);
        $this->controller = new \SubticketController(new \TestableSubticketPlugin());
    }

    protected function tearDown(): void
    {
        unset($_SESSION['subticket_rate_limit']);
        parent::tearDown();
    }

    private function setRateLimit(int $requests, int $blockedUntil): void
    {
        // The controller starts the session, which would replace $_SESSION
        $this->controller->getChildren(null);
        $_SESSION['subticket_rate_limit'] = [
            'requests' => $requests > 0 ? array_fill(0, $requests, time()) : [],
            'blocked_until' => $blockedUntil,
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function actionProvider(): array
    {
        return [
            'children' => ['getChildren', [1]],
            'link' => ['linkExistingTicket', [2, '100001', 'token']],
            'unlink' => ['unlinkTicket', [2, 'token']],
            'batch_parent_status' => ['getBatchParentStatus', ['1,2']],
        ];
    }

    /**
     * @dataProvider actionProvider
     * @param array<int, mixed> $arguments
     */
    public function testStatusIs429AtTheLimitAndWhileBlocked(string $method, array $arguments): void
    {
        $this->setRateLimit(\SubticketController::RATE_LIMIT_REQUESTS, 0);

        foreach (['Please wait 60 seconds', 'Please try again in'] as $message) {
            $response = $this->controller->$method(...$arguments);

            $this->assertSame(['success', 'message', 'data'], array_keys($response));
            $this->assertFalse($response['success']);
            $this->assertStringContainsString($message, $response['message']);
            $this->assertSame([], $response['data']);
            $this->assertSame(429, $this->controller->getHttpStatus());
        }
    }

    public function testStatusIs200BelowTheLimit(): void
    {
        $this->assertSame(200, $this->controller->getHttpStatus());

        $this->setRateLimit(\SubticketController::RATE_LIMIT_REQUESTS - 1, 0);

        $this->assertSame('Invalid ticket ID', $this->controller->getChildren(null)['message']);
        $this->assertSame(200, $this->controller->getHttpStatus());
    }

    public function testStatusIs200AgainAfterTheBlock(): void
    {
        $this->setRateLimit(0, time() + 60);
        $this->controller->getChildren(1);
        $this->assertSame(429, $this->controller->getHttpStatus());

        $this->setRateLimit(0, time() - 1);
        $this->controller->getChildren(null);
        $this->assertSame(200, $this->controller->getHttpStatus());
    }

    public function testEndpointSendsTheStatus(): void
    {
        $root = dirname(__DIR__, 2);
        $includeDir = sys_get_temp_dir() . '/subticket_endpoint_' . uniqid();
        mkdir($includeDir . '/plugins', 0700, true);
        symlink($root, $includeDir . '/plugins/subticket');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $server = proc_open(
            [
                PHP_BINARY,
                '-d', 'include_path=' . $root . '/tests/fixtures/scp',
                '-d', 'session.save_path=' . $includeDir,
                '-S', $address,
                $root . '/scp-files/ajax-subticket.php',
            ],
            [1 => ['null'], 2 => ['null']],
            $pipes,
            null,
            ['SUBTICKET_TEST_INCLUDE_DIR' => $includeDir] + getenv()
        );

        try {
            for ($i = 0; $i < 100 && !($up = @stream_socket_client('tcp://' . $address)); $i++) {
                usleep(50000);
            }
            $this->assertNotFalse($up, 'The web server did not start');
            fclose($up);

            $allowed = $this->request("http://$address/?action=children&tid=abc");
            $limited = [];
            foreach (['children&tid=1', 'link', 'unlink', 'batch_parent_status&ticket_ids=1'] as $action) {
                $limited[$action] = $this->request("http://$address/?limit=1&action=$action");
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($includeDir . '/plugins/subticket');
            array_map('unlink', glob($includeDir . '/sess_*') ?: []);
            rmdir($includeDir . '/plugins');
            rmdir($includeDir);
        }

        $this->assertSame(200, $allowed['status']);
        $this->assertSame('application/json; charset=UTF-8', $allowed['type']);
        $this->assertSame(['success' => false, 'message' => 'Invalid ticket ID', 'data' => []], $allowed['body']);

        foreach ($limited as $action => $response) {
            $this->assertSame(429, $response['status'], $action);
            $this->assertSame('application/json; charset=UTF-8', $response['type'], $action);
            $this->assertFalse($response['body']['success'], $action);
            $this->assertStringContainsString('Too many requests', $response['body']['message'], $action);
            $this->assertSame([], $response['body']['data'], $action);
        }
    }

    /**
     * @return array{status: int, type: string|null, body: mixed}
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
            'body' => json_decode((string)$body, true),
        ];
    }
}
