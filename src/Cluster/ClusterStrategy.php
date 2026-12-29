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

namespace Predis\Cluster;

use InvalidArgumentException;
use Predis\Command\CommandInterface;
use Predis\Command\ScriptCommand;

/**
 * Common class implementing the logic needed to support clustering strategies.
 */
abstract class ClusterStrategy implements StrategyInterface
{
    protected $commands;

    public function __construct()
    {
        $this->commands = $this->getDefaultCommands();
    }

    /**
     * Returns the default map of supported commands with their handlers.
     *
     * @return array
     */
    protected function getDefaultCommands()
    {
        $getKeyFromFirstArgument = [$this, 'getKeyFromFirstArgument'];
        $getKeyFromAllArguments = [$this, 'getKeyFromAllArguments'];

        return [
            /* commands operating on the key space */
            'EXISTS' => $getKeyFromAllArguments,
            'DEL' => $getKeyFromAllArguments,
            'UNLINK' => $getKeyFromAllArguments,
            'TYPE' => $getKeyFromFirstArgument,
            'EXPIRE' => $getKeyFromFirstArgument,
            'EXPIREAT' => $getKeyFromFirstArgument,
            'PERSIST' => $getKeyFromFirstArgument,
            'PEXPIRE' => $getKeyFromFirstArgument,
            'PEXPIREAT' => $getKeyFromFirstArgument,
            'TTL' => $getKeyFromFirstArgument,
            'PTTL' => $getKeyFromFirstArgument,
            'EXPIRETIME' => $getKeyFromFirstArgument,
            'PEXPIRETIME' => $getKeyFromFirstArgument,
            'TOUCH' => $getKeyFromAllArguments,
            'COPY' => [$this, 'getKeyFromFirstTwoKeys'],
            'RENAME' => [$this, 'getKeyFromFirstTwoKeys'],
            'RENAMENX' => [$this, 'getKeyFromFirstTwoKeys'],
            'SORT' => [$this, 'getKeyFromSortCommand'],
            'SORT_RO' => $getKeyFromFirstArgument,
            'DUMP' => $getKeyFromFirstArgument,
            'RESTORE' => $getKeyFromFirstArgument,
            'OBJECT' => [$this, 'getKeyFromObjectCommand'],
            'MEMORY' => [$this, 'getKeyFromObjectCommand'],
            'FLUSHDB' => [$this, 'getFakeKey'],

            /* commands operating on string values */
            'APPEND' => $getKeyFromFirstArgument,
            'DECR' => $getKeyFromFirstArgument,
            'DECRBY' => $getKeyFromFirstArgument,
            'GET' => $getKeyFromFirstArgument,
            'GETDEL' => $getKeyFromFirstArgument,
            'GETEX' => $getKeyFromFirstArgument,
            'GETBIT' => $getKeyFromFirstArgument,
            'MGET' => $getKeyFromAllArguments,
            'SET' => $getKeyFromFirstArgument,
            'GETRANGE' => $getKeyFromFirstArgument,
            'GETSET' => $getKeyFromFirstArgument,
            'INCR' => $getKeyFromFirstArgument,
            'INCRBY' => $getKeyFromFirstArgument,
            'INCRBYFLOAT' => $getKeyFromFirstArgument,
            'INCREX' => $getKeyFromFirstArgument,
            'SETBIT' => $getKeyFromFirstArgument,
            'SETEX' => $getKeyFromFirstArgument,
            'PSETEX' => $getKeyFromFirstArgument,
            'MSET' => [$this, 'getKeyFromInterleavedArguments'],
            'MSETNX' => [$this, 'getKeyFromInterleavedArguments'],
            'MSETEX' => [$this, 'getKeyFromMsetexCommand'],
            'SETNX' => $getKeyFromFirstArgument,
            'SETRANGE' => $getKeyFromFirstArgument,
            'STRLEN' => $getKeyFromFirstArgument,
            'LCS' => [$this, 'getKeyFromFirstTwoKeys'],
            'DELEX' => $getKeyFromFirstArgument,
            'DIGEST' => $getKeyFromFirstArgument,
            'SUBSTR' => $getKeyFromFirstArgument,
            'BITOP' => [$this, 'getKeyFromBitOp'],
            'BITCOUNT' => $getKeyFromFirstArgument,
            'BITFIELD' => $getKeyFromFirstArgument,
            'BITFIELD_RO' => $getKeyFromFirstArgument,
            'BITPOS' => $getKeyFromFirstArgument,
            'BITRANGEINTARRAY' => $getKeyFromFirstArgument,

            /* commands operating on lists */
            'LINSERT' => $getKeyFromFirstArgument,
            'LINDEX' => $getKeyFromFirstArgument,
            'LLEN' => $getKeyFromFirstArgument,
            'LMOVE' => [$this, 'getKeyFromFirstTwoKeys'],
            'LMOVEM' => [$this, 'getKeyFromFirstTwoKeys'],
            'LMPOP' => [$this, 'getKeyFromNumkeysCommands'],
            'LPOP' => $getKeyFromFirstArgument,
            'LPOS' => $getKeyFromFirstArgument,
            'RPOP' => $getKeyFromFirstArgument,
            'RPOPLPUSH' => $getKeyFromAllArguments,
            'BLMOVE' => [$this, 'getKeyFromFirstTwoKeys'],
            'BLMOVEM' => [$this, 'getKeyFromFirstTwoKeys'],
            'BLMPOP' => [$this, 'getKeyFromNumkeysCommands'],
            'BLPOP' => [$this, 'getKeyFromBlockingListCommands'],
            'BRPOP' => [$this, 'getKeyFromBlockingListCommands'],
            'BRPOPLPUSH' => [$this, 'getKeyFromBlockingListCommands'],
            'LPUSH' => $getKeyFromFirstArgument,
            'LPUSHX' => $getKeyFromFirstArgument,
            'RPUSH' => $getKeyFromFirstArgument,
            'RPUSHX' => $getKeyFromFirstArgument,
            'LRANGE' => $getKeyFromFirstArgument,
            'LREM' => $getKeyFromFirstArgument,
            'LSET' => $getKeyFromFirstArgument,
            'LTRIM' => $getKeyFromFirstArgument,

            /* commands operating on arrays */
            'ARCOUNT' => $getKeyFromFirstArgument,
            'ARDEL' => $getKeyFromFirstArgument,
            'ARDELRANGE' => $getKeyFromFirstArgument,
            'ARGET' => $getKeyFromFirstArgument,
            'ARGETRANGE' => $getKeyFromFirstArgument,
            'ARGREP' => $getKeyFromFirstArgument,
            'ARINFO' => $getKeyFromFirstArgument,
            'ARINSERT' => $getKeyFromFirstArgument,
            'ARLASTITEMS' => $getKeyFromFirstArgument,
            'ARLEN' => $getKeyFromFirstArgument,
            'ARMGET' => $getKeyFromFirstArgument,
            'ARMSET' => $getKeyFromFirstArgument,
            'ARNEXT' => $getKeyFromFirstArgument,
            'AROP' => $getKeyFromFirstArgument,
            'ARRING' => $getKeyFromFirstArgument,
            'ARSCAN' => $getKeyFromFirstArgument,
            'ARSEEK' => $getKeyFromFirstArgument,
            'ARSET' => $getKeyFromFirstArgument,

            /* commands operating on sets */
            'SADD' => $getKeyFromFirstArgument,
            'SCARD' => $getKeyFromFirstArgument,
            'SDIFF' => $getKeyFromAllArguments,
            'SDIFFSTORE' => $getKeyFromAllArguments,
            'SDIFFCARD' => [$this, 'getKeyFromNumkeysCommands'],
            'SINTER' => $getKeyFromAllArguments,
            'SINTERSTORE' => $getKeyFromAllArguments,
            'SINTERCARD' => [$this, 'getKeyFromNumkeysCommands'],
            'SUNION' => $getKeyFromAllArguments,
            'SUNIONSTORE' => $getKeyFromAllArguments,
            'SUNIONCARD' => [$this, 'getKeyFromNumkeysCommands'],
            'SISMEMBER' => $getKeyFromFirstArgument,
            'SMISMEMBER' => $getKeyFromFirstArgument,
            'SMEMBERS' => $getKeyFromFirstArgument,
            'SMOVE' => [$this, 'getKeyFromFirstTwoKeys'],
            'SSCAN' => $getKeyFromFirstArgument,
            'SPOP' => $getKeyFromFirstArgument,
            'SRANDMEMBER' => $getKeyFromFirstArgument,
            'SREM' => $getKeyFromFirstArgument,
            'SADDEX' => $getKeyFromFirstArgument,
            'SEXPIRE' => $getKeyFromFirstArgument,
            'SEXPIREAT' => $getKeyFromFirstArgument,
            'SPEXPIRE' => $getKeyFromFirstArgument,
            'SPEXPIREAT' => $getKeyFromFirstArgument,
            'STTL' => $getKeyFromFirstArgument,
            'SPTTL' => $getKeyFromFirstArgument,
            'SEXPIRETIME' => $getKeyFromFirstArgument,
            'SPEXPIRETIME' => $getKeyFromFirstArgument,
            'SPERSIST' => $getKeyFromFirstArgument,

            /* commands operating on sorted sets */
            'ZADD' => $getKeyFromFirstArgument,
            'ZCARD' => $getKeyFromFirstArgument,
            'ZCOUNT' => $getKeyFromFirstArgument,
            'ZDIFF' => [$this, 'getKeyFromNumkeysCommands'],
            'ZDIFFSTORE' => [$this, 'getKeyFromZsetAggregationCommands'],
            'ZINCRBY' => $getKeyFromFirstArgument,
            'ZINTER' => [$this, 'getKeyFromNumkeysCommands'],
            'ZINTERCARD' => [$this, 'getKeyFromNumkeysCommands'],
            'ZINTERSTORE' => [$this, 'getKeyFromZsetAggregationCommands'],
            'ZMPOP' => [$this, 'getKeyFromNumkeysCommands'],
            'BZMPOP' => [$this, 'getKeyFromNumkeysCommands'],
            'ZPOPMAX' => $getKeyFromFirstArgument,
            'ZPOPMIN' => $getKeyFromFirstArgument,
            'BZPOPMAX' => [$this, 'getKeyFromBlockingListCommands'],
            'BZPOPMIN' => [$this, 'getKeyFromBlockingListCommands'],
            'ZRANDMEMBER' => $getKeyFromFirstArgument,
            'ZRANGE' => $getKeyFromFirstArgument,
            'ZRANGESTORE' => [$this, 'getKeyFromFirstTwoKeys'],
            'ZRANGEBYSCORE' => $getKeyFromFirstArgument,
            'ZRANK' => $getKeyFromFirstArgument,
            'ZREM' => $getKeyFromFirstArgument,
            'ZREMRANGEBYRANK' => $getKeyFromFirstArgument,
            'ZREMRANGEBYSCORE' => $getKeyFromFirstArgument,
            'ZREVRANGE' => $getKeyFromFirstArgument,
            'ZREVRANGEBYSCORE' => $getKeyFromFirstArgument,
            'ZREVRANK' => $getKeyFromFirstArgument,
            'ZSCORE' => $getKeyFromFirstArgument,
            'ZMSCORE' => $getKeyFromFirstArgument,
            'ZMOVE' => [$this, 'getKeyFromFirstTwoKeys'],
            'BZMOVE' => [$this, 'getKeyFromFirstTwoKeys'],
            'ZMOVEMEMBER' => [$this, 'getKeyFromFirstTwoKeys'],
            'ZUNION' => [$this, 'getKeyFromNumkeysCommands'],
            'ZUNIONSTORE' => [$this, 'getKeyFromZsetAggregationCommands'],
            'ZSCAN' => $getKeyFromFirstArgument,
            'ZLEXCOUNT' => $getKeyFromFirstArgument,
            'ZRANGEBYLEX' => $getKeyFromFirstArgument,
            'ZREMRANGEBYLEX' => $getKeyFromFirstArgument,
            'ZREVRANGEBYLEX' => $getKeyFromFirstArgument,

            /* commands operating on hashes */
            'HDEL' => $getKeyFromFirstArgument,
            'HEXISTS' => $getKeyFromFirstArgument,
            'HGET' => $getKeyFromFirstArgument,
            'HGETALL' => $getKeyFromFirstArgument,
            'HMGET' => $getKeyFromFirstArgument,
            'HMSET' => $getKeyFromFirstArgument,
            'HRANDFIELD' => $getKeyFromFirstArgument,
            'HINCRBY' => $getKeyFromFirstArgument,
            'HINCRBYFLOAT' => $getKeyFromFirstArgument,
            'HKEYS' => $getKeyFromFirstArgument,
            'HLEN' => $getKeyFromFirstArgument,
            'HSET' => $getKeyFromFirstArgument,
            'HSETNX' => $getKeyFromFirstArgument,
            'HSETEX' => $getKeyFromFirstArgument,
            'HVALS' => $getKeyFromFirstArgument,
            'HSCAN' => $getKeyFromFirstArgument,
            'HSTRLEN' => $getKeyFromFirstArgument,
            'HIMPORT' => [$this, 'getKeyFromHimportCommands'],
            'HEXPIRE' => $getKeyFromFirstArgument,
            'HEXPIREAT' => $getKeyFromFirstArgument,
            'HPERSIST' => $getKeyFromFirstArgument,
            'HPEXPIRE' => $getKeyFromFirstArgument,
            'HPEXPIREAT' => $getKeyFromFirstArgument,
            'HTTL' => $getKeyFromFirstArgument,
            'HPTTL' => $getKeyFromFirstArgument,
            'HEXPIRETIME' => $getKeyFromFirstArgument,
            'HPEXPIRETIME' => $getKeyFromFirstArgument,
            'HGETEX' => $getKeyFromFirstArgument,
            'HGETDEL' => $getKeyFromFirstArgument,

            /* commands operating on streams */
            'XACK' => $getKeyFromFirstArgument,
            'XACKDEL' => $getKeyFromFirstArgument,
            'XADD' => $getKeyFromFirstArgument,
            'XAUTOCLAIM' => $getKeyFromFirstArgument,
            'XCFGSET' => $getKeyFromFirstArgument,
            'XCLAIM' => $getKeyFromFirstArgument,
            'XDEL' => $getKeyFromFirstArgument,
            'XDELEX' => $getKeyFromFirstArgument,
            'XGROUP' => [$this, 'getKeyFromStreamGroupCommands'],
            'XINFO' => [$this, 'getKeyFromStreamGroupCommands'],
            'XLEN' => $getKeyFromFirstArgument,
            'XNACK' => $getKeyFromFirstArgument,
            'XPENDING' => $getKeyFromFirstArgument,
            'XRANGE' => $getKeyFromFirstArgument,
            'XREAD' => [$this, 'getKeyFromStreamReadCommands'],
            'XREADGROUP' => [$this, 'getKeyFromStreamReadCommands'],
            'XREVRANGE' => $getKeyFromFirstArgument,
            'XSETID' => $getKeyFromFirstArgument,
            'XTRIM' => $getKeyFromFirstArgument,

            /* commands operating on blessings */
            'BLESS' => [$this, 'getKeyFromBlessCommands'],

            /* commands operating on vector sets */
            'VADD' => $getKeyFromFirstArgument,
            'VCARD' => $getKeyFromFirstArgument,
            'VDIM' => $getKeyFromFirstArgument,
            'VEMB' => $getKeyFromFirstArgument,
            'VGETATTR' => $getKeyFromFirstArgument,
            'VINFO' => $getKeyFromFirstArgument,
            'VISMEMBER' => $getKeyFromFirstArgument,
            'VLINKS' => $getKeyFromFirstArgument,
            'VRANDMEMBER' => $getKeyFromFirstArgument,
            'VRANGE' => $getKeyFromFirstArgument,
            'VREM' => $getKeyFromFirstArgument,
            'VSETATTR' => $getKeyFromFirstArgument,
            'VSIM' => $getKeyFromFirstArgument,

            /* commands operating on time series */
            'TS.ADD' => $getKeyFromFirstArgument,
            'TS.ALTER' => $getKeyFromFirstArgument,
            'TS.CREATE' => $getKeyFromFirstArgument,
            'TS.CREATERULE' => [$this, 'getKeyFromFirstTwoKeys'],
            'TS.DECRBY' => $getKeyFromFirstArgument,
            'TS.DEL' => $getKeyFromFirstArgument,
            'TS.DELETERULE' => [$this, 'getKeyFromFirstTwoKeys'],
            'TS.GET' => $getKeyFromFirstArgument,
            'TS.INCRBY' => $getKeyFromFirstArgument,
            'TS.INFO' => $getKeyFromFirstArgument,
            'TS.MADD' => [$this, 'getKeyFromTripletArguments'],
            'TS.NRANGE' => [$this, 'getKeyFromNumkeysCommands'],
            'TS.NREVRANGE' => [$this, 'getKeyFromNumkeysCommands'],
            'TS.RANGE' => $getKeyFromFirstArgument,
            'TS.READ' => $getKeyFromFirstArgument,
            'TS.REVRANGE' => $getKeyFromFirstArgument,

            /* commands operating on JSON documents */
            'JSON.ARRAPPEND' => $getKeyFromFirstArgument,
            'JSON.ARRINDEX' => $getKeyFromFirstArgument,
            'JSON.ARRINSERT' => $getKeyFromFirstArgument,
            'JSON.ARRLEN' => $getKeyFromFirstArgument,
            'JSON.ARRPOP' => $getKeyFromFirstArgument,
            'JSON.ARRTRIM' => $getKeyFromFirstArgument,
            'JSON.CLEAR' => $getKeyFromFirstArgument,
            'JSON.DEBUG' => [$this, 'getKeyFromObjectCommand'],
            'JSON.DEL' => $getKeyFromFirstArgument,
            'JSON.FORGET' => $getKeyFromFirstArgument,
            'JSON.GET' => $getKeyFromFirstArgument,
            'JSON.MERGE' => $getKeyFromFirstArgument,
            'JSON.MGET' => [$this, 'getKeyFromJsonMgetCommand'],
            'JSON.MSET' => [$this, 'getKeyFromTripletArguments'],
            'JSON.NUMINCRBY' => $getKeyFromFirstArgument,
            'JSON.OBJKEYS' => $getKeyFromFirstArgument,
            'JSON.OBJLEN' => $getKeyFromFirstArgument,
            'JSON.RESP' => $getKeyFromFirstArgument,
            'JSON.SET' => $getKeyFromFirstArgument,
            'JSON.STRAPPEND' => $getKeyFromFirstArgument,
            'JSON.STRLEN' => $getKeyFromFirstArgument,
            'JSON.TOGGLE' => $getKeyFromFirstArgument,
            'JSON.TYPE' => $getKeyFromFirstArgument,

            /* commands operating on Bloom filters */
            'BF.ADD' => $getKeyFromFirstArgument,
            'BF.EXISTS' => $getKeyFromFirstArgument,
            'BF.INFO' => $getKeyFromFirstArgument,
            'BF.INSERT' => $getKeyFromFirstArgument,
            'BF.LOADCHUNK' => $getKeyFromFirstArgument,
            'BF.MADD' => $getKeyFromFirstArgument,
            'BF.MEXISTS' => $getKeyFromFirstArgument,
            'BF.RESERVE' => $getKeyFromFirstArgument,
            'BF.SCANDUMP' => $getKeyFromFirstArgument,

            /* commands operating on Cuckoo filters */
            'CF.ADD' => $getKeyFromFirstArgument,
            'CF.ADDNX' => $getKeyFromFirstArgument,
            'CF.COUNT' => $getKeyFromFirstArgument,
            'CF.DEL' => $getKeyFromFirstArgument,
            'CF.EXISTS' => $getKeyFromFirstArgument,
            'CF.INFO' => $getKeyFromFirstArgument,
            'CF.INSERT' => $getKeyFromFirstArgument,
            'CF.INSERTNX' => $getKeyFromFirstArgument,
            'CF.LOADCHUNK' => $getKeyFromFirstArgument,
            'CF.MEXISTS' => $getKeyFromFirstArgument,
            'CF.RESERVE' => $getKeyFromFirstArgument,
            'CF.SCANDUMP' => $getKeyFromFirstArgument,

            /* commands operating on Count-Min sketches */
            'CMS.INCRBY' => $getKeyFromFirstArgument,
            'CMS.INFO' => $getKeyFromFirstArgument,
            'CMS.INITBYDIM' => $getKeyFromFirstArgument,
            'CMS.INITBYPROB' => $getKeyFromFirstArgument,
            'CMS.MERGE' => [$this, 'getKeyFromZsetAggregationCommands'],
            'CMS.QUERY' => $getKeyFromFirstArgument,

            /* commands operating on t-digest sketches */
            'TDIGEST.ADD' => $getKeyFromFirstArgument,
            'TDIGEST.BYRANK' => $getKeyFromFirstArgument,
            'TDIGEST.BYREVRANK' => $getKeyFromFirstArgument,
            'TDIGEST.CDF' => $getKeyFromFirstArgument,
            'TDIGEST.CREATE' => $getKeyFromFirstArgument,
            'TDIGEST.INFO' => $getKeyFromFirstArgument,
            'TDIGEST.MAX' => $getKeyFromFirstArgument,
            'TDIGEST.MERGE' => [$this, 'getKeyFromZsetAggregationCommands'],
            'TDIGEST.MIN' => $getKeyFromFirstArgument,
            'TDIGEST.QUANTILE' => $getKeyFromFirstArgument,
            'TDIGEST.RANK' => $getKeyFromFirstArgument,
            'TDIGEST.RESET' => $getKeyFromFirstArgument,
            'TDIGEST.REVRANK' => $getKeyFromFirstArgument,
            'TDIGEST.TRIMMED_MEAN' => $getKeyFromFirstArgument,

            /* commands operating on Top-K sketches */
            'TOPK.ADD' => $getKeyFromFirstArgument,
            'TOPK.INCRBY' => $getKeyFromFirstArgument,
            'TOPK.INFO' => $getKeyFromFirstArgument,
            'TOPK.LIST' => $getKeyFromFirstArgument,
            'TOPK.QUERY' => $getKeyFromFirstArgument,
            'TOPK.RESERVE' => $getKeyFromFirstArgument,

            /* commands operating on search suggestion dictionaries */
            'FT.SUGADD' => $getKeyFromFirstArgument,
            'FT.SUGDEL' => $getKeyFromFirstArgument,
            'FT.SUGGET' => $getKeyFromFirstArgument,
            'FT.SUGLEN' => $getKeyFromFirstArgument,

            /* commands operating on HyperLogLog */
            'PFADD' => $getKeyFromFirstArgument,
            'PFCOUNT' => $getKeyFromAllArguments,
            'PFMERGE' => $getKeyFromAllArguments,

            /* scripting */
            'EVAL' => [$this, 'getKeyFromScriptingCommands'],
            'EVALSHA' => [$this, 'getKeyFromScriptingCommands'],
            'EVAL_RO' => [$this, 'getKeyFromScriptingCommands'],
            'EVALSHA_RO' => [$this, 'getKeyFromScriptingCommands'],
            'FCALL' => [$this, 'getKeyFromScriptingCommands'],
            'FCALL_RO' => [$this, 'getKeyFromScriptingCommands'],

            /* server */
            'INFO' => [$this, 'getFakeKey'],

            /* commands performing geospatial operations */
            'GEOADD' => $getKeyFromFirstArgument,
            'GEOHASH' => $getKeyFromFirstArgument,
            'GEOPOS' => $getKeyFromFirstArgument,
            'GEODIST' => $getKeyFromFirstArgument,
            'GEOSEARCH' => $getKeyFromFirstArgument,
            'GEOSEARCHSTORE' => [$this, 'getKeyFromFirstTwoKeys'],
            'GEORADIUS' => [$this, 'getKeyFromGeoradiusCommands'],
            'GEORADIUSBYMEMBER' => [$this, 'getKeyFromGeoradiusCommands'],
            'GEORADIUS_RO' => $getKeyFromFirstArgument,
            'GEORADIUSBYMEMBER_RO' => $getKeyFromFirstArgument,

            /* sharded pubsub */
            'SSUBSCRIBE' => $getKeyFromAllArguments,
            'SUNSUBSCRIBE' => [$this, 'getKeyFromSUnsubscribeCommand'],
            'SPUBLISH' => $getKeyFromFirstArgument,

            /* cluster */
            'CLUSTER' => [$this, 'getFakeKey'],

            /* control */
            'ACL' => [$this, 'getFakeKey'],
        ];
    }

