<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

use PHPUnit\Framework\Assert;

/**
 * Chromium, controlled through the WebDriver protocol of chromedriver
 */
final class Browser
{
    private const DRIVER = 'http://127.0.0.1:9515';

    /** @var resource */
    private $driver;
    private string $session;

    public function __construct()
    {
        // Without a home directory of its own Chromium does not start
        $home = sys_get_temp_dir() . '/smoke-chromium';
        if (!is_dir($home)) {
            mkdir($home);
        }
        $driver = proc_open(
            ['chromedriver', '--port=9515'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['HOME' => $home] + getenv()
        );
        Assert::assertIsResource($driver, 'chromedriver does not start');
        $this->driver = $driver;

        for ($i = 0; $i < 100 && !$this->isReady(); $i++) {
            usleep(100000);
        }

        $session = $this->send('POST', '/session', ['capabilities' => ['alwaysMatch' => [
            'goog:chromeOptions' => ['args' => ['--headless=new', '--no-sandbox', '--disable-gpu']],
            'unhandledPromptBehavior' => 'ignore',
        ]]]);
        $this->session = '/session/' . $session['sessionId'];
    }

    private function isReady(): bool
    {
        $curl = curl_init(self::DRIVER . '/status');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);

        return is_string(curl_exec($curl));
    }

    public function close(): void
    {
        $this->send('DELETE', $this->session);
        proc_terminate($this->driver);
        proc_close($this->driver);
    }

    public function open(string $path): void
    {
        $this->send('POST', "$this->session/url", ['url' => Session::BASE_URL . $path]);
    }

    public function type(string $selector, string $text): void
    {
        $this->send('POST', $this->element($selector) . '/value', ['text' => $text]);
    }

    public function click(string $selector): void
    {
        $element = $this->element($selector);
        // osTicket's toolbar stays at the top and would cover the element
        $this->send('POST', "$this->session/execute/sync", [
            'script' => 'document.querySelector(arguments[0]).scrollIntoView({block: "center"});',
            'args' => [$selector],
        ]);
        $this->send('POST', "$element/click", new \stdClass());
    }

    /**
     * Wait for an alert(), prompt() or confirm() and close it with OK
     *
     * @return string Text of the dialog
     */
    public function acceptDialog(?string $text = null): string
    {
        for ($i = 0; $i < 100 && !is_string($message = $this->request('GET', "$this->session/alert/text")); $i++) {
            usleep(100000);
        }
        Assert::assertIsString($message, 'No dialog');
        if ($text !== null) {
            $this->send('POST', "$this->session/alert/text", ['text' => $text]);
        }
        $this->send('POST', "$this->session/alert/accept", new \stdClass());

        return $message;
    }

    /**
     * Wait until the JavaScript expression is true
     */
    public function waitFor(string $expression): void
    {
        for ($i = 0; $i < 100; $i++) {
            // While the page reloads there is nothing to ask
            $result = $this->request('POST', "$this->session/execute/sync", [
                'script' => "return Boolean($expression);",
                'args' => [],
            ]);
            if ($result === true) {
                return;
            }
            usleep(100000);
        }

        $page = $this->send('GET', "$this->session/source");
        Assert::fail("Not reached: $expression\n" . substr(strip_tags($page), 0, 3000));
    }

    private function element(string $selector): string
    {
        $element = $this->send('POST', "$this->session/element", ['using' => 'css selector', 'value' => $selector]);

        return "$this->session/element/" . reset($element);
    }

    /**
     * @param non-empty-string $method
     * @param array<string, mixed>|\stdClass|null $data
     * @return mixed
     */
    private function send(string $method, string $path, $data = null)
    {
        $result = $this->request($method, $path, $data);
        if (is_array($result) && isset($result['error'])) {
            Assert::fail("$method $path: {$result['error']}: {$result['message']}");
        }

        return $result;
    }

    /**
     * @param non-empty-string $method
     * @param array<string, mixed>|\stdClass|null $data
     * @return mixed
     */
    private function request(string $method, string $path, $data = null)
    {
        $curl = curl_init(self::DRIVER . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        if ($data !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string)json_encode($data));
        }
        $body = curl_exec($curl);
        Assert::assertIsString($body, 'chromedriver: ' . curl_error($curl));

        return json_decode($body, true)['value'] ?? null;
    }
}
