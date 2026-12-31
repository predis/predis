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

namespace Predis\Transaction;

use InvalidArgumentException;
use Predis\ClientContextInterface;
use Predis\ClientException;
use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\CommunicationException;
use Predis\Connection\AggregateConnectionInterface;
use Predis\NotSupportedException;
use Predis\Observability\ObservabilityInstance;
use Predis\Observability\OTelConfig;
use Predis\Protocol\ProtocolException;
use Predis\Response\Error;
use Predis\Response\ErrorInterface as ErrorResponseInterface;
use Predis\Response\ServerException;
use Predis\Response\Status as StatusResponse;
use Predis\Transaction\Response\BypassTransactionResponse;
use Predis\Transaction\Strategy\ConnectionStrategyResolver;
use Predis\Transaction\Strategy\StrategyInterface;
use Predis\Transaction\Strategy\StrategyResolverInterface;
use Relay\Exception as RelayException;
use Relay\Relay;
use SplQueue;
use Throwable;

/**
 * Client-side abstraction of a Redis transaction based on MULTI / EXEC.
 *
 * {@inheritdoc}
 */
class MultiExec implements ClientContextInterface
{
    private $state;

    protected $client;
    protected $commands;
    protected $exceptions = true;
    protected $attempts = 0;
    protected $watchKeys = [];
    protected $modeCAS = false;

    /**
     * TRUE while execute() is measuring the transaction.
     *
     * @var bool
     */
    private $measured = false;

    /**
     * @var StrategyInterface
     */
    protected $connectionStrategy;

    /**
     * @var array<string, mixed>|null
     */
    private $metricAttributes;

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
     * @param  ClientInterface       $client  Client instance used by the transaction.
     * @param  array|null            $options Initialization options.
     * @throws NotSupportedException
     */
    public function __construct(
        ClientInterface $client,
        ?array $options = null,
        ?StrategyResolverInterface $strategyResolver = null
    ) {
        $this->assertClient($client);

        $this->client = $client;
        $this->state = new MultiExecState();

        if (null === $strategyResolver) {
            $strategyResolver = new ConnectionStrategyResolver();
        }

        $this->connectionStrategy = $strategyResolver->resolve(
            $client->getConnection(),
            $this->state
        );
        $this->configure($client, $options ?: []);
        $this->reset();
    }

    /**
     * Checks if the passed client instance satisfies the required conditions
     * needed to initialize the transaction object.
     *
     * @param ClientInterface $client Client instance used by the transaction object.
     *
     * @throws NotSupportedException
     */
    private function assertClient(ClientInterface $client)
    {
        if (!$client->getCommandFactory()->supports('MULTI', 'EXEC', 'DISCARD')) {
            throw new NotSupportedException(
                'MULTI, EXEC and DISCARD are not supported by the current command factory.'
            );
        }
    }

    /**
     * Configures the transaction using the provided options.
     *
     * @param ClientInterface $client  Underlying client instance.
     * @param array           $options Array of options for the transaction.
     **/
    protected function configure(ClientInterface $client, array $options)
    {
        if (isset($options['exceptions'])) {
            $this->exceptions = (bool) $options['exceptions'];
        } else {
            $this->exceptions = $client->getOptions()->exceptions;
        }

        if (isset($options['cas'])) {
            $this->modeCAS = (bool) $options['cas'];
        }

        if (isset($options['watch']) && $keys = $options['watch']) {
            $this->watchKeys = $keys;
        }

        if (isset($options['retry'])) {
            $this->attempts = (int) $options['retry'];
        }
    }

    /**
     * Resets the state of the transaction.
     */
    protected function reset()
    {
        $this->state->reset();
        $this->commands = new SplQueue();
    }

    /**
     * Initializes the transaction context.
     */
    protected function initialize()
    {
        if ($this->state->isInitialized()) {
            return;
        }

        $this->assertNotAborted();

        if ($this->modeCAS) {
            $this->state->flag(MultiExecState::CAS);
        }

        if ($this->watchKeys) {
            $this->watch($this->watchKeys);
        }

        $cas = $this->state->isCAS();
        $discarded = $this->state->isDiscarded();

        if (!$cas || ($cas && $discarded)) {
            $this->connectionStrategy->initializeTransaction();

            if ($discarded) {
                $this->state->unflag(MultiExecState::CAS);
            }
        }

        $this->state->unflag(MultiExecState::DISCARDED);
        $this->state->flag(MultiExecState::INITIALIZED);
    }

