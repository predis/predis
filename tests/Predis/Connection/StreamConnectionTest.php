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

namespace Predis\Connection;

use PHPUnit\Framework\MockObject\MockObject;
use Predis\Client;
use Predis\Command\RawCommand;
use Predis\CommunicationException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Connection\Resource\Stream;
use Predis\Connection\Resource\StreamFactoryInterface;
use Predis\Consumer\Push\PushResponse;
use Predis\Observability\MetricsConfig;
use Predis\Observability\ObservabilityInstance;
use Predis\Observability\OTelConfig;
use Predis\Protocol\ProtocolException;
use Predis\Response\Error as ErrorResponse;
use Predis\Response\ServerException;
use Predis\Response\Status;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * @method StreamConnection createConnection(bool $initialize = false)
 * @method StreamConnection createConnectionWithParams($parameters, $initialize = false, bool $noAuth = false)
 */
class StreamConnectionTest extends PredisConnectionTestCase
{
    /**
     * @var StreamFactoryInterface
     */
    private $mockStreamFactory;

    /**
     * @var StreamInterface
     */
    private $mockStream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockStreamFactory = $this->getMockBuilder(StreamFactoryInterface::class)->getMock();
        $this->mockStream = $this->getMockBuilder(StreamInterface::class)->getMock();
    }

    /**
     * {@inheritDoc}
     */
    public function getConnectionClass(): string
    {
        return 'Predis\Connection\StreamConnection';
    }

    /**
     * @group disconnected
     */
    public function testThrowsExceptionOnInitializationCommandFailure(): void
    {
        $cmdSelect = RawCommand::create('SELECT', '1000');

        /** @var NodeConnectionInterface|MockObject */
        $connection = $this
            ->getMockBuilder($this->getConnectionClass())
            ->onlyMethods(['write', 'read'])
            ->setConstructorArgs([new Parameters()])
            ->getMock();
        $connection
            ->expects($this->once())
            ->method('write');
        $connection
            ->method('read')
            ->willReturn(
                new ErrorResponse('ERR invalid DB index')
            );

        $connection->addConnectCommand($cmdSelect);

        try {
            $connection->connect();
            $this->fail('Expected a ConnectionException');
        } catch (ConnectionException $exception) {
            $this->assertSame('Failed: ERR invalid DB index [tcp://127.0.0.1:6379]', $exception->getMessage());
            $this->assertInstanceOf(ServerException::class, $exception->getPrevious());
            $this->assertSame('ERR invalid DB index', $exception->getPrevious()->getMessage());
        }
    }

    /**
     * @group disconnected
     */
    public function testConnectWithNoConnectCommands(): void
    {
        $parameters = new Parameters();

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->never())
            ->method('write')
            ->withAnyParameters();

        $this->mockStream
            ->expects($this->never())
            ->method('read')
            ->withAnyParameters();

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $connection->connect();
    }

    /**
     * @group disconnected
     */
    public function testConnectWithConnectCommands(): void
    {
        $parameters = new Parameters();
        $command1 = new RawCommand('AUTH', [12345, 12345]);
        $command2 = new RawCommand('SELECT', [10]);
        $command3 = new RawCommand('CLIENT', ['SETNAME', 'predis']);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        // All handshake commands should be pipelined in a single write
        $pipelinedCommands = $command1->serializeCommand()
            . $command2->serializeCommand()
            . $command3->serializeCommand();

        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->with($pipelinedCommands)
            ->willReturn(strlen($pipelinedCommands));

        $this->mockStream
            ->expects($this->exactly(3))
            ->method('read')
            ->with(-1)
            ->willReturn('+OK\r\n');

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $connection->addConnectCommand($command1);
        $connection->addConnectCommand($command2);
        $connection->addConnectCommand($command3);

        $connection->connect();
    }

    /**
     * @group disconnected
     */
    public function testSessionCommandsAreRegisteredReplacedAndRemovable(): void
    {
        $connection = new StreamConnection(new Parameters(), $this->mockStreamFactory);
        $prepare1 = new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a']);
        $prepare1Replaced = new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a', 'b']);
        $prepare2 = new RawCommand('HIMPORT', ['PREPARE', 'fs2', 'c']);

        $connection->addSessionCommand('himport:fs1', $prepare1);
        $connection->addSessionCommand('himport:fs2', $prepare2);
        $this->assertSame(
            ['himport:fs1' => $prepare1, 'himport:fs2' => $prepare2],
            $connection->getSessionCommands()
        );

        // Last registration under a key wins (mirrors server silent-replace).
        $connection->addSessionCommand('himport:fs1', $prepare1Replaced);
        $this->assertSame($prepare1Replaced, $connection->getSessionCommands()['himport:fs1']);

        $connection->removeSessionCommand('himport:fs1');
        $this->assertSame(['himport:fs2' => $prepare2], $connection->getSessionCommands());
    }

    /**
     * @group disconnected
     */
    public function testRemoveSessionCommandsByPrefix(): void
    {
        $connection = new StreamConnection(new Parameters(), $this->mockStreamFactory);
        $connection->addSessionCommand('himport:fs1', new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a']));
        $connection->addSessionCommand('himport:fs2', new RawCommand('HIMPORT', ['PREPARE', 'fs2', 'b']));
        $connection->addSessionCommand('other:key', new RawCommand('PING'));

        $connection->removeSessionCommandsByPrefix('himport:');

        $this->assertSame(['other:key'], array_keys($connection->getSessionCommands()));
    }

    /**
     * @group disconnected
     */
    public function testSessionCommandsAreNotSerialized(): void
    {
        $connection = new StreamConnection(new Parameters(), $this->mockStreamFactory);
        $connection->addSessionCommand('himport:fs1', new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a']));

        $this->assertNotContains('sessionCommands', $connection->__sleep());
    }

    /**
     * @group disconnected
     */
    public function testReplaysSessionCommandsOnConnect(): void
    {
        $prepare = new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a', 'b']);

        $connection = $this->getMockBuilder(StreamConnection::class)
            ->onlyMethods(['createResource', 'write', 'read'])
            ->setConstructorArgs([new Parameters()])
            ->getMock();
        $connection->method('createResource')->willReturn($this->mockStream);
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($prepare->serializeCommand());
        $connection
            ->expects($this->once())
            ->method('read')
            ->willReturn(Status::get('OK'));

        $connection->addSessionCommand('himport:fs1', $prepare);
        $connection->connect();

        // Kept for future reconnects after a successful replay.
        $this->assertArrayHasKey('himport:fs1', $connection->getSessionCommands());
    }

    /**
     * @group disconnected
     */
    public function testDropsSessionCommandOnErrorReplyWithoutTearingDownConnection(): void
    {
        $prepare = new RawCommand('HIMPORT', ['PREPARE', 'fs1', 'a']);

        $connection = $this->getMockBuilder(StreamConnection::class)
            ->onlyMethods(['createResource', 'write', 'read'])
            ->setConstructorArgs([new Parameters()])
            ->getMock();
        $connection->method('createResource')->willReturn($this->mockStream);
        $connection->method('write');
        $connection
            ->method('read')
            ->willReturn(new ErrorResponse('ERR no such fieldset'));

        $connection->addSessionCommand('himport:fs1', $prepare);
        $connection->connect();

        // The failed session command is dropped, but the connection stays usable.
        $this->assertTrue($connection->isConnected());
        $this->assertArrayNotHasKey('himport:fs1', $connection->getSessionCommands());
    }

    /**
     * @group disconnected
     */
    public function testHandshakeCommandsArePipelinedInSingleNetworkRoundTrip(): void
    {
        $parameters = new Parameters();
        $command1 = new RawCommand('AUTH', ['username', 'password']);
        $command2 = new RawCommand('SELECT', [5]);
        $command3 = new RawCommand('CLIENT', ['SETNAME', 'predis']);
        $command4 = new RawCommand('CLIENT', ['SETINFO', 'LIB-NAME', 'predis']);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        // Verify that all handshake commands are serialized and sent together
        // in a single write operation to reduce initial handshake latency
        $pipelinedCommands = $command1->serializeCommand()
            . $command2->serializeCommand()
            . $command3->serializeCommand()
            . $command4->serializeCommand();

        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->with($pipelinedCommands)
            ->willReturn(strlen($pipelinedCommands));

        // Verify that responses are read separately for each command
        $this->mockStream
            ->expects($this->exactly(4))
            ->method('read')
            ->with(-1)
            ->willReturnOnConsecutiveCalls(
                '+OK\r\n',
                '+OK\r\n',
                '+OK\r\n',
                '+OK\r\n'
            );

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $connection->addConnectCommand($command1);
        $connection->addConnectCommand($command2);
        $connection->addConnectCommand($command3);
        $connection->addConnectCommand($command4);

        $connection->connect();

        // Verify connection is established
        $this->assertTrue($connection->isConnected());
    }

    /**
     * @group disconnected
     */
    public function testDisconnectDoNothingOnAlreadyDisconnectedConnection(): void
    {
        $parameters = new Parameters();

        $this->mockStreamFactory
            ->expects($this->never())
            ->method('createStream')
            ->with(new Parameters())
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->never())
            ->method('close')
            ->withAnyParameters();

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $connection->disconnect();
    }

    /**
     * @group disconnected
     */
    public function testDisconnectOnAlreadyConnectedConnection(): void
    {
        $parameters = new Parameters();

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('close')
            ->withAnyParameters();

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $connection->connect();
        $connection->disconnect();
    }

    /**
     * @group disconnected
     */
    public function testWriteWholeBufferAtOnce(): void
    {
        $parameters = new Parameters();
        $command = new RawCommand('PING');

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->with($command->serializeCommand())
            ->willReturn(strlen($command->serializeCommand()));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);
        $connection->write($command->serializeCommand());
    }

    /**
     * @group disconnected
     */
    public function testWriteBufferByChunks(): void
    {
        $parameters = new Parameters();
        $command = new RawCommand('PING');
        $firstChunk = substr($command->serializeCommand(), 0, strlen($command->serializeCommand()) / 2);
        $secondChunk = substr($command->serializeCommand(), strlen($command->serializeCommand()) / 2);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->exactly(2))
            ->method('write')
            ->withConsecutive([$command->serializeCommand()], [$secondChunk])
            ->willReturnOnConsecutiveCalls(strlen($firstChunk), strlen($secondChunk));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);
        $connection->write($command->serializeCommand());
    }

    /**
     * @group disconnected
     */
    public function testWriteThrowsExceptionOnNonSuccessfulStreamWrite(): void
    {
        $parameters = new Parameters();
        $command = new RawCommand('PING');

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->with($command->serializeCommand())
            ->willThrowException(new RuntimeException('Error from stream during write', 1));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Error while writing bytes to the server. [tcp://127.0.0.1:6379]');

        $connection->write($command->serializeCommand());
    }

    /**
     * @dataProvider simpleDataTypesProvider
     * @group disconnected
     */
    public function testReadSimpleDataTypes(string $payload, $expectedResponse): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('read')
            ->with(-1)
            ->willReturn($payload);

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->assertEquals($expectedResponse, $connection->read());
    }

    /**
     * @dataProvider aggregateDataTypesProvider
     * @group disconnected
     */
    public function testReadAggregateDataTypes(int $count, array $lengths, array $processedLines, $expectedResponse): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->exactly($count))
            ->method('read')
            ->withConsecutive(...$lengths)
            ->willReturnOnConsecutiveCalls(...$processedLines);

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->assertEquals($expectedResponse, $connection->read());
    }

    /**
     * @group disconnected
     */
    public function testReadAggregateDataTypesThrowsExceptionOnBrokenChunk(): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->exactly(2))
            ->method('read')
            ->withConsecutive([-1], [8])
            ->willReturnOnConsecutiveCalls(
                "$6\r\nfoobar\r\n",
                $this->throwException(new RuntimeException('Error while reading', 1))
            );

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Error while reading bytes from the server. [tcp://127.0.0.1:6379]');

        $connection->read();
    }

    /**
     * @group disconnected
     */
    public function testReadThrowsExceptionOnUnknownDataType(): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('read')
            ->with(-1)
            ->willReturn("@wrongtype\r\n");

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage("Unknown response prefix: '@'. [tcp://127.0.0.1:6379]");

        $connection->read();
    }

    /**
     * @group disconnected
     */
    public function testReadThrowsExceptionOnInvalidBrokenStreamTransport(): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('read')
            ->with(-1)
            ->willThrowException(new RuntimeException('Error on read', 1));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Error while reading line from the server. [tcp://127.0.0.1:6379]');

        $connection->read();
    }

    /**
     * @group disconnected
     */
    public function testReadThrowsExceptionOnNonReadableStream(): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('read')
            ->with(-1)
            ->willThrowException(new RuntimeException('Cannot read from non-readable stream'));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot read from non-readable stream');

        $connection->read();
    }

    /**
     * @group disconnected
     */
    public function testReadThrowsExceptionOnEOF(): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('eof')
            ->willReturn(true);

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->expectException(CommunicationException::class);
        $this->expectExceptionMessage('Stream is already at the end');

        $connection->read();
    }

    /**
     * @group disconnected
     */
    public function testWriteRequest(): void
    {
        $parameters = new Parameters();
        $command = new RawCommand('PING');

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->with($command->serializeCommand())
            ->willReturn(strlen($command->serializeCommand()));

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);
        $connection->writeRequest($command);
    }

    /**
     * @dataProvider pushFrameBeforeReplyProvider
     * @group disconnected
     */
    public function testReadResponseSkipsPushFramesThatAreNotTheReply(RawCommand $command, array $lines, $expectedResponse): void
    {
        $parameters = new Parameters(['protocol' => 3]);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->with($parameters)
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->exactly(count($lines)))
            ->method('read')
            ->with(-1)
            ->willReturnOnConsecutiveCalls(...$lines);

        $connection = new StreamConnection($parameters, $this->mockStreamFactory);

        $this->assertEquals($expectedResponse, $connection->readResponse($command));
    }

    public function pushFrameBeforeReplyProvider(): array
    {
        return [
            'invalidations before a reply' => [
                new RawCommand('GET', ['key']),
                [">2\r\n", "+invalidate\r\n", "*1\r\n", "+key\r\n", ">2\r\n", "+invalidate\r\n", "*1\r\n", "+other\r\n", "+value\r\n"],
                'value',
            ],
            'message before a subscribe confirmation' => [
                new RawCommand('SUBSCRIBE', ['channel']),
                [">3\r\n", "+message\r\n", "+channel\r\n", "+payload\r\n", ">3\r\n", "+subscribe\r\n", "+channel\r\n", ":1\r\n"],
                new PushResponse(['subscribe', 'channel', 1]),
            ],
        ];
    }

    /**
     * @group disconnected
     */
    public function testHasDataToRead(): void
    {
        [$local, $remote] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn(new Stream($local));

        $connection = new StreamConnection(new Parameters(), $this->mockStreamFactory);

        $this->assertFalse($connection->hasDataToRead());
        $this->assertFalse($connection->isConnected());

        $connection->connect();
        $this->assertFalse($connection->hasDataToRead());

        fwrite($remote, "+OK\r\n");
        $this->assertTrue($connection->hasDataToRead());

        fclose($remote);
    }

    /**
     * @group disconnected
     */
    public function testHasDataToReadChecksEofOfOtherStreams(): void
    {
        $this->mockStreamFactory
            ->expects($this->once())
            ->method('createStream')
            ->withAnyParameters()
            ->willReturn($this->mockStream);

        $this->mockStream
            ->expects($this->once())
            ->method('eof')
            ->willReturn(false);

        $connection = new StreamConnection(new Parameters(), $this->mockStreamFactory);
        $connection->connect();

        $this->assertTrue($connection->hasDataToRead());
    }

    public function simpleDataTypesProvider(): array
    {
        return [
            'simple_string' => [
                "+OK\r\n",
                'OK',
            ],
            'error' => [
                "-Error message\r\n",
                new ErrorResponse('Error message'),
            ],
            'integer' => [
                ":1000\r\n",
                1000,
            ],
            'null' => [
                "_\r\n",
                null,
            ],
            'double' => [
                ",1.23\r\n",
                1.23,
            ],
            'boolean' => [
                "#f\r\n",
                false,
            ],
            'big_number' => [
                "(3492890328409238509324850943850943825024385\r\n",
                3492890328409238509324850943850943825024385,
            ],
        ];
    }

    public function aggregateDataTypesProvider(): array
    {
        return [
            'bulk_string' => [
                2,
                [[-1], [8]],
                ["$6\r\nfoobar\r\n", "foobar\r\n"],
                'foobar',
            ],
            'array' => [
                5,
                [[-1], [-1], [5], [-1], [5]],
                [
                    "*2\r\n$3\r\nfoo\r\n$3\r\nbar\r\n",
                    "$3\r\nfoo\r\n",
                    "foo\r\n",
                    "$3\r\nbar\r\n",
                    "bar\r\n",
                ],
                ['foo', 'bar'],
            ],
            'verbatim_string' => [
                2,
                [[-1], [17]],
                ["=15\r\ntxt:Some string\r\n", "txt:Some string\r\n"],
                'Some string',
            ],
            'blob_error' => [
                2,
                [[-1], [23]],
                ["!21\r\nSYNTAX invalid syntax\r\n", "SYNTAX invalid syntax\r\n"],
                new ErrorResponse('SYNTAX invalid syntax'),
            ],
            'map' => [
                5,
                [[-1], [-1], [-1], [-1], [-1]],
                [
                    "%2\r\n+first\r\n:1\r\n+second\r\n:2\r\n",
                    "+first\r\n",
                    ":1\r\n",
                    "+second\r\n",
                    ":2\r\n",
                ],
                ['first' => 1, 'second' => 2],
            ],
            'set' => [
                6,
                [[-1], [-1], [-1], [-1], [-1], [-1]],
                [
                    "~5\r\n+orange\r\n+apple\r\n#t\r\n:100\r\n:999\r\n",
                    "+orange\r\n",
                    "+apple\r\n",
                    "#t\r\n",
                    ":100\r\n",
                    ":999\r\n",
                ],
                ['orange', 'apple', true, 100, 999],
            ],
            'set_with_duplicates' => [
                3,
                [[-1], [-1], [-1]],
                [
                    "~2\r\n+orange\r\n+orange\r\n",
                    "+orange\r\n",
                    "+orange\r\n",
                ],
                ['orange', 'orange'],
            ],
            'push' => [
                4,
                [[-1], [-1], [-1], [-1]],
                [
                    ">3\r\n+message\r\n+somechannel\r\n+this is the message\r\n",
                    "+message\r\n",
                    "+somechannel\r\n",
                    "+this is the message\r\n",
                ],
                new PushResponse(['message', 'somechannel', 'this is the message']),
            ],
        ];
    }

    // ******************************************************************** //
    // ---- INTEGRATION TESTS --------------------------------------------- //
    // ******************************************************************** //

    /**
     * @group connected
     */
    public function testGetPeerNameReturnsAddressOfLastConnectedServer(): void
    {
        $connection = $this->createConnection();

        $this->assertNull($connection->getPeerName());

        $connection->connect();
        $peerName = $connection->getPeerName();

        $this->assertStringEndsWith(':' . constant('REDIS_SERVER_PORT'), $peerName);

        $connection->disconnect();

        $this->assertSame($peerName, $connection->getPeerName());
    }

    /**
     * @group connected
     */
    public function testPeerNameIsReadOnConnectWhenMetricsAreEnabled(): void
    {
        if (!interface_exists('OpenTelemetry\API\Metrics\MeterProviderInterface')) {
            $this->markTestSkipped('The OpenTelemetry API is not installed.');
        }

        ObservabilityInstance::getInstance()->init(new OTelConfig(new MetricsConfig(['enabled' => true])));

        try {
            $connection = $this->createConnection();
            $connection->connect();
            // What happens when the first operation fails: the socket is closed before the error is recorded.
            $connection->disconnect();

            $this->assertStringEndsWith(':' . constant('REDIS_SERVER_PORT'), $connection->getPeerName());
        } finally {
            ObservabilityInstance::getInstance()->init(new OTelConfig());
        }
    }

    /**
     * @group connected
     * @requires PHP 5.4
     */
    public function testPersistentParameterWithFalseLikeValues(): void
    {
        $connection1 = $this->createConnectionWithParams(['persistent' => 0]);
        $this->assertNonPersistentConnection($connection1->getResource()->detach());

        $connection2 = $this->createConnectionWithParams(['persistent' => false]);
        $this->assertNonPersistentConnection($connection2->getResource()->detach());

        $connection3 = $this->createConnectionWithParams(['persistent' => '0']);
        $this->assertNonPersistentConnection($connection3->getResource()->detach());

        $connection4 = $this->createConnectionWithParams(['persistent' => 'false']);
        $this->assertNonPersistentConnection($connection4->getResource()->detach());
    }

    /**
     * @group connected
     * @requires PHP 5.4
     */
    public function testPersistentParameterWithTrueLikeValues(): void
    {
        $connection1 = $this->createConnectionWithParams(['persistent' => 1]);
        $this->assertPersistentConnection($connection1->getResource()->detach());

        $connection2 = $this->createConnectionWithParams(['persistent' => true]);
        $this->assertPersistentConnection($connection2->getResource()->detach());

        $connection3 = $this->createConnectionWithParams(['persistent' => '1']);
        $this->assertPersistentConnection($connection3->getResource()->detach());

        $connection4 = $this->createConnectionWithParams(['persistent' => 'true']);
        $this->assertPersistentConnection($connection4->getResource()->detach());

        $connection1->disconnect();
    }

    /**
     * @group connected
     * @requires PHP 5.4
     */
    public function testPersistentConnectionsToSameNodeShareResource(): void
    {
        $connection1 = $this->createConnectionWithParams(['persistent' => true]);
        $connection2 = $this->createConnectionWithParams(['persistent' => true]);

        $this->assertPersistentConnection($connection1->getResource()->detach());
        $this->assertPersistentConnection($connection2->getResource()->detach());

        $this->assertEquals($connection1->getResource(), $connection2->getResource());

        $connection1->disconnect();
    }

    /**
     * @group connected
     * @requires PHP 5.4
     */
    public function testPersistentConnectionsToSameNodeDoNotShareResourceUsingDifferentPersistentID(): void
    {
        $connection1 = $this->createConnectionWithParams(['persistent' => 'conn1']);
        $connection2 = $this->createConnectionWithParams(['persistent' => 'conn2']);

        $this->assertPersistentConnection($connection1->getResource()->detach());
        $this->assertPersistentConnection($connection2->getResource()->detach());

        $this->assertNotSame($connection1->getResource(), $connection2->getResource());
    }

    /**
     * @group connected
     * @group slow
     */
    public function testThrowsExceptionOnConnectionTimeout(): void
    {
        // FACTORY TEST
        $this->expectException(StreamInitException::class);
        $this->expectExceptionMessageMatches('/.* \[tcp:\/\/169.254.10.10:6379\]/');

        $connection = $this->createConnectionWithParams([
            'host' => '169.254.10.10',
            'timeout' => 0.1,
        ], false);

        $connection->connect();
    }

    /**
     * @group connected
     * @group slow
     */
    public function testThrowsExceptionOnConnectionTimeoutIPv6(): void
    {
        // FACTORY TEST
        $this->expectException(StreamInitException::class);
        $this->expectExceptionMessageMatches('/.* \[tcp:\/\/\[0:0:0:0:0:ffff:a9fe:a0a\]:6379\]/');

        $connection = $this->createConnectionWithParams([
            'host' => '0:0:0:0:0:ffff:a9fe:a0a',
            'timeout' => 0.1,
        ], false);

        $connection->connect();
    }

    /**
     * @group connected
     * @group slow
     */
    public function testThrowsExceptionOnUnixDomainSocketNotFound(): void
    {
        // FACTORY TEST
        $this->expectException(StreamInitException::class);
        $this->expectExceptionMessageMatches('/.* \[unix:\/tmp\/nonexistent\/redis\.sock]/');

        $connection = $this->createConnectionWithParams([
            'scheme' => 'unix',
            'path' => '/tmp/nonexistent/redis.sock',
        ], false);

        $connection->connect();
    }

    /**
     * @medium
     * @group connected
     */
    public function testThrowsExceptionOnProtocolDesynchronizationErrors(): void
    {
        $this->expectException('Predis\Protocol\ProtocolException');

        $connection = $this->createConnection();
        $stream = $connection->getResource();

        $connection->writeRequest($this->getCommandFactory()->create('ping'));
        $stream->read(1);

        $connection->read();
    }

    /**
     * @group connected
     */
    public function testTcpNodelayParameterSetsContextFlagWhenTrue()
    {
        $connection = $this->createConnectionWithParams(['tcp_nodelay' => true]);
        $options = stream_context_get_options($connection->getResource()->detach());

        $this->assertIsArray($options);
        $this->assertArrayHasKey('socket', $options);
        $this->assertArrayHasKey('tcp_nodelay', $options['socket']);
        $this->assertTrue($options['socket']['tcp_nodelay']);
    }

    /**
     * @group connected
     */
    public function testTcpNodelayParameterDoesNotSetContextFlagWhenFalse()
    {
        $connection = $this->createConnectionWithParams(['tcp_nodelay' => false]);
        $options = stream_context_get_options($connection->getResource()->detach());

        $this->assertIsArray($options);
        $this->assertArrayHasKey('socket', $options);
        $this->assertArrayHasKey('tcp_nodelay', $options['socket']);
        $this->assertFalse($options['socket']['tcp_nodelay']);
    }

    /**
     * @group connected
     */
    public function testTcpDelayContextFlagIsNotSetByDefault()
    {
        $connection = $this->createConnectionWithParams([]);
        $options = stream_context_get_options($connection->getResource()->detach());

        $this->assertIsArray($options);
        $this->assertArrayHasKey('socket', $options);
        $this->assertArrayHasKey('tcp_nodelay', $options['socket']);
        $this->assertFalse($options['socket']['tcp_nodelay']);
    }

    /**
     * @group connected
     * @requiresRedisVersion < 7.0.0
     */
    public function testConnectDoNotThrowsExceptionOnClientCommandError(): void
    {
        $connection = $this->createConnectionWithParams([]);
        $connection->addConnectCommand(
            new RawCommand('CLIENT', ['SETINFO', 'LIB-NAME', 'predis'])
        );
        $connection->addConnectCommand(
            new RawCommand('CLIENT', ['SETINFO', 'LIB-VER', Client::VERSION])
        );

        $connection->connect();
        $this->assertTrue(true);
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.2.0
     */
    public function testSetClientIdOnResp2Connection(): void
    {
        $connection = $this->createConnectionWithParams([]);
        $connection->addConnectCommand(
            new RawCommand('HELLO', [2])
        );
        $connection->connect();

        $this->assertNotNull($connection->getClientId());
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.2.0
     */
    public function testSetClientIdOnResp3Connection(): void
    {
        $connection = $this->createConnectionWithParams(['protocol' => 3]);
        $connection->addConnectCommand(
            new RawCommand('HELLO', [3])
        );
        $connection->connect();

        $this->assertNotNull($connection->getClientId());
    }

    /**
     * @group connected
     * @return void
     */
    public function testConnectionDoesNotThrowsExceptionOnClientCommandFail(): void
    {
        $failedCommand = new RawCommand('CLIENT', ['FOOBAR']);

        $connection = $this->createConnection();
        $connection->addConnectCommand($failedCommand);

        $connection->connect();

        $this->assertTrue(true);
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.2.0
     */
    public function testConnectionRetriesOnFailingHelloCommand(): void
    {
        $failedCommand = new RawCommand('HELLO', ['FOOBAR']);

        $connection = $this->createConnection();
        $connection->addConnectCommand($failedCommand);

        $connection->connect();

        $clientName = $connection->executeCommand(new RawCommand('CLIENT', ['GETNAME']));

        $this->assertSame('predis', $clientName);
    }

    /**
     * @group connected
     * @return void
     * @requiresRedisVersion >= 6.2.0
     */
    public function testConnectionRetriesOnFailingHelloCommandButFailsOnAuth(): void
    {
        $failedCommand = new RawCommand('HELLO', ['FOOBAR', 'AUTH', 'foobar']);

        $connection = $this->createConnectionWithParams(['password' => ''], false, true);
        $connection->addConnectCommand($failedCommand);

        $this->expectException(ConnectionException::class);
        $connection->connect();
    }

    /**
     * @group disconnected
     * @return void
     */
    public function testGetInitCommandsReturnsGivenInitCommands(): void
    {
        $command = new RawCommand('HELLO', [3]);

        $connection = $this->createConnection();
        $connection->addConnectCommand($command);

        $initCommands = $connection->getInitCommands();

        $this->assertInstanceOf(RawCommand::class, $initCommands[0]);
        $this->assertSame('HELLO', $initCommands[0]->getId());
    }

    /**
     * @group disconnected
     * @dataProvider dirtyPersistentStreamProvider
     */
    public function testReplacesDirtyPersistentStream(bool $eof, int $unreadBytes, array $replies): void
    {
        $select = new RawCommand('SELECT', [2]);
        $freshStream = $this->getMockBuilder(StreamInterface::class)->getMock();

        $this->mockStreamFactory
            ->expects($this->exactly(2))
            ->method('createStream')
            ->willReturnOnConsecutiveCalls($this->mockStream, $freshStream);

        $this->mockStream->method('eof')->willReturn($eof);
        $this->mockStream->method('getMetadata')->with('unread_bytes')->willReturn($unreadBytes);
        $this->mockStream->expects($this->exactly($replies ? 1 : 0))->method('write')->willReturnCallback('strlen');
        $this->mockStream
            ->expects($this->exactly(count($replies)))
            ->method('read')
            ->willReturnOnConsecutiveCalls(...$replies);
        $this->mockStream->expects($this->once())->method('close');

        $freshStream
            ->expects($this->once())
            ->method('write')
            ->with($select->serializeCommand())
            ->willReturnCallback('strlen');
        $freshStream->expects($this->once())->method('read')->willReturn("+OK\r\n");
        $freshStream->expects($this->never())->method('close');

        $connection = new StreamConnection(
            new Parameters(['persistent' => true, 'protocol' => 3]),
            $this->mockStreamFactory
        );
        $connection->addConnectCommand($select);
        $connection->connect();

        $this->assertSame($freshStream, $connection->getResource());
    }

    public function dirtyPersistentStreamProvider(): array
    {
        return [
            'closed by the server' => [true, 0, []],
            'buffered bytes' => [false, 42, []],
            'unread reply' => [false, 0, ["+stale\r\n", "+RESET\r\n", "+OK\r\n"]],
            'rest of a partially read reply' => [false, 0, ["garbage\r\n"]],
            'reply that is not a valid PHP array' => [false, 0, ["%1\r\n", "*0\r\n", "+value\r\n"]],
        ];
    }

    /**
     * @group disconnected
     */
    public function testPersistentFalseStringIsNotPersistent(): void
    {
        $this->mockStreamFactory->expects($this->once())->method('createStream')->willReturn($this->mockStream);
        $this->mockStream->expects($this->never())->method('write');
        $this->mockStream->expects($this->once())->method('close');

        $connection = new StreamConnection(new Parameters(['persistent' => 'false']), $this->mockStreamFactory);
        $connection->connect();
        unset($connection);
    }

    /**
     * @group connected
     * @dataProvider persistentSessionProvider
     * @requiresRedisVersion >= 6.2.0
     */
    public function testPersistentConnectionStartsClean(int $protocol, array $leftover, bool $isReused): void
    {
        $parameters = $this->getParameters([
            'persistent' => true,
            'protocol' => $protocol,
            'conn_uid' => bin2hex(random_bytes(8)),
        ]);

        $interrupted = new Client($parameters);
        $id = $interrupted->client('ID');

        foreach ($leftover as $command) {
            $interrupted->getConnection()->writeRequest(RawCommand::create(...$command));

            // Session commands are answered, any other reply is left unread.
            if ($command[0] !== 'ECHO') {
                $interrupted->getConnection()->read();
            }
        }

        $client = new Client($parameters);

        try {
            $this->assertSame($isReused, $id === $client->client('ID'));

            $publisher = new Client($this->getParameters());
            $this->assertSame(0, $publisher->publish('channel', 'message'));
            $this->assertSame('expected', $client->echo('expected'));
        } finally {
            $client->disconnect();
        }
    }

    public function persistentSessionProvider(): array
    {
        return [
            'clean (RESP2)' => [2, [], true],
            'clean (RESP3)' => [3, [], true],
            'unread reply (RESP2)' => [2, [['ECHO', 'stale']], false],
            'unread reply (RESP3)' => [3, [['ECHO', 'stale']], false],
            'open MULTI (RESP2)' => [2, [['MULTI']], true],
            'open MULTI (RESP3)' => [3, [['MULTI']], true],
            'Pub/Sub (RESP2)' => [2, [['SUBSCRIBE', 'channel']], true],
            'Pub/Sub (RESP3)' => [3, [['SUBSCRIBE', 'channel']], true],
        ];
    }

    /**
     * @group disconnected
     */
    public function testInitializePersistentStreamUsesPingWithNonce(): void
    {
        $written = '';
        $nonce = null;

        $this->mockStreamFactory->expects($this->once())->method('createStream')->willReturn($this->mockStream);
        $this->mockStream->method('eof')->willReturn(false);
        $this->mockStream->method('getMetadata')->with('unread_bytes')->willReturn(0);
        $this->mockStream
            ->expects($this->once())
            ->method('write')
            ->willReturnCallback(static function (string $buffer) use (&$written, &$nonce): int {
                $written = $buffer;
                if (preg_match('/\$4\r\nPING\r\n\$32\r\n([0-9a-f]{32})\r\n/', $buffer, $m)) {
                    $nonce = $m[1];
                }

                return strlen($buffer);
            });
        $this->mockStream
            ->expects($this->exactly(3))
            ->method('read')
            ->willReturnCallback(function (int $length) use (&$nonce): string {
                static $step = 0;
                ++$step;
                if ($step === 1) {
                    return "-ERR unknown command 'RESET'\r\n";
                }
                if ($step === 2) {
                    return '$32' . "\r\n";
                }

                return $nonce . "\r\n";
            });
        $this->mockStream->expects($this->never())->method('close');

        $connection = new StreamConnection(
            new Parameters(['persistent' => true]),
            $this->mockStreamFactory
        );
        $connection->connect();

        $this->assertNotNull($nonce);
        $this->assertStringContainsString("PING\r\n", $written);
        $this->assertStringNotContainsString("ECHO\r\n", $written);
        $this->assertSame($this->mockStream, $connection->getResource());
    }

    /**
     * @group disconnected
     */
    public function testExternallyClosedPersistentStreamThrowsConnectionExceptionOnWrite(): void
    {
        [$local, $remote] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $realStream = new \Predis\Connection\Resource\Stream($local);
        $staleStream = $this->getMockBuilder(StreamInterface::class)->getMock();
        $staleStream->method('eof')->willReturn(true);
        $staleStream->expects($this->once())->method('close');

        $this->mockStreamFactory
            ->expects($this->exactly(2))
            ->method('createStream')
            ->willReturnOnConsecutiveCalls($staleStream, $realStream);

        $connection = new StreamConnection(
            new Parameters(['persistent' => true]),
            $this->mockStreamFactory
        );
        $connection->connect();

        // Simulate a second client closing the shared persistent PHP stream resource.
        fclose($local);
        fclose($remote);

        try {
            $connection->writeRequest(new RawCommand('PING'));
            $this->fail('Expected ConnectionException when writing to an externally closed stream.');
        } catch (\Predis\Connection\ConnectionException $e) {
            $this->assertFalse($connection->isConnected());
        }
    }
}
