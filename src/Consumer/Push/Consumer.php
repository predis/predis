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

namespace Predis\Consumer\Push;

use Predis\ClientInterface;
use Predis\Consumer\AbstractConsumer;
use Predis\Observability\ObservabilityInstance;
use Throwable;

class Consumer extends AbstractConsumer
{
    /**
     * @param ClientInterface $client
     * @param callable|null   $preLoopCallback Callback that should be called on client before enter a loop.
     */
    public function __construct(ClientInterface $client, ?callable $preLoopCallback = null)
    {
        parent::__construct($client);
        $this->collectPushFrames();

        if (null !== $preLoopCallback) {
            try {
                $preLoopCallback($this->client);
            } catch (Throwable $exception) {
                // The destructor does not run when the constructor throws.
                $this->stopCollectingPushFrames();

                throw $exception;
            }
        }
    }

    /**
     * @return PushResponseInterface|null
     */
    public function current(): ?PushResponseInterface
    {
        return parent::current();
    }

    /**
     * Reads line from connection and returns push response or null on any other type.
     *
     * @return PushResponseInterface|null
     */
    protected function getValue(): ?PushResponseInterface
    {
        $response = $this->readFrame();

        if (!$response instanceof PushResponse) {
            return null;
        }

        if ($collector = ObservabilityInstance::getInstance()->getCollector()) {
            // The channel the message was published to follows the pattern in a "pmessage".
            if ($response[0] === 'message' && isset($response[1])) {
                $collector->recordPubSubMessage('in', $response[1], false, $this->getMetricAttributes());
            } elseif ($response[0] === 'pmessage' && isset($response[2])) {
                $collector->recordPubSubMessage('in', $response[2], false, $this->getMetricAttributes());
            }
        }

        return $response;
    }
}
