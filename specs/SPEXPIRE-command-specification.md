# SPEXPIRE command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SPEXPIRE sets a time-to-live, in milliseconds, on one or more members of a set. Identical to SEXPIRE except for the
time unit. Mirrors HPEXPIRE for hash fields.

## Command API

```
SPEXPIRE key milliseconds [NX | XX | GT | LT] MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- milliseconds. Relative TTL in milliseconds.
- NX / XX / GT / LT. Same conditions as SEXPIRE.
- MEMBERS nummembers member [member ...]. Members to expire, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `0` condition not met
- `1` expiration set or updated
- `2` member deleted because the time is in the past

Proposed Predis API (mirrors `hpexpire`):

```php
/**
 * @method array spexpire(string $key, int $milliseconds, array $members, ?string $flag = null)
 */
$client->spexpire('myset', 500, ['a', 'b']);        // SPEXPIRE myset 500 MEMBERS 2 a b
$client->spexpire('myset', 500, ['a', 'b'], 'GT');  // SPEXPIRE myset 500 GT MEMBERS 2 a b
```

- `Predis\Command\Redis\SPEXPIRE` extends `SEXPIRE` and overrides only `getId()`; argument handling and flag
  validation are inherited.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset MEMBERS 2 a b
(integer) 1
> SPEXPIRE myset 500 MEMBERS 3 a b c
1) (integer) 1
2) (integer) 1
3) (integer) -2
> SPEXPIRE myset 1000 NX MEMBERS 1 a
1) (integer) 0
> SPEXPIRE nosuchkey 500 MEMBERS 1 a
1) (integer) -2
```

## Test plan

Disconnected:
- Argument transformation with members only, lowercase flag, members + flag (data provider)
- Unsupported flag throws `UnexpectedValueException`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`):
- Expire all / partial / unknown members with a 100ms TTL, sleep 200ms, assert `SMEMBERS` (data provider, `@group slow`)
- Flags: NX / XX / GT / LT return 1 or 0 as expected; missing key returns -2
