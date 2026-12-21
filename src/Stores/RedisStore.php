<?php

declare(strict_types=1);

namespace Silviooosilva\CacheerPhp\Stores;

use InvalidArgumentException;
use RuntimeException;
use Silviooosilva\CacheerPhp\Config\PipelineConfig;
use Silviooosilva\CacheerPhp\Contracts\AtomicStore;
use Silviooosilva\CacheerPhp\Contracts\BatchStore;
use Silviooosilva\CacheerPhp\Contracts\Clock;
use Silviooosilva\CacheerPhp\Contracts\FlushableScopeStore;
use Silviooosilva\CacheerPhp\Contracts\InspectableStore;
use Silviooosilva\CacheerPhp\Contracts\KeyEncoder;
use Silviooosilva\CacheerPhp\Contracts\Lock;
use Silviooosilva\CacheerPhp\Contracts\LockingStore;
use Silviooosilva\CacheerPhp\Contracts\PrunableStore;
use Silviooosilva\CacheerPhp\Contracts\RedisConnection;
use Silviooosilva\CacheerPhp\Contracts\Store;
use Silviooosilva\CacheerPhp\Contracts\TaggableStore;
use Silviooosilva\CacheerPhp\Contracts\TouchStore;
use Silviooosilva\CacheerPhp\Exceptions\StoreOperationFailedException;
use Silviooosilva\CacheerPhp\Kernel\CacheEntry;
use Silviooosilva\CacheerPhp\Kernel\Key;
use Silviooosilva\CacheerPhp\Kernel\Scope;
use Silviooosilva\CacheerPhp\Kernel\Ttl;
use Silviooosilva\CacheerPhp\Storage\EnvelopeCodec;
use Silviooosilva\CacheerPhp\Storage\KeyEncoder\HashingKeyEncoder;
use Silviooosilva\CacheerPhp\Stores\Support\CounterArithmetic;
use Silviooosilva\CacheerPhp\Stores\Support\RedisLock;
use Silviooosilva\CacheerPhp\Stores\Support\StoredRecord;
use Silviooosilva\CacheerPhp\Support\SystemClock;
use UnexpectedValueException;

/**
 * Redis-backed store driven by an injected connection adapter.
 *
 * Expiry is authoritative in the stored record (checked against the injected
 * clock) with a Redis TTL as an eviction backstop, so behavior is deterministic
 * under a fake clock and memory is still reclaimed in production. Every
 * keyspace traversal uses SCAN confined to this store's prefix — never the
 * blocking KEYS — and counters use a lock-guarded read-modify-write because the
 * stored values are opaque encoded envelopes rather than plain integers.
 */
