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

namespace Predis\Consumer\Push;

use PHPUnit\Framework\MockObject\MockObject;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Parameters;
use Predis\Connection\StreamConnection;
use PredisTestCase;
use RuntimeException;

class ConsumerTest extends PredisTestCase
{
    /**
     * @var MockObject&ClientInterface&MockObject
     */
    private $mockClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockClient = $this->getMockBuilder(ClientInterface::class)->getMock();
    }

    /**
     * @dataProvider responseProvider
     * @group disconnected
     * @param       $readData
     * @param       $expectedResponse
     * @return void
     */
    public function testCurrentReturnsResponseFromServer($readData, $expectedResponse): void
    {
        $mockConnection = $this->getMockBuilder(NodeConnectionInterface::class)->getMock();
        $mockConnection
            ->expects($this->once())
            ->method('read')
            ->withAnyParameters()
            ->willReturn($readData);

        $this->mockClient
            ->expects($this->atLeastOnce())
            ->method('getConnection')
            ->withAnyParameters()
            ->willReturn($mockConnection);

        $consumer = new Consumer($this->mockClient);

        $this->assertSame($expectedResponse, $consumer->current());
    }

    /**
     * @group disconnected
     * @return void
     */
    public function testConstructCallsGivenCallbackOnObjectInstantiation(): void
    {
        $this->mockClient
            ->expects($this->once())
            ->method('disconnect')
            ->withAnyParameters();

        $callback = static function (ClientInterface $client) {
            $client->disconnect();
        };

        new Consumer($this->mockClient, $callback);
    }

    public function responseProvider(): array
    {
        $pushResponse = new PushResponse(['messageType', 'payload']);

        return [
            'with push response' => [$pushResponse, $pushResponse],
            'with another response' => ['string', null],
        ];
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 6.0.0
     */
    public function testInvalidationReadByAnotherCommandIsQueuedForTheConsumerResp3(): void
    {
        $client = $this->createClient(['protocol' => 3]);
        $other = $this->createClient(['protocol' => 3], null, false);

        $client->set('key:1', 'one');
        $client->set('key:2', 'two');
        $push = $client->push(static function (ClientInterface $client) {
            $client->executeRaw(['CLIENT', 'TRACKING', 'ON']);
            $client->get('key:1');
        });

        // The invalidation for key:1 arrives before the reply to GET key:2.
        $other->set('key:1', 'changed');
        usleep(100000);
        $this->assertSame('two', $client->get('key:2'));

        $notification = $push->current();
        $this->assertSame('invalidate', $notification->getDataType());
        $this->assertSame([['key:1']], $notification->getPayload());
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 6.0.0
     */
    public function testReplacedConsumerDoesNotRemoveTheCallbackOfTheNewOneResp3(): void
    {
        $client = $this->createClient(['protocol' => 3]);
        $other = $this->createClient(['protocol' => 3], null, false);

        $client->set('key:1', 'one');
        $client->set('key:2', 'two');
        $push = $client->push(static function (ClientInterface $client) {
            $client->executeRaw(['CLIENT', 'TRACKING', 'ON']);
            $client->get('key:1');
        });

        // The first consumer is destroyed after the second one is created.
        $push = $client->push();

        $other->set('key:1', 'changed');
        usleep(100000);
        $this->assertSame('two', $client->get('key:2'));

        $this->assertSame('invalidate', $push->current()->getDataType());
    }

    /**
     * @group disconnected
     */
    public function testPushCallbackIsRemovedWhenThePreLoopCallbackThrows(): void
    {
        $connection = new StreamConnection(new Parameters());
        $this->mockClient
            ->method('getConnection')
            ->willReturn($connection);

        try {
            new Consumer($this->mockClient, static function () {
                throw new RuntimeException('preLoopCallback failed');
            });
            $this->fail('The exception of the preLoopCallback was not rethrown');
        } catch (RuntimeException $exception) {
            $this->assertSame('preLoopCallback failed', $exception->getMessage());
        }

        $this->assertNull($connection->getPushCallback());
    }

    /**
     * @group connected
     * @group cluster
     * @group relay-incompatible
     * @requiresRedisVersion >= 6.0.0
     */
    public function testInvalidationReadByAnotherCommandIsQueuedForTheConsumerOnClusterResp3(): void
    {
        $options = ['cluster' => 'redis', 'parameters' => ['protocol' => 3]];
        $client = new Client($this->getDefaultParametersArray(), $options);
        $other = new Client($this->getDefaultParametersArray(), $options);

        // The hash tag keeps every key on the same node.
        $client->set('{push}:1', 'one');
        $client->set('{push}:2', 'two');
        $client->set('{push}:3', 'three');
        $push = $client->push(static function (ClientInterface $client) {
            $client->getConnection()->executeCommandOnEachNode(
                $client->createCommand('CLIENT', ['TRACKING', 'ON'])
            );
            $client->get('{push}:1');
            $client->get('{push}:3');
        });

        // The invalidation for {push}:1 arrives before the reply to GET
        // {push}:2, the one for {push}:3 stays in the socket.
        $other->set('{push}:1', 'changed');
        usleep(100000);
        $this->assertSame('two', $client->get('{push}:2'));
        $other->set('{push}:3', 'changed');
        usleep(100000);

        $notification = $push->current();
        $this->assertSame('invalidate', $notification->getDataType());
        $this->assertSame([['{push}:1']], $notification->getPayload());
    }
}
