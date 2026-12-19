<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\Approvals;
use AnyMailMcp\Crypto;
use AnyMailMcp\FileStore;
use AnyMailMcp\Tests\Integration\TestEnv;
use PHPUnit\Framework\TestCase;

/** Approvals, the activity log and known recipients are stored encrypted; older plain files still work. */
final class EncryptedStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestEnv::dataDir();
    }

    protected function tearDown(): void
    {
        TestEnv::rmrf($this->dir);
    }

    public function testPersonalDataIsEncryptedAtRest(): void
    {
        (new ActivityLog($this->dir))->add('Claude', 'send_message', 'info@example.test', 'to: boss@example.test · "Secret salary talk"', null, 'u1', 'Ben');
        $id = (new Approvals($this->dir))->add(['user' => 'u1', 'account' => 'info@example.test', 'kind' => 'send',
            'message' => "Subject: Board minutes\r\n\r\nConfidential", 'recipients' => ['boss@example.test']]);

        $activity = (string) file_get_contents($this->dir . '/activity.php');
        $this->assertStringContainsString(Crypto::PREFIX, $activity);
        $this->assertStringNotContainsString('Secret salary', $activity);
        $approval = (string) file_get_contents((glob($this->dir . '/approvals/' . $id . '_*.php') ?: [''])[0]);
        $this->assertStringNotContainsString('Board minutes', $approval);
        $this->assertStringNotContainsString('boss@example.test', $approval);

        $this->assertStringContainsString('Secret salary', (new ActivityLog($this->dir))->recent()[0]['details']);
        $this->assertSame(['boss@example.test'], (new Approvals($this->dir))->get($id)['recipients']);
    }

    public function testOlderPlainFilesAreReadAndEncryptedOnNextWrite(): void
    {
        (new FileStore($this->dir . '/activity.php'))->transaction(function (array &$d): void {
            $d['entries'][] = ['t' => time(), 'user' => 'u1', 'name' => 'Ben', 'app' => 'Claude', 'tool' => 'read_message',
                'account' => 'info@example.test', 'details' => '"Old subject"', 'error' => null];
        });
        $this->assertStringContainsString('Old subject', (string) file_get_contents($this->dir . '/activity.php'));
        $log = new ActivityLog($this->dir);
        $this->assertSame('"Old subject"', $log->recent()[0]['details']);
        $log->add('Claude', 'list_folders', 'info@example.test', '', null, 'u1', 'Ben');
        $this->assertStringNotContainsString('Old subject', (string) file_get_contents($this->dir . '/activity.php'));
        $this->assertCount(2, $log->recent());
    }
}
