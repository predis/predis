# SEXPIRE command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SEXPIRE sets a time-to-live, in seconds, on one or more members of a set. When the TTL elapses the member is removed
from the set. An optional condition restricts when the expiration is applied. If the given time is in the past the
member is deleted immediately. This mirrors HEXPIRE for hash fields.

## Command API

```
SEXPIRE key seconds [NX | XX | GT | LT] MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- seconds. Relative TTL in seconds.
- NX. Set expiration only when the member has no expiration.
- XX. Set expiration only when the member already has an expiration.
- GT. Set expiration only when the new expiration is greater than the current one.
- LT. Set expiration only when the new expiration is less than the current one.
- MEMBERS nummembers member [member ...]. Members to expire, prefixed by their count. Note the token is `MEMBERS`
  (hash commands use `FIELDS`).

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `0` condition (NX/XX/GT/LT) not met
- `1` expiration set or updated
- `2` member deleted because the time is in the past

Proposed Predis API (mirrors `hexpire`):

```php
/**
 * @method array sexpire(string $key, int $seconds, array $members, ?string $flag = null)
 */
$client->sexpire('myset', 10, ['a', 'b']);         // SEXPIRE myset 10 MEMBERS 2 a b
$client->sexpire('myset', 10, ['a', 'b'], 'NX');   // SEXPIRE myset 10 NX MEMBERS 2 a b
```

- `$flag` is case-insensitive, validated against NX/XX/GT/LT; anything else throws `UnexpectedValueException`.
- Class `Predis\Command\Redis\SEXPIRE` extends `PrefixableCommand`, prefixes first argument.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`
  (`keys-set-member` group in both cluster strategy tests, mirroring `keys-hash-field`).

## Redis-CLI examples

```
> SADD myset a b
(integer) 2
> SEXPIRE myset 10 MEMBERS 3 a b c
1) (integer) 1
2) (integer) 1
3) (integer) -2
> SEXPIRE myset 20 NX MEMBERS 1 a
1) (integer) 0
> SEXPIRE myset 20 GT MEMBERS 1 a
1) (integer) 1
> SEXPIRE nosuchkey 10 MEMBERS 1 a
1) (integer) -2
```

## Test plan

Disconnected:
- Argument transformation with members only, with lowercase flag, and with members + flag (data provider)
- Unsupported flag throws `UnexpectedValueException`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`):
- Expire all members with 1s TTL, sleep, assert `SMEMBERS` empty; partial members expire; unknown members return -2 (data provider, `@group slow`)
- Flags: NX returns 0 on already-expiring members, XX returns 1, GT/LT return 1 or 0 depending on current TTL; missing key returns -2