    /**
     * Dynamically invokes a Redis command with the specified arguments.
     *
     * @param string $method    Command ID.
     * @param array  $arguments Arguments for the command.
     *
     * @return mixed
     */
    public function __call($method, $arguments)
    {
        return $this->executeCommand(
            $this->client->createCommand($method, $arguments)
        );
    }

    /**
     * Reads entries from one or multiple streams.
     *
     * @deprecated Use xread_v4() instead. Public API will be changed in the next major version.
     *
     * @param  int|null    $count   Maximum number of entries per stream
     * @param  int|null    $block   Milliseconds to block waiting for new entries
     * @param  array|null  $streams Stream keys to read from
     * @param  string      ...$id   Last-seen ID per stream
     * @return $this|mixed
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
     * @param  string      $group      Consumer-group name
     * @param  string      $consumer   Consumer name
     * @param  int|null    $count      Maximum number of entries per stream
     * @param  int|null    $blockMs    Milliseconds to block waiting for new entries
     * @param  bool        $noAck      Do not add entries to the pending entries list
     * @param  string      ...$keyOrId Stream keys followed by one ID per stream
     * @return $this|mixed
     */
    public function xreadgroup($group, $consumer, $count = null, $blockMs = null, $noAck = false, ...$keyOrId)
    {
        return $this->__call('xreadgroup', func_get_args());
    }

    /**
     * Executes the specified Redis command.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return $this|mixed
     * @throws AbortedMultiExecException
     * @throws CommunicationException
     */
    public function executeCommand(CommandInterface $command)
    {
        $collector = ObservabilityInstance::getInstance()->getCollector();

        // A callback given to execute() runs inside its measurement, which counts the error.
        if ($collector === null || $this->measured) {
            return $this->queueCommand($command);
        }

        // With the fluent interface MULTI and the queued commands are sent before execute().
        $outer = $collector->setClientAttributes($this->getMetricAttributes());

        try {
            return $collector->countErrors($this->client->getConnection(), function () use ($command) {
                return $this->queueCommand($command);
            });
        } finally {
            $collector->setClientAttributes($outer);
        }
    }

    /**
     * Runs the callback as the client of the transaction, so that what is recorded meanwhile
     * carries its custom attributes.
     *
     * @param  callable $callback
     * @return mixed
     */
    private function asClient(callable $callback)
    {
        $collector = ObservabilityInstance::getInstance()->getCollector();

        if ($collector === null) {
            return $callback();
        }

        $outer = $collector->setClientAttributes($this->getMetricAttributes());

        try {
            return $callback();
        } finally {
            $collector->setClientAttributes($outer);
        }
    }

    /**
     * @param  CommandInterface          $command
     * @return $this|mixed
     * @throws AbortedMultiExecException
     * @throws CommunicationException
     */
    protected function queueCommand(CommandInterface $command)
    {
        $this->initialize();

        $response = $this->connectionStrategy->executeCommand($command);

        if ($response instanceof BypassTransactionResponse) {
            return $response->getResponse();
        }

        if ($response instanceof StatusResponse && $response == 'QUEUED') {
            $this->commands->enqueue($command);
        } elseif ($response instanceof Relay) {
            $this->commands->enqueue($command);
        } elseif ($response instanceof ErrorResponseInterface) {
            if (!$this->state->isExecuting() && !$this->state->isCAS()) {
                $this->abortQueuedTransaction();
                $this->state->flag(MultiExecState::ABORTED);
            }

            throw new AbortedMultiExecException(
                $this, $response->getMessage(), 0, new ServerException($response->getMessage())
            );
        } else {
            $this->onProtocolError('The server did not return a +QUEUED status response.', $command);
        }

        return $this;
    }

    /**
     * Executes WATCH against one or more keys.
     *
     * @param string|array $keys One or more keys.
     *
     * @return mixed
     * @throws NotSupportedException
     * @throws ClientException
     */
    public function watch($keys)
    {
        if (!$this->client->getCommandFactory()->supports('WATCH')) {
            throw new NotSupportedException('WATCH is not supported by the current command factory.');
        }

        $this->assertNotAborted();

        if ($this->state->isWatchAllowed()) {
            throw new ClientException('Sending WATCH after MULTI is not allowed.');
        }

        // Build WATCH through the command factory, so that its processors (such as
        // the key prefix) apply to the watched keys as they do to other commands.
        $keys = $this->client->createCommand('WATCH', is_array($keys) ? $keys : [$keys])->getArguments();

        $response = $this->asClient(function () use ($keys) {
            return $this->connectionStrategy->watch($keys);
        });
        $this->state->flag(MultiExecState::WATCH);

        return $response;
    }

