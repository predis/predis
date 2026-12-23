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

use InvalidArgumentException;
use Predis\ClientContextInterface;
use Predis\ClientException;
use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\CommunicationException;
use Predis\Connection\AggregateConnectionInterface;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\ConnectionException;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\Replication\ReplicationInterface;
use Predis\Connection\Replication\SentinelReplication;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Observability\ObservabilityInstance;
use Predis\Observability\OTelConfig;
use Predis\PredisException;
use Predis\Replication\RoleException;
use Predis\Response\ErrorInterface as ErrorResponseInterface;
use Predis\Response\ResponseInterface;
use Predis\Response\ServerException;
use SplQueue;
use Throwable;

/**
 * Implementation of a command pipeline in which write and read operations of
 * Redis commands are pipelined to alleviate the effects of network round-trips.
 *
 * {@inheritdoc}
 */
class Pipeline implements ClientContextInterface
{
    protected $client;
    private $pipeline;

    private $responses = [];
    private $running = false;

    /**
     * @var array<string, mixed>|null
     */
    private $metricAttributes;

    /**
     * @param ClientInterface $client Client instance used by the context.
     */
    public function __construct(ClientInterface $client)
    {
        $this->client = $client;
        $this->pipeline = new SplQueue();
    }

    /**
     * Returns the custom metric attributes of the client, read once.
     *
     * @return array<string, mixed>
     */
    private function getMetricAttributes(): array
    {
        return $this->metricAttributes
            ?? $this->metricAttributes = OTelConfig::clientAttributes($this->client->getOptions());
    }

    /**
     * Queues a command into the pipeline buffer.
     *
     * @param string $method    Command ID.
     * @param array  $arguments Arguments for the command.
     *
     * @return $this
     */
    public function __call($method, $arguments)
    {
        $command = $this->client->createCommand($method, $arguments);
        $this->recordCommand($command);

        return $this;
    }

    /**
     * Reads entries from one or multiple streams.
     *
     * @deprecated Use xread_v4() instead. Public API will be changed in the next major version.
     *
     * @param  int|null   $count   Maximum number of entries per stream
     * @param  int|null   $block   Milliseconds to block waiting for new entries
     * @param  array|null $streams Stream keys to read from
     * @param  string     ...$id   Last-seen ID per stream
     * @return $this
     */
    public function xread($count = null, $block = null, ?array $streams = null, ...$id)
    {
        return $this->__call('xread', func_get_args());
    }

    /**
     * Reads entries from one or multiple streams as part of a consumer group.
     *
     * @deprecated Use xreadgroup_claim() instead. Public API will be changed in the next major version.
     *
     * @param  string   $group      Consumer-group name
     * @param  string   $consumer   Consumer name
     * @param  int|null $count      Maximum number of entries per stream
     * @param  int|null $blockMs    Milliseconds to block waiting for new entries
     * @param  bool     $noAck      Do not add entries to the pending entries list
     * @param  string   ...$keyOrId Stream keys followed by one ID per stream
     * @return $this
     */
    public function xreadgroup($group, $consumer, $count = null, $blockMs = null, $noAck = false, ...$keyOrId)
    {
        return $this->__call('xreadgroup', func_get_args());
    }

    /**
     * Queues a command instance into the pipeline buffer.
     *
     * @param CommandInterface $command Command to be queued in the buffer.
     */
    protected function recordCommand(CommandInterface $command)
    {
        $this->pipeline->enqueue($command);
    }

    /**
     * Queues a command instance into the pipeline buffer.
     *
     * @param CommandInterface $command Command instance to be queued in the buffer.
     *
     * @return $this
     */
    public function executeCommand(CommandInterface $command)
    {
        $this->recordCommand($command);

        return $this;
    }

    /**
     * Throws an exception on -ERR responses returned by Redis.
     *
     * @param ConnectionInterface    $connection Redis connection that returned the error.
     * @param ErrorResponseInterface $response   Instance of the error response.
     *
     * @throws ServerException
     */
    protected function exception(ConnectionInterface $connection, ErrorResponseInterface $response)
    {
        $connection->disconnect();
        $message = $response->getMessage();

        throw new ServerException($message);
    }

    /**
     * Returns the underlying connection to be used by the pipeline.
     *
     * @return ConnectionInterface
     */
    protected function getConnection()
    {
        $connection = $this->getClient()->getConnection();

        if ($connection instanceof ReplicationInterface) {
            $connection->switchToMaster();
        }

        return $connection;
    }

