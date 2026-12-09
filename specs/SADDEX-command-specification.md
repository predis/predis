# SADDEX command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SADDEX adds one or more members to a set and optionally sets their expiration in the same call. Existing members get
their expiration set, or discarded unless `KEEPTTL` is given. An expiration in the past deletes the members. Optional
`MNX`/`MXX` conditions are all-or-nothing over the whole member list. Redis describes it as "HSETEX without a value".

## Command API

```
SADDEX key [MNX | MXX] [EX seconds | PX milliseconds | EXAT unix-time-seconds | PXAT unix-time-milliseconds | KEEPTTL]
       MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- MNX. Only add when none of the members exist.
- MXX. Only update when all of the members already exist.
- EX seconds / PX milliseconds. Relative TTL.
- EXAT / PXAT unix-time. Absolute expiration.
- KEEPTTL. Keep existing expiration of members that already exist.
- MEMBERS nummembers member [member ...]. Members to add, prefixed by their count.

Order on the wire is fixed: condition, then expiration, then `MEMBERS`.

Response Format:
RESP2/RESP3 - Integer:
- `0` no member was added, updated or deleted (MNX/MXX condition not met, or nothing changed)
- `1` at least one member was added, updated or deleted

Proposed Predis API (mirrors `hsetex`):

```php
/**
 * @method int saddex(string $key, array $members, string $condition = SADDEX::COND_NULL, string $ttlModifier = SADDEX::TTL_NULL, int|bool $ttlModifierValue = false)
 */
$client->saddex('myset', ['a', 'b']);                                   // SADDEX myset MEMBERS 2 a b
$client->saddex('myset', ['a', 'b'], SADDEX::COND_MNX);                 // SADDEX myset MNX MEMBERS 2 a b
$client->saddex('myset', ['a'], SADDEX::COND_NULL, SADDEX::TTL_EX, 10); // SADDEX myset EX 10 MEMBERS 1 a
$client->saddex('myset', ['a'], SADDEX::COND_MXX, SADDEX::TTL_KEEP_TTL); // SADDEX myset MXX KEEPTTL MEMBERS 1 a
```

Constants on `Predis\Command\Redis\SADDEX`:
- `COND_NULL = ''`, `COND_MNX = 'mnx'`, `COND_MXX = 'mxx'`
- `TTL_NULL = ''`, `TTL_EX = 'ex'`, `TTL_PX = 'px'`, `TTL_EXAT = 'exat'`, `TTL_PXAT = 'pxat'`, `TTL_KEEP_TTL = 'keepttl'`

Validation (same as HSETEX): unknown condition or TTL modifier throws `UnexpectedValueException`; a TTL modifier
other than `KEEPTTL` without an integer value throws `UnexpectedValueException`.

- Class extends `PrefixableCommand`, prefixes first argument.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset EX 10 MEMBERS 2 a b
(integer) 1
> STTL myset MEMBERS 2 a b
1) (integer) 10
2) (integer) 10
> SADDEX myset MNX MEMBERS 2 a c
(integer) 0
> SADDEX myset MXX KEEPTTL MEMBERS 2 a b
(integer) 1
> SADDEX myset MEMBERS 1 a
(integer) 1
> STTL myset MEMBERS 1 a
1) (integer) -1
```

## Test plan

Disconnected:
- Argument transformation (data provider): members only; condition only; EX/PX/EXAT/PXAT with value; KEEPTTL;
  condition + TTL; lowercase/uppercase modifier input
- Unknown condition, unknown TTL modifier, and TTL modifier without value each throw `UnexpectedValueException`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`):
- Add members with `EX 1`, assert 1 returned, sleep 2s, assert set empty (`@group slow`)
- MNX returns 1 on a fresh key and 0 when any member exists
- MXX returns 0 when a member is missing and 1 when all exist
- `KEEPTTL` on an existing expiring member returns 0 (nothing changed) and keeps the TTL (`sexpire ... XX` returns 1)
- Plain `saddex` on an expiring member returns 1 and drops its TTL (`sexpire ... XX` returns 0)
