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

namespace Predis\Consumer;

use Predis\ClientInterface;
use Predis\Connection\AbstractConnection;
use Predis\Connection\NodeConnectionInterface;
use Predis\Consumer\Push\PushResponseInterface;
use Predis\Observability\OTelConfig;
use ReturnTypeWillChange;
use SplQueue;

abstract class AbstractConsumer implements ConsumerInterface
{
    /**
     * @var ClientInterface
     */
    protected $client;

    /**
     * @var bool
     */
    protected $isValid = true;

    /**
     * @var int
     */
    protected $position = 0;

    /**
     * @var array<string, mixed>|null
     */
    private $metricAttributes;

    /**
     * Push frames that a command read while this consumer was running.
     *
     * @var SplQueue|null
     */
    private $pushQueue;

    /**
     * Callback that queues the push frames, set on the connections in $pushConnections.
     *
     * @var callable|null
     */
    private $pushCallback;

    /**
     * @var AbstractConnection[]
     */
    private $pushConnections = [];

    public function __construct(ClientInterface $client)
    {
        $this->client = $client;
    }

    /**
     * Returns the custom metric attributes of the client, read once.
     *
     * @return array<string, mixed>
     */
    protected function getMetricAttributes(): array
    {
        return $this->metricAttributes
            ?? $this->metricAttributes = OTelConfig::clientAttributes($this->client->getOptions());
    }

    /**
     * Collects the push frames that commands run on the same client read
     * before their reply, so that the consumer returns them instead of losing
     * them.
     *
     * @param  NodeConnectionInterface|null $connection Node connection to collect from, by default the client connection.
     * @return void
     */
    protected function collectPushFrames(?NodeConnectionInterface $connection = null): void
    {
        if ($this->pushCallback === null) {
            // Captures only the queue: capturing the consumer would keep it
            // alive as long as the connection, and its destructor would never run.
            $queue = $this->pushQueue = new SplQueue();
            $this->pushCallback = static function (PushResponseInterface $push) use ($queue) {
                $queue->enqueue($push);
            };
        }

        $connection = $connection ?? $this->client->getConnection();

        // An aggregate connection is not walked: that can open connections and
        // reset the cluster slot map. Callers pass the node they wrote to.
        if (!$connection instanceof AbstractConnection) {
            return;
        }

        if (!in_array($connection, $this->pushConnections, true)) {
            $this->pushConnections[] = $connection;
        }

        $connection->setPushCallback($this->pushCallback);
    }

    /**
     * Stops collecting push frames read by other commands. A callback that
     * another consumer has set in the meantime is left in place.
     *
     * @return void
     */
    protected function stopCollectingPushFrames(): void
    {
        foreach ($this->pushConnections as $connection) {
            if ($connection->getPushCallback() === $this->pushCallback) {
                $connection->setPushCallback(null);
            }
        }

        $this->pushConnections = [];
    }

    /**
     * Returns the next frame for the consumer: first the push frames read by
     * other commands, then the next frame from the connection.
     *
     * @return mixed
     */
    protected function readFrame()
    {
        if ($this->pushQueue !== null && !$this->pushQueue->isEmpty()) {
            return $this->pushQueue->dequeue();
        }

        /** @var NodeConnectionInterface $connection */
        $connection = $this->client->getConnection();

        return $connection->read();
    }

    public function __destruct()
    {
        $this->stopCollectingPushFrames();
    }

    /**
     * {@inheritDoc}
     */
    public function stop(bool $drop = false): bool
    {
        $this->isValid = false;
        $this->stopCollectingPushFrames();

        if ($drop) {
            $this->client->disconnect();

            return true;
        }

        return true;
    }

    public function getClient(): ClientInterface
    {
        return $this->client;
    }

    /**
     * {@inheritDoc}
     */
    public function current()
    {
        return $this->getValue();
    }

    /**
     * Returns last message from server.
     *
     * @return mixed
     */
    #[ReturnTypeWillChange]
    abstract protected function getValue();

    /**
     * {@inheritDoc}
     */
    public function valid()
    {
        return $this->isValid;
    }

    /**
     * {@inheritDoc}
     */
    public function next()
    {
        if ($this->valid()) {
            ++$this->position;
        }
    }

    /**
     * {@inheritDoc}
     */
    #[ReturnTypeWillChange]
    public function key()
    {
        return $this->position;
    }

    /**
     * {@inheritDoc}
     */
    #[ReturnTypeWillChange]
    public function rewind()
    {
        // NOOP
    }
}
