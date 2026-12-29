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

namespace Predis\Observability;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Configuration\Options;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\ConnectionException;
use Predis\Connection\FactoryInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Parameters;
use Predis\Connection\Resource\StreamFactoryInterface;
use Predis\Connection\StreamConnection;
use Predis\Consumer\PubSub\Consumer as PubSubConsumer;
use Predis\Consumer\Push\Consumer as PushConsumer;
use Predis\Consumer\Push\PushResponse;
use Predis\PredisException;
use Predis\Response\Error;
use Predis\Response\ServerException;
use Predis\Response\Status;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\NoBackoff;
use PredisTestCase;
use Psr\Http\Message\StreamInterface;

/**
 * Covers the custom attributes a client adds to its own metrics with the "otel_config" option.
 */
class ClientAttributesTest extends PredisTestCase
{
    /**
     * Attributes of every measurement, grouped by the name of the instrument.
     *
     * @var array<string, array>
     */
    private $recorded = [];

    protected function setUp(): void
    {
        if (!interface_exists(MeterProviderInterface::class)) {
            $this->markTestSkipped('The OpenTelemetry API is not installed.');
        }
    }

    protected function tearDown(): void
    {
        ObservabilityInstance::getInstance()->init(new OTelConfig());
    }

    /**
     * @group disconnected
     */
    public function testReadsAttributesFromOptionsOfClient(): void
    {
        $this->assertSame([], OTelConfig::clientAttributes(new Options()));
        $this->assertSame(['tenant' => 'a'], OTelConfig::clientAttributes(new Options($this->otelConfig(['tenant' => 'a']))));
    }

    /**
     * @group disconnected
     */
    public function testAddsAttributesToMetricsOfClientOnly(): void
    {
        $this->enableMetrics(['custom_attributes' => ['environment' => 'test']]);

        $this->clientReturning('bar', ['tenant' => 'a'])->get('foo');
        $this->clientReturning('bar')->get('foo');

        [$tagged, $plain] = $this->recorded['db.client.operation.duration'];

        $this->assertSame('a', $tagged['tenant']);
        $this->assertSame('test', $tagged['environment']);
        $this->assertArrayNotHasKey('tenant', $plain);
        $this->assertSame('test', $plain['environment']);
    }

    /**
     * @group disconnected
     */
    public function testAttributesOfClientWinOverTheOnesOfConfigurationAndBuiltInOnes(): void
    {
        $this->enableMetrics(['custom_attributes' => ['region' => 'process', 'db.system.name' => 'process']]);

        $this->clientReturning('bar', ['region' => 'client', 'db.operation.name' => 'client'])->get('foo');

        $attributes = $this->recorded['db.client.operation.duration'][0];

        $this->assertSame('client', $attributes['region']);
        $this->assertSame('client', $attributes['db.operation.name']);
        $this->assertSame('process', $attributes['db.system.name']);
        $this->assertSame('predis:' . Client::VERSION, $attributes['redis.client.library']);
    }

