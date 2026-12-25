<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

use PHPUnit\Framework\Assert;

/**
 * An HTTP response of osTicket
 */
final class Response
{
    public int $status;
    public string $body;

    /** @var array<string, string> Lower-case names */
    public array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
    }

    /**
     * Token of the forms on a page
     */
    public function csrfToken(): string
    {
        $found = preg_match('/name="__CSRFToken__" value="([^"]+)"/', $this->body, $match)
            || preg_match('/name="csrf_token" content="([^"]+)"/', $this->body, $match);
        Assert::assertTrue($found, "No CSRF token (status $this->status): " . substr($this->body, 0, 2000));

        return $match[1];
    }

    /**
     * @return array{success: bool, message: string, data: array<int|string, mixed>}
     */
    public function result(): array
    {
        Assert::assertSame('application/json; charset=UTF-8', $this->headers['content-type'] ?? '', $this->body);
        $result = json_decode($this->body, true);
        Assert::assertIsArray($result, $this->body);
        Assert::assertIsBool($result['success'] ?? null, $this->body);
        Assert::assertIsString($result['message'] ?? null, $this->body);
        Assert::assertIsArray($result['data'] ?? null, $this->body);

        return ['success' => $result['success'], 'message' => $result['message'], 'data' => $result['data']];
    }
}
