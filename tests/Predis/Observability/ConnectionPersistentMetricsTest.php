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
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use Predis\Client;
use Predis\CommunicationException;
use Predis\Connection\ConnectionException;
use Predis\Connection\Parameters;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Connection\Resource\StreamFactoryInterface;
use Predis\Connection\StreamConnection;
use PredisTestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Covers the db.client.connection.count and redis.client.connection.closed metrics
 * of the connection-persistent group.
 */
class ConnectionPersistentMetricsTest extends PredisTestCase
{
    /**
     * Changes applied to db.client.connection.count, as [amount, attributes] pairs.
     *
     * @var array
     */
    private $counts = [];

    /**
     * Attributes of the measurements recorded on redis.client.connection.closed.
     *
     * @var array
     */
    private $closed = [];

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
    public function testCreatesInstrumentsOnlyWhenConnectionPersistentGroupIsEnabled(): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter
            ->expects($this->once())
            ->method('createUpDownCounter')
            ->with('db.client.connection.count', '{connection}', $this->isType('string'))
            ->willReturn($this->createMock(UpDownCounterInterface::class));
        $meter
            ->expects($this->once())
            ->method('createCounter')
            ->with('redis.client.connection.closed', '{connection}', $this->isType('string'))
            ->willReturn($this->createMock(CounterInterface::class));

        $collector = new MetricsCollector($meter, new MetricsConfig([
            'enabled_metric_groups' => [MetricGroup::CONNECTION_PERSISTENT],
        ]));

        $this->assertTrue($collector->tracksConnections());

        $meter = $this->createMock(MeterInterface::class);
        $meter->expects($this->never())->method('createUpDownCounter');
        $meter->expects($this->never())->method('createCounter');

        $collector = new MetricsCollector($meter, new MetricsConfig(['enabled_metric_groups' => [MetricGroup::CONNECTION_BASIC]]));

