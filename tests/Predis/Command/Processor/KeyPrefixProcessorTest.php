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

namespace Predis\Command\Processor;

use PHPUnit\Framework\MockObject\MockObject;
use Predis\ClientException;
use Predis\Command\Argument\Geospatial\ByRadius;
use Predis\Command\Argument\Geospatial\FromMember;
use Predis\Command\CommandInterface;
use Predis\Command\PrefixableCommandInterface;
use Predis\Command\RawCommand;
use Predis\Command\RedisFactory;
use PredisTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use stdClass;

class KeyPrefixProcessorTest extends PredisTestCase
{
    /** @var RedisFactory */
    private $commandsFactory;

    public function setUp(): void
    {
        $this->commandsFactory = new RedisFactory();
    }

    /**
     * @group disconnected
     */
    public function testConstructorWithPrefix(): void
    {
        $prefix = 'prefix:';
        $processor = new KeyPrefixProcessor($prefix);

        $this->assertInstanceOf('Predis\Command\Processor\ProcessorInterface', $processor);
        $this->assertEquals($prefix, $processor->getPrefix());
    }

    /**
     * @group disconnected
     */
    public function testChangePrefix(): void
    {
        $prefix1 = 'prefix:';
        $prefix2 = 'prefix:new:';

        $processor = new KeyPrefixProcessor($prefix1);
        $this->assertEquals($prefix1, $processor->getPrefix());

        $processor->setPrefix($prefix2);
        $this->assertEquals($prefix2, $processor->getPrefix());
    }

    /**
     * @group disconnected
     */
    public function testProcessPrefixableCommandInterface(): void
    {
        $prefix = 'prefix:';

        /** @var CommandInterface|MockObject */
        $command = $this->getMockBuilder('Predis\Command\PrefixableCommandInterface')->getMock();
        $command
            ->expects($this->never())
            ->method('getId');
        $command
            ->expects($this->once())
            ->method('prefixKeys')
            ->with($prefix);

        $processor = new KeyPrefixProcessor($prefix);

        $processor->process($command);
    }

    /**
     * @group disconnected
     */
    public function testSkipNotPrefixableCommands(): void
    {
        /** @var CommandInterface|MockObject */
        $command = $this->getMockBuilder('Predis\Command\CommandInterface')->getMock();
        $command->expects($this->once())
            ->method('getId')
            ->willReturn('unknown');
        $command
            ->expects($this->never())
            ->method('getArguments');

        $processor = new KeyPrefixProcessor('prefix');

        $processor->process($command);
    }

    /**
     * @group disconnected
     */
    public function testInstanceCanBeCastedToString(): void
    {
        $prefix = 'prefix:';
        $processor = new KeyPrefixProcessor($prefix);

        $this->assertEquals($prefix, (string) $processor);
    }

