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

namespace Predis\Command\Redis\Json;

use Predis\Command\PrefixableCommand as RedisCommand;

/**
 * @see https://redis.io/commands/json.debug/
 *
 * This is a container command for debugging related tasks.
 */
class JSONDEBUG extends RedisCommand
{
    public function getId()
    {
        return 'JSON.DEBUG';
    }

    /**
     * {@inheritDoc}
     */
    public function prefixKeys($prefix)
    {
        $arguments = $this->getArguments();

        // Only the MEMORY subcommand takes a key (HELP does not).
        if (count($arguments) < 2 || 'MEMORY' !== strtoupper((string) $arguments[0])) {
            return;
        }

        $arguments[1] = $prefix . $arguments[1];

        $this->setRawArguments($arguments);
    }
}
