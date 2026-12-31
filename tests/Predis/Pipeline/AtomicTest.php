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

namespace Predis\Pipeline;

use Exception;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\Command\Redis\PING;
use Predis\Command\Redis\SET;
use Predis\Connection\ConnectionException;
use Predis\Connection\Parameters;
use Predis\Response;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\ExponentialBackoff;
use Predis\Retry\Strategy\NoBackoff;
use Predis\TimeoutException;
use PredisTestCase;

class AtomicTest extends PredisTestCase
{
    /**
     * @group disconnected
     */
    public function testPipelineWithSingleConnection(): void
    {
        $pong = new Response\Status('PONG');
        $queued = new Response\Status('QUEUED');
        $buffer = (new PING())->serializeCommand() . (new PING())->serializeCommand() . (new PING())->serializeCommand();

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                [$pong, $pong, $pong]
            );
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($buffer);
        $connection
            ->expects($this->exactly(3))
            ->method('readResponse')
            ->willReturnOnConsecutiveCalls(
                $queued,
                $queued,
                $queued
            );

        $connection
            ->expects($this->exactly(2))
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $pipeline = new Atomic(new Client($connection));

        $pipeline->ping();
        $pipeline->ping();
        $pipeline->ping();

        $this->assertSame([$pong, $pong, $pong], $pipeline->execute());
    }

    /**
     * @group disconnected
     */
    public function testThrowsExceptionOnAbortedTransaction(): void
    {
        $buffer = (new PING())->serializeCommand() . (new PING())->serializeCommand() . (new PING())->serializeCommand();
        $this->expectException('Predis\ClientException');
        $this->expectExceptionMessage('The underlying transaction has been aborted by the server');

        $queued = new Response\Status('QUEUED');

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                null
            );
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($buffer);
        $connection
            ->expects($this->exactly(3))
            ->method('readResponse')
            ->willReturnOnConsecutiveCalls(
                $queued,
                $queued,
                $queued
            );
        $connection
            ->expects($this->once())
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $pipeline = new Atomic(new Client($connection));

        $pipeline->ping();
        $pipeline->ping();
        $pipeline->ping();

        $pipeline->execute();
    }

    /**
     * @group disconnected
     */
    public function testPipelineWithErrorInTransaction(): void
    {
        $buffer = (new PING())->serializeCommand() . (new PING())->serializeCommand() . (new PING())->serializeCommand();
        $this->expectException('Predis\Response\ServerException');
        $this->expectExceptionMessage('ERR Test error');

        $queued = new Response\Status('QUEUED');
        $error = new Response\Error('ERR Test error');

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('DISCARD')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                new Response\Status('OK')
            );
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($buffer);
        $connection
            ->expects($this->exactly(3))
            ->method('readResponse')
            ->willReturnOnConsecutiveCalls(
                $queued,
                $queued,
                $error
            );
        $connection
            ->expects($this->once())
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $pipeline = new Atomic(new Client($connection));

        $pipeline->ping();
        $pipeline->ping();
        $pipeline->ping();

        $pipeline->execute();
    }

    /**
     * @group disconnected
     */
    public function testThrowsServerExceptionOnResponseErrorByDefault(): void
    {
        $buffer = (new PING())->serializeCommand() . (new PING())->serializeCommand();
        $this->expectException('Predis\Response\ServerException');
        $this->expectExceptionMessage('ERR Test error');

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('DISCARD')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                new Response\Status('OK')
            );
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($buffer);
        $connection
            ->expects($this->once())
            ->method('readResponse')
            ->willReturn(
                new Response\Error('ERR Test error')
            );
        $connection
            ->expects($this->once())
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $pipeline = new Atomic(new Client($connection));

        $pipeline->ping();
        $pipeline->ping();

        $pipeline->execute();
    }

    /**
     * @group disconnected
     */
    public function testReturnsResponseErrorWithClientExceptionsSetToFalse(): void
    {
        $buffer = (new PING())->serializeCommand() . (new PING())->serializeCommand() . (new PING())->serializeCommand();
        $pong = new Response\Status('PONG');
        $queued = new Response\Status('QUEUED');
        $error = new Response\Error('ERR Test error');

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                [$pong, $pong, $error]
            );
        $connection
            ->expects($this->once())
            ->method('write')
            ->with($buffer);
        $connection
            ->expects($this->exactly(3))
            ->method('readResponse')
            ->willReturnOnConsecutiveCalls(
                $queued,
                $queued,
                $queued
            );

        $connection
            ->expects($this->exactly(2))
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $pipeline = new Atomic(new Client($connection, ['exceptions' => false]));

        $pipeline->ping();
        $pipeline->ping();
        $pipeline->ping();

        $this->assertSame([$pong, $pong, $error], $pipeline->execute());
    }

    /**
     * @group disconnected
     */
    public function testExecutorWithAggregateConnection(): void
    {
        $this->expectException('Predis\ClientException');
        $this->expectExceptionMessage("The class 'Predis\Pipeline\Atomic' does not support aggregate connections");

        $connection = $this->getMockBuilder('Predis\Connection\AggregateConnectionInterface')->getMock();
        $pipeline = new Atomic(new Client($connection));

        $pipeline->ping();

        $pipeline->execute();
    }

    /**
     * @group disconnected
     * @throws Exception
     */
    public function testRetryStandalonePipelineOnRetryableErrors(): void
    {
        $parameters = new Parameters([
            'retry' => new Retry(new ExponentialBackoff(1000, 10000), 3),
        ]);
        $mockConnection = $this->getMockConnection();

        $mockConnection
            ->expects($this->exactly(5))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                new Response\Status('OK'),
                new Response\Status('OK'),
                new Response\Status('OK'),
                ['PONG', 'PONG', 'PONG']
            );

        $mockConnection
            ->expects($this->exactly(4))
            ->method('write')
            ->withAnyParameters()
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new TimeoutException($mockConnection)),
                $this->throwException(new TimeoutException($mockConnection)),
                $this->throwException(new TimeoutException($mockConnection)),
                1000
            );

        $mockConnection
            ->expects($this->exactly(3))
            ->method('readResponse')
            ->withAnyParameters()
            ->willReturnOnConsecutiveCalls(
                "+QUEUED\r\n",
                "+QUEUED\r\n",
                "+QUEUED\r\n"
            );

        $mockConnection
            ->expects($this->atLeast(3))
            ->method('disconnect')
            ->withAnyParameters();

        $mockConnection
            ->expects($this->exactly(2))
            ->method('getParameters')
            ->willReturn($parameters);

        $pipeline = new Atomic(new Client($mockConnection));

        $responses = $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->ping();
            $pipe->ping();
            $pipe->ping();
        });

        $this->assertEquals(['PONG', 'PONG', 'PONG'], $responses);
    }

    /**
     * @group disconnected
     * @throws Exception
     */
    public function testRetryResendsMultiOnNewConnection(): void
    {
        $events = [];
        $reads = 0;
        $setCommand = new SET();
        $setCommand->setArguments(['key', 'value']);
        $setBuffer = $setCommand->serializeCommand();
        $parameters = new Parameters([
            'retry' => new Retry(new NoBackoff(), 1),
        ]);
        $mockConnection = $this->getMockConnection();

        $mockConnection
            ->method('getParameters')
            ->willReturn($parameters);

        $mockConnection
            ->method('executeCommand')
            ->willReturnCallback(static function (CommandInterface $command) use (&$events) {
                $events[] = $command->getId();

                return $command->getId() === 'EXEC' ? ['OK'] : new Response\Status('OK');
            });

        $mockConnection
            ->method('write')
            ->willReturnCallback(static function (string $buffer) use (&$events, $setBuffer): void {
                $events[] = $buffer === $setBuffer ? 'SET' : $buffer;
            });

        $mockConnection
            ->method('readResponse')
            ->willReturnCallback(function () use (&$reads, $mockConnection) {
                if (++$reads === 1) {
                    throw new ConnectionException($mockConnection, 'Connection failed');
                }

                return new Response\Status('QUEUED');
            });

        $mockConnection
            ->method('disconnect')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'disconnect';
            });

        $pipeline = new Atomic(new Client($mockConnection));

        $responses = $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->set('key', 'value');
        });

        $this->assertSame(['MULTI', 'SET', 'disconnect', 'MULTI', 'SET', 'EXEC'], $events);
        $this->assertEquals(['OK'], $responses);
    }

    /**
     * @group disconnected
     */
    public function testDoesNotRetryExecOnConnectionError(): void
    {
        $parameters = new Parameters([
            'retry' => new Retry(new NoBackoff(), 2),
        ]);
        $mockConnection = $this->getMockConnection();
        $mockConnection
            ->method('getParameters')
            ->willReturn($parameters);

        $mockConnection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                $this->throwException(new ConnectionException($mockConnection, 'Connection lost on EXEC'))
            );

        $mockConnection
            ->expects($this->once())
            ->method('write');

        $mockConnection
            ->expects($this->once())
            ->method('readResponse')
            ->willReturn(new Response\Status('QUEUED'));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Connection lost on EXEC');

        $pipeline = new Atomic(new Client($mockConnection));
        $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->set('key', 'value');
        });
    }

    /**
     * @group disconnected
     */
    public function testThrowsServerExceptionOnExecErrorResponse(): void
    {
        $mockConnection = $this->getMockConnection();
        $mockConnection
            ->method('getParameters')
            ->willReturn(new Parameters(['protocol' => 2]));

        $mockConnection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('EXEC')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                new Response\Error('EXECABORT Transaction discarded because of previous errors.')
            );

        $mockConnection
            ->expects($this->once())
            ->method('write');

        $mockConnection
            ->expects($this->once())
            ->method('readResponse')
            ->willReturn(new Response\Status('QUEUED'));

        $mockConnection
            ->expects($this->atLeastOnce())
            ->method('disconnect');

        $this->expectException(Response\ServerException::class);
        $this->expectExceptionMessage('EXECABORT Transaction discarded because of previous errors.');

        $pipeline = new Atomic(new Client($mockConnection));
        $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->set('key', 'value');
        });
    }

    /**
     * @group disconnected
     */
    public function testThrowsServerExceptionOnMultiErrorResponse(): void
    {
        $mockConnection = $this->getMockConnection();
        $mockConnection
            ->method('getParameters')
            ->willReturn(new Parameters([
                'retry' => new Retry(new NoBackoff(), 2),
            ]));

        $mockConnection
            ->expects($this->once())
            ->method('executeCommand')
            ->with($this->isRedisCommand('MULTI'))
            ->willReturn(new Response\Error("READONLY You can't write against a read only replica."));

        $mockConnection
            ->expects($this->never())
            ->method('write');

        $mockConnection
            ->expects($this->atLeastOnce())
            ->method('disconnect');

        $this->expectException(Response\ServerException::class);
        $this->expectExceptionMessage("READONLY You can't write against a read only replica.");

        $pipeline = new Atomic(new Client($mockConnection));
        $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->set('key', 'value');
        });
    }

    /**
     * @group disconnected
     */
    public function testDiscardFailureDuringQueueErrorDoesNotRetryPipeline(): void
    {
        $mockConnection = $this->getMockConnection();
        $mockConnection
            ->method('getParameters')
            ->willReturn(new Parameters([
                'retry' => new Retry(new NoBackoff(), 2),
            ]));

        $mockConnection
            ->expects($this->exactly(2))
            ->method('executeCommand')
            ->withConsecutive(
                [$this->isRedisCommand('MULTI')],
                [$this->isRedisCommand('DISCARD')]
            )
            ->willReturnOnConsecutiveCalls(
                new Response\Status('OK'),
                $this->throwException(new ConnectionException($mockConnection, 'Connection lost on DISCARD'))
            );

        $mockConnection
            ->expects($this->once())
            ->method('write');

        $mockConnection
            ->expects($this->once())
            ->method('readResponse')
            ->willReturn(new Response\Error('ERR syntax error'));

        $mockConnection
            ->expects($this->atLeastOnce())
            ->method('disconnect');

        $this->expectException(Response\ServerException::class);
        $this->expectExceptionMessage('ERR syntax error');

        $pipeline = new Atomic(new Client($mockConnection));
        $pipeline->execute(static function (Pipeline $pipe): void {
            $pipe->set('key', 'value');
        });
    }

    /**
     * @group connected
     */
    public function testReplicationExecutesPipelineWithCRLFValues(): void
    {
        $parameters = $this->getDefaultParametersArray();

        $client = new Client(
            ["tcp://{$parameters['host']}:{$parameters['port']}?role=master&database={$parameters['database']}&password={$parameters['password']}"],
            ['replication' => 'predis']
        );

        $results = $client->pipeline(static function (Pipeline $pipe): void {
            $pipe->set('foo', "bar\r\nbaz");
            $pipe->get('foo');
        });

        $expectedResults = [
            new Response\Status('OK'),
            "bar\r\nbaz",
        ];

        $this->assertSameValues($expectedResults, $results);
    }

    // ******************************************************************** //
    // ---- HELPER METHODS ------------------------------------------------ //
    // ******************************************************************** //

    /**
     * Returns a client instance connected to the specified Redis server.
     *
     * @param array $parameters Additional connection parameters
     * @param array $options    Additional client options
     *
     * @return ClientInterface
     */
    protected function getClient(array $parameters = [], array $options = []): ClientInterface
    {
        return $this->createClient($parameters, $options);
    }
}
