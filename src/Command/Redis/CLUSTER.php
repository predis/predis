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
 * @see https://redis.io/commands/?name=cluster
 */
class CLUSTER extends RedisCommand
{
    public function getId()
    {
        return 'CLUSTER';
    }

    /**
     * {@inheritDoc}
     */
    public function prefixKeys($prefix)
    {
        $arguments = $this->getArguments();

        // Only CLUSTER KEYSLOT takes a key (as its second argument).
        if (isset($arguments[0], $arguments[1]) && strtoupper((string) $arguments[0]) === 'KEYSLOT') {
            $arguments[1] = $prefix . $arguments[1];
            $this->setRawArguments($arguments);
        }
    }
}
