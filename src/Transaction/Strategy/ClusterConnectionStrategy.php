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

namespace Predis\Transaction\Strategy;

use Predis\Command\CommandInterface;
use Predis\Command\Redis\DISCARD;
use Predis\Command\Redis\EXEC;
use Predis\Command\Redis\MULTI;
use Predis\Command\Redis\UNWATCH;
use Predis\Command\Redis\WATCH;
use Predis\Connection\Cluster\ClusterInterface;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Observability\ObservabilityInstance;
use Predis\Response\Error;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Predis\Response\Status;
use Predis\Transaction\Exception\TransactionException;
use Predis\Transaction\MultiExecState;
use Predis\Transaction\Response\BypassTransactionResponse;
use Relay\Relay;
use SplQueue;
use Throwable;

class ClusterConnectionStrategy implements StrategyInterface
{
    /**
     * @var ClusterInterface
     */
    private $connection;

    /**
     * Server-matching slot of the current transaction.
     *
     * @var ?int
     */
    private $slot;

    /**
     * In cluster environment it needs to be queued to ensure
     * that all commands will point to the same node.
     *
     * @var SplQueue
     */
    private $commandsQueue;

    /**
     * Shows if transaction context was initialized.
     *
     * @var bool
     */
    private $isInitialized = false;

    /**
     * Set when a queued command is rejected, so that EXEC fails like it does
     * after Redis rejects one. Commands before MULTI run on their own.
     *
     * @var bool
     */
    private $isAborted = false;

    /**
     * Physical connection holding the transaction and its WATCH state.
     *
     * @var NodeConnectionInterface|null
     */
    private $nodeConnection;

    /**
     * Node connection lost while holding the transaction. Its WATCH is gone
     * with it, so commands fail until discard() or unwatch().
     *
     * @var NodeConnectionInterface|null
     */
    private $lostConnection;

    /**
     * @var \Predis\Cluster\StrategyInterface
     */
    private $clusterStrategy;

    /**
     * @var MultiExecState
     */
    private $state;

    public function __construct(ClusterInterface $connection, MultiExecState $state)
    {
        $this->commandsQueue = new SplQueue();
        $this->connection = $connection;
        $this->state = $state;
        $this->clusterStrategy = $this->connection->getClusterStrategy();
    }

    /**
     * {@inheritDoc}
     */
    public function executeCommand(CommandInterface $command)
    {
        if (!$this->isInitialized && !$this->state->isCAS()) {
            throw new TransactionException('Transaction context should be initialized first');
        }

        $commandSlot = $this->clusterStrategy->getSlot($command);

        if (null === $this->slot) {
            $this->slot = $commandSlot;
        }

        if (null === $commandSlot && null !== $this->slot) {
            $command->setSlot($this->slot);
        }

        if (is_int($commandSlot) && $commandSlot !== $this->slot) {
            if (!$this->state->isCAS()) {
                $this->isAborted = true;
            }

            return new Error(
                'To be able to execute a transaction against cluster, all commands should operate on the same hash slot'
            );
        }

        if ($this->state->isCAS()) {
            return new BypassTransactionResponse($this->executeBeforeMulti($command));
        }

        $this->commandsQueue->enqueue($command);

        return new Status('QUEUED');
    }

