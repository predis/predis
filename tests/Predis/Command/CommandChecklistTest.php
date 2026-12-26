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

namespace Predis\Command;

use Closure;
use Predis\ClientContextInterface;
use Predis\ClientInterface;
use Predis\Cluster\ClusterStrategy;
use Predis\Cluster\RedisStrategy;
use Predis\Replication\ReplicationStrategy;
use PredisTestCase;
use ReflectionClass;

/**
 * Checks every command class against the steps for adding commands in
 * AGENTS.md. The disconnected tests check what can be read from the code, the
 * connected tests check the cluster, prefix and replication handling against
 * the keys and flags that the server reports with COMMAND INFO.
 */
class CommandChecklistTest extends PredisTestCase
{
    private const AGENTS = 'See "Adding commands" in AGENTS.md.';

    /**
     * Commands that ClusterStrategy does not route by key.
     */
    private const NOT_ROUTED_IN_CLUSTER = [
        // No keys
        'AUTH', 'BGREWRITEAOF', 'BGSAVE', 'CLIENT', 'COMMAND', 'CONFIG', 'DBSIZE',
        'DISCARD', 'ECHO', 'EXEC', 'FAILOVER', 'FLUSHALL', 'FUNCTION', 'HOTKEYS',
        'KEYS', 'LASTSAVE', 'MONITOR', 'MULTI', 'PING', 'PSUBSCRIBE', 'PUBLISH',
        'PUBSUB', 'PUNSUBSCRIBE', 'QUIT', 'RANDOMKEY', 'SAVE', 'SCAN', 'SCRIPT',
        'SELECT', 'SENTINEL', 'SHUTDOWN', 'SLAVEOF', 'SLOWLOG', 'SUBSCRIBE', 'TIME',
        'UNSUBSCRIBE', 'UNWATCH', 'WAITAOF',

        // Search indexes and time series selected by label filters span all nodes
        'FT._LIST', 'FT.AGGREGATE', 'FT.ALIASADD', 'FT.ALIASDEL', 'FT.ALIASLIST',
        'FT.ALIASUPDATE', 'FT.ALTER', 'FT.CONFIG', 'FT.CREATE', 'FT.CURSOR',
        'FT.DICTADD', 'FT.DICTDEL', 'FT.DICTDUMP', 'FT.DROPINDEX', 'FT.EXPLAIN',
        'FT.HYBRID', 'FT.INFO', 'FT.PROFILE', 'FT.SEARCH', 'FT.SPELLCHECK',
        'FT.SYNDUMP', 'FT.SYNUPDATE', 'FT.TAGVALS',
        'TS.MGET', 'TS.MRANGE', 'TS.MREVRANGE', 'TS.QUERYINDEX', 'TS.QUERYLABELS',

        // Keys, but handled elsewhere or not meant for clusters
        'MIGRATE', 'MOVE', 'WATCH',
    ];

    /**
     * Commands with keys that ClusterStrategy deliberately does not route:
     * MultiExec sends WATCH to the node of its keys, MOVE needs several
     * databases and MIGRATE moves keys between nodes.
     */
    private const KEYS_NOT_ROUTED_IN_CLUSTER = ['MIGRATE', 'MOVE', 'WATCH'];

    /**
     * Commands without client annotations: Client::monitor() and
     * Client::quit() are methods of their own, and SENTINEL is only sent by
     * the sentinel replication.
     */
    private const NOT_ANNOTATED = ['MONITOR', 'QUIT', 'SENTINEL'];

    /**
     * Methods whose parameters on ClientContextInterface differ from
     * ClientInterface in name or number. Aligning them would break named
     * arguments, so this is left for the next major version. Do not add
     * methods to this list.
     */
    private const SIGNATURE_DIFFERENCES = ['del', 'eval', 'evalsha', 'mget', 'pfcount', 'vadd', 'watch'];

    /**
     * Read-only commands that are not read from replicas: TOUCH is meant to
     * update the access time of keys on the master.
     */
    private const NOT_READ_FROM_REPLICAS = ['TOUCH'];

