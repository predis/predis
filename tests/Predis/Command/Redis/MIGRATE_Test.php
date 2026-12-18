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

use Predis\Command\PrefixableCommand;

/**
 * @group commands
 * @group realm-key
 */
class MIGRATE_Test extends PredisCommandTestCase
{
    /**
     * {@inheritdoc}
     */
    protected function getExpectedCommand(): string
    {
        return 'Predis\Command\Redis\MIGRATE';
    }

    /**
     * {@inheritdoc}
     */
    protected function getExpectedId(): string
    {
        return 'MIGRATE';
    }

    /**
     * @group disconnected
     */
    public function testFilterArguments(): void
    {
        $arguments = ['127.0.0.1', '6379', 'key', '0', '10'];
        $expected = ['127.0.0.1', '6379', 'key', '0', '10'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSame($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testFilterArgumentsRedis300(): void
    {
        $arguments = ['127.0.0.1', '6379', 'key', '0', '10', 'COPY', 'REPLACE'];
        $expected = ['127.0.0.1', '6379', 'key', '0', '10', 'COPY', 'REPLACE'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSame($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testFilterArgumentsWithOptionsArray(): void
    {
        $arguments = ['127.0.0.1', '6379', 'key', '0', '10', ['COPY' => true, 'REPLACE' => true]];
        $expected = ['127.0.0.1', '6379', 'key', '0', '10', 'COPY', 'REPLACE'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSame($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testParseResponse(): void
    {
        $command = $this->getCommand();

        $this->assertSame('OK', $command->parseResponse('OK'));
    }

    /**
     * @group disconnected
     * @dataProvider prefixKeysProvider
     */
    public function testPrefixKeys(array $actualArguments, array $expectedArguments): void
    {
        /** @var PrefixableCommand $command */
        $command = $this->getCommand();
        $prefix = 'prefix:';

        $command->setArguments($actualArguments);
        $command->prefixKeys($prefix);

        $this->assertSame($expectedArguments, $command->getArguments());
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 2.6.0
     */
    public function testReturnsStatusNOKEYOnNonExistingKey(): void
    {
        $redis = $this->getClient();

        $this->assertEquals('NOKEY', $response = $redis->migrate('169.254.10.10', 16379, 'foo', 15, 1));
        $this->assertInstanceOf('Predis\Response\Status', $response);
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 6.0.0
     */
    public function testReturnsStatusNOKEYOnNonExistingKeyResp3(): void
    {
        $redis = $this->getResp3Client();

        $this->assertEquals('NOKEY', $response = $redis->migrate('169.254.10.10', 16379, 'foo', 15, 1));
        $this->assertInstanceOf('Predis\Response\Status', $response);
    }

    /**
     * @group connected
     * @group ext-relay
     * @requiresRedisVersion >= 2.6.0
     */
    public function testReturnsStatusNOKEYOnNonExistingKeyUsingRelay(): void
    {
        $redis = $this->getClient();

        $this->assertEquals('NOKEY', $redis->migrate('169.254.10.10', 16379, 'foo', 15, 1));
    }

    /**
     * @group connected
     * @requiresRedisVersion >= 2.6.0
     * @group slow
     */
    public function testReturnsErrorOnUnreachableDestination(): void
    {
        $this->expectException('Predis\Response\ServerException');
        $this->expectExceptionMessage('IOERR');

        $redis = $this->getClient();

        $redis->set('foo', 'bar');
        $redis->migrate('169.254.10.10', 16379, 'foo', 15, 1);
    }

    public function prefixKeysProvider(): array
    {
        return [
            'single key' => [
                ['127.0.0.1', '6379', 'key', '0', '10'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10'],
            ],
            'single key with COPY and REPLACE' => [
                ['127.0.0.1', '6379', 'key', '0', '10', 'COPY', 'REPLACE'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'COPY', 'REPLACE'],
            ],
            'single key with options array' => [
                ['127.0.0.1', '6379', 'key', '0', '10', ['copy' => true, 'replace' => true]],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'COPY', 'REPLACE'],
            ],
            'single key with AUTH' => [
                ['127.0.0.1', '6379', 'key', '0', '10', 'AUTH', 'secret'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'AUTH', 'secret'],
            ],
            'single key with AUTH password "KEYS"' => [
                ['127.0.0.1', '6379', 'key', '0', '10', 'AUTH', 'KEYS'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'AUTH', 'KEYS'],
            ],
            'single key named "KEYS"' => [
                ['127.0.0.1', '6379', 'KEYS', '0', '10'],
                ['127.0.0.1', '6379', 'prefix:KEYS', '0', '10'],
            ],
            'KEYS option' => [
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option in lowercase' => [
                ['127.0.0.1', '6379', '', '0', '10', 'keys', 'key1'],
                ['127.0.0.1', '6379', '', '0', '10', 'keys', 'prefix:key1'],
            ],
            'KEYS option with COPY and REPLACE' => [
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'REPLACE', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'REPLACE', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option with AUTH' => [
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'secret', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'secret', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option with AUTH2' => [
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'AUTH2', 'user', 'secret', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'AUTH2', 'user', 'secret', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option with AUTH password "KEYS"' => [
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'KEYS', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'KEYS', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option with AUTH2 username and password "KEYS"' => [
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH2', 'KEYS', 'KEYS', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH2', 'KEYS', 'KEYS', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            'KEYS option with a key named "KEYS"' => [
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'KEYS', 'key1'],
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'prefix:KEYS', 'prefix:key1'],
            ],
        ];
    }
}