    /**
     * @group disconnected
     */
    public function testReadsOnlyCustomAttributesFromConfigurationOfClient(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn('bar');

        $client = new Client($connection, ['otel_config' => new OTelConfig(new MetricsConfig([
            'enabled' => false,
            'enabled_metric_groups' => [MetricGroup::STREAMING],
            'exclude_commands' => ['GET'],
            'custom_attributes' => ['tenant' => 'a'],
        ]))]);

        $client->get('foo');

        $this->assertSame('a', $this->recorded['db.client.operation.duration'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testConfigurationOfClientDoesNotEnableMetrics(): void
    {
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn('bar');

        $client = new Client($connection, ['otel_config' => new OTelConfig(new MetricsConfig([
            'enabled' => true,
            'custom_attributes' => ['tenant' => 'a'],
        ]))]);

        $this->assertSame('bar', $client->get('foo'));
        $this->assertFalse(ObservabilityInstance::getInstance()->isEnabled());
    }

    /**
     * @group disconnected
     */
    public function testErrorsReturnedAndRetriedCarryAttributesOfClient(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockConnection(['retry' => new Retry(new NoBackoff(), 1)]);
        $connection
            ->method('executeCommand')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new ConnectionException($connection, 'boom')),
                new Error('WRONGTYPE Operation against a key')
            );

        try {
            (new Client($connection, $this->otelConfig(['tenant' => 'a'])))->get('foo');
            $this->fail('Expected a ServerException');
        } catch (ServerException $exception) {
            // Expected.
        }

        [$retried, $returned] = $this->recorded['redis.client.errors'];

        $this->assertTrue($retried['redis.client.errors.internal']);
        $this->assertSame('a', $retried['tenant']);
        $this->assertFalse($returned['redis.client.errors.internal']);
        $this->assertSame('a', $returned['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testClusterRedirectionCarriesAttributesOfClient(): void
    {
        $this->enableMetrics();

        $owner = $this->getMockConnection('tcp://127.0.0.1:6379');
        $owner->method('executeCommand')->willReturn(new Error('MOVED 1970 127.0.0.1:6380'));

        $target = $this->getMockConnection('tcp://127.0.0.1:6380');
        $target->method('executeCommand')->willReturn('bar');

        $cluster = new RedisCluster($this->createMock(FactoryInterface::class), new Parameters());
        $cluster->useClusterSlots(false);
        $cluster->add($owner);
        $cluster->add($target);

        $this->assertSame('bar', (new Client($cluster, $this->otelConfig(['tenant' => 'a'])))->get('node:1001'));

        $this->assertSame('MOVED', $this->recorded['redis.client.errors'][0]['db.response.status_code']);
        $this->assertSame('a', $this->recorded['redis.client.errors'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testConnectionOpenedByClientCarriesItsAttributes(): void
    {
        $this->enableMetrics();

        // Opened explicitly.
        (new Client($this->createStreamConnection(), $this->otelConfig(['tenant' => 'a'])))->connect();

        // Opened by the first command, as connections are lazy.
        $lazy = $this->createStreamConnection();
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturnCallback(static function () use ($lazy) {
            $lazy->connect();

            return 'bar';
        });

        (new Client($connection, $this->otelConfig(['tenant' => 'b'])))->get('foo');

        // Opened without a client.
        $this->createStreamConnection()->connect();

        [$explicit, $byCommand, $direct] = $this->recorded['db.client.connection.create_time'];

        $this->assertSame('a', $explicit['tenant']);
        $this->assertSame('b', $byCommand['tenant']);
        $this->assertArrayNotHasKey('tenant', $direct);
    }

    /**
     * @group disconnected
     */
    public function testPipelineCarriesAttributesOfItsClient(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('readResponse')->willReturn('bar');

        $this->clientOf($connection, ['tenant' => 'a'])->pipeline(function ($pipe): void {
            $pipe->get('foo');
        });

        $attributes = $this->recorded['db.client.operation.duration'][0];

        $this->assertSame('PIPELINE', $attributes['db.operation.name']);
        $this->assertSame('a', $attributes['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testTransactionCarriesAttributesOfItsClient(): void
    {
        $this->enableMetrics();

        $this->clientOf($this->transactionalConnection(), ['tenant' => 'a'])->transaction(function ($tx): void {
            $tx->set('foo', 'bar');
        });

        $attributes = $this->recorded['db.client.operation.duration'][0];

        $this->assertSame('MULTI', $attributes['db.operation.name']);
        $this->assertSame('a', $attributes['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testErrorRaisedWhileBuildingFluentTransactionCarriesAttributesOfItsClient(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(new Error('NOAUTH Authentication required.'));

        try {
            $this->clientOf($connection, ['tenant' => 'a'])->transaction()->set('foo', 'bar');
            $this->fail('Expected an exception');
        } catch (PredisException $exception) {
            // Expected.
        }

        $this->assertSame('a', $this->recorded['redis.client.errors'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testConnectionOpenedByWatchCarriesAttributesOfItsClient(): void
    {
        $this->enableMetrics();

        $lazy = $this->createStreamConnection();
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturnCallback(static function () use ($lazy) {
            $lazy->connect();

            return new Status('OK');
        });

        $this->clientOf($connection, ['tenant' => 'a'])->transaction(['cas' => true])->watch('foo');

        $this->assertSame('a', $this->recorded['db.client.connection.create_time'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testClientUsedInsideTransactionOfAnotherOneKeepsItsOwnAttributes(): void
    {
        $this->enableMetrics();

        $tagged = $this->clientReturning('bar', ['tenant' => 'b']);
        $plain = $this->clientReturning('bar');

        $this->clientOf($this->transactionalConnection(), ['tenant' => 'a'])->transaction(
            function ($tx) use ($tagged, $plain): void {
                $tagged->get('foo');
                $plain->get('foo');
                $tx->set('foo', 'bar');
            }
        );

        [$first, $second, $transaction] = $this->recorded['db.client.operation.duration'];

        $this->assertSame('b', $first['tenant']);
        $this->assertArrayNotHasKey('tenant', $second);
        $this->assertSame('MULTI', $transaction['db.operation.name']);
        $this->assertSame('a', $transaction['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testPublishedAndReceivedMessagesCarryAttributesOfClient(): void
    {
        $this->enableMetrics();

        $this->clientReturning(1, ['tenant' => 'a'])->publish('channel:foo', 'hello');

        $connection = $this->getMockBuilder(NodeConnectionInterface::class)->getMock();
        $connection->method('read')->willReturn(['message', 'channel:foo', 'hello']);

        (new PubSubConsumer(new Client($connection, $this->otelConfig(['tenant' => 'b']))))->current();

        [$published, $received] = $this->recorded['redis.client.pubsub.messages'];

        $this->assertSame('out', $published['redis.client.pubsub.message.direction']);
        $this->assertSame('a', $published['tenant']);
        $this->assertSame('in', $received['redis.client.pubsub.message.direction']);
        $this->assertSame('b', $received['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testConsumerReadsAttributesOfClientOnce(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockBuilder(NodeConnectionInterface::class)->getMock();
        $connection->method('read')->willReturn(['message', 'channel:foo', 'hello']);

        $client = $this->getMockBuilder(Client::class)
            ->setConstructorArgs([$connection, $this->otelConfig(['tenant' => 'b'])])
            ->onlyMethods(['getOptions'])
            ->getMock();
        $client
            ->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options($this->otelConfig(['tenant' => 'b'])));

        $consumer = new PubSubConsumer($client);
        $consumer->current();
        $consumer->next();
        $consumer->current();

        $this->assertSame(['b', 'b'], array_column($this->recorded['redis.client.pubsub.messages'], 'tenant'));
    }

    /**
     * @group disconnected
     */
    public function testMessageReceivedByPushConsumerCarriesAttributesOfClient(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockBuilder(NodeConnectionInterface::class)->getMock();
        $connection->method('read')->willReturn(new PushResponse(['message', 'channel:foo', 'hello']));

        (new PushConsumer(new Client($connection, $this->otelConfig(['tenant' => 'b']))))->current();
        // The attributes of the client do not leak to what is recorded next.
        $this->clientReturning(1)->publish('channel:foo', 'hello');

        [$received, $published] = $this->recorded['redis.client.pubsub.messages'];

        $this->assertSame('in', $received['redis.client.pubsub.message.direction']);
        $this->assertSame('b', $received['tenant']);
        $this->assertArrayNotHasKey('tenant', $published);
    }

    /**
     * @group disconnected
     */
    public function testConnectionOpenedBySubscriptionCarriesAttributesOfClient(): void
    {
        $this->enableMetrics();

        $lazy = $this->createStreamConnection();
        $connection = $this->getMockBuilder(NodeConnectionInterface::class)->getMock();
        $connection->method('writeRequest')->willReturnCallback(static function () use ($lazy): void {
            $lazy->connect();
        });

        $pubsub = new PubSubConsumer(new Client($connection, $this->otelConfig(['tenant' => 'a'])));
        $pubsub->subscribe('channel:foo');

        $this->assertSame('a', $this->recorded['db.client.connection.create_time'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testStreamLagCarriesAttributesOfClient(): void
    {
        $this->enableMetrics();

        $entryId = (int) (microtime(true) * 1000) . '-0';

        $this->clientReturning([['stream:foo', [[$entryId, ['field', 'value']]]]], ['tenant' => 'a'])
            ->xread(null, null, ['stream:foo'], '0');

        $this->assertSame('a', $this->recorded['redis.client.stream.lag'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testClientDerivedFromAnotherOneSharesItsAttributes(): void
    {
        $this->enableMetrics();

        foreach ($this->clientReturning('bar', ['tenant' => 'a']) as $nodeClient) {
            $nodeClient->get('foo');
        }

        $this->assertSame('a', $this->recorded['db.client.operation.duration'][0]['tenant']);
    }

    /**
     * @group disconnected
     */
    public function testAttributesOfClientAreDroppedOnceItIsDone(): void
    {
        $this->enableMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willThrowException(new ConnectionException($connection, 'boom'));

        try {
            (new Client($connection, $this->otelConfig(['tenant' => 'a'])))->get('foo');
            $this->fail('Expected a ConnectionException');
        } catch (ConnectionException $exception) {
            // Expected.
        }

        $this->assertSame('a', $this->recorded['db.client.operation.duration'][0]['tenant']);
        $this->assertArrayNotHasKey('tenant', ObservabilityInstance::getInstance()->getCollector()->buildAttributes());
    }

    /**
     * Returns the client options that give the custom attributes to a client.
     *
     * @param  array<string, mixed> $attributes
     * @return array
     */
    private function otelConfig(array $attributes): array
    {
        return ['otel_config' => new OTelConfig(new MetricsConfig(['custom_attributes' => $attributes]))];
    }

    /**
     * Returns a client on the given connection, with the given custom attributes.
     *
     * @param NodeConnectionInterface $connection
     * @param array<string, mixed>    $attributes
     */
    private function clientOf(NodeConnectionInterface $connection, array $attributes): Client
    {
        return new Client($connection, $this->otelConfig($attributes));
    }

    /**
     * Returns a client whose connection answers every command with the given response.
     *
     * @param mixed                     $response
     * @param array<string, mixed>|null $attributes Custom attributes of the client, none when omitted.
     */
    private function clientReturning($response, ?array $attributes = null): Client
    {
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn($response);

        return new Client($connection, $attributes === null ? [] : $this->otelConfig($attributes));
    }

    /**
     * Returns a connection that answers the commands of a transaction.
     */
    private function transactionalConnection(): NodeConnectionInterface
    {
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('isConnected')->willReturn(true);
        $connection
            ->method('executeCommand')
            ->willReturnCallback(static function (CommandInterface $command) {
                switch ($command->getId()) {
                    case 'MULTI':
                        return new Status('OK');
                    case 'EXEC':
                        return [new Status('OK')];
                    default:
                        return new Status('QUEUED');
                }
            });

        return $connection;
    }

    /**
     * Returns a connection that opens on a stream that is never used.
     */
    private function createStreamConnection(): StreamConnection
    {
        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStream')->willReturnCallback(function () {
            return $this->createMock(StreamInterface::class);
        });

        return new StreamConnection(Parameters::create('tcp://127.0.0.1:6379'), $factory);
    }

    /**
     * Enables every metric group with instruments that store the attributes recorded on them.
     *
     * @param array $options Additional metrics options.
     */
    private function enableMetrics(array $options = []): void
    {
        $meter = $this->createMock(MeterInterface::class);

        $meter->method('createCounter')->willReturnCallback(function ($name) {
            $counter = $this->createMock(CounterInterface::class);
            $counter->method('isEnabled')->willReturn(true);
            $counter->method('add')->willReturnCallback(function ($amount, $attributes) use ($name): void {
                $this->recorded[$name][] = $attributes;
            });

            return $counter;
        });

        $meter->method('createHistogram')->willReturnCallback(function ($name) {
            $histogram = $this->createMock(HistogramInterface::class);
            $histogram->method('isEnabled')->willReturn(true);
            $histogram->method('record')->willReturnCallback(function ($amount, $attributes) use ($name): void {
                $this->recorded[$name][] = $attributes;
            });

            return $histogram;
        });

        $provider = $this->createMock(MeterProviderInterface::class);
        $provider->method('getMeter')->willReturn($meter);

        ObservabilityInstance::getInstance()->init(new OTelConfig(
            new MetricsConfig($options + ['enabled' => true, 'enabled_metric_groups' => MetricGroup::ALL]),
            $provider
        ));
    }
}
