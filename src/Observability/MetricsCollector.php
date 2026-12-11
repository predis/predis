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
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Command\ScriptCommand;
use Predis\CommunicationException;
use Predis\Connection\Cluster\ClusterInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Replication\ReplicationInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Connection\StreamConnection;
use Predis\PredisException;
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
     * Lower-cased messages of the ERR replies reported in the auth category.
     */
    protected const AUTH_ERRORS = [
        'invalid password',
        "wrong number of arguments for 'auth' command",
        'auth <password> called without any password configured for the default user. are you sure your configuration is correct?',
        'client sent auth, but no password is set',
    ];

    /**
     * Lower-cased messages of the ERR replies reported in the network category.
     */
    protected const NETWORK_ERRORS = [
        'max number of clients reached',
        'problem with ldap service',
    ];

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
     * @var CounterInterface|null
     */
    protected $errors;

    /**
     * @var HistogramInterface|null
     */
    protected $connectionCreateTime;

    /**
     * @var CounterInterface|null
     */
    protected $pubSubMessages;

    /**
     * @var HistogramInterface|null
     */
    protected $streamLag;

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
     * Command of the operation being measured, NULL for pipelines and transactions.
     *
     * @var CommandInterface|null
     */
    protected $command;

    /**
     * Connection of the client running the operation being measured.
     *
     * @var ConnectionInterface|null
     */
    protected $connection;

    /**
     * Error and node behind the next retry, or behind the failure of the operation when no retry is
     * left, when the code recording them does not know them.
     *
     * @var array{0: ErrorResponseInterface, 1: NodeConnectionInterface|null}|null
     */
    protected $retryCause;

    /**
     * Custom attributes of the client that is working, added after the ones of the configuration.
     *
     * @var array<string, mixed>
     */
    protected $clientAttributes = [];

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

        if ($config->isGroupEnabled(MetricGroup::CONNECTION_BASIC)) {
            $this->connectionCreateTime = $meter->createHistogram(
                'db.client.connection.create_time',
                's',
                'Time it took to create a new connection, handshake included.',
                ['ExplicitBucketBoundaries' => $config->getBucketsConnectionCreateTime()]
            );
        }

        if ($config->isGroupEnabled(MetricGroup::RESILIENCY)) {
            $this->errors = $meter->createCounter(
                'redis.client.errors',
                '{error}',
                'Errors returned to the application or handled by the client.'
            );
        }

        if ($config->isGroupEnabled(MetricGroup::PUBSUB)) {
            $this->pubSubMessages = $meter->createCounter(
                'redis.client.pubsub.messages',
                '{message}',
                'Pub/Sub messages published and received.'
            );
        }

        if ($config->isGroupEnabled(MetricGroup::STREAMING)) {
            $this->streamLag = $meter->createHistogram(
                'redis.client.stream.lag',
                's',
                'Time between the creation of a stream entry and its delivery to the application.',
                ['ExplicitBucketBoundaries' => $config->getBucketsStreamProcessingDuration()]
            );
        }
    }

    /**
     * Records what the response of a command executed by the client tells about Pub/Sub and streams:
     * a published message, or the lag of the entries read from a stream.
     *
     * @param CommandInterface $command
     * @param mixed            $response
     */
    public function recordCommandResponse(CommandInterface $command, $response): void
    {
        if ($this->pubSubMessages === null && $this->streamLag === null) {
            return;
        }

        if ($response instanceof ErrorResponseInterface) {
            return;
        }

        switch ($command->getId()) {
            case 'PUBLISH':
                $this->recordPubSubMessage('out', $command->getArgument(0));
                break;

            case 'SPUBLISH':
                $this->recordPubSubMessage('out', $command->getArgument(0), true);
                break;

            case 'XREAD':
            case 'XREADGROUP':
                $this->recordStreamLag($command, $response);
                break;
        }
    }

    /**
     * Counts a Pub/Sub message.
     *
     * @param string                    $direction        "out" for a published message, "in" for a received one.
     * @param mixed                     $channel
     * @param bool                      $sharded
     * @param array<string, mixed>|null $clientAttributes Custom attributes of the client that received the
     *                                                    message, when they are not set already.
     */
    public function recordPubSubMessage(
        string $direction,
        $channel,
        bool $sharded = false,
        ?array $clientAttributes = null
    ): void {
        if ($this->pubSubMessages === null) {
            return;
        }

        $outer = $this->clientAttributes;
        $this->clientAttributes = $clientAttributes ?? $outer;

        try {
            $attributes = [
                'redis.client.pubsub.message.direction' => $direction,
                'redis.client.pubsub.sharded' => $sharded,
            ];

            if (!$this->config->hidePubSubChannelNames()) {
                $attributes['redis.client.pubsub.channel'] = (string) $channel;
            }

            $this->pubSubMessages->add(1, $this->buildAttributes($attributes));
        } catch (Throwable $exception) {
            // Telemetry must never break the operation it observes.
        } finally {
            $this->clientAttributes = $outer;
        }
    }

    /**
     * Records how old each entry returned by XREAD or XREADGROUP is, from the time in its ID.
     *
     * @param CommandInterface $command
     * @param mixed            $response
     */
    protected function recordStreamLag(CommandInterface $command, $response): void
    {
        if ($this->streamLag === null || !is_array($response)) {
            return;
        }

        try {
            $arguments = $command->getArguments();
            $group = ($arguments[0] ?? null) === 'GROUP' ? ['redis.client.stream.consumer_group' => (string) $arguments[1]] : [];
            $now = microtime(true);

            foreach ($response as $key => $value) {
                // Streams come as [name, entries] pairs or, with RESP3, Relay and XREAD, as name => entries.
                [$stream, $entries] = is_int($key) && is_string($value[0] ?? null) ? $value : [$key, $value];
                $name = $this->config->hideStreamNames() ? [] : ['redis.client.stream.name' => (string) $stream];
                $attributes = $this->buildAttributes($group + $name);

                foreach ((array) $entries as $entryKey => $entry) {
                    // Entries come as [id, fields] or, with Relay, as id => fields. An ID is never an
                    // integer key, while a field of the entry can be named "0".
                    $id = is_int($entryKey) ? ($entry[0] ?? null) : $entryKey;

                    // An ID is "<milliseconds>-<sequence>": the cast keeps the leading number.
                    if (is_string($id) && ($milliseconds = (int) $id) > 0) {
                        $this->streamLag->record(max(0, $now - $milliseconds / 1000), $attributes);
                    }
                }
            }
        } catch (Throwable $exception) {
            // Telemetry must never break the operation it observes.
        }
    }

    /**
     * Tells if the given operation must go through measureOperation(), to record its duration or its errors.
     *
     * @param  string $operation Command ID, PIPELINE or MULTI.
     * @return bool
     */
    public function tracksOperation(string $operation): bool
    {
        return $this->tracksErrors() || $this->tracksDuration($operation);
    }

    /**
     * @param  string $operation
     * @return bool
     */
    protected function tracksDuration(string $operation): bool
    {
        return $this->operationDuration !== null
            && $this->operationDuration->isEnabled()
            && $this->config->shouldTrackCommand($operation);
    }

    /**
     * @return bool
     */
    protected function tracksErrors(): bool
    {
        return $this->errors !== null && $this->errors->isEnabled();
    }

    /**
     * Returns the time to pass to recordConnectionCreateTime() once the connection is established,
     * or NULL when the creation of connections is not measured.
     *
     * @return int|float|null
     */
    public function startConnectionTimer()
    {
        return $this->connectionCreateTime !== null && $this->connectionCreateTime->isEnabled() ? hrtime(true) : null;
    }

    /**
     * Records the time it took to establish a connection.
     *
     * @param NodeConnectionInterface $connection
     * @param int|float               $start      Value returned by startConnectionTimer().
     */
    public function recordConnectionCreateTime(NodeConnectionInterface $connection, $start): void
    {
        $duration = (hrtime(true) - $start) / 1e9;

        try {
            $attributes = $this->nodeAttributes($connection);
            unset($attributes['network.peer.address'], $attributes['network.peer.port']);

            $this->connectionCreateTime->record($duration, $this->buildAttributes($attributes));
        } catch (Throwable $exception) {
            // Telemetry must never break the operation it observes.
        }
    }

    /**
     * Records a failure that is about to be retried and counts the retry of the operation being measured.
     * A retry made outside of an operation, like a Pub/Sub subscription written again, is not counted.
     *
     * @param Throwable $error
     */
    public function recordRetry(Throwable $error): void
    {
        [$cause, $node] = $this->retryCause ?? [$error, null];
        $this->retryCause = null;

        $this->recordInternalError($cause, $node);

        // Outside of an operation nothing would reset the count.
        if ($this->connection !== null) {
            ++$this->retryAttempts;
        }
    }

    /**
     * Reports the error response that makes the operation being measured retry, for a retry recorded
     * by code that only knows the attempt failed: a cluster transaction aborted by a redirection.
     *
     * @param ErrorResponseInterface       $error
     * @param NodeConnectionInterface|null $node  Node that returned the error, when known.
     */
    public function setRetryCause(ErrorResponseInterface $error, ?NodeConnectionInterface $node = null): void
    {
        $this->retryCause = [$error, $node];
    }

    /**
     * Records an error handled by the client instead of being returned to the application,
     * such as a failure that is retried or a cluster redirection.
     *
     * @param Throwable|ErrorResponseInterface $error
     * @param NodeConnectionInterface|null     $node  Node that caused the error, when known.
     */
    public function recordInternalError($error, ?NodeConnectionInterface $node = null): void
    {
        if ($node === null && $error instanceof CommunicationException) {
            $node = $error->getConnection();
        } elseif ($node === null && $this->connection !== null) {
            // A refused connection or an error reply that is retried: the node is found like at the end of the operation.
            try {
                $node = $this->resolveNode($this->connection, $this->command, $error);
            } catch (Throwable $exception) {
                $node = null;
            }
        }

        $this->recordError($error, $node, true);
    }

    /**
     * Records an error returned to the application outside of a measured operation.
     *
     * @param Throwable|ErrorResponseInterface $error
     * @param ConnectionInterface              $connection Connection of the client that met the error.
     */
    public function recordReturnedError($error, ConnectionInterface $connection): void
    {
        try {
            $node = $this->resolveNode($connection, null, $error);
        } catch (Throwable $exception) {
            $node = null;
        }

        $this->recordError($error, $node, false);
    }

    /**
     * Runs code that is not a measured operation and counts the error it raises as returned to the
     * application. Retries are counted from zero, like in a measured operation.
     *
     * @param  ConnectionInterface $connection Connection of the client running the code.
     * @param  callable            $callback
     * @return mixed
     * @throws Throwable
     */
    public function countErrors(ConnectionInterface $connection, callable $callback)
    {
        $outer = [$this->retryAttempts, $this->servingNode, $this->command, $this->connection];
        [$this->retryAttempts, $this->servingNode, $this->command, $this->connection] = [0, null, null, $connection];

        try {
            return $callback();
        } catch (Throwable $exception) {
            $this->recordReturnedError($exception, $connection);

            throw $exception;
        } finally {
            [$this->retryAttempts, $this->servingNode, $this->command, $this->connection] = $outer;
            $this->retryCause = null;
        }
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
        $outer = [$this->retryAttempts, $this->servingNode, $this->command, $this->connection];
        // The error of the EVAL sent after NOSCRIPT reaches the application through EVALSHA, which counts it.
        $countError = !($this->command instanceof ScriptCommand && $operation === 'EVAL');
        $this->retryAttempts = 0;
        $this->servingNode = null;
        $this->command = $command;
        $this->connection = $connection;
        $start = hrtime(true);

        try {
            try {
                $response = $callback();
            } catch (Throwable $exception) {
                $this->recordOperation($operation, $start, $connection, $command, $exception, $countError);

                throw $exception;
            }

            $error = $response instanceof ErrorResponseInterface ? $response : null;
            $this->recordOperation($operation, $start, $connection, $command, $error, $countError);

            return $response;
        } finally {
            [$this->retryAttempts, $this->servingNode, $this->command, $this->connection] = $outer;
            // A cause that no retry followed must not be reported for a later one.
            $this->retryCause = null;
        }
    }

    /**
     * @param string                                $operation
     * @param int|float                             $start      Value of hrtime(true) when the operation started.
     * @param ConnectionInterface                   $connection
     * @param CommandInterface|null                 $command
     * @param Throwable|ErrorResponseInterface|null $error
     * @param bool                                  $countError FALSE when another operation counts the error.
     */
    protected function recordOperation(
        string $operation,
        $start,
        ConnectionInterface $connection,
        ?CommandInterface $command,
        $error,
        bool $countError = true
    ): void {
        $tracksDuration = $this->tracksDuration($operation);

        // The common case with the default groups: a success, and no duration to record.
        if ($error === null && !$tracksDuration) {
            return;
        }

        $duration = (hrtime(true) - $start) / 1e9;

        try {
            $node = $this->resolveNode($connection, $command, $error);
        } catch (Throwable $exception) {
            $node = null;
        }

        // No retry was left for the reported cause: the operation failed because of it, not of the
        // exception raised to say so.
        if ($error !== null && $this->retryCause !== null) {
            [$error, $node] = $this->retryCause;
        }

        if ($error !== null && $countError) {
            $this->recordError($error, $node, false);
        }

        if (!$tracksDuration) {
            return;
        }

        try {
            $attributes = [
                'db.operation.name' => $operation,
                'redis.client.operation.retry_attempts' => $this->retryAttempts,
            ];

            $attributes += $this->nodeAttributes($node);
            $attributes += $this->errorAttributes($error);

            $this->operationDuration->record($duration, $this->buildAttributes($attributes));
        } catch (Throwable $exception) {
            // Telemetry must never break the operation it observes.
        }
    }

    /**
     * Counts an error on redis.client.errors.
     *
     * @param Throwable|ErrorResponseInterface $error
     * @param NodeConnectionInterface|null     $node
     * @param bool                             $internal TRUE when the client handled the error itself.
     */
    protected function recordError($error, ?NodeConnectionInterface $node, bool $internal): void
    {
        if (!$this->tracksErrors()) {
            return;
        }

        try {
            $attributes = $this->nodeAttributes($node) + $this->errorAttributes($error) + [
                'redis.client.errors.internal' => $internal,
                'redis.client.operation.retry_attempts' => $this->retryAttempts,
            ];
            unset($attributes['db.namespace']);

            $this->errors->add(1, $this->buildAttributes($attributes));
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

        // An exception raised for a reply of the server wraps it: a connection refused while connecting,
        // for a wrong password, or a transaction aborted by a command the server rejected.
        if ($error instanceof Throwable && $error->getPrevious() instanceof ErrorResponseInterface) {
            $error = $error->getPrevious();
        }

        // Error responses and the exceptions created from them carry the error prefix sent by the server.
        // Categories follow redis-py, which also classifies a few generic ERR replies by their message.
        if ($error instanceof ErrorResponseInterface) {
            $parts = explode(' ', $error->getMessage(), 2);
            $status = $parts[0];
            $message = $status === 'ERR' ? strtolower($parts[1] ?? '') : null;

            if (in_array($status, ['NOAUTH', 'WRONGPASS', 'NOPERM'], true) || in_array($message, self::AUTH_ERRORS, true)) {
                $category = 'auth';
            } elseif ($status === 'LOADING' || in_array($message, self::NETWORK_ERRORS, true)) {
                $category = 'network';
            } else {
                $category = 'server';
            }

            // The same type whether the error is thrown or returned as a response object.
            $attributes = ['error.type' => 'ServerException', 'redis.client.errors.category' => $category];

            // A reply that does not start with an error code, such as "Syntax error at offset 3", has no status code.
            if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $status)) {
                $attributes['db.response.status_code'] = $status;
            }

            return $attributes;
        }

        if ($error instanceof CommunicationException || $error instanceof StreamInitException) {
            $category = 'network';
        } else {
            // Like redis-py, errors raised by the client itself count as server errors.
            $category = $error instanceof PredisException ? 'server' : 'other';
        }

        return [
            // Class name without its namespace.
            'error.type' => substr(strrchr('\\' . get_class($error), '\\'), 1),
            'redis.client.errors.category' => $category,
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
     * Sets the custom attributes of the client that starts working. They are added to every
     * measurement until the caller puts back the returned ones, once the client is done.
     *
     * Code that records without knowing its client, such as retries and new connections,
     * gets the attributes of the client it works for this way.
     *
     * @param  array<string, mixed> $attributes
     * @return array<string, mixed> Attributes that were set until now.
     */
    public function setClientAttributes(array $attributes): array
    {
        $previous = $this->clientAttributes;
        $this->clientAttributes = $attributes;

        return $previous;
    }

    /**
     * Completes metric specific attributes with the ones shared by every metric.
     * Custom attributes are applied last, the ones of the client after the ones of the
     * configuration, so they win over built-in ones.
     *
     * @param  array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function buildAttributes(array $attributes = []): array
    {
        return $this->clientAttributes + $this->customAttributes + $attributes + $this->sharedAttributes;
    }
}