    /**
     * Read-only commands that ReplicationStrategy does not read from replicas
     * yet. Remove a command from this list when adding it there, and do not
     * add new commands to it.
     */
    private const REPLICA_READS_TODO = [
        'ARCOUNT', 'ARGET', 'ARGETRANGE', 'ARGREP', 'ARINFO', 'ARLASTITEMS', 'ARLEN', 'ARMGET',
        'ARNEXT', 'AROP', 'ARSCAN', 'BITFIELD_RO', 'BITRANGEINTARRAY', 'DIGEST', 'DUMP',
        'EVALSHA_RO', 'EVAL_RO', 'EXPIRETIME', 'FCALL_RO', 'HEXPIRETIME', 'HPEXPIRETIME', 'HPTTL',
        'HRANDFIELD', 'HTTL', 'LCS', 'PEXPIRETIME', 'PTTL', 'SDIFFCARD', 'SEXPIRETIME',
        'SINTERCARD', 'SMISMEMBER', 'SORT_RO', 'SPEXPIRETIME', 'SPTTL', 'STTL', 'SUNIONCARD',
        'VCARD', 'VDIM', 'VEMB', 'VGETATTR', 'VINFO', 'VLINKS', 'VRANDMEMBER', 'VRANGE', 'VSIM',
        'XLEN', 'XPENDING', 'XRANGE', 'XREAD', 'XREVRANGE', 'ZDIFF', 'ZINTER', 'ZINTERCARD',
        'ZMSCORE', 'ZRANDMEMBER', 'ZUNION', 'BF.EXISTS', 'BF.INFO', 'BF.MEXISTS', 'BF.SCANDUMP',
        'CMS.INFO', 'CMS.QUERY', 'CF.COUNT', 'CF.EXISTS', 'CF.INFO', 'CF.MEXISTS', 'CF.SCANDUMP',
        'JSON.ARRINDEX', 'JSON.ARRLEN', 'JSON.DEBUG', 'JSON.GET', 'JSON.MGET', 'JSON.OBJKEYS',
        'JSON.OBJLEN', 'JSON.RESP', 'JSON.STRLEN', 'JSON.TYPE', 'FT.SUGGET', 'FT.SUGLEN',
        'TDIGEST.BYRANK', 'TDIGEST.BYREVRANK', 'TDIGEST.CDF', 'TDIGEST.INFO', 'TDIGEST.MAX',
        'TDIGEST.MIN', 'TDIGEST.QUANTILE', 'TDIGEST.RANK', 'TDIGEST.REVRANK',
        'TDIGEST.TRIMMED_MEAN', 'TS.GET', 'TS.INFO', 'TS.NRANGE', 'TS.NREVRANGE', 'TS.RANGE',
        'TS.READ', 'TS.REVRANGE', 'TOPK.INFO', 'TOPK.LIST', 'TOPK.QUERY',
    ];

    /**
     * Commands that would disrupt the test server.
     */
    private const NO_CONNECTED_TESTS = [
        'AUTH', 'BGREWRITEAOF', 'BGSAVE', 'FLUSHALL', 'SAVE', 'SENTINEL', 'SHUTDOWN', 'SLAVEOF',
    ];

    /**
     * Commands without connected tests, or without connected RESP3 tests,
     * yet. Remove a command from these lists when adding its tests, and do not
     * add new commands to them.
     */
    private const CONNECTED_TESTS_TODO = [
        'BLPOP', 'BRPOP', 'BRPOPLPUSH', 'DUMP', 'PUBSUB', 'RESTORE', 'SUBSTR',
    ];
    private const RESP3_TESTS_TODO = [
        'BITFIELD_RO', 'CLUSTER', 'DELEX', 'DIGEST', 'EVALSHA_RO', 'FAILOVER', 'FLUSHDB', 'GETEX',
        'HEXPIRE', 'HEXPIREAT', 'HEXPIRETIME', 'HGETDEL', 'HGETEX', 'HPERSIST', 'HPEXPIRE',
        'HPEXPIREAT', 'HPEXPIRETIME', 'HPTTL', 'HRANDFIELD', 'HSETEX', 'HTTL', 'LASTSAVE', 'MSETEX',
        'PFADD', 'PFCOUNT', 'PFMERGE', 'SADDEX', 'SELECT', 'SEXPIRE', 'SEXPIREAT', 'SEXPIRETIME',
        'SPERSIST', 'SPEXPIRE', 'SPEXPIREAT', 'SPEXPIRETIME', 'SPTTL', 'SPUBLISH', 'SSUBSCRIBE',
        'STTL', 'SUNSUBSCRIBE', 'WAITAOF', 'XACK', 'XACKDEL', 'XAUTOCLAIM', 'XCFGSET', 'XDELEX',
        'XGROUP', 'XREADGROUP', 'XSETID', 'JSON.MERGE', 'JSON.MSET', 'FT._LIST',
    ];

