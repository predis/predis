# SPEXPIRETIME command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SPEXPIRETIME returns the absolute expiration time of one or more set members as a Unix timestamp in milliseconds.
Identical to SEXPIRETIME except for the time unit. Mirrors HPEXPIRETIME for hash fields.

## Command API

```
SPEXPIRETIME key MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- MEMBERS nummembers member [member ...]. Members to inspect, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `-1` member exists but has no expiration
- `>= 1` expiration as a Unix timestamp in milliseconds

Proposed Predis API (mirrors `hpexpiretime`):

```php
/**
 * @method array spexpiretime(string $key, array $members)
 */
$client->spexpiretime('myset', ['a', 'b']);   // SPEXPIRETIME myset MEMBERS 2 a b
```

- `Predis\Command\Redis\SPEXPIRETIME` extends `STTL` and overrides only `getId()`.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset PXAT 1893456000000 MEMBERS 1 a
(integer) 1
> SADDEX myset MEMBERS 1 b
(integer) 1
> SPEXPIRETIME myset MEMBERS 3 a b c
1) (integer) 1893456000000
2) (integer) -1
3) (integer) -2
```

## Test plan

Disconnected:
- Argument transformation `['key', ['a', 'b']]` → `['key', 'MEMBERS', 2, 'a', 'b']`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`):
- Member added with `PXAT <ts>` returns exactly `<ts>`, member without expiration returns -1, unknown member
  returns -2, missing key returns -2
