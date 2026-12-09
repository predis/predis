# SPERSIST command specification

## Supported version

Redis >= 8.12.0 (set member expiration, redis/redis#15938). Tests gated with `@requiresRedisVersion >= 8.11.0`.

## Command description

SPERSIST removes the expiration from one or more set members, making them persistent. Mirrors HPERSIST for hash
fields.

## Command API

```
SPERSIST key MEMBERS nummembers member [member ...]
```

Arguments:
- key. The set key.
- MEMBERS nummembers member [member ...]. Members to persist, prefixed by their count.

Response Format:
RESP2/RESP3 - Array of integers, one per member, in the order given:
- `-2` member (or key) does not exist
- `-1` member exists but has no expiration
- `1` expiration removed

Proposed Predis API (mirrors `hpersist`):

```php
/**
 * @method array spersist(string $key, array $members)
 */
$client->spersist('myset', ['a', 'b']);   // SPERSIST myset MEMBERS 2 a b
```

- `Predis\Command\Redis\SPERSIST` extends `STTL` and overrides only `getId()`. Note: the hash counterpart HPERSIST
  is not prefixable, which looks like an oversight; SPERSIST inherits key prefixing from STTL.
- Registered in `ClusterStrategy` under "commands operating on sets" with `$getKeyFromFirstArgument`, added to the
  `keys-set-member` group in both cluster strategy tests.

## Redis-CLI examples

```
> SADDEX myset EX 100 MEMBERS 1 a
(integer) 1
> SADDEX myset MEMBERS 1 b
(integer) 1
> SPERSIST myset MEMBERS 3 a b c
1) (integer) 1
2) (integer) -1
3) (integer) -2
> STTL myset MEMBERS 1 a
1) (integer) -1
```

## Test plan

Disconnected:
- Argument transformation `['key', ['a', 'b']]` → `['key', 'MEMBERS', 2, 'a', 'b']`
- Key prefixing applies only to the key

Connected (`@requiresRedisVersion >= 8.11.0`, set up with `saddex`):
- Expiring member returns 1 and `sttl` then reports -1; member without expiration returns -1; unknown member
  returns -2; missing key returns -2