    /**
     * Returns the list of IDs for the supported commands.
     *
     * @return array
     */
    public function getSupportedCommands()
    {
        return array_keys($this->commands);
    }

    /**
     * Sets an handler for the specified command ID.
     *
     * The signature of the callback must have a single parameter of type
     * Predis\Command\CommandInterface.
     *
     * When the callback argument is omitted or NULL, the previously associated
     * handler for the specified command ID is removed.
     *
     * @param string $commandID Command ID.
     * @param mixed  $callback  A valid callable object, or NULL to unset the handler.
     *
     * @throws InvalidArgumentException
     */
    public function setCommandHandler($commandID, $callback = null)
    {
        $commandID = strtoupper($commandID);

        if (!isset($callback)) {
            unset($this->commands[$commandID]);

            return;
        }

        if (!is_callable($callback)) {
            throw new InvalidArgumentException(
                'The argument must be a callable object or NULL.'
            );
        }

        $this->commands[$commandID] = $callback;
    }

    /**
     * Get fake key for commands with no key argument.
     *
     * @return string
     */
    protected function getFakeKey(): string
    {
        return 'key';
    }

    /**
     * Extracts the key from the first argument of a command instance.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string
     */
    protected function getKeyFromFirstArgument(CommandInterface $command)
    {
        return $command->getArgument(0);
    }

