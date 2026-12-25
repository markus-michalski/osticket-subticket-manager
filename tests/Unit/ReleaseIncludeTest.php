<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The release package: .releaseinclude lists its files one by one, plugin.php
 * describes it to osTicket
 *
 * @coversNothing
 */
class ReleaseIncludeTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    /**
     * @return array<int, string>
     */
    private function listed(): array
    {
        $lines = file(self::ROOT . '.releaseinclude', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_values(array_filter($lines, function (string $line): bool {
            return $line[0] !== '#';
        }));
    }

    public function testEveryListedFileExists(): void
    {
        foreach ($this->listed() as $path) {
            // vendor/ is built for the release
            if (strpos($path, 'vendor/') !== 0) {
                $this->assertFileExists(self::ROOT . $path);
            }
        }
    }

    public function testTheAutoloaderIsListed(): void
    {
        $this->assertContains('vendor/autoload.php', $this->listed());
        $this->assertContains('vendor/composer/', $this->listed());
    }

    public function testThePluginRequiresOsTicket118(): void
    {
        $this->assertSame('1.18', (include self::ROOT . 'plugin.php')['ost_version']);
    }

    public function testEveryFileOfThePluginIsListed(): void
    {
        $files = glob(self::ROOT . '*.php') ?: [];
        foreach (['src', 'ajax', 'js', 'scp-files'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . $directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                $files[] = (string)$file;
            }
        }
        $files = array_map(function (string $file): string {
            return substr($file, strlen(self::ROOT));
        }, $files);

        $this->assertSame([], array_values(array_diff($files, $this->listed())));
    }
}
