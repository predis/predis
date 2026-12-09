# SPTTL command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SPTTL returns the remaining time-to-live, in milliseconds, of one or more set members. Identical to STTL except for
the time unit. Mirrors HPTTL for hash fields.

## Command API

```
SPTTL key MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- MEMBERS nummembers member [member ...]. Members to inspect, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `-1` member exists but has no expiration
- `>= 0` remaining TTL in milliseconds

Proposed Predis API (mirrors `hpttl`):

```php
/**
 * @method array spttl(string $key, array $members)
 */
$client->spttl('myset', ['a', 'b']);   // SPTTL myset MEMBERS 2 a b
```

- `Predis\Command\Redis\SPTTL` extends `STTL` and overrides only `getId()`.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset EX 10 MEMBERS 1 a
(integer) 1
> SADDEX myset MEMBERS 1 b
(integer) 1
> SPTTL myset MEMBERS 3 a b c
1) (integer) 9998
2) (integer) -1
3) (integer) -2
```

## Test plan

Disconnected:
- Argument transformation `['key', ['a', 'b']]` → `['key', 'MEMBERS', 2, 'a', 'b']`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`):
- Member with `EX 10` returns a value in `(9000, 10000]`, member without expiration returns -1, unknown member
  returns -2, missing key returns -2
