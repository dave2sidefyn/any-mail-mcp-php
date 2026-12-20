<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Config;
use AnyMailMcp\Tests\Integration\TestEnv;
use AnyMailMcp\UserError;
use AnyMailMcp\Users;
use PHPUnit\Framework\TestCase;

/** Ids are random hex; one of digits only becomes an integer array key in PHP and must work like any other. */
final class UsersTest extends TestCase
{
    private const ID = '377724430608';
    private const MAILBOX = 'alice@example.test';
    private string $dataDir;

    protected function setUp(): void
    {
        $this->dataDir = TestEnv::dataDir();
    }

    protected function tearDown(): void
    {
        TestEnv::rmrf($this->dataDir);
    }

    public function testDigitOnlyIdWorks(): void
    {
        $cfg = TestEnv::install($this->dataDir);
        $cfg->set('users', [self::ID => ['name' => 'Owner', 'login' => 'owner@example.test', 'role' => 'admin',
            'password_hash' => password_hash('a long password', PASSWORD_DEFAULT), 'mailboxes' => [self::MAILBOX]]]);
        $users = new Users($cfg);

        $this->assertSame(self::ID, $users->idByLogin('owner@example.test'));
        $this->assertSame(self::ID, $users->verify('owner@example.test', 'a long password'));
        $this->assertSame(self::ID, $users->idByInvite($users->newInvite(self::ID)));
        $this->assertSame([self::ID], $users->usersOf(self::MAILBOX));
        $users->setOwners(self::MAILBOX, [self::ID]);
        $this->assertTrue($users->owns(self::ID, self::MAILBOX));
        $users->setMailboxUsers(self::MAILBOX, $users->usersOf(self::MAILBOX), [self::ID => 'read']);
        $this->assertSame('read', Users::levelOf($users->get(self::ID), self::MAILBOX));

        $this->assertTrue($users->isLastAdmin(self::ID));
        $this->expectException(UserError::class);
        $users->remove(self::ID);
    }
}
