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

use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use Predis\Response\ServerException;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\NoBackoff;
use PredisTestCase;

/**
 * Exports metrics with the OpenTelemetry SDK over OTLP to a collector, then reads them back
 * from the Prometheus endpoint of the collector (see .github/otel-collector.yml).
 *
 * @group otel
 */
class OTelIntegrationTest extends PredisTestCase
{
    /**
     * @var string
     */
    private $runId;

    protected function setUp(): void
    {
        if (!class_exists(MetricExporter::class)) {
            $this->markTestSkipped('The OpenTelemetry SDK and OTLP exporter are not installed.');
        }

        // Applies @requiresRedisVersion.
        parent::setUp();

        // The collector keeps the series of previous runs, this label tells ours apart.
        $this->runId = uniqid('predis');
    }

    protected function tearDown(): void
    {
        ObservabilityInstance::getInstance()->init(new OTelConfig());
    }

    /**
     * @group connected
     */
    public function testExportsOperationDurationThroughCollector(): void
    {
        $client = $this->createClient();

        $this->initObservability([MetricGroup::COMMAND, MetricGroup::RESILIENCY]);

        $client->set('otel:string', 'bar');
        $client->get('otel:string');

        try {
            $client->lpush('otel:string', 'x');
            $this->fail('LPUSH on a string key should fail');
        } catch (ServerException $exception) {
            // Recorded as a failed operation.
        }

        $client->pipeline(function ($pipeline) {
            $pipeline->set('otel:counter', 1);
            $pipeline->incr('otel:counter');
            $pipeline->get('otel:counter');
        });

        $client->transaction(function ($transaction) {
            $transaction->incr('otel:counter');
        });

        $this->assertTrue(ObservabilityInstance::getInstance()->forceFlush());

        $name = 'db_client_operation_duration_seconds';
        $series = $this->scrape($name . '_count', 5);

        $node = [
            'db_system_name' => 'redis',
            'redis_client_library' => 'predis:' . \Predis\Client::VERSION,
            'db_namespace' => (string) constant('REDIS_SERVER_DBNUM'),
            'server_address' => constant('REDIS_SERVER_HOST'),
            'server_port' => (string) constant('REDIS_SERVER_PORT'),
            'network_peer_address' => constant('REDIS_SERVER_HOST'),
            'network_peer_port' => (string) constant('REDIS_SERVER_PORT'),
            'redis_client_operation_retry_attempts' => '0',
        ];

        $this->assertSeries($series, $name . '_count', ['db_operation_name' => 'SET'] + $node);
        $this->assertSeries($series, $name . '_count', ['db_operation_name' => 'GET'] + $node);
        $this->assertSeries($series, $name . '_count', [
            'db_operation_name' => 'LPUSH',
            'error_type' => 'ServerException',
            'db_response_status_code' => 'WRONGTYPE',
            'redis_client_errors_category' => 'server',
        ] + $node);
        $this->assertSeries($series, $name . '_count', ['db_operation_name' => 'PIPELINE', 'db_operation_batch_size' => '3'] + $node);
        $this->assertSeries($series, $name . '_count', ['db_operation_name' => 'MULTI', 'db_operation_batch_size' => '1'] + $node);

        // The bucket boundaries advised by Predis reach the backend, not the SDK defaults (0, 5, 10, ...).
        $this->assertSeries($series, $name . '_bucket', ['db_operation_name' => 'SET', 'le' => '0.0001']);
        $this->assertSeries($series, $name . '_bucket', ['db_operation_name' => 'SET', 'le' => '2.5']);

        // Only the failed LPUSH is counted as an error.
        $this->assertSeries($series, 'redis_client_errors_total', [
            'error_type' => 'ServerException',
            'db_response_status_code' => 'WRONGTYPE',
            'redis_client_errors_category' => 'server',
            'redis_client_errors_internal' => 'false',
            'server_address' => constant('REDIS_SERVER_HOST'),
        ]);
        $this->assertSeries($series, 'redis_client_errors_total', []);
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 5.0.0
     */
    public function testExportsRetryAttemptsThroughCollector(): void
    {
        $client = $this->createClient(['retry' => new Retry(new NoBackoff(), 3)]);

        // Closes the connection server-side: the next command fails once, then succeeds on retry.
        $this->createClient()->executeRaw(['CLIENT', 'KILL', 'ID', $client->executeRaw(['CLIENT', 'ID'])]);

        $this->initObservability([MetricGroup::COMMAND, MetricGroup::RESILIENCY]);

        $this->assertNull($client->get('otel:missing'));
        $this->assertTrue(ObservabilityInstance::getInstance()->forceFlush());

        $name = 'db_client_operation_duration_seconds_count';
        $series = $this->scrape($name, 1);

        $this->assertSeries($series, $name, ['db_operation_name' => 'GET', 'redis_client_operation_retry_attempts' => '1']);
        $this->assertStringNotContainsString('error_type', implode("\n", preg_grep('/^db_client_operation_duration/', $series)));

        // The failure that was retried is counted as handled by the client.
        $this->assertSeries($series, 'redis_client_errors_total', [
            'redis_client_errors_category' => 'network',
            'redis_client_errors_internal' => 'true',
            'redis_client_operation_retry_attempts' => '0',
        ]);
    }

    /**
     * @group connected
     */
    public function testExportsConnectionMetricsThroughCollector(): void
    {
        $this->initObservability([MetricGroup::CONNECTION_BASIC]);

        $client = $this->createClient();
        $client->ping();

        $server = [
            'server_address' => constant('REDIS_SERVER_HOST'),
            'server_port' => (string) constant('REDIS_SERVER_PORT'),
            'db_namespace' => (string) constant('REDIS_SERVER_DBNUM'),
        ];

        $this->assertTrue(ObservabilityInstance::getInstance()->forceFlush());
        $series = $this->scrape('db_client_connection_create_time_seconds_count', 1);

        $this->assertSeries($series, 'db_client_connection_create_time_seconds_count', $server);
        // The bucket boundaries advised by Predis reach the backend.
        $this->assertSeries($series, 'db_client_connection_create_time_seconds_bucket', $server + ['le' => '0.0001']);
    }

    /**
     * @group connected
     */
    public function testExportsCustomAttributesOfClientThroughCollector(): void
    {
        $this->initObservability([MetricGroup::COMMAND, MetricGroup::RESILIENCY, MetricGroup::CONNECTION_BASIC]);

        $identifiedAs = static function (string $id): array {
            return ['otel_config' => new OTelConfig(new MetricsConfig(['custom_attributes' => ['client.id' => $id]]))];
        };

        // Three clients in one process: two with their own identifier, one without.
        $orders = $this->createClient(null, $identifiedAs('orders'));
        $billing = $this->createClient(null, $identifiedAs('billing'));
        $plain = $this->createClient();

        $orders->set('otel:string', 'bar');
        $billing->get('otel:string');
        $plain->echo('hello');

        $orders->pipeline(function ($pipeline) {
            $pipeline->incr('otel:counter');
        });

        $billing->transaction(function ($transaction) {
            $transaction->incr('otel:counter');
        });

        try {
            $billing->lpush('otel:string', 'x');
            $this->fail('LPUSH on a string key should fail');
        } catch (ServerException $exception) {
            // Counted as an error of the billing client.
        }

        $this->assertTrue(ObservabilityInstance::getInstance()->forceFlush());

        $duration = 'db_client_operation_duration_seconds_count';
        $series = $this->scrape($duration, 9);

        // Each operation is exported under the identifier of the client that ran it.
        $this->assertSeries($series, $duration, ['db_operation_name' => 'SET', 'client_id' => 'orders']);
        $this->assertSeries($series, $duration, ['db_operation_name' => 'PIPELINE', 'client_id' => 'orders']);
        $this->assertSeries($series, $duration, ['db_operation_name' => 'GET', 'client_id' => 'billing']);
        $this->assertSeries($series, $duration, ['db_operation_name' => 'MULTI', 'client_id' => 'billing']);
        $this->assertSeries($series, $duration, ['db_operation_name' => 'LPUSH', 'client_id' => 'billing']);

        // The same command run by two clients gives two series, and none is mixed up.
        $this->assertSeries($series, $duration, ['db_operation_name' => 'FLUSHDB', 'client_id' => 'orders']);
        $this->assertSeries($series, $duration, ['db_operation_name' => 'FLUSHDB', 'client_id' => 'billing']);
        $this->assertCount(0, $this->seriesMatching($series, $duration, ['db_operation_name' => 'SET', 'client_id' => 'billing']));
        $this->assertCount(0, $this->seriesMatching($series, $duration, ['db_operation_name' => 'GET', 'client_id' => 'orders']));

        // The client without an identifier exports no such label.
        $echo = $this->seriesMatching($series, $duration, ['db_operation_name' => 'ECHO']);
        $this->assertCount(1, $echo);
        $this->assertStringNotContainsString('client_id=', current($echo));

        // Errors and new connections carry the identifier too.
        $this->assertSeries($series, 'redis_client_errors_total', ['db_response_status_code' => 'WRONGTYPE', 'client_id' => 'billing']);
        $this->assertCount(0, $this->seriesMatching($series, 'redis_client_errors_total', ['client_id' => 'orders']));

        $created = 'db_client_connection_create_time_seconds_count';
        $this->assertSeries($series, $created, ['client_id' => 'orders']);
        $this->assertSeries($series, $created, ['client_id' => 'billing']);
        $this->assertCount(3, $this->seriesMatching($series, $created, []));
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 5.0.0
     */
    public function testExportsPubSubAndStreamMetricsThroughCollector(): void
    {
        $this->initObservability([MetricGroup::PUBSUB, MetricGroup::STREAMING]);

        $client = $this->createClient();

        $pubsub = $this->createClient(['read_write_timeout' => 2])->pubSubLoop(['subscribe' => 'otel:channel']);
        $this->assertSame('subscribe', $pubsub->current()->kind);

        $client->publish('otel:channel', 'hello');
        $this->assertSame('message', $pubsub->current()->kind);
        $pubsub->stop(true);

        $client->xadd('otel:stream', ['field' => 'value']);
        $client->xgroup->create('otel:stream', 'otel-group', '0');
        $this->assertCount(1, $client->xread(null, null, ['otel:stream'], '0'));
        $this->assertCount(1, $client->xreadgroup('otel-group', 'otel-consumer', null, null, false, 'otel:stream', '>'));

        $this->assertTrue(ObservabilityInstance::getInstance()->forceFlush());
        $this->scrape('redis_client_pubsub_messages_total', 2);
        $series = $this->scrape('redis_client_stream_lag_seconds_count', 2, ' 1');

        $message = ['redis_client_pubsub_channel' => 'otel:channel', 'redis_client_pubsub_sharded' => 'false'];
        $this->assertSeries($series, 'redis_client_pubsub_messages_total', $message + ['redis_client_pubsub_message_direction' => 'out']);
        $this->assertSeries($series, 'redis_client_pubsub_messages_total', $message + ['redis_client_pubsub_message_direction' => 'in']);

        // One series for XREAD, one for XREADGROUP which also carries the consumer group.
        $this->assertSeries($series, 'redis_client_stream_lag_seconds_count', [
            'redis_client_stream_name' => 'otel:stream',
            'redis_client_stream_consumer_group' => 'otel-group',
        ]);
        // The bucket boundaries advised by Predis reach the backend.
        $this->assertSeries($series, 'redis_client_stream_lag_seconds_bucket', [
            'redis_client_stream_consumer_group' => 'otel-group',
            'le' => '0.0001',
        ]);
    }

    /**
     * Enables the given metric groups with a provider exporting to the collector.
     */
    private function initObservability(array $groups): void
    {
        $endpoint = getenv('OTEL_COLLECTOR_ENDPOINT') ?: 'http://127.0.0.1:4318';
        $transport = (new OtlpHttpTransportFactory())->create($endpoint . '/v1/metrics', 'application/x-protobuf');

        $provider = MeterProvider::builder()
            ->setResource(ResourceInfo::create(Attributes::create(['service.name' => 'predis-tests'])))
            ->addReader(new ExportingReader(new MetricExporter($transport)))
            ->build();

        ObservabilityInstance::getInstance()->init(new OTelConfig(
            new MetricsConfig([
                'enabled' => true,
                'enabled_metric_groups' => $groups,
                'custom_attributes' => ['test.run' => $this->runId],
            ]),
            $provider
        ));
    }

    /**
     * Returns the Prometheus series of this run, waiting for the collector to publish them.
     *
     * @return string[]
     */
    private function scrape(string $metric, int $expected): array
    {
        $endpoint = getenv('OTEL_PROMETHEUS_ENDPOINT') ?: 'http://127.0.0.1:8889/metrics';

        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $series = array_values(array_filter(explode("\n", (string) @file_get_contents($endpoint)), function (string $line) {
                return strpos($line, 'test_run="' . $this->runId . '"') !== false;
            }));

            $found = array_filter($series, function (string $line) use ($metric) {
                return strpos($line, $metric . '{') === 0;
            });

            if (count($found) >= $expected) {
                return $series;
            }

            usleep(200000);
        }

        $this->fail("The collector did not publish $expected '$metric' series:\n" . implode("\n", $series));
    }

    /**
     * Asserts that exactly one series has the given name and labels.
     *
     * @param string[]              $series
     * @param array<string, string> $labels
     */
    private function assertSeries(array $series, string $name, array $labels): void
    {
        $matches = $this->seriesMatching($series, $name, $labels);

        $this->assertCount(1, $matches, "$name " . json_encode($labels) . " not found in:\n" . implode("\n", $series));
    }

    /**
     * Returns the series that have the given name and labels.
     *
     * @param  string[]              $series
     * @param  array<string, string> $labels
     * @return string[]
     */
    private function seriesMatching(array $series, string $name, array $labels): array
    {
        return array_filter($series, function (string $line) use ($name, $labels) {
            if (strpos($line, $name . '{') !== 0) {
                return false;
            }

            foreach ($labels as $label => $value) {
                if (!preg_match('/[{,]' . $label . '="' . preg_quote($value, '/') . '"/', $line)) {
                    return false;
                }
            }

            return true;
        });
    }
}
