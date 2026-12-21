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

use PHPUnit\Framework\TestCase;

class RedirectionBackoffTest extends TestCase
{
    /**
     * @group disconnected
     */
    public function testFirstRedirectionIsFollowedRightAway(): void
    {
        $this->assertSame(0, (new RedirectionBackoff(10000, 100000))->compute(0));
    }

    /**
     * @group disconnected
     */
    public function testChainedRedirectionsBackOffExponentiallyUpToCap(): void
    {
        $backoff = new RedirectionBackoff(10000, 100000);

        $this->assertSame(10000, $backoff->compute(1));
        $this->assertSame(20000, $backoff->compute(2));
        $this->assertSame(80000, $backoff->compute(4));
        $this->assertSame(100000, $backoff->compute(5));
        $this->assertSame(100000, $backoff->compute(15));
    }
}
