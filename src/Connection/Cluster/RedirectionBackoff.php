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

namespace Predis\Connection\Cluster;

use Predis\Retry\Strategy\ExponentialBackoff;

/**
 * Backoff between the -MOVED and -READONLY redirections followed for a single
 * command. The first redirection is followed right away, as it usually only
 * means that the slots map was not known yet. Further ones wait exponentially
 * longer, giving the cluster time to settle during a failover or resharding.
 */
class RedirectionBackoff extends ExponentialBackoff
{
    /**
     * {@inheritDoc}
     */
    public function compute(int $failures): int
    {
        return $failures === 0 ? 0 : parent::compute($failures - 1);
    }
}