    /**
     * Finalizes the transaction by executing MULTI on the server. CAS mode ends
     * only once MULTI succeeds: when Redis rejects it, the connection stays out
     * of MULTI and keeps watching its keys.
     *
     * @return MultiExec
     */
    public function multi()
    {
        $this->asClient(function (): void {
            $this->initialize();

            if ($this->state->isCAS()) {
                $this->connectionStrategy->multi();
                $this->state->unflag(MultiExecState::CAS);
            }
        });

        return $this;
    }

    /**
     * Executes UNWATCH.
     *
     * @return MultiExec
     * @throws NotSupportedException
     */
    public function unwatch()
    {
        if (!$this->client->getCommandFactory()->supports('UNWATCH')) {
            throw new NotSupportedException(
                'UNWATCH is not supported by the current command factory.'
            );
        }

        if ($this->state->isAborted()) {
            return $this;
        }

        $this->state->unflag(MultiExecState::WATCH);

        if ($this->state->isInitialized() && !$this->state->isCAS()) {
            $this->__call('UNWATCH', []);
        } else {
            $this->asClient(function (): void {
                $this->connectionStrategy->unwatch();
            });
        }

        return $this;
    }

    /**
     * Resets the transaction by UNWATCH-ing the keys that are being WATCHed and
     * DISCARD-ing pending commands that have been already sent to the server.
     *
     * @return MultiExec
     */
    public function discard()
    {
        $this->state->unflag(MultiExecState::ABORTED);

        $this->asClient(function (): void {
            if ($this->state->isInitialized()) {
                try {
                    if ($this->state->isCAS()) {
                        $this->connectionStrategy->unwatch();
                    } else {
                        $this->connectionStrategy->discard();
                    }
                } finally {
                    $this->reset();
                    $this->state->flag(MultiExecState::DISCARDED);
                }
            } elseif ($this->state->isWatching()) {
                try {
                    $this->connectionStrategy->unwatch();
                } finally {
                    $this->reset();
                }
            }
        });

        return $this;
    }

    /**
     * Executes the whole transaction.
     *
     * @return mixed
     */
    public function exec()
    {
        return $this->execute();
    }

    /**
     * Checks the state of the transaction before execution.
     *
     * @param mixed $callable Callback for execution.
     *
     * @throws InvalidArgumentException
     * @throws ClientException
     */
    private function checkBeforeExecution($callable)
    {
        if ($this->state->isExecuting()) {
            throw new ClientException(
                'Cannot invoke "execute" or "exec" inside an active transaction context.'
            );
        }

        if ($callable) {
            if (!is_callable($callable)) {
                throw new InvalidArgumentException('The argument must be a callable object.');
            }

            if (!$this->commands->isEmpty()) {
                $this->abortQueuedTransaction();

                throw new ClientException(
                    'Cannot execute a transaction block after using fluent interface.'
                );
            }
        } elseif ($this->attempts) {
            $this->abortQueuedTransaction();

            throw new ClientException(
                'Automatic retries are supported only when a callable block is provided.'
            );
        }
    }

    /**
     * Handles the actual execution of the whole transaction.
     *
     * @param mixed $callable Optional callback for execution.
     *
     * @return array
     * @throws CommunicationException
     * @throws AbortedMultiExecException
     * @throws ServerException
     */
    public function execute($callable = null)
    {
        $collector = ObservabilityInstance::getInstance()->getCollector();

        if ($collector === null) {
            return $this->executeTransaction($callable);
        }

        // What is recorded while the transaction runs carries the custom attributes of its client.
        $outer = $collector->setClientAttributes($this->getMetricAttributes());

        try {
            if (!$collector->tracksOperation('MULTI')) {
                return $this->executeTransaction($callable);
            }

            $this->measured = true;

            return $collector->measureOperation(
                'MULTI',
                $this->client->getConnection(),
                function () use ($callable) {
                    return $this->executeTransaction($callable);
                }
            );
        } finally {
            $this->measured = false;
            $collector->setClientAttributes($outer);
        }
    }

