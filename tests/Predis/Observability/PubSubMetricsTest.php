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
use Predis\Client;
use Predis\Consumer\PubSub\Consumer as PubSubConsumer;
use Predis\Consumer\Push\Consumer as PushConsumer;
use Predis\Consumer\Push\PushResponse;
use Predis\Response\Error;
use PredisTestCase;
use RuntimeException;

/**
 * Covers the redis.client.pubsub.messages metric of the pubsub group.
 */
class PubSubMetricsTest extends PredisTestCase
{
    /**
     * Attributes of the messages added to the counter.
     *
     * @var array
     */
    private $messages = [];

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
    public function testCreatesCounterOnlyWhenPubSubGroupIsEnabled(): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter
            ->expects($this->once())
            ->method('createCounter')
            ->with('redis.client.pubsub.messages', '{message}', $this->isType('string'))
            ->willReturn($this->createMock(CounterInterface::class));

        new MetricsCollector($meter, new MetricsConfig(['enabled_metric_groups' => [MetricGroup::PUBSUB]]));

        $meter = $this->createMock(MeterInterface::class);
        $meter->expects($this->never())->method('createCounter');

        new MetricsCollector($meter, new MetricsConfig(['enabled_metric_groups' => [MetricGroup::COMMAND]]));

        $this->assertFalse((new MetricsConfig())->isGroupEnabled(MetricGroup::PUBSUB));
    }

    /**
     * @group disconnected
     */
    public function testCountsPublishedMessages(): void
    {
        $this->enablePubSubMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(1);
        $client = new Client($connection);

        $client->publish('channel:foo', 'hello');
        $client->spublish('channel:bar', 'hello');
        $client->get('channel:foo');

        $base = ['db.system.name' => 'redis', 'redis.client.library' => 'predis:' . Client::VERSION];

        $this->assertEquals([
            $base + [
                'redis.client.pubsub.message.direction' => 'out',
                'redis.client.pubsub.channel' => 'channel:foo',
                'redis.client.pubsub.sharded' => false,
            ],
            $base + [
                'redis.client.pubsub.message.direction' => 'out',
                'redis.client.pubsub.channel' => 'channel:bar',
                'redis.client.pubsub.sharded' => true,
            ],
        ], $this->messages);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresPublishThatFailed(): void
    {
        $this->enablePubSubMetrics();

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(new Error('ERR failed'));

        (new Client($connection, ['exceptions' => false]))->publish('channel:foo', 'hello');

        $this->assertSame([], $this->messages);
    }

    /**
     * @group disconnected
     */
    public function testCountsReceivedMessages(): void
    {
        $this->enablePubSubMetrics();

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection->method('read')->willReturnOnConsecutiveCalls(
            ['subscribe', 'channel:foo', 1],
            ['message', 'channel:foo', 'hello'],
            ['pmessage', 'channel:*', 'channel:bar', 'hello'],
            ['pong', '']
        );

        $pubsub = new PubSubConsumer(new Client($connection), ['subscribe' => 'channel:foo']);

        for ($i = 0; $i < 4; ++$i) {
            $pubsub->current();
        }

        $this->assertCount(2, $this->messages);
        $this->assertSame('in', $this->messages[0]['redis.client.pubsub.message.direction']);
        $this->assertSame('channel:foo', $this->messages[0]['redis.client.pubsub.channel']);
        $this->assertFalse($this->messages[0]['redis.client.pubsub.sharded']);
        // The channel the message was published to, not the pattern that matched it.
        $this->assertSame('channel:bar', $this->messages[1]['redis.client.pubsub.channel']);
    }

    /**
     * @group disconnected
     */
    public function testCountsMessagesReceivedByPushConsumer(): void
    {
        $this->enablePubSubMetrics();

        $connection = $this->getMockBuilder('Predis\Connection\NodeConnectionInterface')->getMock();
        $connection->method('read')->willReturnOnConsecutiveCalls(
            new PushResponse(['subscribe', 'channel:foo', 1]),
            new PushResponse(['message', 'channel:foo', 'hello']),
            new PushResponse(['pmessage', 'channel:*', 'channel:bar', 'hello']),
            new PushResponse(['invalidate', ['key']]),
            'PONG'
        );

        $push = new PushConsumer(new Client($connection));

        for ($i = 0; $i < 5; ++$i) {
            $push->current();
        }

        $this->assertCount(2, $this->messages);
        $this->assertSame('in', $this->messages[0]['redis.client.pubsub.message.direction']);
        $this->assertSame('channel:foo', $this->messages[0]['redis.client.pubsub.channel']);
        // The channel the message was published to, not the pattern that matched it.
        $this->assertSame('channel:bar', $this->messages[1]['redis.client.pubsub.channel']);
    }

    /**
     * @group disconnected
     */
    public function testHidesChannelNames(): void
    {
        $this->enablePubSubMetrics(['hide_pubsub_channel_names' => true]);

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(1);

        (new Client($connection))->publish('channel:foo', 'hello');

        $this->assertCount(1, $this->messages);
        $this->assertArrayNotHasKey('redis.client.pubsub.channel', $this->messages[0]);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresMessagesWhenGroupIsDisabled(): void
    {
        $this->enablePubSubMetrics(['enabled_metric_groups' => [MetricGroup::RESILIENCY]]);

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(1);

        (new Client($connection))->publish('channel:foo', 'hello');

        $this->assertSame([], $this->messages);
    }

    /**
     * @group disconnected
     */
    public function testRecordingFailureDoesNotBreakCommand(): void
    {
        $counter = $this->createMock(CounterInterface::class);
        $counter->expects($this->once())->method('add')->willThrowException(new RuntimeException('exporter failure'));
        $this->initObservability($counter, []);

        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn(1);

        $this->assertSame(1, (new Client($connection))->publish('channel:foo', 'hello'));
    }

    /**
     * Enables metrics with a counter that stores what is added to it.
     */
    private function enablePubSubMetrics(array $options = []): void
    {
        $counter = $this->createMock(CounterInterface::class);
        $counter->method('add')->willReturnCallback(function ($amount, $attributes): void {
            $this->messages[] = $attributes;
        });

        $this->initObservability($counter, $options);
    }

    private function initObservability(CounterInterface $counter, array $options): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter->method('createCounter')->willReturn($counter);
        $provider = $this->createMock(MeterProviderInterface::class);
        $provider->method('getMeter')->willReturn($meter);

        ObservabilityInstance::getInstance()->init(new OTelConfig(
            new MetricsConfig($options + ['enabled' => true, 'enabled_metric_groups' => [MetricGroup::PUBSUB]]),
            $provider
        ));
    }
}
