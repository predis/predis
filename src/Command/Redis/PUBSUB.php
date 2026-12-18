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

namespace Predis\Command\Redis;

use Predis\Command\PrefixableCommand as RedisCommand;

/**
 * @see http://redis.io/commands/pubsub
 */
class PUBSUB extends RedisCommand
{
    /**
     * {@inheritdoc}
     */
    public function getId()
    {
        return 'PUBSUB';
    }

    /**
     * {@inheritdoc}
     */
    public function parseResponse($data)
    {
        switch (strtolower($this->getArgument(0))) {
            case 'numsub':
                return self::processNumsub($data);

            default:
                return $data;
        }
    }

    /**
     * Returns the processed response to PUBSUB NUMSUB.
     *
     * @param array $channels List of channels
     *
     * @return array
     */
    protected static function processNumsub(array $channels)
    {
        $processed = [];
        $count = count($channels);

        for ($i = 0; $i < $count; ++$i) {
            $processed[$channels[$i]] = $channels[++$i];
        }

        return $processed;
    }

    /**
     * {@inheritDoc}
     */
    public function prefixKeys($prefix)
    {
        $arguments = $this->getArguments();

        if (count($arguments) < 2) {
            return;
        }

        switch (strtoupper((string) $arguments[0])) {
            case 'CHANNELS':
            case 'SHARDCHANNELS':
                $arguments[1] = $prefix . $arguments[1];
                $this->setRawArguments($arguments);
                break;

            case 'NUMSUB':
            case 'SHARDNUMSUB':
                $this->applyPrefixSkippingFirstArgument($prefix);
                break;
        }
    }
}