    /**
     * Extracts the key from a command with multiple keys only when all keys in
     * the arguments array produce the same hash.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromAllArguments(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (!$this->checkSameSlotForKeys($arguments)) {
            return null;
        }

        return $arguments[0];
    }

    /**
     * Extracts the key from a command with multiple keys only when all keys in
     * the arguments array produce the same hash.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromInterleavedArguments(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $keys = [];

        for ($i = 0; $i < count($arguments); $i += 2) {
            $keys[] = $arguments[$i];
        }

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $arguments[0];
    }

    /**
     * Extracts the key from SORT command.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromSortCommand(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $firstKey = $arguments[0];

        if (1 === $argc = count($arguments)) {
            return $firstKey;
        }

        $keys = [$firstKey];

        for ($i = 1; $i < $argc; ++$i) {
            if (strtoupper($arguments[$i]) === 'STORE') {
                $keys[] = $arguments[++$i];
            }
        }

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $firstKey;
    }

    /**
     * Extracts the key from commands where it follows a subcommand (e.g. OBJECT
     * ENCODING, MEMORY USAGE and JSON.DEBUG MEMORY).
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromObjectCommand(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (!isset($arguments[1])) {
            return null;
        }

        return $arguments[1];
    }

    /**
     * Extracts the key from commands where the first two arguments are keys,
     * followed by non-key arguments (e.g. LMOVEM).
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromFirstTwoKeys(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (!isset($arguments[1])) {
            return $arguments[0] ?? null;
        }

        if (!$this->checkSameSlotForKeys(array_slice($arguments, 0, 2))) {
            return null;
        }

        return $arguments[0];
    }

    /**
     * Extracts the key from commands where the keys follow their count (e.g.
     * LMPOP). In the blocking variants the count comes after the timeout.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromNumkeysCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $position = in_array($command->getId(), ['BLMPOP', 'BZMPOP'], true) ? 1 : 0;
        $keys = array_slice($arguments, $position + 1, $arguments[$position]);

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * Extracts the key from the MSETEX command, where the number of key-value
     * pairs is followed by the pairs and then by the options.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromMsetexCommand(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $pairs = array_slice($arguments, 1, $arguments[0] * 2);
        $keys = [];

        for ($i = 0; $i < count($pairs); $i += 2) {
            $keys[] = $pairs[$i];
        }

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * Extracts the key from commands that take each key with two other
     * arguments (e.g. JSON.MSET and TS.MADD).
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromTripletArguments(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $keys = [];

        for ($i = 0, $count = count($arguments); $i < $count; $i += 3) {
            $keys[] = $arguments[$i];
        }

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * Extracts the key from the JSON.MGET command, where the keys are followed
     * by a path.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromJsonMgetCommand(CommandInterface $command)
    {
        $keys = array_slice($command->getArguments(), 0, -1);

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * Extracts the key from blocking commands where the keys are followed by a
     * timeout (e.g. BLPOP and BZPOPMIN).
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromBlockingListCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (!$this->checkSameSlotForKeys(array_slice($arguments, 0, count($arguments) - 1))) {
            return null;
        }

        return $arguments[0];
    }

    /**
     * Extracts the key from BITOP command.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromBitOp(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (!$this->checkSameSlotForKeys(array_slice($arguments, 1, count($arguments)))) {
            return null;
        }

        return $arguments[1];
    }

    /**
     * Extracts the key from BLESS commands.
     *
     * BLESS GET/SET/CLEAR operate on a key at position 1, after the subcommand.
     * BLESS SCAN takes a cursor and a flag instead of a key, so it has no slot
     * and this returns null.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromBlessCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (isset($arguments[0], $arguments[1]) && in_array(strtoupper($arguments[0]), ['GET', 'SET', 'CLEAR'], true)) {
            return $arguments[1];
        }

        return null;
    }

    /**
     * Extracts the key from HIMPORT commands.
     *
     * Only HIMPORT SET operates on a key (at position 1, after the subcommand)
     * and is routed by its hash slot. HIMPORT PREPARE/DISCARD/DISCARDALL are
     * connection-session commands that the server advertises as all-shards
     * commands; they have no key, so this returns null and the cluster
     * connection rejects them. The dedicated container command is the sanctioned
     * path for fanning those out across the master shards.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromHimportCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        if (isset($arguments[0], $arguments[1]) && strtoupper($arguments[0]) === 'SET') {
            return $arguments[1];
        }

        return null;
    }

    /**
     * Extracts the key from GEORADIUS and GEORADIUSBYMEMBER commands.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromGeoradiusCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $argc = count($arguments);
        $startIndex = $command->getId() === 'GEORADIUS' ? 5 : 4;

        if ($argc > $startIndex) {
            $keys = [$arguments[0]];

            for ($i = $startIndex; $i < $argc; ++$i) {
                $argument = strtoupper($arguments[$i]);
                if ($argument === 'STORE' || $argument === 'STOREDIST') {
                    $keys[] = $arguments[++$i];
                }
            }

            if (!$this->checkSameSlotForKeys($keys)) {
                return null;
            }
        }

        return $arguments[0];
    }

    /**
     * Extracts the key from commands where the destination key is followed by
     * the number of source keys and the source keys (e.g. ZUNIONSTORE and
     * CMS.MERGE).
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromZsetAggregationCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();
        $keys = array_merge([$arguments[0]], array_slice($arguments, 2, $arguments[1]));

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $arguments[0];
    }

    /**
     * Extracts key from SUNSUBSCRIBE command if it's given.
     *
     * @param  CommandInterface $command
     * @return string
     */
    protected function getKeyFromSUnsubscribeCommand(CommandInterface $command): ?string
    {
        $arguments = $command->getArguments();

        // SUNSUBSCRIBE command could be called without arguments, so it doesn't matter on each node it will be called.
        if (empty($arguments)) {
            return 'fake';
        }

        return $this->getKeyFromAllArguments($command);
    }

