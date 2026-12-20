<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\McpServer;
use AnyMailMcp\UpdateSwap;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * An admin updates a copy of the app with one click from a fake GitHub. A release that does not start, a wrong download
 * and an interrupted update all leave the old version running. Needs no mail server.
 */
final class UpdateFlowTest extends TestCase
{
    private const NEW = '99.0.0';
    private string $tmp;
    private string $app;
    private string $data;
    private LocalServer $github;
    private LocalServer $server;

    protected function setUp(): void
    {
        $this->tmp = (string) realpath(TestEnv::dataDir());
        $this->app = $this->tmp . '/app';
        $this->data = $this->tmp . '/data';
        mkdir($this->app);
        mkdir($this->data, 0700);
        $root = dirname(__DIR__, 2);
        foreach (['src', 'templates', 'assets', 'bin', 'vendor', 'index.php', '.htaccess', 'composer.json'] as $f) {
            self::copy($root . '/' . $f, $this->app . '/' . $f);
        }
        mkdir($this->tmp . '/github');
        file_put_contents($this->tmp . '/github/index.php', '<?php $f = __DIR__ . "/" . basename($_SERVER["REQUEST_URI"]); is_file($f) ? readfile($f) : http_response_code(404);');
        $this->github = new LocalServer($this->data, $this->tmp . '/github');
        TestEnv::install($this->data);
    }

    protected function tearDown(): void
    {
        foreach (['server', 'github'] as $s) {
            if (isset($this->$s)) {
                $this->$s->stop();
            }
        }
        putenv('ANY_MAIL_MCP_DATA');
        UpdateSwap::delete($this->tmp);
    }

    private static function copy(string $from, string $to): void
    {
        if (is_dir($from)) {
            mkdir($to);
            foreach (array_diff(scandir($from), ['.', '..']) as $f) {
                self::copy($from . '/' . $f, $to . '/' . $f);
            }
        } else {
            copy($from, $to);
        }
    }

