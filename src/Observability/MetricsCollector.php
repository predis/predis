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
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\CommunicationException;
use Predis\Connection\Cluster\ClusterInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Replication\ReplicationInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Connection\StreamConnection;
use Predis\Response\ErrorInterface as ErrorResponseInterface;
use Throwable;
use WeakMap;

/**
 * Owns the OpenTelemetry instruments of the enabled metric groups and records measurements on them.
 */
class MetricsCollector
{
    public const METER_NAME = 'predis';

    /**
     * @var MeterInterface
     */
    protected $meter;

    /**
     * @var MetricsConfig
     */
    protected $config;

    /**
     * @var array<string, mixed>
     */
    private $customAttributes;

    /**
     * @var array<string, mixed>
     */
    private $sharedAttributes;

    /**
     * @var HistogramInterface|null
     */
    protected $operationDuration;

    /**
     * @var int
     */
    protected $retryAttempts = 0;

    /**
     * Node that served the operation being measured, when the connection had to report it.
     *
     * @var NodeConnectionInterface|null
     */
    protected $servingNode;

    /**
     * Attributes of each connection with the peer name they were built for.
     *
     * @var WeakMap<NodeConnectionInterface, array{string|null, array<string, mixed>}>
     */
    private $nodeAttributes;

    /**
     * @param MeterInterface $meter
     * @param MetricsConfig  $config
     */
    public function __construct(MeterInterface $meter, MetricsConfig $config)
    {
        $this->meter = $meter;
        $this->config = $config;
        // The collector needs open-telemetry/api, so PHP 8.1 or newer.
        $this->nodeAttributes = new WeakMap();
        $this->customAttributes = $config->getCustomAttributes();
        $this->sharedAttributes = [
            'db.system.name' => 'redis',
            'redis.client.library' => 'predis:' . Client::VERSION,
        ];

        if ($config->isGroupEnabled(MetricGroup::COMMAND)) {
            $this->operationDuration = $meter->createHistogram(
                'db.client.operation.duration',
                's',
                'Duration of operations as seen by the application, retries included.',
                ['ExplicitBucketBoundaries' => $config->getBucketsOperationDuration()]
            );
        }
    }

    /**
     * Tells if the duration of the given operation must be measured.
     *
     * @param  string $operation Command ID, PIPELINE or MULTI.
     * @return bool
     */
    public function tracksOperation(string $operation): bool
    {
        return $this->operationDuration !== null
            && $this->operationDuration->isEnabled()
            && $this->config->shouldTrackCommand($operation);
    }

    /**
     * Counts a retry of the operation being measured.
     */
    public function countRetry(): void
    {
        ++$this->retryAttempts;
    }

    /**
     * Reports the node that served the operation being measured, for connections that cannot
     * tell it afterwards: a cluster following an ASK redirect leaves its slots map untouched.
     *
     * @param NodeConnectionInterface $node
     */
    public function setServingNode(NodeConnectionInterface $node): void
    {
        $this->servingNode = $node;
    }

    /**
     * Runs an operation and records its duration, including the error it ended with.
     *
     * @param  string                $operation  Command ID, PIPELINE or MULTI.
     * @param  ConnectionInterface   $connection Connection of the client running the operation.
     * @param  callable              $callback   Executes the operation and returns its response.
     * @param  CommandInterface|null $command    Command being executed, NULL for pipelines and transactions.
     * @return mixed
     * @throws Throwable
     */
    public function measureOperation(
        string $operation,
        ConnectionInterface $connection,
        callable $callback,
        ?CommandInterface $command = null
    ) {
        // Measurements nest (EVALSHA falling back to EVAL), the state of the outer one is put back at the end.
        $outer = [$this->retryAttempts, $this->servingNode];
        $this->retryAttempts = 0;
        $this->servingNode = null;
        $start = hrtime(true);

        try {
            try {
                $response = $callback();
            } catch (Throwable $exception) {
                $this->recordOperationDuration($operation, $start, $connection, $command, $exception);

                throw $exception;
            }

            $error = $response instanceof ErrorResponseInterface ? $response : null;
            $this->recordOperationDuration($operation, $start, $connection, $command, $error);

            return $response;
        } finally {
            [$this->retryAttempts, $this->servingNode] = $outer;
        }
    }

    /**
     * @param string                                $operation
     * @param int|float                             $start      Value of hrtime(true) when the operation started.
     * @param ConnectionInterface                   $connection
     * @param CommandInterface|null                 $command
     * @param Throwable|ErrorResponseInterface|null $error
     */
    protected function recordOperationDuration(
        string $operation,
        $start,
        ConnectionInterface $connection,
        ?CommandInterface $command,
        $error
    ): void {
        $duration = (hrtime(true) - $start) / 1e9;

        try {
            $attributes = [
                'db.operation.name' => $operation,
                'redis.client.operation.retry_attempts' => $this->retryAttempts,
            ];

            $attributes += $this->nodeAttributes($this->resolveNode($connection, $command, $error));
            $attributes += $this->errorAttributes($error);

            $this->operationDuration->record($duration, $this->buildAttributes($attributes));
        } catch (Throwable $exception) {
            // Telemetry must never break the operation it observes.
        }
    }