final class RedisStore implements
    Store,
    BatchStore,
    TouchStore,
    PrunableStore,
    InspectableStore,
    FlushableScopeStore,
    TaggableStore,
    AtomicStore,
    LockingStore
{
    /**
     * The keyspace markers this store places after its prefix.
     */
    private const MARKERS = ['e', 't', 'l', 'lk', 'kt'];

    /**
     * Ends one entry: removes it from every tag set its membership set lists
     * (except one the caller is deleting anyway), then deletes the entry and the
     * membership set. Returns how many entries were deleted (0 or 1).
     *
     * KEYS[1] entry, KEYS[2] its membership set; ARGV[1] tag key prefix,
     * ARGV[2] the tag to skip (or '').
     */
    private const END_ENTRY = <<<'LUA'
        for _, tag in ipairs(redis.call('SMEMBERS', KEYS[2])) do
            if tag ~= ARGV[2] then
                redis.call('SREM', ARGV[1] .. tag, KEYS[1])
            end
        end
        local removed = redis.call('DEL', KEYS[1])
        redis.call('DEL', KEYS[2])
        return removed
        LUA;

    /**
     * Writes a batch in one round trip. KEYS are entry keys; ARGV[1] is the
     * TTL in milliseconds (0 = none) and ARGV[i + 1] the record for KEYS[i].
     */
    private const SET_MANY = <<<'LUA'
        local ttl = tonumber(ARGV[1])
        for i, key in ipairs(KEYS) do
            if ttl > 0 then
                redis.call('SET', key, ARGV[i + 1], 'PX', ttl)
            else
                redis.call('SET', key, ARGV[i + 1])
            end
        end
        return #KEYS
        LUA;

    /**
     * Ends a batch of entries in one round trip, as END_ENTRY does for one:
     * KEYS[1..n] are entry keys and KEYS[n+1..2n] their membership sets;
     * ARGV[1] is the tag key prefix and ARGV[2] is n.
     */
    private const END_ENTRIES = <<<'LUA'
        local count = tonumber(ARGV[2])
        local removed = 0
        for i = 1, count do
            local entry = KEYS[i]
            local membership = KEYS[count + i]
            for _, tag in ipairs(redis.call('SMEMBERS', membership)) do
                redis.call('SREM', ARGV[1] .. tag, entry)
            end
            removed = removed + redis.call('DEL', entry)
            redis.call('DEL', membership)
        end
        return removed
        LUA;

    /**
     * Entries per batch script, so one script never blocks Redis for long.
     */
    private const BATCH_CHUNK = 500;

    /**
     * @var EnvelopeCodec
     */
    private readonly EnvelopeCodec $codec;

    /**
     * @var KeyEncoder
     */
    private readonly KeyEncoder $keyEncoder;

    /**
     * @var Clock
     */
    private readonly Clock $clock;

    /**
     * @param RedisConnection $redis
     * @param string $prefix
     * @param ?EnvelopeCodec $codec
     * @param ?KeyEncoder $keyEncoder
     * @param ?Clock $clock
     */
    public function __construct(
        private readonly RedisConnection $redis,
        private readonly string $prefix = 'cacheer',
        ?EnvelopeCodec $codec = null,
        ?KeyEncoder $keyEncoder = null,
        ?Clock $clock = null,
    ) {
        self::assertSafePrefix($this->prefix);
        $this->codec = $codec ?? PipelineConfig::default()->codec();
        $this->keyEncoder = $keyEncoder ?? new HashingKeyEncoder();
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param Key $key
     * @return CacheEntry
     */
    public function get(Key $key): CacheEntry
    {
        $entryKey = $this->entryKey($key);
        $record = $this->readEntry($entryKey);

        if ($record === null) {
            return CacheEntry::miss($key);
        }

        if ($this->isExpired($record->expiresAt)) {
            $this->redis->delete([$entryKey]);

            return CacheEntry::miss($key);
        }

        return CacheEntry::hit($key, $this->codec->decode($record->blob), $record->createdAt, $record->expiresAt);
    }

    /**
     * @param Key $key
     * @param mixed $value
     * @param Ttl $ttl
     */
    public function set(Key $key, mixed $value, Ttl $ttl): void
    {
        $this->write($key, $value, $ttl->expiresAt($this->clock), $ttl->inSeconds());
    }

    /**
     * @param Key $key
     * @return bool
     */
    public function delete(Key $key): bool
    {
        return $this->endEntry($this->entryKey($key)) > 0;
    }

    public function clear(): void
    {
        $this->deleteByPattern($this->pattern('e'));
        $this->deleteByPattern($this->pattern('t'));
        $this->deleteByPattern($this->pattern('kt'));
    }

    /**
     * @param iterable<Key> $keys
     * @return list<CacheEntry>
     */
    public function getMany(iterable $keys): array
    {
        $keyList = $this->keyList($keys);
        if ($keyList === []) {
            return [];
        }

        $raw = $this->redis->getMany(array_map(fn (Key $key): string => $this->entryKey($key), $keyList));

        $entries = [];
        foreach ($keyList as $index => $key) {
            $entries[] = $this->hydrate($key, $raw[$index] ?? null);
        }

        return $entries;
    }

    /**
     * @param iterable $entries
     * @param Ttl $ttl
     */
    public function setMany(iterable $entries, Ttl $ttl): void
    {
        $now = $this->clock->now();
        $expiresAt = $ttl->expiresAt($this->clock);
        $seconds = $ttl->inSeconds();

        // Encode every value before sending anything, then write each chunk in
        // one round trip instead of one per entry.
        $keys = [];
        $records = [];
        foreach ($entries as $entry) {
            $keys[] = $this->entryKey($entry['key']);
            $records[] = StoredRecord::forKey($entry['key'], $now, $expiresAt, $this->codec->encode($entry['value']))->toString();
        }

        foreach (array_chunk(array_keys($keys), self::BATCH_CHUNK) as $chunk) {
            $this->redis->eval(
                self::SET_MANY,
                array_map(static fn (int $i): string => $keys[$i], $chunk),
                [(string) ($seconds === null ? 0 : $seconds * 1000), ...array_map(static fn (int $i): string => $records[$i], $chunk)],
            );
        }
    }

    /**
     * @param iterable<Key> $keys
     * @return bool
     */
    public function deleteMany(iterable $keys): bool
    {
        $entryKeys = array_map(fn (Key $key): string => $this->entryKey($key), $this->keyList($keys));
        $removed = 0;

        foreach (array_chunk($entryKeys, self::BATCH_CHUNK) as $chunk) {
            $removed += (int) $this->redis->eval(
                self::END_ENTRIES,
                [...$chunk, ...array_map($this->membershipKey(...), $chunk)],
                [$this->prefix . ':t:', (string) count($chunk)],
            );
        }

        // True only if every key had an entry, as deleting one by one reports.
        return $removed === count($entryKeys);
    }

    /**
     * @param Key $key
     * @param Ttl $ttl
     * @return bool
     */
    public function touch(Key $key, Ttl $ttl): bool
    {
        $record = $this->readEntry($this->entryKey($key));

        if ($record === null || $this->isExpired($record->expiresAt)) {
            return false;
        }

        $this->persist(
            StoredRecord::forKey($key, $record->createdAt, $ttl->expiresAt($this->clock), $record->blob),
            $ttl->inSeconds(),
        );

        return true;
    }

    /**
     * @return int
     */
    public function prune(): int
    {
        $removed = 0;

        foreach ($this->redis->scan($this->pattern('e')) as $entryKey) {
            $record = $this->readEntry($entryKey);
            if ($record !== null && $this->isExpired($record->expiresAt)) {
                $removed += $this->redis->delete([$entryKey]);
            }
        }

        return $removed;
    }

    /**
     * @param ?Scope $scope
     * @return iterable<CacheEntry>
     */
    public function entries(?Scope $scope = null): iterable
    {
        $scope ??= Scope::root();

        foreach ($this->redis->scan($this->pattern('e')) as $entryKey) {
            $record = $this->readEntry($entryKey);
            if ($record === null || $this->isExpired($record->expiresAt)) {
                continue;
            }

            $key = $record->key();
            if ($scope->contains($key->scope())) {
                yield CacheEntry::hit($key, $this->codec->decode($record->blob), $record->createdAt, $record->expiresAt);
            }
        }
    }

    /**
     * @param Scope $scope
     */
    public function clearScope(Scope $scope): void
    {
        if ($scope->isRoot()) {
            $this->clear();

            return;
        }

        $doomed = [];
        foreach ($this->redis->scan($this->pattern('e')) as $entryKey) {
            $record = $this->readEntry($entryKey);
            if ($record !== null && $scope->contains($record->key()->scope())) {
                $doomed[] = $entryKey;
            }
        }

        foreach ($doomed as $entryKey) {
            $this->endEntry($entryKey);
        }
    }

    /**
     * @param Key $key
     * @param string ...$tags
     */
    public function tag(Key $key, string ...$tags): void
    {
        // Tags group stored entries; a key with no live entry has nothing to group.
        if ($this->get($key)->isMiss()) {
            return;
        }

        $entryKey = $this->entryKey($key);
        foreach ($tags as $tag) {
            $this->redis->sAdd($this->tagKey($tag), $entryKey);
            $this->redis->sAdd($this->membershipKey($entryKey), $tag);
        }
    }

    /**
     * @param string $tag
     * @return int
     */
    public function clearTag(string $tag): int
    {
        $removed = 0;
        foreach ($this->redis->sMembers($this->tagKey($tag)) as $entryKey) {
            // The entry also leaves its other tags; this tag's set goes below.
            $removed += $this->endEntry($entryKey, except: $tag);
        }

        $this->redis->delete([$this->tagKey($tag)]);

        return $removed;
    }

    /**
     * @param Key $key
     * @param int $amount
     * @param ?int $initial
     * @param ?Ttl $ttl
     * @return int
     */
    public function increment(Key $key, int $amount = 1, ?int $initial = null, ?Ttl $ttl = null): int
    {
        return $this->guarded('increment', $key, function () use ($key, $amount, $initial, $ttl): int {
            $entry = $this->get($key);

            if ($entry->isHit()) {
                $current = $entry->value();
                if (!is_int($current)) {
                    throw new StoreOperationFailedException(
                        'increment',
                        $key,
                        new UnexpectedValueException('Cannot increment a non-integer cache value.'),
                    );
                }
                $next = CounterArithmetic::add($key, $current, $amount);
                $expiresAt = $ttl === null ? $entry->expiresAt() : $ttl->expiresAt($this->clock);
            } else {
                $next = CounterArithmetic::add($key, $initial ?? 0, $amount);
                $expiresAt = $ttl?->expiresAt($this->clock);
            }

            $this->write($key, $next, $expiresAt, $this->remainingSeconds($expiresAt));

            return $next;
        });
    }

    /**
     * @param Key $key
     * @param mixed $expected
     * @param mixed $value
     * @param ?Ttl $ttl
     * @return bool
     */
    public function compareAndSwap(Key $key, mixed $expected, mixed $value, ?Ttl $ttl = null): bool
    {
        return $this->guarded('compareAndSwap', $key, function () use ($key, $expected, $value, $ttl): bool {
            $entry = $this->get($key);

            if ($entry->isMiss() || $entry->value() !== $expected) {
                return false;
            }

            $expiresAt = $ttl === null ? $entry->expiresAt() : $ttl->expiresAt($this->clock);
            $this->write($key, $value, $expiresAt, $this->remainingSeconds($expiresAt));

            return true;
        });
    }

    /**
     * @param string $name
     * @param Ttl $ttl
     * @return Lock
     */
    public function lock(string $name, Ttl $ttl): Lock
    {
        return new RedisLock($this->redis, $this->clock, $this->prefix . ':l:' . $name, $ttl);
    }

    /**
     * Runs a read-modify-write under this key's lock, and refuses to run it at
     * all when the lock cannot be acquired in time.
     *
     * @param string $name
     * @param Key $key
     * @param callable(): mixed $operation
     * @return mixed
     */
    private function guarded(string $name, Key $key, callable $operation): mixed
    {
        $lock = new RedisLock(
            $this->redis,
            $this->clock,
            $this->prefix . ':lk:' . $this->keyEncoder->encode($key),
            Ttl::seconds(30),
        );

        if (!$lock->block(5.0)) {
            throw new StoreOperationFailedException($name, $key, new RuntimeException('Timed out waiting for the key lock.'));
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param Key $key
     * @param mixed $value
     * @param ?int $expiresAt
     * @param ?int $ttlSeconds
     */
    private function write(Key $key, mixed $value, ?int $expiresAt, ?int $ttlSeconds): void
    {
        $this->redis->set(
            $this->entryKey($key),
            StoredRecord::forKey($key, $this->clock->now(), $expiresAt, $this->codec->encode($value))->toString(),
            $ttlSeconds === null ? null : $ttlSeconds * 1000,
        );
    }

    /**
     * @param StoredRecord $record
     * @param ?int $ttlSeconds
     */
    private function persist(StoredRecord $record, ?int $ttlSeconds): void
    {
        $this->redis->set(
            $this->entryKey($record->key()),
            $record->toString(),
            $ttlSeconds === null ? null : $ttlSeconds * 1000,
        );
    }

    /**
     * @param Key $key
     * @param ?string $raw
     * @return CacheEntry
     */
    private function hydrate(Key $key, ?string $raw): CacheEntry
    {
        $record = $raw === null ? null : StoredRecord::fromString($raw);

        if ($record === null || $this->isExpired($record->expiresAt)) {
            return CacheEntry::miss($key);
        }

        return CacheEntry::hit($key, $this->codec->decode($record->blob), $record->createdAt, $record->expiresAt);
    }

    /**
     * @param string $entryKey
     * @return ?StoredRecord
     */
    private function readEntry(string $entryKey): ?StoredRecord
    {
        $raw = $this->redis->get($entryKey);

        return $raw === null ? null : StoredRecord::fromString($raw);
    }

    /**
     * @param string $pattern
     */
    private function deleteByPattern(string $pattern): void
    {
        $keys = [];
        foreach ($this->redis->scan($pattern) as $key) {
            $keys[] = $key;
            if (count($keys) >= 200) {
                $this->redis->delete($keys);
                $keys = [];
            }
        }

        if ($keys !== []) {
            $this->redis->delete($keys);
        }
    }

    /**
     * @param ?int $expiresAt
     * @return ?int
     */
    private function remainingSeconds(?int $expiresAt): ?int
    {
        return $expiresAt === null ? null : max(1, $expiresAt - $this->clock->now());
    }

    /**
     * @param ?int $expiresAt
     * @return bool
     */
    private function isExpired(?int $expiresAt): bool
    {
        return $expiresAt !== null && $expiresAt <= $this->clock->now();
    }

    /**
     * @param Key $key
     * @return string
     */
    private function entryKey(Key $key): string
    {
        return $this->prefix . ':e:' . $this->keyEncoder->encode($key);
    }

    /**
     * @param string $tag
     * @return string
     */
    private function tagKey(string $tag): string
    {
        return $this->prefix . ':t:' . $tag;
    }

    /**
     * The set of tags an entry belongs to — the reverse of its tag sets.
     *
     * @param string $entryKey
     * @return string
     */
    private function membershipKey(string $entryKey): string
    {
        return $this->prefix . ':kt:' . substr($entryKey, strlen($this->prefix . ':e:'));
    }

    /**
     * @param string $entryKey
     * @param string $except
     * @return int
     */
    private function endEntry(string $entryKey, string $except = ''): int
    {
        return (int) $this->redis->eval(
            self::END_ENTRY,
            [$entryKey, $this->membershipKey($entryKey)],
            [$this->prefix . ':t:', $except],
        );
    }

    /**
     * A SCAN pattern for one of this store's keyspaces. The prefix is escaped so
     * glob metacharacters in it match literally rather than other prefixes.
     *
     * @param string $marker
     * @return string
     */
    private function pattern(string $marker): string
    {
        return addcslashes($this->prefix, '*?[]\\') . ':' . $marker . ':*';
    }

    /**
     * Rejects a prefix that would nest inside another store's keyspace: with
     * "app:e", every key would sit under the entries of a store prefixed "app",
     * whose clear() and SCANs would reach it. Ordinary namespacing ("app:cache")
     * is unaffected.
     *
     * @param string $prefix
     */
    private static function assertSafePrefix(string $prefix): void
    {
        $segments = array_slice(explode(':', $prefix), 1);

        if (array_intersect($segments, self::MARKERS) !== []) {
            throw new InvalidArgumentException(sprintf(
                'Redis prefix "%s" cannot contain the segments ":%s"; they are reserved for the store\'s own keyspaces.',
                $prefix,
                implode('", ":', self::MARKERS),
            ));
        }
    }

    /**
     * @param iterable<Key> $keys
     * @return list<Key>
     */
    private function keyList(iterable $keys): array
    {
        $list = [];
        foreach ($keys as $key) {
            $list[] = $key;
        }

        return $list;
    }
}
