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

namespace Predis\Connection;

use Predis\Command\Command;
use Predis\Command\CommandInterface;
use SplObjectStorage;

abstract class AbstractAggregateConnection implements AggregateConnectionInterface, PushCallbackAwareInterface
{
    /**
     * @var callable|null
     */
    private $pushCallback;

    /**
     * Node connections that get the push callback.
     *
     * @var SplObjectStorage|null
     */
    private $pushNodes;

    /**
     * Sets the push callback on every node connection, including the ones
     * added later, e.g. when a cluster connects to a new node.
     *
     * {@inheritDoc}
     */
    public function setPushCallback(?callable $callback): void
    {
        $this->pushCallback = $callback;

        foreach ($this->pushNodes ?? [] as $connection) {
            $connection->setPushCallback($callback);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getPushCallback(): ?callable
    {
        return $this->pushCallback;
    }

    /**
     * Gives the push callback to a node connection added to the aggregate.
     *
     * @param  NodeConnectionInterface $connection
     * @return void
     */
    protected function addPushNode(NodeConnectionInterface $connection): void
    {
        if (!$connection instanceof PushCallbackAwareInterface) {
            return;
        }

        $this->pushNodes = $this->pushNodes ?? new SplObjectStorage();
        $this->pushNodes->attach($connection);

        if ($this->pushCallback !== null) {
            $connection->setPushCallback($this->pushCallback);
        }
    }

    /**
     * Takes the push callback back from a node connection removed from the aggregate.
     *
     * @param  NodeConnectionInterface $connection
     * @return void
     */
    protected function removePushNode(NodeConnectionInterface $connection): void
    {
        if (!$connection instanceof PushCallbackAwareInterface
            || $this->pushNodes === null
            || !$this->pushNodes->contains($connection)
        ) {
            return;
        }

        $this->pushNodes->detach($connection);

        if ($this->pushCallback !== null && $connection->getPushCallback() === $this->pushCallback) {
            $connection->setPushCallback(null);
        }
    }

    /**
     * {@inheritDoc}
     */
    abstract public function add(NodeConnectionInterface $connection);

    /**
     * {@inheritDoc}
     */
    abstract public function remove(NodeConnectionInterface $connection);

    /**
     * {@inheritDoc}
     */
    abstract public function getConnectionByCommand(CommandInterface $command);

    /**
     * {@inheritDoc}
     */
    abstract public function getConnectionById($connectionID);

    /**
     * {@inheritDoc}
     */
    abstract public function connect();

    /**
     * {@inheritDoc}
     */
    abstract public function disconnect();

    /**
     * {@inheritDoc}
     */
    abstract public function isConnected();

    /**
     * {@inheritDoc}
     */
    abstract public function writeRequest(CommandInterface $command);

    /**
     * {@inheritDoc}
     */
    abstract public function readResponse(CommandInterface $command);

    /**
     * {@inheritDoc}
     */
    abstract public function executeCommand(CommandInterface $command);

    /**
     * {@inheritDoc}
     */
    abstract public function getParameters();

    /**
     * {@inheritDoc}
     */
    public function write(string $buffer): void
    {
        $offset = 0;
        $length = strlen($buffer);

        while ($offset < $length) {
            $start = $offset;
            $lineEnd = strpos($buffer, "\r\n", $offset);
            $argsCount = (int) substr($buffer, $offset + 1, $lineEnd - $offset - 1);
            $offset = $lineEnd + 2;

            // Advance by each bulk string's own declared byte length rather than
            // splitting on literal "\r\n", which a bulk string's value may legitimately
            // contain (see GHSA-w6f5-v2h6-g786).
            for ($i = 0; $i < $argsCount; ++$i) {
                $lineEnd = strpos($buffer, "\r\n", $offset);
                $bulkLen = (int) substr($buffer, $offset + 1, $lineEnd - $offset - 1);
                $offset = $lineEnd + 2 + $bulkLen + 2;
            }

            $command = substr($buffer, $start, $offset - $start);
            $commandObj = Command::deserializeCommand($command);
            $this->getConnectionByCommand($commandObj)->write($command);
        }
    }

    /**
     * Returns connection parameters copied from an existing node for a
     * discovered peer reached on its own host and port.
     *
     * @param ParametersInterface $parameters Parameters of the source node.
     * @param string[]            $exclude    Additional parameter keys to omit.
     *
     * @return array
     */
    protected function getInheritedNodeParameters(ParametersInterface $parameters, array $exclude = []): array
    {
        $excluded = array_merge(['host', 'port', 'path', 'alias'], $exclude);

        if ($parameters->isDisabledRetry()) {
            $excluded[] = 'retry';
        }

        $inherited = array_diff_key(
            $parameters->toArray(),
            array_flip($excluded)
        );

        // Discovered nodes are reached on the host and port reported by the
        // server, so they cannot share a UNIX domain socket.
        if (($inherited['scheme'] ?? null) === 'unix') {
            unset($inherited['scheme']);
        }

        return $inherited;
    }
}
