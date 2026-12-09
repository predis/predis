# STTL command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

STTL returns the remaining time-to-live, in seconds, of one or more set members. Read-only. Mirrors HTTL for hash
fields.

## Command API

```
STTL key MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- MEMBERS nummembers member [member ...]. Members to inspect, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `-1` member exists but has no expiration
- `>= 0` remaining TTL in seconds

Proposed Predis API (mirrors `httl`):

```php
/**
 * @method array sttl(string $key, array $members)
 */
$client->sttl('myset', ['a', 'b']);   // STTL myset MEMBERS 2 a b
```

- `Predis\Command\Redis\STTL` extends `PrefixableCommand`, prefixes first argument. `setArguments()` tolerates a
  missing members array so the cluster slot tests can instantiate it with `['key']` only.
- STTL will be the base class for SPTTL, SEXPIRETIME, SPEXPIRETIME and SPERSIST, which share the exact argument
  shape and override only `getId()`.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset EX 10 MEMBERS 1 a
(integer) 1
> SADDEX myset MEMBERS 1 b
(integer) 1
> STTL myset MEMBERS 3 a b c
1) (integer) 10
2) (integer) -1
3) (integer) -2
> STTL nosuchkey MEMBERS 1 a
1) (integer) -2
```

## Test plan

Disconnected:
- Argument transformation `['key', ['a', 'b']]` → `['key', 'MEMBERS', 2, 'a', 'b']`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`):
- Member with `EX 10` returns 10, member without expiration returns -1, unknown member returns -2, missing key
  returns -2
