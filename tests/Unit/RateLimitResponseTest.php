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
}
