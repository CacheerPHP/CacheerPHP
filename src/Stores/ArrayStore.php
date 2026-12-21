<?php

declare(strict_types=1);

namespace Silviooosilva\CacheerPhp\Stores;

use Silviooosilva\CacheerPhp\Contracts\AtomicStore;
use Silviooosilva\CacheerPhp\Contracts\BatchStore;
use Silviooosilva\CacheerPhp\Contracts\Clock;
use Silviooosilva\CacheerPhp\Contracts\FlushableScopeStore;
use Silviooosilva\CacheerPhp\Contracts\InspectableStore;
use Silviooosilva\CacheerPhp\Contracts\Lock;
use Silviooosilva\CacheerPhp\Contracts\LockingStore;
use Silviooosilva\CacheerPhp\Contracts\PrunableStore;
use Silviooosilva\CacheerPhp\Contracts\Store;
use Silviooosilva\CacheerPhp\Contracts\TaggableStore;
use Silviooosilva\CacheerPhp\Contracts\TouchStore;
use Silviooosilva\CacheerPhp\Exceptions\StoreOperationFailedException;
use Silviooosilva\CacheerPhp\Kernel\CacheEntry;
use Silviooosilva\CacheerPhp\Kernel\Key;
use Silviooosilva\CacheerPhp\Kernel\Scope;
use Silviooosilva\CacheerPhp\Kernel\Ttl;
use Silviooosilva\CacheerPhp\Stores\Support\CounterArithmetic;
use Silviooosilva\CacheerPhp\Stores\Support\InProcessLock;
use Silviooosilva\CacheerPhp\Stores\Support\InProcessLockRegistry;
use Silviooosilva\CacheerPhp\Support\SystemClock;
use UnexpectedValueException;

/**
 * Service-free executable reference for the v6 store contracts.
 */
