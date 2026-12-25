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

namespace Predis;

use Predis\Command\Argument\Geospatial\ByInterface;
use Predis\Command\Argument\Geospatial\FromInterface;
use Predis\Command\Argument\Search\AggregateArguments;
use Predis\Command\Argument\Search\AlterArguments;
use Predis\Command\Argument\Search\CreateArguments;
use Predis\Command\Argument\Search\DropArguments;
use Predis\Command\Argument\Search\ExplainArguments;
use Predis\Command\Argument\Search\HybridSearch\HybridSearchQuery;
use Predis\Command\Argument\Search\ProfileArguments;
use Predis\Command\Argument\Search\SchemaFields\FieldInterface;
use Predis\Command\Argument\Search\SearchArguments;
use Predis\Command\Argument\Search\SugAddArguments;
use Predis\Command\Argument\Search\SugGetArguments;
use Predis\Command\Argument\Search\SynUpdateArguments;
use Predis\Command\Argument\Server\LimitOffsetCount;
use Predis\Command\Argument\Server\To;
use Predis\Command\Argument\TimeSeries\AddArguments;
use Predis\Command\Argument\TimeSeries\AlterArguments as TSAlterArguments;
use Predis\Command\Argument\TimeSeries\CreateArguments as TSCreateArguments;
use Predis\Command\Argument\TimeSeries\DecrByArguments;
use Predis\Command\Argument\TimeSeries\GetArguments;
use Predis\Command\Argument\TimeSeries\IncrByArguments;
use Predis\Command\Argument\TimeSeries\InfoArguments;
use Predis\Command\Argument\TimeSeries\MGetArguments;
use Predis\Command\Argument\TimeSeries\MRangeArguments;
use Predis\Command\Argument\TimeSeries\NRangeArguments;
use Predis\Command\Argument\TimeSeries\RangeArguments;
use Predis\Command\Argument\TimeSeries\ReadArguments;
use Predis\Command\CommandInterface;
use Predis\Command\Container\ACL;
use Predis\Command\Container\BLESS;
use Predis\Command\Container\CLIENT;
use Predis\Command\Container\CLUSTER;
use Predis\Command\Container\FUNCTIONS;
use Predis\Command\Container\HIMPORT;
use Predis\Command\Container\HOTKEYS;
use Predis\Command\Container\Json\JSONDEBUG;
use Predis\Command\Container\Search\FTCONFIG;
use Predis\Command\Container\Search\FTCURSOR;
use Predis\Command\Container\XGROUP;
use Predis\Command\Container\XINFO;
use Predis\Command\Redis\HSETEX;
use Predis\Command\Redis\SADDEX;
use Predis\Command\Redis\VADD;