    /**
     * @group disconnected
     */
    public function testEveryCommandIsRoutedInClustersOrExempted(): void
    {
        $routed = $this->getClusterHandlers();
        $ids = $this->getCommandIds();

        $this->assertSame([], array_values(array_diff($ids, array_keys($routed), self::NOT_ROUTED_IN_CLUSTER)), 'Commands missing from ClusterStrategy. ' . self::AGENTS);
        $this->assertSame([], array_values(array_intersect(array_keys($routed), self::NOT_ROUTED_IN_CLUSTER)), 'Commands in ClusterStrategy that are also in NOT_ROUTED_IN_CLUSTER.');
        $this->assertSame([], array_values(array_diff(self::NOT_ROUTED_IN_CLUSTER, $ids)), 'Commands in NOT_ROUTED_IN_CLUSTER without a command class.');
    }

    /**
     * @group disconnected
     */
    public function testCommandsRoutedByKeyArePrefixable(): void
    {
        $handlers = $this->getClusterHandlers();
        $missing = [];

        foreach ($this->getCommandClasses() as $class) {
            $id = $this->getCommandId($class);

            if (isset($handlers[$id]) && $this->isRoutedByKey($handlers[$id]) && !$class->implementsInterface(PrefixableCommandInterface::class)) {
                $missing[] = $class->getShortName();
            }
        }

        $this->assertSame([], $missing, 'Commands routed by key that do not implement PrefixableCommandInterface. ' . self::AGENTS);
    }

    /**
     * @group disconnected
     */
    public function testEveryCommandIsAnnotatedOnBothClientInterfaces(): void
    {
        foreach ([ClientInterface::class, ClientContextInterface::class] as $interface) {
            [$methods, $properties] = $this->getClientAnnotations($interface);
            $missing = [];

            foreach ($this->getCommandClasses() as $class) {
                $id = $this->getCommandId($class);

                if (in_array($id, self::NOT_ANNOTATED, true)) {
                    continue;
                }

                if (!$this->isContainerCommand($class)) {
                    $annotated = isset($methods[strtolower(rtrim($class->getShortName(), '_'))]);
                } elseif ($interface === ClientInterface::class) {
                    // Client::__get() returns container commands.
                    $annotated = isset($properties[strtolower(str_replace('.', '', $id))]);
                } else {
                    // Pipelines and transactions have no __get(), only __call().
                    continue;
                }

                if (!$annotated) {
                    $missing[] = $class->getShortName();
                }
            }

            $this->assertSame([], $missing, "Commands not annotated on $interface. " . self::AGENTS);
        }
    }

    /**
     * @group disconnected
     */
    public function testClientInterfacesHaveMatchingAnnotations(): void
    {
        [$methods] = $this->getClientAnnotations(ClientInterface::class);
        [$contextMethods] = $this->getClientAnnotations(ClientContextInterface::class);

        // Client::pipeline() is not available within pipelines and transactions.
        unset($methods['pipeline']);

        $this->assertSame([], array_keys(array_diff_key($methods, $contextMethods)), 'Methods annotated on ClientInterface but not on ClientContextInterface. ' . self::AGENTS);
        $this->assertSame([], array_keys(array_diff_key($contextMethods, $methods)), 'Methods annotated on ClientContextInterface but not on ClientInterface. ' . self::AGENTS);

        $differences = [];

        foreach ($methods as $name => [, $parameters]) {
            $this->assertSame('$this', $contextMethods[$name][0], "ClientContextInterface::$name() must return \$this. " . self::AGENTS);

            if (!$this->haveMatchingParameters($parameters, $contextMethods[$name][1])) {
                $differences[] = $name;
            }
        }

        sort($differences);

        $this->assertSame(self::SIGNATURE_DIFFERENCES, $differences, 'Methods with parameters that differ between ClientInterface and ClientContextInterface (update SIGNATURE_DIFFERENCES only when removing methods from it). ' . self::AGENTS);
    }