    /**
     * @param  mixed                     $callable Optional callback for execution.
     * @return array|null
     * @throws CommunicationException
     * @throws AbortedMultiExecException
     * @throws ServerException
     */
    protected function executeTransaction($callable)
    {
        $this->assertNotAborted();
        $this->checkBeforeExecution($callable);

        $execResponse = null;
        $attempts = $this->attempts;

        do {
            if ($callable) {
                $this->executeTransactionBlock($callable);
            }

            if ($this->commands->isEmpty()) {
                if ($this->state->isWatching() || ($this->state->isInitialized() && !$this->state->isCAS())) {
                    $this->abortQueuedTransaction();
                }

                return;
            }

            try {
                $execResponse = $this->connectionStrategy->executeTransaction();
            } catch (ServerException $exception) {
                $this->reset();

                throw $exception;
            }

            $commands = $this->commands;
            $this->reset();

            // A cluster transaction queues its commands client-side, so the
            // one rejected by the server is only known once it runs.
            if ($execResponse instanceof ErrorResponseInterface) {
                throw new AbortedMultiExecException(
                    $this, $execResponse->getMessage(), 0, new ServerException($execResponse->getMessage())
                );
            }

            // The additional `false` check is needed for Relay,
            // let's hope it won't break anything
            if ($execResponse === null || $execResponse === false) {
                if ($attempts === 0) {
                    throw new AbortedMultiExecException(
                        $this, 'The current transaction has been aborted by the server.'
                    );
                }

                if ($collector = ObservabilityInstance::getInstance()->getCollector()) {
                    $collector->recordRetry(new AbortedMultiExecException(
                        $this, 'The current transaction has been aborted by the server.'
                    ));
                }

                continue;
            }

            break;
        } while ($attempts-- > 0);

        $response = [];
        $size = count($execResponse);
        $protocolVersion = $this->client->getConnection()->getParameters()->protocol;

        if ($size !== count($commands)) {
            $this->onProtocolError('EXEC returned an unexpected number of response items.', $commands->bottom());
        }

        for ($i = 0; $i < $size; ++$i) {
            $cmdResponse = $execResponse[$i];

            if ($this->exceptions && $cmdResponse instanceof ErrorResponseInterface) {
                throw new ServerException($cmdResponse->getMessage());
            }

            if ($cmdResponse instanceof RelayException) {
                if ($this->exceptions) {
                    throw new ServerException($cmdResponse->getMessage(), $cmdResponse->getCode(), $cmdResponse);
                }

                $commands->dequeue();
                $response[$i] = new Error($cmdResponse->getMessage());
                continue;
            }

            if ($protocolVersion === 2) {
                $response[$i] = $commands->dequeue()->parseResponse($cmdResponse);
            } else {
                $response[$i] = $commands->dequeue()->parseResp3Response($cmdResponse);
            }
        }

        return $response;
    }

    /**
     * Passes the current transaction object to a callable block for execution.
     *
     * @param mixed $callable Callback.
     *
     * @throws CommunicationException
     * @throws ServerException
     */
    protected function executeTransactionBlock($callable)
    {
        $exception = null;
        $this->state->flag(MultiExecState::INSIDEBLOCK);

        try {
            call_user_func($callable, $this);
        } catch (CommunicationException $exception) {
            // NOOP
        } catch (Throwable $exception) {
            $this->abortQueuedTransaction();
        }

        $this->state->unflag(MultiExecState::INSIDEBLOCK);

        if ($exception) {
            throw $exception;
        }
    }

    /**
     * Discards the transaction, keeping the error that aborted it rather than
     * one from DISCARD. When DISCARD fails, the connection strategy closes the
     * connection, so that it cannot stay in MULTI.
     */
    private function abortQueuedTransaction(): void
    {
        try {
            $this->discard();
        } catch (Throwable $exception) {
        }
    }

    /**
     * Prevents commands queued after a failed one from running as a new
     * transaction, unless discard() is called first.
     *
     * @throws AbortedMultiExecException
     */
    private function assertNotAborted(): void
    {
        if ($this->state->isAborted()) {
            throw new AbortedMultiExecException(
                $this, 'The transaction has already been aborted, call discard() to start a new one.'
            );
        }
    }

    /**
     * Helper method for protocol errors encountered inside the transaction.
     *
     * @param string           $message Error message.
     * @param CommandInterface $command Command sent to the connection holding the transaction.
     */
    private function onProtocolError($message, CommandInterface $command)
    {
        $connection = $this->client->getConnection();

        if ($connection instanceof AggregateConnectionInterface) {
            $connection = $connection->getConnectionByCommand($command);
        }

        CommunicationException::handle(new ProtocolException($connection, $message));
    }
}
