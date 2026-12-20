<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterTest extends TestCase
{
    public function testOnlyPathsInsideTheAppAreUnpacked(): void
    {
        $this->assertSame('src/App.php', Updater::safePath('any-mail-mcp/src/App.php'));
        $this->assertSame('src', Updater::safePath('any-mail-mcp/src/'));
        $this->assertSame('', Updater::safePath('any-mail-mcp/'));
        foreach (['src/App.php', '/etc/passwd', 'any-mail-mcp/../x', 'any-mail-mcp/src/../../x', 'any-mail-mcp//etc', 'any-mail-mcp/./x',
            'any-mail-mcp\\..\\x', 'any-mail-mcp/a\\b', 'any-mail-mcp/C:/x', "any-mail-mcp/a\0b", 'any-mail-mcp/data/config.php',
            'any-mail-mcp/.update/plan.json', 'any-mail-mcp/.update.lock', 'any-mail-mcp-data/x'] as $bad) {
            $this->assertNull(Updater::safePath($bad), $bad);
        }
    }
}