    /**
     * Returns the node an operation was executed on, when it is known without contacting any server.
     *
     * @param  ConnectionInterface                   $connection
     * @param  CommandInterface|null                 $command
     * @param  Throwable|ErrorResponseInterface|null $error
     * @return NodeConnectionInterface|null
     */
    protected function resolveNode(ConnectionInterface $connection, ?CommandInterface $command, $error)
    {
        if ($error instanceof CommunicationException) {
            return $error->getConnection();
        }

        if ($connection instanceof NodeConnectionInterface) {
            return $connection;
        }

        if ($connection instanceof ReplicationInterface) {
            return $connection->getCurrent();
        }

        if (!$connection instanceof ClusterInterface) {
            return null;
        }

        // A transaction runs on one node, reported by its strategy. A pipeline spans several.
        if ($command === null) {
            return $this->servingNode;
        }

        // After a command that got a reply, an error included, the slots map already points to
        // the node that sent it, unless the cluster reported another one.
        if ($error === null || $error instanceof ErrorResponseInterface) {
            return $this->servingNode ?? $connection->getConnectionByCommand($command);
        }

        return null;
    }

    /**
     * @param  NodeConnectionInterface|null $node
     * @return array<string, mixed>
     */
    protected function nodeAttributes(?NodeConnectionInterface $node): array
    {
        if ($node === null) {
            return [];
        }

        $peer = $node instanceof StreamConnection ? $node->getPeerName() : null;

        // Built once per connection, and again when it reconnects to another address.
        if (isset($this->nodeAttributes[$node]) && $this->nodeAttributes[$node][0] === $peer) {
            return $this->nodeAttributes[$node][1];
        }

        $parameters = $node->getParameters();
        // The database selected when connecting, a later SELECT is not tracked.
        $attributes = ['db.namespace' => (string) ($parameters->database ?? 0)];

        if ($parameters->scheme === 'unix') {
            $attributes['server.address'] = $parameters->path;
        } else {
            $attributes['server.address'] = $parameters->host;
            $attributes['server.port'] = (int) $parameters->port;
        }

        if ($peer === null) {
            // Relay does not expose the resolved address of its socket, and a connection that never
            // opened has none: the configured address is the closest known.
            $attributes['network.peer.address'] = $attributes['server.address'];

            if (isset($attributes['server.port'])) {
                $attributes['network.peer.port'] = $attributes['server.port'];
            }
        } elseif (false === $separator = strrpos($peer, ':')) {
            $attributes['network.peer.address'] = $peer;
        } else {
            $attributes['network.peer.address'] = trim(substr($peer, 0, $separator), '[]');
            $attributes['network.peer.port'] = (int) substr($peer, $separator + 1);
        }

        $this->nodeAttributes[$node] = [$peer, $attributes];

        return $attributes;
    }

    /**
     * @param  Throwable|ErrorResponseInterface|null $error
     * @return array<string, mixed>
     */
    protected function errorAttributes($error): array
    {
        if ($error === null) {
            return [];
        }

        // A connection that the server refused while connecting, for a wrong password, wraps its reply.
        if ($error instanceof CommunicationException && $error->getPrevious() instanceof ErrorResponseInterface) {
            $error = $error->getPrevious();
        }

        // Error responses and the exceptions created from them carry the error prefix sent by the server.
        if ($error instanceof ErrorResponseInterface) {
            $status = $error->getErrorType();

            return [
                'error.type' => $status,
                'db.response.status_code' => $status,
                'redis.client.errors.category' => in_array($status, ['NOAUTH', 'WRONGPASS', 'NOPERM'], true)
                    ? 'auth'
                    : 'server',
            ];
        }

        $isNetwork = $error instanceof CommunicationException || $error instanceof StreamInitException;

        return [
            'error.type' => get_class($error),
            'redis.client.errors.category' => $isNetwork ? 'network' : 'other',
        ];
    }

    /**
     * @return MetricsConfig
     */
    public function getConfig(): MetricsConfig
    {
        return $this->config;
    }

    /**
     * Completes metric specific attributes with the ones shared by every metric.
     * Custom attributes are applied last, so they win over built-in ones.
     *
     * @param  array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function buildAttributes(array $attributes = []): array
    {
        return $this->customAttributes + $attributes + $this->sharedAttributes;
    }
}
