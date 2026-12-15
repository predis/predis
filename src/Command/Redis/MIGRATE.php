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
 * @see http://redis.io/commands/migrate
 */
class MIGRATE extends RedisCommand
{
    /**
     * {@inheritdoc}
     */
    public function getId()
    {
        return 'MIGRATE';
    }

    /**
     * {@inheritdoc}
     */
    public function setArguments(array $arguments)
    {
        if (is_array(end($arguments))) {
            foreach (array_pop($arguments) as $modifier => $value) {
                $modifier = strtoupper($modifier);

                if ($modifier === 'COPY' && $value == true) {
                    $arguments[] = $modifier;
                }

                if ($modifier === 'REPLACE' && $value == true) {
                    $arguments[] = $modifier;
                }
            }
        }

        parent::setArguments($arguments);
    }

    /**
     * {@inheritDoc}
     *
     * Prefixes the key argument of the single-key form, or every key following
     * the KEYS option of the multi-key form (where the key argument must be an
     * empty string and is left untouched).
     */
    public function prefixKeys($prefix)
    {
        $arguments = $this->getArguments();
        $argumentsCount = count($arguments);

        if ($argumentsCount < 3) {
            return;
        }

        $firstKeyOffset = null;

        // Options start after: host, port, key, destination-db, timeout.
        for ($i = 5; $i < $argumentsCount; ++$i) {
            $option = strtoupper((string) $arguments[$i]);

            if ($option === 'AUTH') {
                ++$i; // skip password
            } elseif ($option === 'AUTH2') {
                $i += 2; // skip username and password
            } elseif ($option === 'KEYS') {
                $firstKeyOffset = $i + 1;
                break;
            }
        }

        if ($firstKeyOffset === null) {
            $arguments[2] = $prefix . $arguments[2];
        } else {
            for ($i = $firstKeyOffset; $i < $argumentsCount; ++$i) {
                $arguments[$i] = $prefix . $arguments[$i];
            }
        }

        $this->setRawArguments($arguments);
    }
}