final class ArrayStore implements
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
     * @var array<string, CacheEntry>
     */
    private array $items = [];

    /**
     * Tag => key identities. Membership lasts until the entry is deleted or
     * cleared; it survives overwrites and expiry, as on every store.
     *
     * @var array<string, array<string, true>>
     */
    private array $tags = [];

    /**
     * Key identity => tags: the reverse of $tags, so ending an entry drops its
     * memberships without scanning every tag.
     *
     * @var array<string, array<string, true>>
     */
    private array $tagsByKey = [];

    /**
     * @var InProcessLockRegistry
     */
    private readonly InProcessLockRegistry $locks;

    /**
     * @param Clock $clock
     */
    public function __construct(private readonly Clock $clock = new SystemClock())
    {
        $this->locks = new InProcessLockRegistry($this->clock);
    }

    /**
     * @param Key $key
     * @return CacheEntry
     */
    public function get(Key $key): CacheEntry
    {
        $identity = $key->identity();
        $entry = $this->items[$identity] ?? null;

        if ($entry === null) {
            return CacheEntry::miss($key);
        }

        if ($entry->isExpired($this->clock)) {
            unset($this->items[$identity]);

            return CacheEntry::miss($key);
        }

        return $entry;
    }

    /**
     * @param Key $key
     * @param mixed $value
     * @param Ttl $ttl
     */
    public function set(Key $key, mixed $value, Ttl $ttl): void
    {
        $createdAt = $this->clock->now();
        $this->items[$key->identity()] = CacheEntry::hit(
            $key,
            $value,
            $createdAt,
            $ttl->expiresAt($this->clock),
        );
    }

    /**
     * @param Key $key
     * @return bool
     */
    public function delete(Key $key): bool
    {
        // Deleting ends the entry's tag membership even when it already expired.
        $this->forgetTags($key->identity());

        if ($this->get($key)->isMiss()) {
            return false;
        }

        unset($this->items[$key->identity()]);

        return true;
    }

    public function clear(): void
    {
        $this->items = [];
        $this->tags = [];
        $this->tagsByKey = [];
    }

    /**
     * @param iterable<Key> $keys
     * @return list<CacheEntry>
     */
    public function getMany(iterable $keys): array
    {
        $entries = [];

        foreach ($keys as $key) {
            $entries[] = $this->get($key);
        }

        return $entries;
    }

    /**
     * @param iterable $entries
     * @param Ttl $ttl
     */
    public function setMany(iterable $entries, Ttl $ttl): void
    {
        $normalized = [];

        foreach ($entries as $entry) {
            $normalized[] = [
                'key'   => $entry['key'],
                'value' => $entry['value'],
            ];
        }

        $createdAt = $this->clock->now();
        $expiresAt = $ttl->expiresAt($this->clock);

        foreach ($normalized as $entry) {
            $key = $entry['key'];
            $this->items[$key->identity()] = CacheEntry::hit(
                $key,
                $entry['value'],
                $createdAt,
                $expiresAt,
            );
        }
    }

    /**
     * @param iterable<Key> $keys
     * @return bool
     */
    public function deleteMany(iterable $keys): bool
    {
        $deleted = true;

        foreach ($keys as $key) {
            $deleted = $this->delete($key) && $deleted;
        }

        return $deleted;
    }

    /**
     * @param Key $key
     * @param Ttl $ttl
     * @return bool
     */
    public function touch(Key $key, Ttl $ttl): bool
    {
        $entry = $this->get($key);
        if ($entry->isMiss()) {
            return false;
        }

        $this->items[$key->identity()] = CacheEntry::hit(
            $key,
            $entry->value(),
            $entry->createdAt() ?? $this->clock->now(),
            $ttl->expiresAt($this->clock),
        );

        return true;
    }

    /**
     * @return int
     */
    public function prune(): int
    {
        $removed = 0;

        foreach ($this->items as $identity => $entry) {
            if (!$entry->isExpired($this->clock)) {
                continue;
            }

            unset($this->items[$identity]);
            $removed++;
        }

        // PHP arrays keep their peak capacity after unset(), so a store that
        // shed most of its entries would still hold their memory. Rebuilding
        // the array once at least half of it is gone releases that space.
        if ($removed > 0 && $removed >= count($this->items)) {
            $this->items = array_slice($this->items, 0, null, true);
        }

        return $removed;
    }

    /**
     * @param ?Scope $scope
     * @return iterable<CacheEntry>
     */
    public function entries(?Scope $scope = null): iterable
    {
        $this->prune();
        $scope ??= Scope::root();

        foreach ($this->items as $entry) {
            if ($scope->contains($entry->key()->scope())) {
                yield $entry;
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

        foreach ($this->items as $identity => $entry) {
            if ($scope->contains($entry->key()->scope())) {
                unset($this->items[$identity]);
                $this->forgetTags($identity);
            }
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

        $identity = $key->identity();
        foreach ($tags as $tag) {
            $this->tags[$tag][$identity] = true;
            $this->tagsByKey[$identity][$tag] = true;
        }
    }

    /**
     * @param string $tag
     * @return int
     */
    public function clearTag(string $tag): int
    {
        $removed = 0;

        foreach (array_keys($this->tags[$tag] ?? []) as $identity) {
            if (isset($this->items[$identity])) {
                unset($this->items[$identity]);
                $removed++;
            }

            // The entry is gone, so it leaves its other tags too.
            $this->forgetTags($identity);
        }

        unset($this->tags[$tag]);

        return $removed;
    }

    /**
     * @param string $identity
     */
    private function forgetTags(string $identity): void
    {
        foreach (array_keys($this->tagsByKey[$identity] ?? []) as $tag) {
            unset($this->tags[$tag][$identity]);

            if ($this->tags[$tag] === []) {
                unset($this->tags[$tag]);
            }
        }

        unset($this->tagsByKey[$identity]);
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

        $this->items[$key->identity()] = CacheEntry::hit($key, $next, $this->clock->now(), $expiresAt);

        return $next;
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
        $entry = $this->get($key);

        if ($entry->isMiss() || $entry->value() !== $expected) {
            return false;
        }

        $expiresAt = $ttl === null ? $entry->expiresAt() : $ttl->expiresAt($this->clock);
        $this->items[$key->identity()] = CacheEntry::hit($key, $value, $this->clock->now(), $expiresAt);

        return true;
    }

    /**
     * @param string $name
     * @param Ttl $ttl
     * @return Lock
     */
    public function lock(string $name, Ttl $ttl): Lock
    {
        return new InProcessLock($this->locks, $this->clock, $name, $ttl);
    }
}
