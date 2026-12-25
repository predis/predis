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

class VREM extends RedisCommand
{
    /**
     * @return string
     */
    public function getId(): string
    {
        return 'VREM';
    }

    /**
     * @param       $data
     * @return bool
     */
    public function parseResponse($data): bool
    {
        return (bool) $data;
    }

    /**
     * {@inheritDoc}
     */
    public function prefixKeys($prefix)
    {
        $this->applyPrefixForFirstArgument($prefix);
    }
}