    /**
     * Implements the logic to flush the queued commands and read the responses
     * from the current connection.
     *
     * @param ConnectionInterface $connection Current connection instance.
     * @param SplQueue            $commands   Queued commands.
     *
     * @return array
     * @throws Throwable
     */
    protected function executePipeline(ConnectionInterface $connection, SplQueue $commands)
    {
        $retry = $connection->getParameters()->retry;
        // A role mismatch means the Sentinel topology moved under our feet;
        // catch it here so the failure callback can refresh the topology.
        $retry->updateCatchableExceptions([RoleException::class]);
        $backupQueue = $this->createDeepCloneQueue($commands);

        $responses = $retry->callWithRetry(
            function () use ($connection, &$commands) {
                return $this->executePipelineInternal($connection, $commands);
            },
            function (Throwable $e) use (&$commands, $backupQueue, $connection) {
                if (!$e instanceof CommunicationException && !$e instanceof StreamInitException) {
                    throw $e;
                }

                if ($connection instanceof AggregateConnectionInterface) {
                    $this->onAggregateConnectionFailCallback($connection, $e);
                } else {
                    $connection->disconnect();
                }

                // In case of error whole pipeline should be retried
                // So we need to write all original commands again
                $commands = $this->createDeepCloneQueue($backupQueue);
            }
        );

        // When `exceptions` are disabled READONLY errors are returned to the
        // caller as response objects instead of being thrown, so neither the
        // retry loop nor the failure callback above ever sees them. Scan the
        // responses to still refresh the topology when the demoted master
        // reports itself as read-only.
        if ($connection instanceof SentinelReplication) {
            foreach ($responses as $response) {
                if ($response instanceof ErrorResponseInterface
                    && strpos($response->getMessage(), 'READONLY') === 0
                ) {
                    // The pipeline has already completed and its responses must
                    // reach the caller, so the best-effort refresh must not
                    // throw: with no Sentinel reachable, or with the refreshed
                    // master refusing the connection, the responses would be
                    // lost behind the exception. The next pipeline re-resolves
                    // the topology through getConnection() instead.
                    try {
                        $connection->querySentinel();
                        // Re-pin the pipeline to the refreshed master: this also
                        // disconnects the socket still open to the demoted one.
                        $connection->switchToMaster();
                    } catch (PredisException $ignored) {
                        // Refresh failed: keep the completed responses.
                    }
                    break;
                }
            }
        }

        return $responses;
    }

    /**
     * @param  ConnectionInterface $connection
     * @param  SplQueue            $commands
     * @return array
     * @throws ServerException
     * @throws Throwable
     */
    protected function executePipelineInternal(
        ConnectionInterface $connection,
        SplQueue $commands
    ): array {
        $responses = [];
        $exceptions = $this->throwServerExceptions();
        $protocolVersion = (int) $connection->getParameters()->protocol;

        if ($connection instanceof AggregateConnectionInterface) {
            $this->writeToMultiNode($connection, $commands);
        } else {
            $this->writeToSingleNode($connection, $commands);
        }

        while (!$commands->isEmpty()) {
            $command = $commands->dequeue();

            if ($connection instanceof AggregateConnectionInterface) {
                $response = $connection->getConnectionByCommand($command)->readResponse($command);
            } else {
                $response = $connection->readResponse($command);
            }

            if (!$response instanceof ResponseInterface) {
                if ($protocolVersion === 2) {
                    $responses[] = $command->parseResponse($response);
                } else {
                    $responses[] = $command->parseResp3Response($response);
                }
            } elseif ($response instanceof ErrorResponseInterface && $exceptions) {
                $this->exception($connection, $response);
            } else {
                $responses[] = $response;
            }
        }

        return $responses;
    }

    /**
     * Creates a deep copy of commands queue for backup.
     *
     * @param  SplQueue $queue
     * @return SplQueue
     */
    private function createDeepCloneQueue(SplQueue $queue): SplQueue
    {
        $new = new SplQueue();

        foreach ($queue as $command) {
            $new->enqueue(clone $command);
        }

        return $new;
    }

    /**
     * Writes pipelined commands to single node connection.
     *
     * @param  ConnectionInterface $connection
     * @param  SplQueue            $commands
     * @return void
     * @throws Throwable
     */
    protected function writeToSingleNode(ConnectionInterface $connection, SplQueue $commands)
    {
        $buffer = '';

        foreach ($commands as $command) {
            $buffer .= $command->serializeCommand();
        }

        $connection->write($buffer);
    }

    /**
     * Writes pipelined commands to multi node connection.
     *
     * @param  AggregateConnectionInterface $connection
     * @param  SplQueue                     $commands
     * @return void
     * @throws Throwable
     */
    protected function writeToMultiNode(AggregateConnectionInterface $connection, SplQueue $commands)
    {
        $retry = $connection->getParameters()->retry;

        foreach ($commands as $command) {
            $nodeConnection = $connection->getConnectionByCommand($command);
            $nodeConnection->write($command->serializeCommand());
        }
    }