    /**
     * @group disconnected
     */
    public function testCanDefineNewCommandHandlers(): void
    {
        $command = $this->getCommandInstance('NEWCMD', ['key', 'value']);

        $callable = $this->getMockBuilder('stdClass')
            ->addMethods(['__invoke'])
            ->getMock();
        $callable
            ->expects($this->once())
            ->method('__invoke')
            ->with($command, 'prefix:')
            ->willReturnCallback(static function ($command, $prefix): void {
                $command->setRawArguments(['prefix:key', 'value']);
            });

        $processor = new KeyPrefixProcessor('prefix:');
        $processor->setCommandHandler('NEWCMD', $callable);
        $processor->process($command);

        $this->assertSame(['prefix:key', 'value'], $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testCanOverrideExistingCommandHandlers(): void
    {
        $command = $this->getCommandInstance('SET', ['key', 'value']);

        $callable = $this->getMockBuilder('stdClass')
            ->addMethods(['__invoke'])
            ->getMock();
        $callable
            ->expects($this->once())
            ->method('__invoke')
            ->with($command, 'prefix:')
            ->willReturnCallback(static function ($command, $prefix): void {
                $command->setRawArguments(['prefix:key', 'value']);
            });

        $processor = new KeyPrefixProcessor('prefix:');
        $processor->setCommandHandler('SET', $callable);
        $processor->process($command);

        $this->assertSame(['prefix:key', 'value'], $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testCanUndefineCommandHandlers(): void
    {
        $command = $this->getCommandInstance('SET', ['key', 'value']);

        $processor = new KeyPrefixProcessor('prefix:');
        $processor->setCommandHandler('SET', null);
        $processor->process($command);

        $this->assertSame(['key', 'value'], $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testCannotDefineCommandHandlerWithInvalidType(): void
    {
        $this->expectException('InvalidArgumentException');
        $this->expectExceptionMessage('Callback must be a valid callable object or NULL');

        $processor = new KeyPrefixProcessor('prefix:');
        $processor->setCommandHandler('NEWCMD', new stdClass());
    }

    /**
     * @group disconnected
     * @dataProvider commandArgumentsDataProvider
     *
     * @param  string          $commandID
     * @param  array           $arguments
     * @param  array           $expected
     * @throws ClientException
     */
    public function testApplyPrefixToCommand($commandID, array $arguments, array $expected): void
    {
        $processor = new KeyPrefixProcessor('prefix:');
        $command = $this->commandsFactory->create($commandID, $arguments);

        $processor->process($command);

        $this->assertSame($expected, $command->getArguments());
    }

    /**
     * Every command that takes keys must implement PrefixableCommandInterface,
     * otherwise its keys silently bypass the `prefix` option.
     *
     * @group disconnected
     */
    public function testCommandsWithKeysArePrefixable(): void
    {
        $keyless = [
            'ACL', 'AUTH', 'BGREWRITEAOF', 'BGSAVE', 'CLIENT', 'COMMAND',
            'CONFIG', 'DBSIZE', 'DISCARD', 'ECHO', 'EXEC', 'FAILOVER', 'FLUSHALL',
            'FLUSHDB', 'FUNCTION', 'HOTKEYS', 'INFO', 'LASTSAVE', 'MONITOR', 'MULTI',
            'PING', 'QUIT', 'RANDOMKEY', 'SAVE', 'SCAN', 'SCRIPT', 'SELECT',
            'SENTINEL', 'SHUTDOWN', 'SLAVEOF', 'SLOWLOG', 'TIME', 'UNWATCH', 'WAITAOF',
            'FT.CONFIG', 'FT._LIST',
            'TS.MGET', 'TS.MRANGE', 'TS.MREVRANGE', 'TS.QUERYINDEX', 'TS.QUERYLABELS',
        ];

        $directory = realpath(__DIR__ . '/../../../../src/Command/Redis');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        $missing = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Predis\\Command\\Redis\\' . str_replace(
                [DIRECTORY_SEPARATOR, '.php'],
                ['\\', ''],
                substr($file->getPathname(), strlen($directory) + 1)
            );

            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->implementsInterface(CommandInterface::class)) {
                continue;
            }

            $command = $reflection->newInstanceWithoutConstructor();

            if (!$command instanceof PrefixableCommandInterface && !in_array($command->getId(), $keyless, true)) {
                $missing[] = $command->getId();
            }
        }

        sort($missing);

        $this->assertSame([], $missing, 'Commands that take keys must implement PrefixableCommandInterface');
    }

    // ******************************************************************** //
    // ---- HELPER METHODS ------------------------------------------------ //
    // ******************************************************************** //

    /**
     * Returns a command instance by ID populated with the specified arguments.
     *
     * @param string $commandID ID of the Redis command
     * @param array  $arguments List of arguments for the command
     *
     * @return CommandInterface
     */
    public function getCommandInstance(string $commandID, array $arguments): CommandInterface
    {
        $command = new RawCommand($commandID);
        $command->setRawArguments($arguments);

        return $command;
    }

    /**
     * Data provider for key prefixing test.
     *
     * @return array
     */
    public function commandArgumentsDataProvider(): array
    {
        return [
            /* ---------------- Redis 1.2 ---------------- */
            ['EXISTS',
                ['key'],
                ['prefix:key'],
            ],
            ['DEL',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['DELEX',
                ['key1', 'IFEQ', 'value'],
                ['prefix:key1', 'IFEQ', 'value'],
            ],
            ['DIGEST',
                ['key1'],
                ['prefix:key1'],
            ],
            ['TYPE',
                ['key'],
                ['prefix:key'],
            ],
            ['KEYS',
                ['pattern'],
                ['prefix:pattern'],
            ],
            ['RENAME',
                ['key', 'newkey'],
                ['prefix:key', 'prefix:newkey'],
            ],
            ['RENAMENX',
                ['key', 'newkey'],
                ['prefix:key', 'prefix:newkey'],
            ],
            ['EXPIRE',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['EXPIREAT',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['TTL',
                ['key', 10],
                ['prefix:key', 10],
            ],
            ['MOVE',
                ['key', 'db'],
                ['prefix:key', 'db'],
            ],
            ['SORT',
                ['key', ['by' => 'by_key_*', 'get' => ['object_*', '#'], 'limit' => [1, 4], 'sort' => 'asc', 'alpha' => true, 'store' => 'destination_key']],
                ['prefix:key', 'BY', 'prefix:by_key_*', 'GET', 'prefix:object_*', 'GET', '#', 'LIMIT', 1, 4, 'ASC', 'ALPHA', 'STORE', 'prefix:destination_key'],
            ],
            ['DUMP',
                ['key'],
                ['prefix:key'],
            ],
            ['RESTORE',
                ['key', 0, "\x00\xC0\n\x06\x00\xF8r?\xC5\xFB\xFB_("],
                ['prefix:key', 0, "\x00\xC0\n\x06\x00\xF8r?\xC5\xFB\xFB_("],
            ],
            ['SET',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['SET',
                ['key', 'value', 'EX', 10, 'NX'],
                ['prefix:key', 'value', 'EX', 10, 'NX'],
            ],
            ['SETNX',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['MSET',
                ['foo', 'bar', 'hoge', 'piyo'],
                ['prefix:foo', 'bar', 'prefix:hoge', 'piyo'],
            ],
            ['MSETEX',
                [['key' => 'value', 'key1' => 'value', 'key2' => 'value'], 'NX', 'EX', 10],
                [3, 'prefix:key', 'value', 'prefix:key1', 'value', 'prefix:key2', 'value', 'NX', 'EX', 10],
            ],
            ['MSETNX',
                ['foo', 'bar', 'hoge', 'piyo'],
                ['prefix:foo', 'bar', 'prefix:hoge', 'piyo'],
            ],
            ['GET',
                ['key'],
                ['prefix:key'],
            ],
            ['MGET',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['GETSET',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['INCR',
                ['key'],
                ['prefix:key'],
            ],
            ['INCRBY',
                ['key', 5],
                ['prefix:key', 5],
            ],
            ['DECR',
                ['key'],
                ['prefix:key'],
            ],
            ['DECRBY',
                ['key', 5],
                ['prefix:key', 5],
            ],
            ['RPUSH',
                ['key', 'value1', 'value2', 'value3'],
                ['prefix:key', 'value1', 'value2', 'value3'],
            ],
            ['LPUSH',
                ['key', 'value1', 'value2', 'value3'],
                ['prefix:key', 'value1', 'value2', 'value3'],
            ],
            ['LLEN',
                ['key'],
                ['prefix:key'],
            ],
            ['LRANGE',
                ['key', 0, -1],
                ['prefix:key', 0, -1],
            ],
            ['LTRIM',
                ['key', 0, 1],
                ['prefix:key', 0, 1],
            ],
            ['LINDEX',
                ['key', 1],
                ['prefix:key', 1],
            ],
            ['LSET',
                ['key', 0, 'value'],
                ['prefix:key', 0, 'value'],
            ],
            ['LREM',
                ['key', 0, 'value'],
                ['prefix:key', 0, 'value'],
            ],
            ['LPOP',
                ['key'],
                ['prefix:key'],
            ],
            ['RPOP',
                ['key'],
                ['prefix:key'],
            ],
            ['RPOPLPUSH',
                ['key:source', 'key:destination'],
                ['prefix:key:source', 'prefix:key:destination'],
            ],
            ['SADD',
                ['key', 'member1', 'member2', 'member3'],
                ['prefix:key', 'member1', 'member2', 'member3'],
            ],
            ['SREM',
                ['key', 'member1', 'member2', 'member3'],
                ['prefix:key', 'member1', 'member2', 'member3'],
            ],
            ['SPOP',
                ['key'],
                ['prefix:key'],
            ],
            ['SMOVE',
                ['key:source', 'key:destination', 'member'],
                ['prefix:key:source', 'prefix:key:destination', 'member'],
            ],
            ['SCARD',
                ['key'],
                ['prefix:key'],
            ],
            ['SISMEMBER',
                ['key', 'member'],
                ['prefix:key', 'member'],
            ],
            ['SINTER',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['SINTERSTORE',
                ['key:destination', 'key1', 'key2'],
                ['prefix:key:destination', 'prefix:key1', 'prefix:key2'],
            ],
            ['SUNION',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['SUNIONSTORE',
                ['key:destination', 'key1', 'key2'],
                ['prefix:key:destination', 'prefix:key1', 'prefix:key2'],
            ],
            ['SDIFF',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['SDIFFSTORE',
                ['key:destination', 'key1', 'key2'],
                ['prefix:key:destination', 'prefix:key1', 'prefix:key2'],
            ],
            ['SMEMBERS',
                ['key'],
                ['prefix:key'],
            ],
            ['SMISMEMBER',
                ['key', 'member1', 'member2', 'member3'],
                ['prefix:key', 'member1', 'member2', 'member3'],
            ],
            ['SRANDMEMBER',
                ['key', 1],
                ['prefix:key', 1],
            ],
            ['ZADD',
                ['key', 'score1', 'member1', 'score2', 'member2'],
                ['prefix:key', 'score1', 'member1', 'score2', 'member2'],
            ],
            ['ZINCRBY',
                ['key', 1.0, 'member'],
                ['prefix:key', 1.0, 'member'],
            ],
            ['ZRANDMEMBER',
                ['key', 10],
                ['prefix:key', 10],
            ],
            ['ZREM',
                ['key', 'member1', 'member2', 'member3'],
                ['prefix:key', 'member1', 'member2', 'member3'],
            ],
            ['ZRANGE',
                ['key', 0, 100, 'WITHSCORES'],
                ['prefix:key', 0, 100, 'WITHSCORES'],
            ],
            ['ZREVRANGE',
                ['key', 0, 100, 'WITHSCORES'],
                ['prefix:key', 0, 100, 'WITHSCORES'],
            ],
            ['ZRANGEBYSCORE',
                ['key', 0, 100, 'LIMIT', 0, 100, 'WITHSCORES'],
                ['prefix:key', 0, 100, 'LIMIT', 0, 100, 'WITHSCORES'],
            ],
            ['ZCARD',
                ['key'],
                ['prefix:key'],
            ],
            ['ZSCORE',
                ['key', 'member'],
                ['prefix:key', 'member'],
            ],
            ['ZMSCORE',
                ['key', 'member1', 'member2'],
                ['prefix:key', 'member1', 'member2'],
            ],
            ['ZREMRANGEBYSCORE',
                ['key', 0, 10],
                ['prefix:key', 0, 10],
            ],
            /* ---------------- Redis 2.0 ---------------- */
            ['SETEX',
                ['key', 10, 'value'],
                ['prefix:key', 10, 'value'],
            ],
            ['APPEND',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['SUBSTR',
                ['key', 5, 10],
                ['prefix:key', 5, 10],
            ],
            ['BLPOP',
                ['key1', 'key2', 'key3', 10],
                ['prefix:key1', 'prefix:key2', 'prefix:key3', 10],
            ],
            ['BRPOP',
                ['key1', 'key2', 'key3', 10],
                ['prefix:key1', 'prefix:key2', 'prefix:key3', 10],
            ],
            ['ZUNIONSTORE',
                ['key:destination', ['key1', 'key2']],
                ['prefix:key:destination', 2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZINTERSTORE',
                ['key:destination', ['key1', 'key2']],
                ['prefix:key:destination', 2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZCOUNT',
                ['key', 0, 10],
                ['prefix:key', 0, 10],
            ],
            ['ZRANK',
                ['key', 'member'],
                ['prefix:key', 'member'],
            ],
            ['ZREVRANK',
                ['key', 'member'],
                ['prefix:key', 'member'],
            ],
            ['ZREMRANGEBYRANK',
                ['key', 0, 10],
                ['prefix:key', 0, 10],
            ],
            ['HSET',
                ['key', 'field', 'value'],
                ['prefix:key', 'field', 'value'],
            ],
            ['HSETNX',
                ['key', 'field', 'value'],
                ['prefix:key', 'field', 'value'],
            ],
            ['HMSET',
                ['key', 'field1', 'value1', 'field2', 'value2'],
                ['prefix:key', 'field1', 'value1', 'field2', 'value2'],
            ],
            ['HINCRBY',
                ['key', 'field', 10],
                ['prefix:key', 'field', 10],
            ],
            ['HGET',
                ['key', 'field'],
                ['prefix:key', 'field'],
            ],
            ['HMGET',
                ['key', 'field1', 'field2', 'field3'],
                ['prefix:key', 'field1', 'field2', 'field3'],
            ],
            ['HDEL',
                ['key', 'field1', 'field2', 'field3'],
                ['prefix:key', 'field1', 'field2', 'field3'],
            ],
            ['HEXISTS',
                ['key', 'field'],
                ['prefix:key', 'field'],
            ],
            ['HLEN',
                ['key'],
                ['prefix:key'],
            ],
            ['HKEYS',
                ['key'],
                ['prefix:key'],
            ],
            ['HVALS',
                ['key'],
                ['prefix:key'],
            ],
            ['HGETALL',
                ['key'],
                ['prefix:key'],
            ],
            ['SUBSCRIBE',
                ['channel:foo', 'channel:hoge'],
                ['prefix:channel:foo', 'prefix:channel:hoge'],
            ],
            ['UNSUBSCRIBE',
                ['channel:foo', 'channel:hoge'],
                ['prefix:channel:foo', 'prefix:channel:hoge'],
            ],
            ['PSUBSCRIBE',
                ['channel:foo:*', 'channel:hoge:*'],
                ['prefix:channel:foo:*', 'prefix:channel:hoge:*'],
            ],
            ['PUNSUBSCRIBE',
                ['channel:foo:*', 'channel:hoge:*'],
                ['prefix:channel:foo:*', 'prefix:channel:hoge:*'],
            ],
            ['PUBLISH',
                ['channel', 'message'],
                ['prefix:channel', 'message'],
            ],
            /* ---------------- Redis 2.2 ---------------- */
            ['PERSIST',
                ['key'],
                ['prefix:key'],
            ],
            ['STRLEN',
                ['key'],
                ['prefix:key'],
            ],
            ['SETRANGE',
                ['key', 5, 'string'],
                ['prefix:key', 5, 'string'],
            ],
            ['GETRANGE',
                ['key', 5, 10],
                ['prefix:key', 5, 10],
            ],
            ['SETBIT',
                ['key', 7, 1],
                ['prefix:key', 7, 1],
            ],
            ['GETBIT',
                ['key', 100],
                ['prefix:key', 100],
            ],
            ['RPUSHX',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['LPUSHX',
                ['key', 'value'],
                ['prefix:key', 'value'],
            ],
            ['LINSERT',
                ['key', 'before', 'value1', 'value2'],
                ['prefix:key', 'before', 'value1', 'value2'],
            ],
            ['BRPOPLPUSH',
                ['key:source', 'key:destination', 10],
                ['prefix:key:source', 'prefix:key:destination', 10],
            ],
            ['ZREVRANGEBYSCORE',
                ['key', 0, 100, 'LIMIT', 0, 100, 'WITHSCORES'],
                ['prefix:key', 0, 100, 'LIMIT', 0, 100, 'WITHSCORES'],
            ],
            ['WATCH',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            ['OBJECT',
                ['ENCODING', 'key'],
                ['ENCODING', 'prefix:key'],
            ],
            /* ---------------- Redis 2.6 ---------------- */
            ['PTTL',
                ['key', 10],
                ['prefix:key', 10],
            ],
            ['PEXPIRE',
                ['key', 1500],
                ['prefix:key', 1500],
            ],
            ['PEXPIREAT',
                ['key', 1555555555005],
                ['prefix:key', 1555555555005],
            ],
            ['PSETEX',
                ['key', 1500, 'value'],
                ['prefix:key', 1500, 'value'],
            ],
            ['INCRBYFLOAT',
                ['key', 10.5],
                ['prefix:key', 10.5],
            ],
            ['BITOP',
                ['AND', 'key:dst', 'key:01', 'key:02'],
                ['AND', 'prefix:key:dst', 'prefix:key:01', 'prefix:key:02'],
            ],
            ['BITCOUNT',
                ['key', 0, 10],
                ['prefix:key', 0, 10],
            ],
            ['HINCRBYFLOAT',
                ['key', 'field', 10.5],
                ['prefix:key', 'field', 10.5],
            ],
            ['EVAL',
                ['return {KEYS[1],KEYS[2],ARGV[1],ARGV[2]}', 2, 'foo', 'hoge', 'bar', 'piyo'],
                ['return {KEYS[1],KEYS[2],ARGV[1],ARGV[2]}', 2, 'prefix:foo', 'prefix:hoge', 'bar', 'piyo'],
            ],
            ['EVALSHA',
                ['a42059b356c875f0717db19a51f6aaca9ae659ea', 2, 'foo', 'hoge', 'bar', 'piyo'],
                ['a42059b356c875f0717db19a51f6aaca9ae659ea', 2, 'prefix:foo', 'prefix:hoge', 'bar', 'piyo'],
            ],
            ['BITPOS',
                ['key', 0],
                ['prefix:key', 0],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', 'key', '0', '10'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10'],
            ],
            /* ---------------- Redis 2.8 ---------------- */
            ['SSCAN',
                ['key', '0', 'MATCH', 'member:*', 'COUNT', 10],
                ['prefix:key', '0', 'MATCH', 'member:*', 'COUNT', 10],
            ],
            ['ZSCAN',
                ['key', '0', 'MATCH', 'member:*', 'COUNT', 10],
                ['prefix:key', '0', 'MATCH', 'member:*', 'COUNT', 10],
            ],
            ['HSCAN',
                ['key', '0', 'MATCH', 'field:*', 'COUNT', 10],
                ['prefix:key', '0', 'MATCH', 'field:*', 'COUNT', 10],
            ],
            ['PFADD',
                ['key', 'a', 'b', 'c'],
                ['prefix:key', 'a', 'b', 'c'],
            ],
            ['PFCOUNT',
                ['key:1', 'key:2', 'key:3'],
                ['prefix:key:1', 'prefix:key:2', 'prefix:key:3'],
            ],
            ['PFMERGE',
                ['key:1', 'key:2', 'key:3'],
                ['prefix:key:1', 'prefix:key:2', 'prefix:key:3'],
            ],
            ['ZLEXCOUNT',
                ['key', '-', '+'],
                ['prefix:key', '-', '+'],
            ],
            ['ZRANGEBYLEX',
                ['key', '-', '+', 'LIMIT', '0', '10'],
                ['prefix:key', '-', '+', 'LIMIT', '0', '10'],
            ],
            ['ZREMRANGEBYLEX',
                ['key', '-', '+'],
                ['prefix:key', '-', '+'],
            ],
            ['ZREVRANGEBYLEX',
                ['key', '+', '-', 'LIMIT', '0', '10'],
                ['prefix:key', '+', '-', 'LIMIT', '0', '10'],
            ],
            ['PUBSUB',
                ['CHANNELS', 'news:*'],
                ['CHANNELS', 'prefix:news:*'],
            ],
            ['PUBSUB',
                ['NUMSUB', 'ch1', 'ch2'],
                ['NUMSUB', 'prefix:ch1', 'prefix:ch2'],
            ],
            /* ---------------- Redis 3.0 ---------------- */
            ['CLUSTER',
                ['KEYSLOT', 'key'],
                ['KEYSLOT', 'prefix:key'],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', 'key', '0', '10', 'COPY', 'REPLACE'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'COPY', 'REPLACE'],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'REPLACE', 'AUTH2', 'user', 'secret', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'COPY', 'REPLACE', 'AUTH2', 'user', 'secret', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'KEYS', 'KEYS', 'key1', 'key2'],
                ['127.0.0.1', '6379', '', '0', '10', 'AUTH', 'KEYS', 'KEYS', 'prefix:key1', 'prefix:key2'],
            ],
            ['MIGRATE',
                ['127.0.0.1', '6379', 'key', '0', '10', 'AUTH', 'KEYS'],
                ['127.0.0.1', '6379', 'prefix:key', '0', '10', 'AUTH', 'KEYS'],
            ],
            ['EXISTS',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            /* ---------------- Redis 3.2 ---------------- */
            ['HSTRLEN',
                ['key', 'field'],
                ['prefix:key', 'field'],
            ],
            ['BITFIELD',
                ['key', 'GET', 'u8', '0', 'SET', 'u8', '0', '1'],
                ['prefix:key', 'GET', 'u8', '0', 'SET', 'u8', '0', '1'],
            ],
            ['GEOADD',
                ['key', '13.361389', '38.115556', 'member:1', '15.087269', '37.502669', 'member:2'],
                ['prefix:key', '13.361389', '38.115556', 'member:1', '15.087269', '37.502669', 'member:2'],
            ],
            ['GEOHASH',
                ['key', 'member:1', 'member:2'],
                ['prefix:key', 'member:1', 'member:2'],
            ],
            ['GEOPOS',
                ['key', 'member:1', 'member:2'],
                ['prefix:key', 'member:1', 'member:2'],
            ],
            ['GEODIST',
                ['key', 'member:1', 'member:2', 'km'],
                ['prefix:key', 'member:1', 'member:2', 'km'],
            ],
            ['GEORADIUS',
                ['key', '15', '37', '200', 'km'],
                ['prefix:key', '15', '37', '200', 'km'],
            ],
            ['GEORADIUS',
                ['key', '15', '37', '200', 'km', 'WITHDIST', 'STORE', 'key:store', 'STOREDIST', 'key:storedist'],
                ['prefix:key', '15', '37', '200', 'km', 'WITHDIST', 'STORE', 'prefix:key:store', 'STOREDIST', 'prefix:key:storedist'],
            ],
            ['GEORADIUSBYMEMBER',
                ['key', 'member', '100', 'km'],
                ['prefix:key', 'member', '100', 'km'],
            ],
            ['GEORADIUSBYMEMBER',
                ['key', 'member', '100', 'km', 'WITHDIST', 'STORE', 'key:store', 'STOREDIST', 'key:storedist'],
                ['prefix:key', 'member', '100', 'km', 'WITHDIST', 'STORE', 'prefix:key:store', 'STOREDIST', 'prefix:key:storedist'],
            ],
            ['TOUCH',
                ['key1', 'key2', 'key3'],
                ['prefix:key1', 'prefix:key2', 'prefix:key3'],
            ],
            /* ---------------- Redis 5.0 ---------------- */
            ['XADD',
                ['key', ['field' => 'value']],
                ['prefix:key', '*', 'field', 'value'],
            ],
            ['XRANGE',
                ['key', '-', '+'],
                ['prefix:key', '-', '+'],
            ],
            ['XREVRANGE',
                ['key', '+', '-'],
                ['prefix:key', '+', '-'],
            ],
            ['XDEL',
                ['key', 'id'],
                ['prefix:key', 'id'],
            ],
            ['XLEN',
                ['key'],
                ['prefix:key'],
            ],
            ['XACK',
                ['key', 'group', 'id'],
                ['prefix:key', 'group', 'id'],
            ],
            ['XTRIM',
                ['key', 'MAXLEN', 100],
                ['prefix:key', 'MAXLEN', 100],
            ],
            ['XGROUP',
                ['CREATE', 'key', 'group', '$'],
                ['CREATE', 'prefix:key', 'group', '$'],
            ],
            ['XREADGROUP',
                ['group', 'consumer', 10, 10, true, 'stream', 'stream1', '0-0', '0-0'],
                ['GROUP', 'group', 'consumer', 'COUNT', 10, 'BLOCK', 10, 'NOACK', 'STREAMS', 'prefix:stream', 'prefix:stream1', '0-0', '0-0'],
            ],
            ['XREADGROUP_CLAIM',
                ['group', 'consumer', ['stream' => '0-0', 'stream1' => '0-0'], 10, 10, true, 10],
                ['GROUP', 'group', 'consumer', 'COUNT', 10, 'BLOCK', 10, 'NOACK', 'CLAIM', 10, 'STREAMS', 'prefix:stream', 'prefix:stream1', '0-0', '0-0'],
            ],
            ['ZPOPMIN',
                ['key'],
                ['prefix:key'],
            ],
            ['ZPOPMAX',
                ['key'],
                ['prefix:key'],
            ],
            ['BZPOPMIN',
                [['key1', 'key2'], 10],
                ['prefix:key1', 'prefix:key2', 10],
            ],
            ['BZPOPMAX',
                [['key1', 'key2'], 10],
                ['prefix:key1', 'prefix:key2', 10],
            ],
            ['XREAD',
                [2, 20, ['stream', 'stream1'], '0-0', '0-0'],
                ['COUNT', 2, 'BLOCK', 20, 'STREAMS', 'prefix:stream', 'prefix:stream1', '0-0', '0-0'],
            ],
            ['XINFO',
                ['STREAM', 'key'],
                ['STREAM', 'prefix:key'],
            ],
            /* ---------------- Redis 6.0 ---------------- */
            ['BITFIELD_RO',
                ['key'],
                ['prefix:key'],
            ],
            /* ---------------- Redis 6.2 ---------------- */
            ['GETDEL',
                ['key'],
                ['prefix:key'],
            ],
            ['LMOVE',
                ['key:source', 'key:destination', 'left', 'right'],
                ['prefix:key:source', 'prefix:key:destination', 'left', 'right'],
            ],
            ['BLMOVE',
                ['key:source', 'key:destination', 'left', 'right', 10],
                ['prefix:key:source', 'prefix:key:destination', 'left', 'right', 10],
            ],
            ['COPY',
                ['source', 'destination'],
                ['prefix:source', 'prefix:destination'],
            ],
            ['GETEX',
                ['key'],
                ['prefix:key'],
            ],
            ['HRANDFIELD',
                ['key'],
                ['prefix:key'],
            ],
            ['ZDIFF',
                [['key1', 'key2']],
                [2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZDIFFSTORE',
                ['destination', ['key1', 'key2']],
                ['prefix:destination', 2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZRANGESTORE',
                ['destination', 'source', 0, -1],
                ['prefix:destination', 'prefix:source', 0, -1],
            ],
            ['GEOSEARCHSTORE',
                ['destination', 'source', new FromMember('member'), new ByRadius(1, 'km')],
                ['prefix:destination', 'prefix:source', 'FROMMEMBER', 'member', 'BYRADIUS', 1, 'km'],
            ],
            ['XAUTOCLAIM',
                ['key', 'group', 'consumer', 10, '0-0', 5, true],
                ['prefix:key', 'group', 'consumer', 10, '0-0', 'COUNT', 5, 'JUSTID'],
            ],
            /* ---------------- Redis 7.0 ---------------- */
            ['EXPIRETIME',
                ['key'],
                ['prefix:key'],
            ],
            ['LMPOP',
                [['key1', 'key2', 'key3'], 'left', 10],
                [3, 'prefix:key1', 'prefix:key2', 'prefix:key3', 'LEFT', 'COUNT', 10],
            ],
            ['BLMPOP',
                [10, ['key1', 'key2', 'key3'], 'left', 10],
                [10, 3, 'prefix:key1', 'prefix:key2', 'prefix:key3', 'LEFT', 'COUNT', 10],
            ],
            ['LCS',
                ['key1', 'key2'],
                ['prefix:key1', 'prefix:key2'],
            ],
            ['PEXPIRETIME',
                ['key'],
                ['prefix:key'],
            ],
            ['SORT_RO',
                ['key'],
                ['prefix:key'],
            ],
            ['SINTERCARD',
                [['key1', 'key2']],
                [2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZINTERCARD',
                [['key1', 'key2']],
                [2, 'prefix:key1', 'prefix:key2'],
            ],
            ['ZMPOP',
                [['key1', 'key2'], 'max', 3],
                [2, 'prefix:key1', 'prefix:key2', 'MAX', 'COUNT', 3],
            ],
            ['BZMPOP',
                [10, ['key1', 'key2'], 'max', 3],
                [10, 2, 'prefix:key1', 'prefix:key2', 'MAX', 'COUNT', 3],
            ],
            ['EVAL_RO',
                ['return {KEYS[1],KEYS[2],ARGV[1],ARGV[2]}', ['foo', 'hoge'], 'bar', 'piyo'],
                ['return {KEYS[1],KEYS[2],ARGV[1],ARGV[2]}', 2, 'prefix:foo', 'prefix:hoge', 'bar', 'piyo'],
            ],
            ['EVALSHA_RO',
                ['a42059b356c875f0717db19a51f6aaca9ae659ea', ['foo', 'hoge'], 'bar', 'piyo'],
                ['a42059b356c875f0717db19a51f6aaca9ae659ea', 2, 'prefix:foo', 'prefix:hoge', 'bar', 'piyo'],
            ],
            ['FCALL_RO',
                ['myfunc', ['foo', 'hoge'], 'bar', 'piyo'],
                ['myfunc', 2, 'prefix:foo', 'prefix:hoge', 'bar', 'piyo'],
            ],
            /* ---------------- Redis 7.4 ---------------- */
            ['HEXPIRE',
                ['key', 10, ['field1', 'field2']],
                ['prefix:key', 10, 'FIELDS', 2, 'field1', 'field2'],
            ],
            ['HEXPIRETIME',
                ['key', ['field1', 'field2']],
                ['prefix:key', 'FIELDS', 2, 'field1', 'field2'],
            ],
            ['HPERSIST',
                ['key', ['field1', 'field2']],
                ['prefix:key', 'FIELDS', 2, 'field1', 'field2'],
            ],
            /* ---------------- Redis 8.0 ---------------- */
            ['HGETEX',
                ['key', ['field1', 'field2']],
                ['prefix:key', 'FIELDS', 2, 'field1', 'field2'],
            ],
            ['HGETDEL',
                ['key', ['field1', 'field2']],
                ['prefix:key', 'FIELDS', 2, 'field1', 'field2'],
            ],
            ['HSETEX',
                ['key', ['field1' => 'value1', 'field2' => 'value2']],
                ['prefix:key', 'FIELDS', 2, 'field1', 'value1', 'field2', 'value2'],
            ],
            ['VADD',
                ['key', [0.1, 0.2, 0.3], 'elem'],
                ['prefix:key', 'VALUES', 3, 0.1, 0.2, 0.3, 'elem'],
            ],
            ['VCARD',
                ['key'],
                ['prefix:key'],
            ],
            ['VDIM',
                ['key'],
                ['prefix:key'],
            ],
            ['VEMB',
                ['key', 'elem'],
                ['prefix:key', 'elem'],
            ],
            ['VGETATTR',
                ['key', 'elem'],
                ['prefix:key', 'elem'],
            ],
            ['VINFO',
                ['key'],
                ['prefix:key'],
            ],
            ['VLINKS',
                ['key', 'elem'],
                ['prefix:key', 'elem'],
            ],
            ['VRANDMEMBER',
                ['key'],
                ['prefix:key'],
            ],
            ['VREM',
                ['key', 'elem'],
                ['prefix:key', 'elem'],
            ],
            ['VSETATTR',
                ['key', 'elem', ['attr' => 'value']],
                ['prefix:key', 'elem', '{"attr":"value"}'],
            ],
            ['VSIM',
                ['key', [0.1, 0.2, 0.3]],
                ['prefix:key', 'VALUES', 3, 0.1, 0.2, 0.3],
            ],
            /* ---------------- Redis 8.x ---------------- */
            ['SDIFFCARD',
                [['key1', 'key2']],
                [2, 'prefix:key1', 'prefix:key2'],
            ],
            ['SUNIONCARD',
                [['key1', 'key2']],
                [2, 'prefix:key1', 'prefix:key2'],
            ],
            /* ---------------- RediSearch ---------------- */
            ['FTSUGADD',
                ['key', 'string', 1],
                ['prefix:key', 'string', 1],
            ],
            ['FTSUGDEL',
                ['key', 'string'],
                ['prefix:key', 'string'],
            ],
            ['FTSUGGET',
                ['key', 'prefix'],
                ['prefix:key', 'prefix'],
            ],
            ['FTSUGLEN',
                ['key'],
                ['prefix:key'],
            ],
            /* ---------------- RedisJSON ---------------- */
            ['JSONDEBUG',
                ['MEMORY', 'key', '$'],
                ['MEMORY', 'prefix:key', '$'],
            ],
        ];
    }
}