    /**
     * Extracts the key from XGROUP and XINFO commands, where it follows the subcommand.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromStreamGroupCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        // Subcommands such as XINFO HELP and XGROUP HELP take no key at all.
        if (!isset($arguments[1])) {
            return null;
        }

        return $arguments[1];
    }

    /**
     * Extracts the key from XREAD and XREADGROUP commands, where the STREAMS token is followed by
     * the same number of keys and IDs.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromStreamReadCommands(CommandInterface $command)
    {
        $arguments = $command->getArguments();

        $offset = $command->getId() === 'XREADGROUP' ? 3 : 0;
        $position = null;

        for ($index = $offset, $argc = count($arguments); $index < $argc; ++$index) {
            if (is_string($arguments[$index]) && strtoupper($arguments[$index]) === 'STREAMS') {
                $position = $index;
                break;
            }
        }

        if ($position === null) {
            return null;
        }

        $keysAndIds = array_slice($arguments, $position + 1);
        $count = count($keysAndIds);

        if ($count === 0 || $count % 2 !== 0) {
            return null;
        }

        $keys = array_slice($keysAndIds, 0, intdiv($count, 2));

        if (!$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * Extracts the key from EVAL, EVALSHA and FCALL commands.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return string|null
     */
    protected function getKeyFromScriptingCommands(CommandInterface $command)
    {
        $keys = $command instanceof ScriptCommand
            ? $command->getKeys()
            : array_slice($args = $command->getArguments(), 2, $args[1]);

        if (!$keys || !$this->checkSameSlotForKeys($keys)) {
            return null;
        }

        return $keys[0];
    }

