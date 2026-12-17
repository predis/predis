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

/**
 * A connection that hands the RESP3 push frames it skips while reading a
 * command reply, e.g. Pub/Sub messages or client-side caching invalidations,
 * to a callback instead of dropping them.
 */
interface PushCallbackAwareInterface
{
    /**
     * Sets the callback that receives the skipped push frames.
     *
     * @param  callable|null $callback Callback receiving a PushResponseInterface, or null to remove it.
     * @return void
     */
    public function setPushCallback(?callable $callback): void;

    /**
     * Returns the callback that receives the skipped push frames.
     *
     * @return callable|null
     */
    public function getPushCallback(): ?callable;
}
