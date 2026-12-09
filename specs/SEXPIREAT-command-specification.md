# SEXPIREAT command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SEXPIREAT sets an absolute expiration, as a Unix timestamp in seconds, on one or more members of a set. Same
conditions and reply codes as SEXPIRE. A timestamp in the past deletes the member immediately (reply `2`). Mirrors
HEXPIREAT for hash fields.

## Command API

```
SEXPIREAT key unix-time-seconds [NX | XX | GT | LT] MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- unix-time-seconds. Absolute expiration as a Unix timestamp in seconds.
- NX / XX / GT / LT. Same conditions as SEXPIRE.
- MEMBERS nummembers member [member ...]. Members to expire, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `0` condition not met
- `1` expiration set or updated
- `2` member deleted because the time is in the past

Proposed Predis API (mirrors `hexpireat`):

```php
/**
 * @method array sexpireat(string $key, int $unixTimeSeconds, array $members, ?string $flag = null)
 */
$client->sexpireat('myset', time() + 60, ['a', 'b']);        // SEXPIREAT myset <ts> MEMBERS 2 a b
$client->sexpireat('myset', time() + 60, ['a', 'b'], 'NX');  // SEXPIREAT myset <ts> NX MEMBERS 2 a b
```

- `Predis\Command\Redis\SEXPIREAT` extends `SEXPIRE` and overrides only `getId()`.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset MEMBERS 2 a b
(integer) 1
> SEXPIREAT myset 1893456000 MEMBERS 3 a b c
1) (integer) 1
2) (integer) 1
3) (integer) -2
> SEXPIREAT myset 1893456000 NX MEMBERS 1 a
1) (integer) 0
> SEXPIREAT myset 1 MEMBERS 1 b
1) (integer) 2
> SMEMBERS myset
1) "a"
```

## Test plan

Disconnected:
- Argument transformation with members only, lowercase flag, members + flag (data provider)
- Unsupported flag throws `UnexpectedValueException`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`, timestamps computed at run time):
- Expire all / partial / unknown members with `time() + 1`, sleep 2s, assert `SMEMBERS` (data provider, `@group slow`)
- Past timestamp returns `2` and removes the member immediately
- Flags: NX / XX / GT / LT return 1 or 0 as expected; missing key returns -2