        $this->assertFalse($collector->tracksConnections());
        // The group is not part of the defaults.
        $this->assertFalse((new MetricsConfig())->isGroupEnabled(MetricGroup::CONNECTION_PERSISTENT));
    }

    /**
     * @group disconnected
     */
    public function testCountsConnectionWhileItIsOpen(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('tcp://redis.example:6380?database=5');
        $connection->connect();
        $connection->connect();

        $attributes = [
            'db.system.name' => 'redis',
            'redis.client.library' => 'predis:' . Client::VERSION,
            'server.address' => 'redis.example',
            'server.port' => 6380,
            'db.namespace' => '5',
        ];

        $this->assertEquals([[1, $attributes]], $this->counts);
        $this->assertSame([], $this->closed);

        $connection->disconnect();
        $connection->disconnect();

        $this->assertEquals([[1, $attributes], [-1, $attributes]], $this->counts);
        // The SDK tells series apart by the order of their attributes too.
        $this->assertSame($this->counts[0][1], $this->counts[1][1]);
        $this->assertEquals(
            [$attributes + ['redis.client.connection.close.reason' => 'application_close']],
            $this->closed
        );

        $connection->connect();

        $this->assertSame([1, -1, 1], array_column($this->counts, 0));
    }

    /**
     * @group disconnected
     */
    public function testRecordsConnectionClosedWhenItIsDestroyed(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('unix:///tmp/redis.sock');
        $connection->connect();
        unset($connection);

        $this->assertSame([1, -1], array_column($this->counts, 0));
        $this->assertSame('/tmp/redis.sock', $this->counts[1][1]['server.address']);
        $this->assertArrayNotHasKey('server.port', $this->counts[1][1]);
        $this->assertSame(['application_close'], array_column($this->closed, 'redis.client.connection.close.reason'));
    }

    /**
     * @group disconnected
     */
    public function testReleasesPersistentConnectionWithoutClosingItWhenItIsDestroyed(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('tcp://127.0.0.1:6379?persistent=1');
        $connection->connect();
        unset($connection);

        $this->assertSame([1, -1], array_column($this->counts, 0));
        $this->assertSame([], $this->closed);
    }

    /**
     * @group disconnected
     */
    public function testRecordsPersistentConnectionClosedByApplication(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('tcp://127.0.0.1:6379?persistent=1');
        $connection->connect();
        $connection->disconnect();
        unset($connection);

        $this->assertSame([1, -1], array_column($this->counts, 0));
        $this->assertSame(['application_close'], array_column($this->closed, 'redis.client.connection.close.reason'));
    }

    /**
     * @group disconnected
     */
    public function testRecordsConnectionClosedByError(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('tcp://127.0.0.1:6379');
        $connection->connect();

        try {
            CommunicationException::handle(new ConnectionException($connection, 'Connection reset by peer'));
            $this->fail('Expected a ConnectionException');
        } catch (ConnectionException $exception) {
            // Expected.
        }

        $this->assertFalse($connection->isConnected());
        $this->assertSame([1, -1], array_column($this->counts, 0));
        $this->assertCount(1, $this->closed);
        $this->assertSame('error', $this->closed[0]['redis.client.connection.close.reason']);
        $this->assertSame('ConnectionException', $this->closed[0]['error.type']);
        $this->assertSame('network', $this->closed[0]['redis.client.errors.category']);

        // The error does not stick to the connection.
        $connection->connect();
        $connection->disconnect();

        $this->assertSame('application_close', $this->closed[1]['redis.client.connection.close.reason']);
        $this->assertArrayNotHasKey('error.type', $this->closed[1]);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresConnectionThatFailedToOpen(): void
    {
        $this->enableConnectionMetrics();

        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStream')->willThrowException(new StreamInitException('refused'));
        $connection = new StreamConnection($this->getParameters(), $factory);

        try {
            $connection->connect();
            $this->fail('Expected a StreamInitException');
        } catch (StreamInitException $exception) {
            // Expected.
        }

        $connection->disconnect();

        $this->assertSame([], $this->counts);
        $this->assertSame([], $this->closed);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresConnectionsWhenGroupIsDisabled(): void
    {
        $this->enableConnectionMetrics([MetricGroup::CONNECTION_BASIC]);

        $connection = $this->createConnection('tcp://127.0.0.1:6379');
        $connection->connect();
        $connection->disconnect();

        $this->assertSame([], $this->counts);
        $this->assertSame([], $this->closed);
    }

    /**
     * @group disconnected
     */
    public function testConnectionLeavesTheCountOfTheCollectorThatCountedIt(): void
    {
        $this->enableConnectionMetrics();

        $connection = $this->createConnection('tcp://127.0.0.1:6379');
        $connection->connect();

        $first = $this->counts;
        $this->counts = [];
        // Observability is initialized again while the connection is open.
        ObservabilityInstance::getInstance()->init(new OTelConfig());

        $connection->disconnect();

        $this->assertSame([1], array_column($first, 0));
        $this->assertSame([-1], array_column($this->counts, 0));
    }

    /**
     * @group disconnected
     */
    public function testRecordingFailureDoesNotBreakConnection(): void
    {
        $upDownCounter = $this->createMock(UpDownCounterInterface::class);
        $upDownCounter->method('add')->willThrowException(new RuntimeException('exporter failure'));
        $counter = $this->createMock(CounterInterface::class);
        $counter->method('add')->willThrowException(new RuntimeException('exporter failure'));
        $this->initObservability($upDownCounter, $counter, [MetricGroup::CONNECTION_PERSISTENT]);

        $connection = $this->createConnection('tcp://127.0.0.1:6379');
        $connection->connect();

        $this->assertTrue($connection->isConnected());

        $connection->disconnect();

        $this->assertFalse($connection->isConnected());
    }

    /**
     * Returns a connection whose stream never reaches a server.
     */
    private function createConnection(string $uri): StreamConnection
    {
        $factory = $this->createMock(StreamFactoryInterface::class);
        $factory->method('createStream')->willReturnCallback(function () {
            return $this->createMock(StreamInterface::class);
        });

        return new StreamConnection(Parameters::create($uri), $factory);
    }

    /**
     * Enables metrics with instruments that store what is recorded on them.
     *
     * @param string[] $groups
     */
    private function enableConnectionMetrics(array $groups = [MetricGroup::CONNECTION_PERSISTENT]): void
    {
        $upDownCounter = $this->createMock(UpDownCounterInterface::class);
        $upDownCounter->method('add')->willReturnCallback(function ($amount, $attributes) {
            $this->counts[] = [$amount, $attributes];
        });

        $counter = $this->createMock(CounterInterface::class);
        $counter->method('add')->willReturnCallback(function ($amount, $attributes) {
            $this->closed[] = $attributes;
        });

        $this->initObservability($upDownCounter, $counter, $groups);
    }

    private function initObservability(UpDownCounterInterface $upDownCounter, CounterInterface $counter, array $groups): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter->method('createUpDownCounter')->willReturn($upDownCounter);
        $meter->method('createCounter')->willReturn($counter);
        $provider = $this->createMock(MeterProviderInterface::class);
        $provider->method('getMeter')->willReturn($meter);

        ObservabilityInstance::getInstance()->init(new OTelConfig(
            new MetricsConfig(['enabled' => true, 'enabled_metric_groups' => $groups]),
            $provider
        ));
    }
}
