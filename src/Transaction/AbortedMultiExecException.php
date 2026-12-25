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

namespace Predis\Transaction;

use Exception;
use Predis\PredisException;

/**
 * Exception class that identifies a MULTI / EXEC transaction aborted by Redis.
 */
class AbortedMultiExecException extends PredisException
{
    private $transaction;

    /**
     * @param MultiExec      $transaction Transaction that generated the exception.
     * @param string         $message     Error message.
     * @param int            $code        Error code.
     * @param Exception|null $previous    Error returned by the server, when it aborted the transaction.
     */
    public function __construct(MultiExec $transaction, $message, $code = 0, ?Exception $previous = null)
    {
        parent::__construct($message, is_null($code) ? 0 : $code, $previous);

        $this->transaction = $transaction;
    }

    /**
     * Returns the transaction that generated the exception.
     *
     * @return MultiExec
     */
    public function getTransaction()
    {
        return $this->transaction;
    }
}