    /** Publishes a release on the fake GitHub; $change edits the files before they are packed. */
    private function release(?callable $change = null, bool $rightChecksum = true): void
    {
        $dir = $this->tmp . '/release';
        self::copy($this->app, $dir);
        UpdateSwap::delete($dir . '/.update');
        UpdateSwap::delete($dir . '/.update.lock');
        $f = $dir . '/src/McpServer.php';
        file_put_contents($f, str_replace("VERSION = '" . McpServer::VERSION . "'", "VERSION = '" . self::NEW . "'", file_get_contents($f)));
        file_put_contents($dir . '/NEW.md', 'new file');
        if ($change !== null) {
            $change($dir);
        }
        $file = $this->tmp . '/github/any-mail-mcp.zip';
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $p) {
            $zip->addFile((string) $p, 'any-mail-mcp/' . substr((string) $p, strlen($dir) + 1));
        }
        $zip->close();
        file_put_contents($this->tmp . '/github/latest', json_encode(['tag_name' => 'v' . self::NEW, 'body' => "### Added\n- Something **new**",
            'assets' => [['name' => 'any-mail-mcp.zip', 'size' => filesize($file),
                'digest' => 'sha256:' . ($rightChecksum ? hash_file('sha256', $file) : str_repeat('0', 64))]]]));
    }

    /** Starts the copy, pointed at the fake GitHub, and signs in. */
    private function start(): void
    {
        $f = $this->app . '/src/UpdateCheck.php';
        $code = str_replace(["'https://api.github.com/repos/' . self::REPO . '/releases/latest'", "'https://github.com/' . self::REPO . '/releases/download/'"],
            ["'" . $this->github->base . "/latest'", "'" . $this->github->base . "/'"], file_get_contents($f), $n);
        $this->assertSame(2, $n);
        file_put_contents($f, $code);
        file_put_contents($this->app . '/src/Obsolete.php', '<?php');
        // Several workers: the update asks the site itself.
        $this->server = new LocalServer($this->data, $this->app, ['PHP_CLI_SERVER_WORKERS' => '4', 'ANY_MAIL_MCP_NO_UPDATE_CHECK' => '']);
        $this->assertSame(302, $this->server->request('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery'])[0]);
        $this->assertSame(302, $this->post(['action' => 'check'])[0]);
    }

    private function csrf(): string
    {
        preg_match('~name="csrf" value="([a-f0-9]+)"~', $this->server->request('GET', '/admin/updates')[2], $m);
        return $m[1] ?? '';
    }

    private function post(array $form): array
    {
        return $this->server->request('POST', '/admin/updates', ['csrf' => $this->csrf()] + $form);
    }

    private function version(): string
    {
        clearstatcache();
        preg_match("/VERSION = '([^']+)'/", (string) file_get_contents($this->app . '/src/McpServer.php'), $m);
        return $m[1] ?? '';
    }

    private function lastLog(): array
    {
        return (new ActivityLog($this->data))->recent()[0];
    }

    public function testOneClickUpdate(): void
    {
        $this->release();
        file_put_contents($this->app . '/.htaccess', "\n# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler x\n# php -- END cPanel-generated handler, do not edit\n", FILE_APPEND);
        file_put_contents($this->app . '/robots.txt', 'mine');
        $this->start();
        $config = file_get_contents($this->data . '/config.php');

        [, , $html] = $this->server->request('GET', '/admin/updates');
        $this->assertStringContainsString('Update to v' . self::NEW, $html);
        $this->assertStringContainsString('<li>Something new</li>', $html);
        $this->assertSame(400, $this->server->request('POST', '/admin/updates', ['action' => 'install', 'version' => self::NEW])[0], 'no CSRF token');
        $this->assertSame(302, $this->post(['action' => 'install', 'version' => '98.0.0'])[0]);
        $this->assertStringContainsString('Another version is out', $this->server->request('GET', '/admin/updates')[2]);
        $this->assertSame(McpServer::VERSION, $this->version());

        $this->assertSame(302, $this->post(['action' => 'install', 'version' => self::NEW])[0]);
        $this->assertSame(self::NEW, $this->version());
        [$st, , $html] = $this->server->request('GET', '/admin/updates');
        $this->assertSame(200, $st, 'still signed in');
        $this->assertStringContainsString('Version ' . self::NEW . ' is installed.', $html);
        $this->assertStringNotContainsString('cannot call itself', $html, 'the new version was asked');

        $this->assertFileExists($this->app . '/NEW.md');
        $this->assertFileDoesNotExist($this->app . '/src/Obsolete.php');
        $this->assertFileExists($this->app . '/.update/old/src/Obsolete.php', 'backup');
        $this->assertSame('mine', file_get_contents($this->app . '/robots.txt'));
        $this->assertStringContainsString('AddHandler x', file_get_contents($this->app . '/.htaccess'));
        $this->assertSame($config, file_get_contents($this->data . '/config.php'));
        foreach (['plan.json', 'token', 'new', 'release.zip'] as $f) {
            $this->assertFileDoesNotExist($this->app . '/.update/' . $f);
        }
        $log = $this->lastLog();
        $this->assertSame(['update', McpServer::VERSION . ' → ' . self::NEW, null], [$log['tool'], $log['details'], $log['error']]);
    }

    public function testReleaseThatDoesNotStartIsRolledBack(): void
    {
        $this->release(fn (string $dir) => file_put_contents($dir . '/src/App.php', '<?php namespace AnyMailMcp; throw new \RuntimeException("broken");'));
        $this->start();
        $this->assertSame(302, $this->post(['action' => 'install', 'version' => self::NEW])[0]);
        $this->assertSame(McpServer::VERSION, $this->version());
        $this->assertFileExists($this->app . '/src/Obsolete.php');
        $this->assertFileDoesNotExist($this->app . '/NEW.md');
        [$st, , $html] = $this->server->request('GET', '/admin/updates');
        $this->assertSame(200, $st);
        $this->assertStringContainsString('The previous version was restored', $html);
        $this->assertStringContainsString('did not start', $this->lastLog()['error']);
    }

    public function testBadReleasesChangeNothing(): void
    {
        foreach ([
            'checksum differs' => [null, false],
            'does not run on this PHP' => [fn (string $d) => file_put_contents($d . '/src/Page.php', '<?php class {'), true],
            'needs PHP 99.0' => [fn (string $d) => file_put_contents($d . '/composer.json', '{"require":{"php":">=99.0"}}'), true],
            'unsafe path' => [fn (string $d) => mkdir($d . '/data') && file_put_contents($d . '/data/config.php', 'x'), true],
            'src/UpdateSwap.php is missing' => [fn (string $d) => unlink($d . '/src/UpdateSwap.php'), true],
        ] as $message => [$change, $checksum]) {
            UpdateSwap::delete($this->tmp . '/release');
            UpdateSwap::delete($this->tmp . '/github/any-mail-mcp.zip');
            $this->release($change, $checksum);
            isset($this->server) || $this->start();
            $this->post(['action' => 'install', 'version' => self::NEW]);
            $this->assertStringContainsString($message, $this->server->request('GET', '/admin/updates')[2]);
            $this->assertSame(McpServer::VERSION, $this->version());
            $this->assertDirectoryDoesNotExist($this->app . '/.update/old');
        }
    }

    public function testInterruptedUpdateIsUndoneByTheNextRequest(): void
    {
        $this->startWithoutSignIn();
        foreach (['src', 'vendor', 'index.php'] as $f) {
            self::copy($this->app . '/' . $f, $this->app . '/.update/new/' . $f);
        }
        file_put_contents($this->app . '/.update/new/src/App.php', '<?php broken');
        file_put_contents($this->app . '/.update/new/EXTRA.md', 'x');
        UpdateSwap::apply($this->app, ['index.php', 'EXTRA.md', 'src', 'vendor']);
        // The process died between moving vendor/ away and putting the new one in place.
        UpdateSwap::delete($this->app . '/vendor');

        // While the update is still alive (it holds the lock), requests wait for it.
        $lock = fopen($this->app . '/.update.lock', 'c');
        flock($lock, LOCK_EX);
        [$st, $h] = $this->server->request('GET', '/help');
        $this->assertSame([503, '10'], [$st, $h['retry-after'] ?? null]);
        $this->assertFileDoesNotExist($this->app . '/vendor');
        flock($lock, LOCK_UN);

        $this->assertSame(503, $this->server->request('GET', '/help')[0]);
        $this->assertSame(200, $this->server->request('GET', '/help')[0]);
        $this->assertFileExists($this->app . '/vendor/autoload.php');
        $this->assertFileDoesNotExist($this->app . '/EXTRA.md');
        $this->assertFileDoesNotExist($this->app . '/.update/plan.json');
    }

    private function startWithoutSignIn(): void
    {
        mkdir($this->app . '/.update/new', 0755, true);
        $this->server = new LocalServer($this->data, $this->app);
    }
}