    /**
     * {@inheritDoc}
     */
    public function initializeTransaction(): bool
    {
        $this->isInitialized = true;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function executeTransaction()
    {
        if (!$this->isInitialized) {
            throw new TransactionException('Transaction context should be initialized first');
        }

        $this->assertConnectionNotLost();

        if ($this->isAborted) {
            $this->releaseNode(new UNWATCH());

            throw new ServerException('EXECABORT Transaction discarded because of previous errors.');
        }

        $exec = new EXEC();
        $multiResp = $this->setSlotAndExecute(new MULTI());

        // Begin transaction
        if (('OK' != $multiResp) && !$multiResp instanceof Relay) {
            if ($this->abortTransaction(new UNWATCH(), $multiResp)) {
                return null;
            }

            throw new ServerException($multiResp->getMessage());
        }

        // Transaction body
        while (!$this->commandsQueue->isEmpty()) {
            /** @var CommandInterface $command */
            $command = $this->commandsQueue->dequeue();
            $commandResp = $this->setSlotAndExecute($command);

            if (('QUEUED' != $commandResp) && !$commandResp instanceof Relay) {
                return $this->abortTransaction(new DISCARD(), $commandResp) ? null : $commandResp;
            }
        }

        // Execute transaction
        $exec = $this->setSlotAndExecute($exec);

        if ($exec instanceof ErrorInterface) {
            if ($this->abortTransaction(new UNWATCH(), $exec)) {
                return null;
            }

            throw new ServerException($exec->getMessage());
        }

        $this->reset();

        return $exec;
    }

    /**
     * Commands are queued client-side until the transaction is executed, so
     * MULTI is sent by executeTransaction() and never stays open in between.
     *
     * {@inheritDoc}
     */
    public function multi()
    {
        $this->isInitialized = true;

        return new Status('OK');
    }

    /**
     * {@inheritDoc}
     */
    public function watch(array $keys)
    {
        if (!$this->clusterStrategy->checkSameSlotForKeys($keys)) {
            throw new TransactionException('WATCHed keys should point to the same hash slot');
        }

        $this->slot = $this->clusterStrategy->getSlotByKey($keys[0]);

        $watch = new WATCH();
        $watch->setArguments($keys);

        return 'OK' == $this->executeBeforeMulti($watch);
    }

    /**
     * {@inheritDoc}
     */
    public function discard()
    {
        // MULTI is only open while executeTransaction() is running,
        // so WATCH is all that can be pending on the node here.
        return $this->unwatch();
    }

    /**
     * {@inheritDoc}
     */
    public function unwatch()
    {
        try {
            return $this->releaseNode(new UNWATCH());
        } finally {
            $this->lostConnection = null;
        }
    }

    /**
     * Executes a command ahead of MULTI. Like in Redis, an error response keeps
     * the WATCH on the node holding the transaction, so that EXEC still fails
     * after a change to a watched key. A -MOVED response only updates the slots
     * map, as the queued commands are rejected by that node. The first command
     * releases its node on error, as nothing is watched yet.
     *
     * @param  CommandInterface $command
     * @return mixed
     * @throws ServerException
     */
    private function executeBeforeMulti(CommandInterface $command)
    {
        $isHeld = null !== $this->nodeConnection;
        $response = $this->setSlotAndExecute($command);

        if ($response instanceof ErrorInterface) {
            $message = $response->getMessage();

            if (!$isHeld) {
                $this->abort(new UNWATCH(), $response);
            } elseif (0 === strpos($message, 'MOVED ') && $this->connection instanceof RedisCluster) {
                $this->connection->applyMovedResponse(substr($message, 6));
            }

            throw new ServerException($message);
        }

        return $response;
    }

    /**
     * Aborts the transaction after an error response and tells whether it can
     * be retried like after a WATCH conflict.
     * That is the case when the transaction's slot was moved or the cluster is
     * unavailable. Other errors would repeat, as a transaction does not send
     * ASKING for a slot being migrated, so the caller reports them with the
     * server's message.
     *
     * @param  CommandInterface $cleanup
     * @param  mixed            $response
     * @return bool
     */
    private function abortTransaction(CommandInterface $cleanup, $response): bool
    {
        $slot = $this->slot;
        $node = $this->nodeConnection;
        $this->abort($cleanup, $response);

        if (!$response instanceof ErrorInterface) {
            return true;
        }

        switch ($response->getErrorType()) {
            case 'MOVED':
                $details = explode(' ', $response->getMessage(), 3);
                $retryable = null !== $slot && isset($details[1]) && (string) $slot === $details[1];
                break;

            case 'TRYAGAIN':
            case 'CLUSTERDOWN':
            case 'READONLY':
                $retryable = true;
                break;

            default:
                $retryable = false;
        }

        // The retry is recorded by the transaction, which only sees that the attempt was aborted.
        if ($retryable && $collector = ObservabilityInstance::getInstance()->getCollector()) {
            $collector->setRetryCause($response, $node);
        }

        return $retryable;
    }

    /**
     * Releases the node after a response that aborts the transaction. A -MOVED
     * response also updates the slots map, so the next attempt is sent to the
     * node the slot was moved to.
     *
     * @param CommandInterface $cleanup
     * @param mixed            $response
     */
    private function abort(CommandInterface $cleanup, $response): void
    {
        $node = $this->nodeConnection;
        $this->releaseNode($cleanup);

        if (!$response instanceof ErrorInterface || !$this->connection instanceof RedisCluster) {
            return;
        }

        $details = explode(' ', $response->getMessage(), 2);

        if ('MOVED' === $details[0] && isset($details[1])) {
            $this->connection->applyMovedResponse($details[1]);
        } elseif ('READONLY' === $details[0] && $node) {
            $this->connection->applyReadOnlyResponse($node);
        }
    }

    /**
     * Cleans up the node holding the transaction and resets the strategy,
     * closing the connection when the node rejects the cleanup command.
     *
     * @param  CommandInterface $command
     * @return mixed
     */
    private function releaseNode(CommandInterface $command)
    {
        try {
            if (!$this->nodeConnection) {
                return new Status('OK');
            }

            $response = $this->setSlotAndExecute($command);

            if ('OK' != $response && !$response instanceof Relay) {
                $this->nodeConnection->disconnect();
            }

            return $response;
        } finally {
            $this->reset();
        }
    }

    /**
     * @throws ConnectionException
     */
    private function assertConnectionNotLost(): void
    {
        if ($this->lostConnection) {
            throw new ConnectionException($this->lostConnection, 'The connection holding the transaction was lost.');
        }
    }

    /**
     * Assigns slot to a command and executes.
     *
     * @param  CommandInterface $command
     * @return mixed
     */
    private function setSlotAndExecute(CommandInterface $command)
    {
        $this->assertConnectionNotLost();

        try {
            return $this->executeOnNode($command);
        } finally {
            // Every command of the transaction runs on this node, the cluster connection cannot tell which.
            if ($this->nodeConnection && $collector = ObservabilityInstance::getInstance()->getCollector()) {
                $collector->setServingNode($this->nodeConnection);
            }
        }
    }

    /**
     * @param  CommandInterface $command
     * @return mixed
     */
    private function executeOnNode(CommandInterface $command)
    {
        try {
            if (null !== $this->slot) {
                $command->setSlot($this->slot);
            }

            if (!$this->nodeConnection) {
                // Following -ASK would run the command on another node than
                // the one taken from the slots map to hold the transaction.
                $response = $this->connection instanceof RedisCluster
                    ? $this->connection->executeCommandOnSlotOwner($command)
                    : $this->connection->executeCommand($command);
                $this->nodeConnection = $this->connection->getConnectionByCommand($command);

                return $response;
            }

            return $this->nodeConnection->executeCommand($command);
        } catch (Throwable $exception) {
            $node = $this->nodeConnection;
            $this->reset();

            if ($node) {
                $node->disconnect();
                $this->lostConnection = $node;
                $this->reportNodeFailure($node, $exception);
            }

            throw $exception;
        }
    }

    /**
     * Lets the cluster evict an unreachable node and refresh its slots map, so
     * the next transaction is not sent to the same node again.
     *
     * @param NodeConnectionInterface $node
     * @param Throwable               $exception
     */
    private function reportNodeFailure(NodeConnectionInterface $node, Throwable $exception): void
    {
        if (!$this->connection instanceof RedisCluster) {
            return;
        }

        if (!$exception instanceof ConnectionException && !$exception instanceof StreamInitException) {
            return;
        }

        try {
            $this->connection->applyNodeFailure($node);
        } catch (Throwable $ignored) {
            // The failure that aborted the transaction is the one worth reporting.
        }
    }

    private function reset(): void
    {
        $this->slot = null;
        $this->nodeConnection = null;
        $this->commandsQueue = new SplQueue();
        $this->isInitialized = false;
        $this->isAborted = false;
    }
}