    /**
     * {@inheritdoc}
     */
    public function getSlot(CommandInterface $command)
    {
        $slot = $command->getSlot();

        if (!isset($slot) && isset($this->commands[$cmdID = $command->getId()])) {
            $key = call_user_func($this->commands[$cmdID], $command);

            if (isset($key)) {
                $slot = $this->getSlotByKey($key);
                $command->setSlot($slot);
            }
        }

        return $slot;
    }

    /**
     * {@inheritdoc}
     */
    public function checkSameSlotForKeys(array $keys): bool
    {
        if (!$count = count($keys)) {
            return false;
        }

        $currentSlot = $this->getSlotByKey($keys[0]);

        for ($i = 1; $i < $count; ++$i) {
            $nextSlot = $this->getSlotByKey($keys[$i]);

            if ($currentSlot !== $nextSlot) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns only the hashable part of a key (delimited by "{...}"), or the
     * whole key if a key tag is not found in the string.
     *
     * @param string $key A key.
     *
     * @return string
     */
    protected function extractKeyTag($key)
    {
        if (false !== $start = strpos($key, '{')) {
            if (false !== ($end = strpos($key, '}', $start)) && $end !== ++$start) {
                $key = substr($key, $start, $end - $start);
            }
        }

        return $key;
    }
}
