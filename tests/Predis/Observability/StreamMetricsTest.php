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

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use Predis\Client;
use PredisTestCase;
use RuntimeException;

/**
 * Covers the redis.client.stream.lag metric of the streaming group.
 */
class StreamMetricsTest extends PredisTestCase
{
    /**
     * Measurements recorded on the histogram, as [lag, attributes] pairs.
     *
     * @var array
     */
    private $lags = [];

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
    public function testCreatesHistogramOnlyWhenStreamingGroupIsEnabled(): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter
            ->expects($this->once())
            ->method('createHistogram')
            ->with('redis.client.stream.lag', 's', $this->isType('string'), ['ExplicitBucketBoundaries' => [1, 60]])
            ->willReturn($this->createMock(HistogramInterface::class));

        new MetricsCollector($meter, new MetricsConfig([
            'enabled_metric_groups' => [MetricGroup::STREAMING],
            'buckets_stream_processing_duration' => [1, 60],
        ]));

        $meter = $this->createMock(MeterInterface::class);
        $meter->expects($this->never())->method('createHistogram');

        new MetricsCollector($meter, new MetricsConfig(['enabled_metric_groups' => [MetricGroup::RESILIENCY]]));

        $this->assertFalse((new MetricsConfig())->isGroupEnabled(MetricGroup::STREAMING));
    }

    /**
     * @group disconnected
     */
    public function testRecordsLagOfEachEntryReadFromStreams(): void
    {
        $this->enableStreamMetrics();

        // Two streams, the entries of the first one are 5 and 2 seconds old.
        $response = [
            ['stream:foo', [[$this->entryId(5), ['field', 'value']], [$this->entryId(2), ['field', 'value']]]],
            ['stream:bar', [[$this->entryId(0), ['field', 'value']]]],
        ];

        $this->clientReturning($response)->xread(null, null, ['stream:foo', 'stream:bar'], '0', '0');

        $this->assertCount(3, $this->lags);
        $this->assertEqualsWithDelta(5, $this->lags[0][0], 1);
        $this->assertEqualsWithDelta(2, $this->lags[1][0], 1);
        $this->assertEqualsWithDelta(0, $this->lags[2][0], 1);

        $this->assertEquals([
            'db.system.name' => 'redis',
            'redis.client.library' => 'predis:' . Client::VERSION,
            'redis.client.stream.name' => 'stream:foo',
        ], $this->lags[0][1]);
        $this->assertSame('stream:bar', $this->lags[2][1]['redis.client.stream.name']);
    }

    /**
     * @group disconnected
     */
    public function testRecordsConsumerGroup(): void
    {
        $this->enableStreamMetrics();

        $response = [['stream:foo', [[$this->entryId(1), ['field', 'value']]]]];

        $this->clientReturning($response)->xreadgroup('workers', 'worker-1', null, null, false, 'stream:foo', '>');

        $this->assertCount(1, $this->lags);
        $this->assertSame('workers', $this->lags[0][1]['redis.client.stream.consumer_group']);
        $this->assertSame('stream:foo', $this->lags[0][1]['redis.client.stream.name']);
    }

    /**
     * @group disconnected
     */
    public function testReadsStreamsReturnedAsMap(): void
    {
        $this->enableStreamMetrics();

        // RESP3 returns streams as a map, Relay also returns entries as a map.
        $response = [
            'stream:foo' => [[$this->entryId(1), ['field', 'value']]],
            'stream:bar' => [$this->entryId(1) => ['field' => 'value']],
        ];

        $this->clientReturning($response)->xreadgroup('workers', 'worker-1', null, null, false, 'stream:foo', 'stream:bar', '>', '>');

        $this->assertSame(['stream:foo', 'stream:bar'], array_column(array_column($this->lags, 1), 'redis.client.stream.name'));
    }

    /**
     * @group disconnected
     */
    public function testReadsIdOfEntryReturnedAsMapFromItsKey(): void
    {
        $this->enableStreamMetrics();

        // With Relay a field named "0" sits where the ID is in a [id, fields] pair.
        $response = ['stream:foo' => [
            $this->entryId(1) => ['0' => $this->entryId(3600)],
            $this->entryId(2) => ['0' => 'value'],
        ]];

        $this->clientReturning($response)->xread(null, null, ['stream:foo'], '0');

        $this->assertCount(2, $this->lags);
        $this->assertLessThan(60, $this->lags[0][0]);
        $this->assertLessThan(60, $this->lags[1][0]);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresEntryWithoutTimeInItsId(): void
    {
        $this->enableStreamMetrics();

        $response = [['stream:foo', [
            ['not-an-id', ['field', 'value']],
            [$this->entryId(1), ['field', 'value']],
        ]]];

        $this->clientReturning($response)->xread(null, null, ['stream:foo'], '0');

        $this->assertCount(1, $this->lags);
        $this->assertLessThan(60, $this->lags[0][0]);
    }

    /**
     * @group disconnected
     */
    public function testNeverRecordsNegativeLag(): void
    {
        $this->enableStreamMetrics();

        // The clock of the server is ahead of ours.
        $this->clientReturning([['stream:foo', [[$this->entryId(-60), ['field', 'value']]]]])
            ->xread(null, null, ['stream:foo'], '0');

        $this->assertSame(0, $this->lags[0][0]);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresReadThatReturnedNothing(): void
    {
        $this->enableStreamMetrics();

        $this->clientReturning(null)->xread(null, 10, ['stream:foo'], '$');
        $this->clientReturning(null)->xreadgroup('workers', 'worker-1', null, 10, false, 'stream:foo', '>');

        $this->assertSame([], $this->lags);
    }

    /**
     * @group disconnected
     */
    public function testHidesStreamNames(): void
    {
        $this->enableStreamMetrics(['hide_stream_names' => true]);

        $this->clientReturning([['stream:foo', [[$this->entryId(1), ['field', 'value']]]]])
            ->xread(null, null, ['stream:foo'], '0');

        $this->assertCount(1, $this->lags);
        $this->assertArrayNotHasKey('redis.client.stream.name', $this->lags[0][1]);
    }

    /**
     * @group disconnected
     */
    public function testIgnoresStreamsWhenGroupIsDisabled(): void
    {
        $this->enableStreamMetrics(['enabled_metric_groups' => [MetricGroup::RESILIENCY]]);

        $this->clientReturning([['stream:foo', [[$this->entryId(1), ['field', 'value']]]]])
            ->xread(null, null, ['stream:foo'], '0');

        $this->assertSame([], $this->lags);
    }

    /**
     * @group disconnected
     */
    public function testRecordingFailureDoesNotBreakCommand(): void
    {
        $histogram = $this->createMock(HistogramInterface::class);
        $histogram->expects($this->once())->method('record')->willThrowException(new RuntimeException('exporter failure'));
        $this->initObservability($histogram, []);

        $id = $this->entryId(1);
        $response = $this->clientReturning([['stream:foo', [[$id, ['field', 'value']]]]])
            ->xread(null, null, ['stream:foo'], '0');

        $this->assertSame(['stream:foo' => [[$id, ['field', 'value']]]], $response);
    }

    /**
     * Returns the ID of a stream entry created the given number of seconds ago.
     */
    private function entryId(int $secondsAgo): string
    {
        return (int) ((microtime(true) - $secondsAgo) * 1000) . '-0';
    }

    /**
     * Returns a client whose connection answers every command with the given response.
     *
     * @param mixed $response
     */
    private function clientReturning($response): Client
    {
        $connection = $this->getMockConnection('tcp://127.0.0.1:6379');
        $connection->method('executeCommand')->willReturn($response);

        return new Client($connection);
    }

    /**
     * Enables metrics with a histogram that stores what is recorded on it.
     */
    private function enableStreamMetrics(array $options = []): void
    {
        $histogram = $this->createMock(HistogramInterface::class);
        $histogram->method('record')->willReturnCallback(function ($amount, $attributes): void {
            $this->lags[] = [$amount, $attributes];
        });

        $this->initObservability($histogram, $options);
    }

    private function initObservability(HistogramInterface $histogram, array $options): void
    {
        $meter = $this->createMock(MeterInterface::class);
        $meter->method('createHistogram')->willReturn($histogram);
        $provider = $this->createMock(MeterProviderInterface::class);
        $provider->method('getMeter')->willReturn($meter);

        ObservabilityInstance::getInstance()->init(new OTelConfig(
            new MetricsConfig($options + ['enabled' => true, 'enabled_metric_groups' => [MetricGroup::STREAMING]]),
            $provider
        ));
    }
}