/**
 * Interface defining a client-side context such as a pipeline or transaction.
 *
 * @method $this copy(string $source, string $destination, int $db = -1, bool $replace = false)
 * @method $this del(string[]|string $keyOrKeys, string ...$keys = null)
 * @method $this delex(string $key, string $flag, $flagValue)
 * @method $this digest(string $key)
 * @method $this dump(string $key)
 * @method $this restore(string $key, int $ttl, string $value, string ...$modifiers)
 * @method $this migrate(string $host, int $port, string $key, int $destinationDb, int $timeout, array|string ...$options)
 * @method $this exists(string $key)
 * @method $this expire(string $key, int $seconds, string $expireOption = '')
 * @method $this expireat(string $key, int $timestamp, string $expireOption = '')
 * @method $this expiretime(string $key)
 * @method $this keys(string $pattern)
 * @method $this move(string $key, int $db)
 * @method $this object($subcommand, string $key)
 * @method $this persist(string $key)
 * @method $this pexpire(string $key, int $milliseconds, string $option = null)
 * @method $this pexpireat(string $key, int $timestamp, string $option = null)
 * @method $this pttl(string $key)
 * @method $this randomkey()
 * @method $this rename(string $key, string $target)
 * @method $this renamenx(string $key, string $target)
 * @method $this scan($cursor, ?array $options = null)
 * @method $this sort(string $key, ?array $options = null)
 * @method $this sort_ro(string $key, ?string $byPattern = null, ?LimitOffsetCount $limit = null, array $getPatterns = [], ?string $sorting = null, bool $alpha = false)
 * @method $this ttl(string $key)
 * @method $this type(string $key)
 * @method $this unlink(string[]|string $keyOrKeys, string ...$keys = null)
 * @method $this touch(string[]|string $keyOrKeys, string ...$keys = null)
 * @method $this append(string $key, $value)
 * @method $this arcount(string $key)
 * @method $this ardel(string $key, int ...$index)
 * @method $this ardelrange(string $key, int ...$startEnd)
 * @method $this arget(string $key, int $index)
 * @method $this argetrange(string $key, int $start, int $end)
 * @method $this argrep(string $key, int $start, int $end, array $predicates, ?string $combinator = null, ?int $limit = null, bool $withValues = false, bool $noCase = false)
 * @method $this arinfo(string $key, bool $full = false)
 * @method $this arinsert(string $key, string ...$value)
 * @method $this arlastitems(string $key, int $count, bool $reverse = false)
 * @method $this arlen(string $key)
 * @method $this armget(string $key, int ...$index)
 * @method $this armset(string $key, array $indexValueDictionary)
 * @method $this arnext(string $key)
 * @method $this arop(string $key, int $start, int $end, string $operation, $matchValue = null)
 * @method $this arring(string $key, int $size, string ...$value)
 * @method $this arscan(string $key, int $start, int $end, ?int $limit = null)
 * @method $this arseek(string $key, int $index)
 * @method $this arset(string $key, int $index, string ...$value)
 * @method $this bfadd(string $key, $item)
 * @method $this bfexists(string $key, $item)
 * @method $this bfinfo(string $key, string $modifier = '')
 * @method $this bfinsert(string $key, int $capacity = -1, float $error = -1, int $expansion = -1, bool $noCreate = false, bool $nonScaling = false, string ...$item)
 * @method $this bfloadchunk(string $key, int $iterator, $data)
 * @method $this bfmadd(string $key, ...$item)
 * @method $this bfmexists(string $key, ...$item)
 * @method $this bfreserve(string $key, float $errorRate, int $capacity, int $expansion = -1, bool $nonScaling = false)
 * @method $this bfscandump(string $key, int $iterator)
 * @method $this bitcount(string $key, $start = null, $end = null, string $index = 'byte')
 * @method $this bitop($operation, $destkey, $key)
 * @method $this bitfield(string $key, $subcommand, ...$subcommandArg)
 * @method $this bitfield_ro(string $key, ?array $encodingOffsetMap = null)
 * @method $this bitpos(string $key, $bit, $start = null, $end = null, string $index = 'byte')
 * @method $this bitrangeintarray(string $key, int $start, int $end, ?string $index = null, ?int $limit = null, bool $zeros = false)
 * @method $this blmpop(int $timeout, array $keys, string $modifier = 'left', int $count = 1)
 * @method $this bzpopmax(array $keys, int $timeout)
 * @method $this bzpopmin(array $keys, int $timeout)
 * @method $this bzmove(string $source, string $destination, string $where, int|float $timeout, ?int $count = null)
 * @method $this bzmpop(int $timeout, array $keys, string $modifier = 'min', int $count = 1)
 * @method $this cfadd(string $key, $item)
 * @method $this cfaddnx(string $key, $item)
 * @method $this cfcount(string $key, $item)
 * @method $this cfdel(string $key, $item)
 * @method $this cfexists(string $key, $item)
 * @method $this cfloadchunk(string $key, int $iterator, $data)
 * @method $this cfmexists(string $key, ...$item)
 * @method $this cfinfo(string $key)
 * @method $this cfinsert(string $key, int $capacity = -1, bool $noCreate = false, string ...$item)
 * @method $this cfinsertnx(string $key, int $capacity = -1, bool $noCreate = false, string ...$item)
 * @method $this cfreserve(string $key, int $capacity, int $bucketSize = -1, int $maxIterations = -1, int $expansion = -1)
 * @method $this cfscandump(string $key, int $iterator)
 * @method $this cmsincrby(string $key, string|int ...$itemIncrementDictionary)
 * @method $this cmsinfo(string $key)
 * @method $this cmsinitbydim(string $key, int $width, int $depth, ?int $cellSize = null)
 * @method $this cmsinitbyprob(string $key, float $errorRate, float $probability, ?int $cellSize = null)
 * @method $this cmsmerge(string $destination, array $sources, array $weights = [])
 * @method $this cmsquery(string $key, string ...$item)
 * @method $this decr(string $key)
 * @method $this decrby(string $key, int $decrement)
 * @method $this failover(?To $to = null, bool $abort = false, int $timeout = -1)
 * @method $this fcall(string $function, array $keys, ...$args)
 * @method $this fcall_ro(string $function, array $keys, ...$args)
 * @method $this ft_list()
 * @method $this ftaggregate(string $index, string $query, ?AggregateArguments $arguments = null)
 * @method $this ftaliasadd(string $alias, string $index)
 * @method $this ftaliasdel(string $alias)
 * @method $this ftaliaslist(string $index)
 * @method $this ftaliasupdate(string $alias, string $index)
 * @method $this ftalter(string $index, FieldInterface[] $schema, ?AlterArguments $arguments = null)
 * @method $this ftcreate(string $index, FieldInterface[] $schema, ?CreateArguments $arguments = null)
 * @method $this ftdictadd(string $dict, ...$term)
 * @method $this ftdictdel(string $dict, ...$term)
 * @method $this ftdictdump(string $dict)
 * @method $this ftdropindex(string $index, ?DropArguments $arguments = null)
 * @method $this ftexplain(string $index, string $query, ?ExplainArguments $arguments = null)
 * @method $this fthybrid(string $index, HybridSearchQuery $query)
 * @method $this ftinfo(string $index)
 * @method $this ftprofile(string $index, ProfileArguments $arguments)
 * @method $this ftsearch(string $index, string $query, ?SearchArguments $arguments = null)
 * @method $this ftspellcheck(string $index, string $query, ?SearchArguments $arguments = null)
 * @method $this ftsugadd(string $key, string $string, float $score, ?SugAddArguments $arguments = null)
 * @method $this ftsugdel(string $key, string $string)
 * @method $this ftsugget(string $key, string $prefix, ?SugGetArguments $arguments = null)
 * @method $this ftsuglen(string $key)
 * @method $this ftsyndump(string $index)
 * @method $this ftsynupdate(string $index, string $synonymGroupId, ?SynUpdateArguments $arguments = null, string ...$terms)
 * @method $this fttagvals(string $index, string $fieldName)
 * @method $this get(string $key)
 * @method $this getbit(string $key, $offset)
 * @method $this getex(string $key, $modifier = '', $value = false)
 * @method $this getrange(string $key, $start, $end)
 * @method $this substr(string $key, $start, $end)
 * @method $this getdel(string $key)
 * @method $this getset(string $key, $value)
 * @method $this incr(string $key)
 * @method $this incrby(string $key, int $increment)
 * @method $this incrbyfloat(string $key, int|float $increment)
 * @method $this increx(string $key, int|float|string $value, ?int $lbound = null, ?int $ubound = null, bool $saturate = false, ?string $expireType = null, $expireValue = null, bool $enx = false)
 * @method $this mget(string[]|string $keyOrKeys, string ...$keys = null)
 * @method $this mset(array $dictionary)
 * @method $this msetex(array $dictionary, ?string $existModifier = null, ?string $expireResolution = null, ?int $expireTTL = null)
 * @method $this msetnx(array $dictionary)
 * @method $this psetex(string $key, $milliseconds, $value)
 * @method $this set(string $key, $value, $expireResolution = null, $expireTTL = null, $flag = null, $flagValue = null)
 * @method $this setbit(string $key, $offset, $value)
 * @method $this setex(string $key, $seconds, $value)
 * @method $this setnx(string $key, $value)
 * @method $this setrange(string $key, $offset, $value)
 * @method $this strlen(string $key)
 * @method $this hdel(string $key, array $fields)
 * @method $this hexists(string $key, string $field)
 * @method $this hexpire(string $key, int $seconds, array $fields, string $flag = null)
 * @method $this hexpireat(string $key, int $unixTimeSeconds, array $fields, string $flag = null)
 * @method $this hexpiretime(string $key, array $fields)
 * @method $this hpersist(string $key, array $fields)
 * @method $this hpexpire(string $key, int $milliseconds, array $fields, string $flag = null)
 * @method $this hpexpireat(string $key, int $unixTimeMilliseconds, array $fields, string $flag = null)
 * @method $this hpexpiretime(string $key, array $fields)
 * @method $this hget(string $key, string $field)
 * @method $this hgetex(string $key, array $fields, string $modifier = HGETEX::NULL, int|bool $modifierValue = false)
 * @method $this hgetall(string $key)
 * @method $this hgetdel(string $key, array $fields)
 * @method $this hincrby(string $key, string $field, int $increment)
 * @method $this hincrbyfloat(string $key, string $field, int|float $increment)
 * @method $this hkeys(string $key)
 * @method $this hlen(string $key)
 * @method $this hmget(string $key, array $fields)
 * @method $this hmset(string $key, array $dictionary)
 * @method $this hrandfield(string $key, int $count = 1, bool $withValues = false)
 * @method $this hscan(string $key, $cursor, ?array $options = null)
 * @method $this hset(string $key, string $field, string $value)
 * @method $this hsetex(string $key, array $fieldValueMap, string $setModifier = HSETEX::SET_NULL, string $ttlModifier = HSETEX::TTL_NULL, int|bool $ttlModifierValue = false)
 * @method $this hsetnx(string $key, string $field, string $value)
 * @method $this httl(string $key, array $fields)
 * @method $this hpttl(string $key, array $fields)
 * @method $this hvals(string $key)
 * @method $this hstrlen(string $key, string $field)
 * @method $this jsonarrappend(string $key, string $path = '$', ...$value)
 * @method $this jsonarrindex(string $key, string $path, string $value, int $start = 0, int $stop = 0)
 * @method $this jsonarrinsert(string $key, string $path, int $index, string ...$value)
 * @method $this jsonarrlen(string $key, string $path = '$')
 * @method $this jsonarrpop(string $key, string $path = '$', int $index = -1)
 * @method $this jsonarrtrim(string $key, string $path, int $start, int $stop)
 * @method $this jsonclear(string $key, string $path = '$')
 * @method $this jsondel(string $key, string $path = '$')
 * @method $this jsonforget(string $key, string $path = '$')
 * @method $this jsonget(string $key, string $indent = '', string $newline = '', string $space = '', string ...$paths)
 * @method $this jsonnumincrby(string $key, string $path, int $value)
 * @method $this jsonmerge(string $key, string $path, string $value)
 * @method $this jsonmget(array $keys, string $path)
 * @method $this jsonmset(string ...$keyPathValue)
 * @method $this jsonobjkeys(string $key, string $path = '$')
 * @method $this jsonobjlen(string $key, string $path = '$')
 * @method $this jsonresp(string $key, string $path = '$')
 * @method $this jsonset(string $key, string $path, string $value, ?string $subcommand = null, ?string $fpha = null)
 * @method $this jsonstrappend(string $key, string $path, string $value)
 * @method $this jsonstrlen(string $key, string $path = '$')
 * @method $this jsontoggle(string $key, string $path)
 * @method $this jsontype(string $key, string $path = '$')
 * @method $this blmove(string $source, string $destination, string $where, string $to, int $timeout)
 * @method $this blmovem(string $source, string $destination, string $from, string $to, int|float $timeout, ?string $quantifier = null, ?int $count = null, ?string $ordering = null)
 * @method $this blpop(array|string $keys, int|float $timeout)
 * @method $this brpop(array|string $keys, int|float $timeout)
 * @method $this brpoplpush(string $source, string $destination, int|float $timeout)
 * @method $this lcs(string $key1, string $key2, bool $len = false, bool $idx = false, int $minMatchLen = 0, bool $withMatchLen = false)
 * @method $this lindex(string $key, int $index)
 * @method $this linsert(string $key, $whence, $pivot, $value)
 * @method $this llen(string $key)
 * @method $this lmove(string $source, string $destination, string $where, string $to)
 * @method $this lmovem(string $source, string $destination, string $from, string $to, ?string $quantifier = null, ?int $count = null, ?string $ordering = null)
 * @method $this lmpop(array $keys, string $modifier = 'left', int $count = 1)
 * @method $this lpop(string $key)
 * @method $this lpush(string $key, array $values)
 * @method $this lpushx(string $key, array $values)
 * @method $this lrange(string $key, int $start, int $stop)
 * @method $this lrem(string $key, int $count, string $value)
 * @method $this lset(string $key, int $index, string $value)
 * @method $this ltrim(string $key, int $start, int $stop)
 * @method $this rpop(string $key)
 * @method $this rpoplpush(string $source, string $destination)
 * @method $this rpush(string $key, array $values)
 * @method $this rpushx(string $key, array $values)
 * @method $this sadd(string $key, array $members)
 * @method $this saddex(string $key, array $members, string $condition = SADDEX::COND_NULL, string $ttlModifier = SADDEX::TTL_NULL, int|bool $ttlModifierValue = false)
 * @method $this scard(string $key)
 * @method $this sdiff(array|string $keys)
 * @method $this sdiffcard(array $keys, int $limit = 0)
 * @method $this sdiffstore(string $destination, array|string $keys)
 * @method $this sexpire(string $key, int $seconds, array $members, ?string $flag = null)
 * @method $this sexpireat(string $key, int $unixTimeSeconds, array $members, ?string $flag = null)
 * @method $this sexpiretime(string $key, array $members)
 * @method $this sinter(array|string $keys)
 * @method $this sintercard(array $keys, int $limit = 0)
 * @method $this sinterstore(string $destination, array|string $keys)
 * @method $this sismember(string $key, string $member)
 * @method $this smembers(string $key)
 * @method $this smismember(string $key, string ...$members)
 * @method $this smove(string $source, string $destination, string $member)
 * @method $this spersist(string $key, array $members)
 * @method $this spexpire(string $key, int $milliseconds, array $members, ?string $flag = null)
 * @method $this spexpireat(string $key, int $unixTimeMilliseconds, array $members, ?string $flag = null)
 * @method $this spexpiretime(string $key, array $members)
 * @method $this spop(string $key, ?int $count = null)
 * @method $this spttl(string $key, array $members)
 * @method $this srandmember(string $key, ?int $count = null)
 * @method $this srem(string $key, array|string $member)
 * @method $this sscan(string $key, int $cursor, array $options = null)
 * @method $this ssubscribe(string ...$shardChannels)
 * @method $this sttl(string $key, array $members)
 * @method $this subscribe(string ...$channels)
 * @method $this psubscribe(string ...$patterns)
 * @method $this sunsubscribe(?string ...$shardChannels = null)
 * @method $this sunion(array|string $keys)
 * @method $this sunioncard(array $keys, bool $approx = false, int $limit = 0)
 * @method $this sunionstore(string $destination, array|string $keys)
 * @method $this tdigestadd(string $key, float ...$value)
 * @method $this tdigestbyrank(string $key, int ...$rank)
 * @method $this tdigestbyrevrank(string $key, int ...$reverseRank)
 * @method $this tdigestcdf(string $key, int ...$value)
 * @method $this tdigestcreate(string $key, int $compression = 0)
 * @method $this tdigestinfo(string $key)
 * @method $this tdigestmax(string $key)
 * @method $this tdigestmerge(string $destinationKey, array $sourceKeys, int $compression = 0, bool $override = false)
 * @method $this tdigestquantile(string $key, float ...$quantile)
 * @method $this tdigestmin(string $key)
 * @method $this tdigestrank(string $key, float ...$value)
 * @method $this tdigestreset(string $key)
 * @method $this tdigestrevrank(string $key, float ...$value)
 * @method $this tdigesttrimmed_mean(string $key, float $lowCutQuantile, float $highCutQuantile)
 * @method $this topkadd(string $key, ...$items)
 * @method $this topkincrby(string $key, ...$itemIncrement)
 * @method $this topkinfo(string $key)
 * @method $this topklist(string $key, bool $withCount = false)
 * @method $this topkquery(string $key, ...$items)
 * @method $this topkreserve(string $key, int $topK, int $width = 8, int $depth = 7, float $decay = 0.9)
 * @method $this tsadd(string $key, int $timestamp, string|float $value, ?AddArguments $arguments = null)
 * @method $this tsalter(string $key, ?TSAlterArguments $arguments = null)
 * @method $this tscreate(string $key, ?TSCreateArguments $arguments = null)
 * @method $this tscreaterule(string $sourceKey, string $destKey, string $aggregator, int $bucketDuration, int $alignTimestamp = 0)
 * @method $this tsdecrby(string $key, float $value, ?DecrByArguments $arguments = null)
 * @method $this tsdel(string $key, int $fromTimestamp, int $toTimestamp)
 * @method $this tsdeleterule(string $sourceKey, string $destKey)
 * @method $this tsget(string $key, ?GetArguments $arguments = null)
 * @method $this tsincrby(string $key, float $value, ?IncrByArguments $arguments = null)
 * @method $this tsinfo(string $key, ?InfoArguments $arguments = null)
 * @method $this tsmadd(mixed ...$keyTimestampValue)
 * @method $this tsmget(MGetArguments $arguments, string ...$filterExpression)
 * @method $this tsmrange($fromTimestamp, $toTimestamp, MRangeArguments $arguments)
 * @method $this tsmrevrange($fromTimestamp, $toTimestamp, MRangeArguments $arguments)
 * @method $this tsnrange(array $keys, $fromTimestamp, $toTimestamp, ?NRangeArguments $arguments = null)
 * @method $this tsnrevrange(array $keys, $fromTimestamp, $toTimestamp, ?NRangeArguments $arguments = null)
 * @method $this tsqueryindex(string ...$filterExpression)
 * @method $this tsquerylabels(?string $label = null, string ...$filterExpression)
 * @method $this tsrange(string $key, $fromTimestamp, $toTimestamp, ?RangeArguments $arguments = null)
 * @method $this tsread(string $key, $timestamp, ?ReadArguments $arguments = null)
 * @method $this tsrevrange(string $key, $fromTimestamp, $toTimestamp, ?RangeArguments $arguments = null)
 * @method $this xack(string $key, string $group, string ...$id)
 * @method $this xackdel(string $key, string $group, string $mode, array $ids)
 * @method $this xadd(string $key, array $dictionary, string $id = '*', array $options = null)
 * @method $this xautoclaim(string $key, string $group, string $consumer, int $minIdleTime, string $start, ?int $count = null, bool $justId = false)
 * @method $this xclaim(string $key, string $group, string $consumer, int $minIdleTime, string|array $ids, ?int $idle = null, ?int $time = null, ?int $retryCount = null, bool $force = false, bool $justId = false, ?string $lastId = null)
 * @method $this xcfgset(string $key, ?int $duration = null, ?int $maxsize = null)
 * @method $this xdel(string $key, string ...$id)
 * @method $this xdelex(string $key, string $mode, array $ids)
 * @method $this xlen(string $key)
 * @method $this xnack(string $key, string $group, string $mode, array $ids, ?int $retryCount = null, bool $force = false)
 * @method $this xpending(string $key, string $group, ?int $minIdleTime = null, ?string $start = null, ?string $end = null, ?int $count = null, ?string $consumer = null)
 * @method $this xrevrange(string $key, string $end, string $start, ?int $count = null)
 * @method $this xrange(string $key, string $start, string $end, ?int $count = null)
 * @method $this xread(int $count = null, int $block = null, array $streams = null, string ...$id)
 * @method $this xread_v4(array $keyIdDict, ?int $count = null, ?int $blockMs = null, ?int $maxCount = null, ?int $maxSize = null)
 * @method $this xreadgroup(string $group, string $consumer, ?int $count = null, ?int $blockMs = null, bool $noAck = false, string ...$keyOrId)
 * @method $this xreadgroup_claim(string $group, string $consumer, array $keyIdDict, ?int $count = null, ?int $blockMs = null, bool $noAck = false, ?int $claim = null, ?int $maxCount = null, ?int $maxSize = null)
 * @method $this xsetid(string $key, string $lastId, ?int $entriesAdded = null, ?string $maxDeleteId = null)
 * @method $this xtrim(string $key, array|string $strategy, string $threshold, array $options = null)
 * @method $this zadd(string $key, array $membersAndScoresDictionary)
 * @method $this zcard(string $key)
 * @method $this zcount(string $key, int|string $min, int|string $max)
 * @method $this zdiff(array $keys, bool $withScores = false)
 * @method $this zdiffstore(string $destination, array $keys)
 * @method $this zincrby(string $key, int $increment, string $member)
 * @method $this zintercard(array $keys, int $limit = 0)
 * @method $this zinterstore(string $destination, array $keys, int[] $weights = [], string $aggregate = 'sum')
 * @method $this zinter(array $keys, int[] $weights = [], string $aggregate = 'sum', bool $withScores = false)
 * @method $this zmove(string $source, string $destination, string|array $selection, ?int $count = null)
 * @method $this zmovemember(string $source, string $destination, array $members, ?string $condition = null)
 * @method $this zmpop(array $keys, string $modifier = 'min', int $count = 1)
 * @method $this zmscore(string $key, string ...$member)
 * @method $this zpopmin(string $key, int $count = 1)
 * @method $this zpopmax(string $key, int $count = 1)
 * @method $this zrandmember(string $key, int $count = 1, bool $withScores = false)
 * @method $this zrange(string $key, int|string $start, int|string $stop, ?array $options = null)
 * @method $this zrangebyscore(string $key, int|string $min, int|string $max, ?array $options = null)
 * @method $this zrangestore(string $destination, string $source, int|string $min, int|string $max, string|bool $by = false, bool $reversed = false, bool $limit = false, int $offset = 0, int $count = 0)
 * @method $this zrank(string $key, string $member)
 * @method $this zrem(string $key, string ...$member)
 * @method $this zremrangebyrank(string $key, int|string $start, int|string $stop)
 * @method $this zremrangebyscore(string $key, int|string $min, int|string $max)
 * @method $this zrevrange(string $key, int|string $start, int|string $stop, ?array $options = null)
 * @method $this zrevrangebyscore(string $key, int|string $max, int|string $min, ?array $options = null)
 * @method $this zrevrank(string $key, string $member)
 * @method $this zunion(array $keys, int[] $weights = [], string $aggregate = 'sum', bool $withScores = false)
 * @method $this zunionstore(string $destination, array $keys, int[] $weights = [], string $aggregate = 'sum')
 * @method $this zscore(string $key, string $member)
 * @method $this zscan(string $key, int $cursor, ?array $options = null)
 * @method $this zrangebylex(string $key, string $start, string $stop, ?array $options = null)
 * @method $this zrevrangebylex(string $key, string $start, string $stop, ?array $options = null)
 * @method $this zremrangebylex(string $key, string $min, string $max)
 * @method $this zlexcount(string $key, string $min, string $max)
 * @method $this pexpiretime(string $key)
 * @method $this pfadd(string $key, array $elements)
 * @method $this pfmerge(string $destinationKey, array|string $sourceKeys)
 * @method $this pfcount(string[]|string $keyOrKeys, string ...$keys = null)
 * @method $this pubsub($subcommand, $argument)
 * @method $this publish($channel, $message)
 * @method $this discard()
 * @method $this exec()
 * @method $this multi()
 * @method $this unwatch()
 * @method $this waitaof(int $numLocal, int $numReplicas, int $timeout)
 * @method $this unsubscribe(string ...$channels)
 * @method $this punsubscribe(string ...$patterns)
 * @method $this vadd(string $key, string|array $vector, string $elem, int $dim = null, bool $cas = false, string $quant = VADD::QUANT_DEFAULT, int $bef = null, string|array $attributes = null, int $numlinks = null)
 * @method $this vcard(string $key)
 * @method $this vdim(string $key)
 * @method $this vemb(string $key, string $elem, bool $raw = false)
 * @method $this vgetattr(string $key, string $elem, bool $asJson = false)
 * @method $this vinfo(string $key)
 * @method $this vlinks(string $key, string $elem, bool $withScores = false)
 * @method $this vrandmember(string $key, int $count = null)
 * @method $this vrange(string $key, string $start, string $end, int $count = null)
 * @method $this vrem(string $key, string $elem)
 * @method $this vsetattr(string $key, string $elem, string|array $attributes)
 * @method $this vsim(string $key, string|array $vectorOrElem, bool $isElem = false, bool $withScores = false, int $count = null, float $epsilon = null, int $ef = null, string $filter = null, int $filterEf = null, bool $truth = false, bool $noThread = false)
 * @method $this watch(string[]|string $keyOrKeys)
 * @method $this eval(string $script, int $numkeys, string ...$keyOrArg = null)
 * @method $this eval_ro(string $script, array $keys, ...$argument)
 * @method $this evalsha(string $script, int $numkeys, string ...$keyOrArg = null)
 * @method $this evalsha_ro(string $sha1, array $keys, ...$argument)
 * @method $this script($subcommand, $argument = null)
 * @method $this shutdown(?bool $noSave = null, bool $now = false, bool $force = false, bool $abort = false)
 * @method $this auth(string $password)
 * @method $this echo(string $message)
 * @method $this ping(?string $message = null)
 * @method $this select(int $database)
 * @method $this quit()
 * @method $this bgrewriteaof()
 * @method $this bgsave()
 * @method $this config($subcommand, $argument = null)
 * @method $this dbsize()
 * @method $this flushall()
 * @method $this flushdb()
 * @method $this info(string ...$section = null)
 * @method $this lastsave()
 * @method $this save()
 * @method $this slaveof(string $host, int $port)
 * @method $this slowlog($subcommand, $argument = null)
 * @method $this spublish(string $shardChannel, string $message)
 * @method $this time()
 * @method $this command($subcommand, $argument = null)
 * @method $this geoadd(string $key, $longitude, $latitude, $member)
 * @method $this geohash(string $key, array $members)
 * @method $this geopos(string $key, array $members)
 * @method $this geodist(string $key, $member1, $member2, $unit = null)
 * @method $this georadius(string $key, $longitude, $latitude, $radius, $unit, ?array $options = null)
 * @method $this georadiusbymember(string $key, $member, $radius, $unit, ?array $options = null)
 * @method $this geosearch(string $key, FromInterface $from, ByInterface $by, ?string $sorting = null, int $count = -1, bool $any = false, bool $withCoord = false, bool $withDist = false, bool $withHash = false)
 * @method $this geosearchstore(string $destination, string $source, FromInterface $from, ByInterface $by, ?string $sorting = null, int $count = -1, bool $any = false, bool $storeDist = false)
 *
 * Container commands
 * @property BLESS     $bless
 * @property CLIENT    $client
 * @property CLUSTER   $cluster
 * @property HIMPORT   $himport
 * @property HOTKEYS   $hotkeys
 * @property FUNCTIONS $function
 * @property FTCONFIG  $ftconfig
 * @property FTCURSOR  $ftcursor
 * @property JSONDEBUG $jsondebug
 * @property ACL       $acl
 * @property XGROUP    $xgroup
 * @property XINFO     $xinfo
 */
interface ClientContextInterface
{
    /**
     * Sends the specified command instance to Redis.
     *
     * @param CommandInterface $command Command instance.
     *
     * @return mixed
     */
    public function executeCommand(CommandInterface $command);

    /**
     * Sends the specified command with its arguments to Redis.
     *
     * @param string $method    Command ID.
     * @param array  $arguments Arguments for the command.
     *
     * @return mixed
     */
    public function __call($method, $arguments);

    /**
     * Starts the execution of the context.
     *
     * @param mixed $callable Optional callback for execution.
     *
     * @return array
     */
    public function execute($callable = null);
}
