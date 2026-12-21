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

use Predis\PredisException;

/**
 * Signals a -MOVED or -READONLY redirection to RedisCluster::executeCommand(),
 * which applies it and executes the command again until too many redirections
 * have been chained.
 */
class RedirectionException extends PredisException
{
    /**
     * @var callable
     */
    private $apply;

    /**
     * @param string   $message Redirection returned by Redis.
     * @param callable $apply   Callback that updates cluster state for the redirection.
     */
    public function __construct(string $message, callable $apply)
    {
        parent::__construct($message);

        $this->apply = $apply;
    }

    /**
     * Updates cluster state for the redirection, before executing the command again.
     */
    public function apply(): void
    {
        ($this->apply)();
    }
}