    /**
     * Compares the parameters of a method on ClientInterface with the same
     * method on ClientContextInterface, which may leave out their types.
     */
    private function haveMatchingParameters(string $parameters, string $contextParameters): bool
    {
        $split = static function (string $parameters): array {
            return $parameters === '' ? [] : array_map('trim', explode(',', $parameters));
        };

        // Returns the type, with its union members sorted, and the rest of a parameter.
        $parse = static function (string $parameter): array {
            if (!preg_match('/^(.*?)\s*((?:\.\.\.)?\$.*)$/', $parameter, $matches) || $matches[1] === '') {
                return ['', $parameter];
            }

            $types = explode('|', ltrim($matches[1], '?'));

            if ($matches[1][0] === '?' || preg_match('/=\s*null$/', $matches[2])) {
                $types[] = 'null';
            }

            $types = array_unique($types);
            sort($types);

            return [implode('|', $types), $matches[2]];
        };

        $expected = $split($parameters);
        $actual = $split($contextParameters);

        if (count($expected) !== count($actual)) {
            return false;
        }

        foreach ($expected as $i => $parameter) {
            [$type, $rest] = $parse($parameter);
            [$contextType, $contextRest] = $parse($actual[$i]);

            if ($rest !== $contextRest || ($contextType !== '' && $contextType !== $type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @group disconnected
     */
    public function testEveryCommandHasTests(): void
    {
        $noTests = $noConnected = $noResp3 = [];

        // PHPUnit only runs files ending in "Test.php", case-sensitively, and
        // glob() matches the case even on case-insensitive filesystems.
        $files = array_flip(array_merge(glob(__DIR__ . '/Redis/*_Test.php'), glob(__DIR__ . '/Redis/*/*_Test.php')));

        foreach ($this->getCommandClasses() as $path => $class) {
            $file = __DIR__ . '/Redis/' . rtrim($path, '_') . '_Test.php';
            $id = $this->getCommandId($class);

            if (!isset($files[$file])) {
                $noTests[] = $class->getShortName();
                continue;
            }

            if (in_array($id, self::NO_CONNECTED_TESTS, true)) {
                continue;
            }

            $source = file_get_contents($file);

            if (strpos($source, '@group connected') === false) {
                $noConnected[] = $id;
            } elseif (strpos($source, 'getResp3Client(') === false) {
                $noResp3[] = $id;
            }
        }

        $this->assertSame([], $noTests, 'Commands without a test in tests/Predis/Command/Redis. ' . self::AGENTS);
        $this->assertSame(self::CONNECTED_TESTS_TODO, array_values(array_unique($noConnected)), 'Commands without connected tests (update CONNECTED_TESTS_TODO only when removing commands from it). ' . self::AGENTS);
        $this->assertSame(self::RESP3_TESTS_TODO, array_values(array_unique($noResp3)), 'Commands without connected RESP3 tests (update RESP3_TESTS_TODO only when removing commands from it). ' . self::AGENTS);
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 7.0.0
     */
    public function testCommandsWithKeysAreRoutedByKeyAndPrefixable(): void
    {
        $handlers = $this->getClusterHandlers();
        $notRouted = $notPrefixable = $routedWithoutKeys = [];

        foreach ($this->getServerCommandInfo() as $id => $info) {
            $routedByKey = isset($handlers[$id]) && $this->isRoutedByKey($handlers[$id]);

            if ($info['keys'] && !$routedByKey && !in_array($id, self::KEYS_NOT_ROUTED_IN_CLUSTER, true)) {
                $notRouted[] = $id;
            }

            if (!$info['keys'] && $routedByKey) {
                $routedWithoutKeys[] = $id;
            }

            if ($info['keys'] && !$info['prefixable']) {
                $notPrefixable[] = $id;
            }
        }

        $this->assertSame([], $notRouted, 'Commands with keys that ClusterStrategy does not route by key. ' . self::AGENTS);
        $this->assertSame([], $routedWithoutKeys, 'Commands without keys that ClusterStrategy routes by key.');
        $this->assertSame([], $notPrefixable, 'Commands with keys that do not implement PrefixableCommandInterface. ' . self::AGENTS);
    }

    /**
     * @group connected
     * @group relay-incompatible
     * @requiresRedisVersion >= 7.0.0
     */
    public function testReadOnlyCommandsAreReadFromReplicas(): void
    {
        $readOnly = Closure::bind(function () {
            return $this->readonly;
        }, new ReplicationStrategy(), ReplicationStrategy::class)();

        $notRead = $stillListed = $writes = [];

        foreach ($this->getServerCommandInfo() as $id => $info) {
            // Container commands have subcommands with flags of their own.
            if ($info['subcommands'] || in_array($id, self::NOT_READ_FROM_REPLICAS, true)) {
                continue;
            }

            $isGap = $info['readonly'] && $info['keys'] && !isset($readOnly[$id]);
            $listed = in_array($id, self::REPLICA_READS_TODO, true);

            if ($isGap && !$listed) {
                $notRead[] = $id;
            } elseif (!$isGap && $listed) {
                $stillListed[] = $id;
            }

            // Commands that can write are only read from replicas when a callback says so.
            if ($info['write'] && ($readOnly[$id] ?? false) === true) {
                $writes[] = $id;
            }
        }

        $this->assertSame([], $notRead, 'Read-only commands missing from ReplicationStrategy::getReadOnlyOperations(). ' . self::AGENTS);
        $this->assertSame([], $stillListed, 'Commands to remove from REPLICA_READS_TODO.');
        $this->assertSame([], $writes, 'Commands that can write but are always read from replicas.');
    }

    /**
     * Returns the keys and flags the server reports for every command class.
     *
     * @return array<string, array{keys: bool, readonly: bool, write: bool, subcommands: bool, prefixable: bool}>
     */
    private function getServerCommandInfo(): array
    {
        $prefixable = [];

        foreach ($this->getCommandClasses() as $class) {
            $id = $this->getCommandId($class);
            $prefixable[$id] = ($prefixable[$id] ?? true) && $class->implementsInterface(PrefixableCommandInterface::class);
        }

        $ids = array_keys($prefixable);
        $replies = $this->createClient(null, null, false)->executeRaw(array_merge(['COMMAND', 'INFO'], $ids));
        $commands = [];

        foreach ($ids as $i => $id) {
            if (!is_array($info = $replies[$i] ?? null)) {
                continue; // Not supported by this server.
            }

            $hasKeys = static function (array $info): bool {
                return $info[3] > 0 || !empty($info[8]);
            };

            $subcommands = $info[9] ?? [];
            $flags = array_map('strval', $info[2]);

            $commands[$id] = [
                'keys' => $subcommands ? in_array(true, array_map($hasKeys, $subcommands), true) : $hasKeys($info),
                'readonly' => in_array('readonly', $flags, true),
                'write' => in_array('write', $flags, true),
                'subcommands' => !empty($subcommands),
                'prefixable' => $prefixable[$id],
            ];
        }

        return $commands;
    }

    /**
     * Returns the instantiable command classes by their path below
     * src/Command/Redis, without the extension.
     *
     * @return array<string, ReflectionClass>
     */
    private function getCommandClasses(): array
    {
        $directory = __DIR__ . '/../../../src/Command/Redis/';
        $classes = [];

        foreach (array_merge(glob("{$directory}*.php"), glob("{$directory}*/*.php")) as $file) {
            $path = substr($file, strlen($directory), -4);

            if (strpos($path, 'AbstractCommand/') === 0 || strpos($path, 'Utils/') === 0) {
                continue;
            }

            $class = new ReflectionClass('Predis\\Command\\Redis\\' . str_replace('/', '\\', $path));

            if ($class->isInstantiable() && $class->implementsInterface(CommandInterface::class)) {
                $classes[$path] = $class;
            }
        }

        return $classes;
    }

    /**
     * @return string[]
     */
    private function getCommandIds(): array
    {
        return array_values(array_unique(array_map([$this, 'getCommandId'], $this->getCommandClasses())));
    }

    private function getCommandId(ReflectionClass $class): string
    {
        return $class->newInstanceWithoutConstructor()->getId();
    }

    private function isContainerCommand(ReflectionClass $class): bool
    {
        return class_exists(str_replace('\\Command\\Redis\\', '\\Command\\Container\\', $class->getName()));
    }

    /**
     * @return array<string, callable> ClusterStrategy's key handlers by command ID.
     */
    private function getClusterHandlers(): array
    {
        $strategy = new RedisStrategy();

        return Closure::bind(function () {
            return $this->commands;
        }, $strategy, ClusterStrategy::class)();
    }

    private function isRoutedByKey($handler): bool
    {
        return !(is_array($handler) && $handler[1] === 'getFakeKey');
    }

    /**
     * Returns the @method annotations (return type and parameters by lower
     * case name) and the @property annotations (type by name) of an interface.
     *
     * @return array{0: array<string, array{0: string, 1: string}>, 1: array<string, string>}
     */
    private function getClientAnnotations(string $interface): array
    {
        $doc = (new ReflectionClass($interface))->getDocComment();
        $methods = $properties = [];

        preg_match_all('/@method\s+(\S+)\s+(\w+)\(([^)]*)\)/', $doc, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $return, $name, $parameters]) {
            $methods[strtolower($name)] = [$return, preg_replace('/\s+/', ' ', trim($parameters))];
        }

        preg_match_all('/@property\S*\s+(\S+)\s+\$(\w+)/', $doc, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $type, $name]) {
            $properties[$name] = $type;
        }

        return [$methods, $properties];
    }
}
