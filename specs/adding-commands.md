# Adding new command best practices

## API specification

The Redis API is specified in the [Redis documentation](https://redis.io/commands). This is a source of the truth
for all command related information. However, Redis is a living project and new commands are added all the time.
New command might be not yet available in the documentation. In this case the developer needs to create a new
command specification from `.claude/commands/add-command/command-specification-template.md` template.

## Expose commands API via Predis

Commands public API is defined in `src/ClientInterface.php` and `src/ClientContextInterface.php` files. New
commands should be added to these files and sorted alphabetically by command name. The methods defined by
docblock in the interfaces are "virtual" methods and handled by `__call()` magic method in `Client` class to
map them to actual command instances defined in `src/Command/Redis` directory.

### Name convention

Command methods in the API should be named lowercase exactly as the command is named in Redis documentation.
However, there are few exceptions to this rule:
  * Commands which are reserved PHP keywords (like `function`) should be suffixed with underscore to make them
    valid PHP method names (like `function_`).
  * Module commands that contains prefixes (like `JSON.SET`) should be named without dot (like `jsonset`).
  * Container commands that contains subcommands (like `XGROUP CREATE`) should represent container command
    as property in `Client` class and subcommand as method in container class. For example `XGROUP CREATE` should be
    accessed as `$client->xgroup->create()`.

### Container commands

If command contains subcommands (like `XGROUP CREATE`, `XGROUP DESTROY`, `XGROUP SETID`), then it should be
defined as container command. Container command class should be defined in `src/Command/Container` directory and
implement `Predis\Command\Container\ContainerInterface`. Container command should have a method for each
subcommand that it contains. The method should have the same name as the subcommand. This approach allows to provide
a better API for subcommands.

At the end command still needs to be defined in `src/Command/Redis` directory as container class just adds an argument
with subcommand name and suits better for autocompletion and readability. Arguments and response transformation
still needs to be handled `Command::setArguments()` and `Command::parseResponse()` methods.

### Files structure

```
src/
├── Command/
│   ├── Redis/           # Command classes for Redis commands
│   │   ├── JSON/        # Module commands
│   │   │   ├── SET.php
│   │   │   └── GET.php
│   │   ├── XGROUP.php
│   │   └── PING.php
│   ├── Container/       # Container commands
│   │   ├── XGROUP.php
│   │   └── JSON.php
├── ClientInterface.php  # Public API for Client class
└── ClientContextInterface.php
```

## Cluster support

For new key-based commands to be routable in Redis Cluster mode, the command ID must be
registered in `src/Cluster/ClusterStrategy.php` together with a key-extraction strategy.
Without this entry the cluster client cannot compute a slot for the command and the
request will fail with "Cannot use ... with redis-cluster".

Add the entry under the section that matches the command's data type (e.g. `commands
operating on lists`, `commands operating on hashes`). If a suitable section does not
exist yet, introduce a new one with a short comment header.

### Key-extraction strategies

Pick the strategy that matches the command's argument layout:

| Strategy | When to use | Examples |
|----------|-------------|----------|
| `$getKeyFromFirstArgument` | The first argument is the only key (most commands). | `GET`, `LSET`, `HSET` |
| `$getKeyFromAllArguments` | Every argument is a key. | `DEL`, `EXISTS`, `MGET` |
| `[$this, 'getFakeKey']` | The command does not operate on a specific key but should still be cluster-routable. | `FLUSHDB`, `INFO`, `CLUSTER` |
| Custom callback (e.g. `[$this, 'getKeyFromBlockingListCommands']`) | The key position is non-trivial (interleaved options, count prefixes, embedded subcommands). | `BLPOP`, `EVAL`, `GEORADIUS` |

When none of the existing helpers fit, add a dedicated method on `ClusterStrategy` and
reference it from the command map.

### Argument validation and slot extraction

The cluster strategy resolves the slot by calling the command's `setArguments()` and
then reading the key from the resulting argument list. If `setArguments()` throws on
incomplete or invalid input (e.g. enum validation, missing required positional args),
the cluster slot tests in `tests/Predis/Cluster/*StrategyTest.php` will fail because
they instantiate every registered command with a single placeholder key.

To stay compatible, `setArguments()` must tolerate the minimal `['key']` shape used by
those tests. Two acceptable patterns:

- Skip the validation/transformation early when there are not enough arguments and
  forward the raw list to `parent::setArguments($arguments)`.
- Use null-coalescing reads (`$arguments[3] ?? null`) so missing positional values do
  not trigger fatal errors before slot extraction runs.

Throw on bad input only when the user actually supplied it.

### Test coverage

Both cluster-strategy tests enumerate every supported command and check the routing
class — they need to be updated whenever an entry is added to or removed from
`ClusterStrategy`:

- `tests/Predis/Cluster/PredisStrategyTest.php` — `getExpectedCommands()` map
- `tests/Predis/Cluster/RedisStrategyTest.php` — `getExpectedCommands()` map

Add the new command ID with the matching routing tag (`'keys-first'`, `'keys-all'`,
`'keys-fake'`, `'keys-blockinglist'`, `'keys-zaggregated'`, `'keys-bitop'`,
`'keys-script'`, `'keys-sunsubscribe'`, `'variable'`). Without these updates,
`testSupportedCommands` fails immediately.

## Protocols compatibility

SDK supports two types of Redis wire protocol: RESP2 and RESP3. And aims to provide a compatibility between them
for seamless user experience. However, there are some differences in types that defined by these protocols.

Because, RESP3 introduce new types that wasn't previously supported by RESP2, we're aiming for forward compatibility
and ensure that all new types supported by RESP3 can be used with RESP2. In most cases the semantic of RESP3 can be
easily recognized and converting existing RESP2 response in RESP3 is a matter of parsing strategy.

To understand how does Redis types defined by RESP2 and RESP3 protocol maps to PHP types,
see `src/Protocol/Parser/Strategy/`.

To keep RESP2 and RESP3 backward-compatible in terms of dictionaries, we use `arrayToDictionary()` method
from `src/Command/Redis/Utils/CommandUtility.php`.

The Command API provides separate methods for RESP2 and RESP3 response parsing, so if the command reply
format differs between RESP2 and RESP3, we need to implement logic to handle it in `parseResponse()` and
`parseResp3Response()` methods.

## Arguments transformation

Some of the Redis commands may have a complex API structure, so we need to make it user-friendly and apply
some transformation within `Command::setArguments()` method. For example, some commands may need to have
a COUNT argument for aggregated types followed by number of arguments and arguments itself, in this case
we hide this complexity from user and instead expose argument as array in public API and transform it
to Redis-friendly format in `setArguments()` method.

```php
/**
 * @method array xrange(string $key, string $start, string $end, ?int $count = null)
 */
public function setArguments(array $arguments)
{
    if (count($arguments) === 4) {
        $arguments[] = $arguments[3];
        $arguments[3] = 'COUNT';
    }

    parent::setArguments($arguments);
}
```

In terms of required and optional arguments we follow the specification and trying to reflect it as close
as possible.

Some of the most complex commands may require separate QueryBuilder objects to be built (f.e FT.SEARCH, FT.HYBRID)
see `src/Command/Argument/Search` for examples.

### Testing

To test the command, you need to create a test file in `tests/Predis/Command/Redis` directory. The test file
should be named like `CommandName_Test.php` and contain a class named like `CommandName_Test` that extends
`PredisCommandTestCase`.

Within a single test class we keep unit and integration tests together. Unit tests are executed without
Redis server and integration tests are executed against Redis server. To mark integration test, use
`@group connected` annotation. We have a special annotations to restrict test execution to specific
Redis version or module version. For example `@requiresRedisVersion >= 7.2.0` or module version
`@requiresRedisJsonVersion >= 2.0.0` (for Redis-stack).

Usually, unit tests mostly tests arguments and response transformations, whereas integration tests
sends actual command to Redis server and ensure that we support all arguments and response types including
RESP2 and RESP3.

Since, we're aiming for 100% test coverage we need to ensure that all branches of code are executed.
To ensure that every argument is transformed correctly, we need to test all possible combinations of
arguments, we're using a dataProviders to provide test data for arguments, this test calls `testFilterArguments`
with different arguments and checks if the command is transformed correctly.

We also want to test negative scenarios if we handle it and throws an exception.
