<?php

/*
 * This file is part of the Predis package.
 *
 * (c) 2009-2020 Daniele Alessandri
 * (c) 2021-2026 Till Krüss
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Predis\Command\Redis;

use Predis\Command\Argument\Search\SchemaFields\TextField;
use Predis\Response\ServerException;

class ACL_Test extends PredisCommandTestCase
{
    /**
     * {@inheritDoc}
     */
    protected function getExpectedCommand(): string
    {
        return ACL::class;
    }

    /**
     * {@inheritDoc}
     */
    protected function getExpectedId(): string
    {
        return 'ACL';
    }

    /**
     * @group disconnected
     */
    public function testSetUserFilterArguments(): void
    {
        $arguments = ['SETUSER', 'username', 'rule1', 'rule2'];
        $expected = ['SETUSER', 'username', 'rule1', 'rule2'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSameValues($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testDryRunFilterArguments(): void
    {
        $arguments = ['DRYRUN', 'username', 'command', 'arg1', 'arg2'];
        $expected = ['DRYRUN', 'username', 'command', 'arg1', 'arg2'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSameValues($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testGetUserFilterArguments(): void
    {
        $arguments = ['GETUSER', 'username'];
        $expected = ['GETUSER', 'username'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSameValues($expected, $command->getArguments());
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.0.0
     */
    public function testSetUserCreatesACLUser(): void
    {
        $redis = $this->getClient();

        $this->assertEquals('OK', $redis->acl->setUser('Test'));
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.0.0
     */
    public function testSetUserResp3(): void
    {
        $redis = $this->getResp3Client();

        $this->assertEquals('OK', $redis->acl->setUser('Test'));
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 7.0.0
     */
    public function testDryRunSimulateExecutionOfGivenCommandByUser(): void
    {
        $redis = $this->getClient();

        $this->assertEquals('OK', $redis->acl->setUser('Test', '+SET', '~*'));
        $this->assertEquals(
            'OK',
            $redis->acl->dryRun('Test', 'SET', 'foo', 'bar')
        );
        $this->assertEquals(
            "User Test has no permissions to run the 'get' command",
            $redis->acl->dryRun('Test', 'GET', 'foo')
        );
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 7.0.0
     */
    public function testDryRunResp3(): void
    {
        $redis = $this->getResp3Client();

        $this->assertEquals('OK', $redis->acl->setUser('Test', '+SET', '~*'));
        $this->assertEquals(
            'OK',
            $redis->acl->dryRun('Test', 'SET', 'foo', 'bar')
        );
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.0.0
     */
    public function testGetUserReturnsUserDefinedRules(): void
    {
        $redis = $this->getClient();

        $this->assertEquals(
            'OK',
            $redis->acl->setUser(
                'alan',
                'allkeys',
                '+@string',
                '+@set',
                '-SADD',
                '>alanpassword'
            )
        );

        foreach (['flags', 'passwords', 'commands', 'keys', 'channels'] as $key) {
            $this->assertContains($key, $redis->acl->getUser('alan'));
        }
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 7.9.0
     */
    public function testModuleCategoriesAppearsInListOfAllCategories(): void
    {
        $redis = $this->getClient();
        $allCategories = $redis->acl->cat();

        foreach (['bloom', 'cuckoo', 'cms', 'topk', 'tdigest', 'search', 'timeseries', 'json'] as $category) {
            $this->assertContains($category, $allCategories);
        }
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @return void
     * @requiresRedisVersion >= 7.9.0
     */
    public function testSetModuleCommandPrivileges(): void
    {
        $this->assertModuleCommandsRequirePrivileges([
            'search' => ['+ft.create', '+ft.search'],
            'json' => ['+json.set'],
            'bloom' => ['+bf.add'],
            'timeseries' => ['+ts.add'],
        ]);
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @return void
     * @requiresRedisVersion >= 7.9.0
     */
    public function testSetModuleCategoryPrivileges(): void
    {
        $this->assertModuleCommandsRequirePrivileges([
            'search' => ['+@search'],
            'json' => ['+@json'],
            'bloom' => ['+@bloom'],
            'timeseries' => ['+@timeseries'],
        ]);
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.0.0
     */
    public function testGetUserResp3(): void
    {
        $redis = $this->getResp3Client();

        $this->assertEquals(
            'OK',
            $redis->acl->setUser(
                'alan',
                'allkeys',
                '+@string',
                '+@set',
                '-SADD',
                '>alanpassword'
            )
        );

        foreach (['flags', 'passwords', 'commands', 'keys', 'channels'] as $key) {
            $this->assertArrayHasKey($key, $redis->acl->getUser('alan'));
        }
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.0.0
     */
    public function testSetUserThrowsExceptionOnIncorrectRuleProvided(): void
    {
        $redis = $this->getClient();

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage("ERR Error in ACL SETUSER modifier 'foobar'");

        $redis->acl->setUser('Test', 'foobar');
    }

    /**
     * Checks that a user without permissions can't run a command of each
     * module, and can once the module's rules are granted.
     *
     * @param array<string, string[]> $rules ACL rules to grant, by module
     */
    private function assertModuleCommandsRequirePrivileges(array $rules): void
    {
        $admin = $this->getClient();

        $this->assertEquals('OK', $admin->acl->setUser('testUser', 'reset', 'nopass', 'on', 'allkeys'));

        try {
            $redis = $this->getClient(false);
            $this->assertEquals('OK', $redis->auth('testUser', ''));

            $this->assertCommandDenied('ft.create', static function () use ($redis): void {
                $redis->ftcreate('index', [new TextField('foo')]);
            });
            $this->assertEquals('OK', $admin->acl->setUser('testUser', ...$rules['search']));
            $this->assertEquals('OK', $redis->ftcreate('index', [new TextField('foo')]));
            $this->assertSame([0], $redis->ftsearch('index', '*'));

            $this->assertCommandDenied('json.set', static function () use ($redis): void {
                $redis->jsonset('json', '$', '{"key":"value"}');
            });
            $this->assertEquals('OK', $admin->acl->setUser('testUser', ...$rules['json']));
            $this->assertEquals('OK', $redis->jsonset('json', '$', '{"key":"value"}'));

            $this->assertCommandDenied('bf.add', static function () use ($redis): void {
                $redis->bfadd('bloom', 'value');
            });
            $this->assertEquals('OK', $admin->acl->setUser('testUser', ...$rules['bloom']));
            $this->assertEquals(1, $redis->bfadd('bloom', 'value'));

            $this->assertCommandDenied('ts.add', static function () use ($redis): void {
                $redis->tsadd('timeseries', 1000, 0.01);
            });
            $this->assertEquals('OK', $admin->acl->setUser('testUser', ...$rules['timeseries']));
            $this->assertEquals(1000, $redis->tsadd('timeseries', 1000, 0.01));
        } finally {
            $admin->acl->delUser('testUser');
        }
    }

    private function assertCommandDenied(string $command, callable $callback): void
    {
        try {
            $callback();
        } catch (ServerException $exception) {
            $this->assertStringContainsStringIgnoringCase(
                "no permissions to run the '{$command}' command",
                $exception->getMessage()
            );

            return;
        }

        $this->fail("Expected the '{$command}' command to be denied");
    }
}
