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
 * @see http://redis.io/commands/object
 */
class OBJECT_ extends RedisCommand
{
    /**
     * {@inheritdoc}
     */
    public function getId()
    {
        return 'OBJECT';
    }

    /**
     * {@inheritDoc}
     */
    public function prefixKeys($prefix)
    {
        $arguments = $this->getArguments();

        // Only the subcommands taking a key have it as second argument (HELP has none).
        if (
            isset($arguments[0], $arguments[1])
            && in_array(strtoupper((string) $arguments[0]), ['ENCODING', 'FREQ', 'IDLETIME', 'REFCOUNT'], true)
        ) {
            $arguments[1] = $prefix . $arguments[1];
            $this->setRawArguments($arguments);
        }
    }
}