    /**
     * Flushes the buffer holding all of the commands queued so far.
     *
     * @param bool $send Specifies if the commands in the buffer should be sent to Redis.
     *
     * @return $this
     */
    public function flushPipeline($send = true)
    {
        if ($send && !$this->pipeline->isEmpty()) {
            $collector = ObservabilityInstance::getInstance()->getCollector();
            // What is recorded while the pipeline runs carries the custom attributes of its client.
            $outer = $collector
                ? $collector->setClientAttributes($this->getMetricAttributes())
                : [];

            try {
                $connection = $this->getConnection();

                try {
                    if ($collector === null || !$collector->tracksOperation('PIPELINE')) {
                        $responses = $this->executePipeline($connection, $this->pipeline);
                    } else {
                        $responses = $collector->measureOperation(
                            'PIPELINE',
                            $connection,
                            function () use ($connection) {
                                return $this->executePipeline($connection, $this->pipeline);
                            }
                        );
                    }
                } catch (Throwable $exception) {
                    $this->pipeline = new SplQueue();

                    try {
                        if ($connection->isConnected()) {
                            $connection->disconnect();
                        }
                    } finally {
                        // When the retry loop is exhausted (or retries are
                        // disabled) the topology must still be refreshed so
                        // that the next pipeline resolves the master Sentinel
                        // currently points to. The refresh runs after the
                        // disconnect, and a failing Sentinel lookup must not
                        // mask the original pipeline error.
                        if ($connection instanceof SentinelReplication
                            && ($exception instanceof RoleException
                                || ($exception instanceof ServerException
                                    && strpos($exception->getMessage(), 'READONLY') === 0))
                        ) {
                            try {
                                $connection->querySentinel();
                            } catch (ClientException $ignored) {
                                // No Sentinel reachable: keep the original error.
                            }
                        }

                        throw $exception;
                    }
                }
            } finally {
                if ($collector !== null) {
                    $collector->setClientAttributes($outer);
                }
            }

            $this->responses = array_merge($this->responses, $responses);
        } else {
            $this->pipeline = new SplQueue();
        }

        return $this;
    }

    /**
     * Marks the running status of the pipeline.
     *
     * @param bool $bool Sets the running status of the pipeline.
     *
     * @throws ClientException
     */
    private function setRunning($bool)
    {
        if ($bool && $this->running) {
            throw new ClientException('The current pipeline context is already being executed.');
        }

        $this->running = $bool;
    }

    /**
     * Handles the actual execution of the whole pipeline.
     *
     * @param mixed $callable Optional callback for execution.
     *
     * @return array
     * @throws Throwable
     * @throws InvalidArgumentException
     */
    public function execute($callable = null)
    {
        if ($callable && !is_callable($callable)) {
            throw new InvalidArgumentException('The argument must be a callable object.');
        }

        $this->setRunning(true);

        try {
            if ($callable) {
                call_user_func($callable, $this);
            }

            $this->flushPipeline();
        } catch (Throwable $exception) {
            $this->pipeline = new SplQueue();

            throw $exception;
        } finally {
            $this->setRunning(false);
        }

        return $this->responses;
    }

    /**
     * Returns if the pipeline should throw exceptions on server errors.
     *
     * @return bool
     */
    protected function throwServerExceptions()
    {
        return (bool) $this->client->getOptions()->exceptions;
    }

    /**
     * Returns the underlying client instance used by the pipeline object.
     *
     * @return ClientInterface
     */
    public function getClient()
    {
        return $this->client;
    }

    /**
     * Handle aggregate connection exception.
     *
     * @param  AggregateConnectionInterface $connection
     * @param  Throwable                    $e
     * @return void
     */
    private function onAggregateConnectionFailCallback(AggregateConnectionInterface $connection, Throwable $e)
    {
        // Other nodes still hold unread responses of the failed attempt.
        $connection->disconnect();

        if ($e instanceof RoleException && $connection instanceof SentinelReplication) {
            $connection->querySentinel();
            // querySentinel() wipes the server list, which drops the
            // master pin set by getConnection() before the retry loop;
            // without re-pinning, read commands of the retried pipeline
            // would be sent to a replica. Re-resolve the new master and
            // keep the whole pipeline pinned to it.
            $connection->switchToMaster();
        }

        if ($e instanceof ConnectionException && $nodeConnection = $e->getConnection()) {
            $nodeConnection->disconnect();
            $connection->remove($nodeConnection);
        }

        if (
            ($e instanceof ConnectionException || $e instanceof StreamInitException)
            && $connection instanceof RedisCluster
            && $connection->useClusterSlots
        ) {
            $connection->askSlotMap();
        }
    }
}
