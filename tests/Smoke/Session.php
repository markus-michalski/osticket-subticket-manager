<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

use PHPUnit\Framework\Assert;

/**
 * A browser session without JavaScript: requests to osTicket with cookies
 */
final class Session
{
    public const BASE_URL = 'http://127.0.0.1';
    public const PASSWORD = 'Smoke-Test-Passw0rd!';

    /** @var array<string, string> */
    private array $cookies = [];

    public static function forAgent(string $username): self
    {
        $session = new self();
        $page = $session->get('/scp/login.php');
        $session->post('/scp/login.php', [
            '__CSRFToken__' => $page->csrfToken(),
            'do' => 'scplogin',
            'userid' => $username,
            'passwd' => self::PASSWORD,
        ]);

        $start = $session->get('/scp/tickets.php');
        Assert::assertSame(200, $start->status, "$username is not logged in");
        Assert::assertStringContainsString('logout.php', $start->body, "$username is not logged in");

        return $session;
    }

    public function get(string $path): Response
    {
        return $this->request($path, null);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function post(string $path, array $fields, ?string $headerToken = null): Response
    {
        return $this->request($path, $fields, $headerToken);
    }

    /**
     * Call an action of scp/ajax-subticket.php as the panel does
     *
     * osTicket's own scripts add the token to the headers of every AJAX
     * request, staff.inc.php checks it before the plugin checks the field.
     *
     * @param array<string, mixed> $fields
     */
    public function panelAction(string $action, array $fields): Response
    {
        $token = $this->get('/scp/tickets.php')->csrfToken();

        return $this->post("/scp/ajax-subticket.php?action=$action", $fields + ['csrf_token' => $token], $token);
    }

    /**
     * @param array<string, mixed>|null $fields Sent as form if given
     */
    private function request(string $path, ?array $fields, ?string $headerToken = null): Response
    {
        $headers = [];
        $curl = curl_init(self::BASE_URL . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headerToken === null ? [] : ["X-CSRFToken: $headerToken"],
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $headers[$name] = trim($parts[1]);
                    if ($name === 'set-cookie') {
                        [$cookie, $value] = explode('=', explode(';', $headers[$name])[0], 2);
                        $this->cookies[$cookie] = urldecode($value);
                    }
                }

                return strlen($line);
            },
        ]);
        $cookies = http_build_query($this->cookies, '', '; ', PHP_QUERY_RFC3986);
        if ($cookies !== '') {
            curl_setopt($curl, CURLOPT_COOKIE, $cookies);
        }
        if ($fields !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
        }

        $body = curl_exec($curl);
        Assert::assertIsString($body, "$path: " . curl_error($curl));

        return new Response((int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, $body);
    }
}
