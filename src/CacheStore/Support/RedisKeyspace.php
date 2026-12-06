<?php

namespace Silviooosilva\CacheerPhp\CacheStore\Support;

use Silviooosilva\CacheerPhp\Helpers\CacheerHelper;

/**
 * Handles namespacing and TTL resolution for Redis cache keys.
 */
final class RedisKeyspace
{
    /**
     * @var string
     */
    private string $namespace;

    /**
     * @var int|null
     */
    private ?int $defaultTTL;

    /**
     * @param string $namespace
     * @param int|null $defaultTTL
     *
     * @return void
     */
    public function __construct(string $namespace = '', ?int $defaultTTL = null)
    {
        $this->namespace = $namespace;
        $this->defaultTTL = $defaultTTL;
    }

    /**
     * @param string $key
     * @param string $namespace
     *
     * @return string
     */
    public function build(string $key, string $namespace = ''): string
    {
        return $this->namespace . ($namespace ? $namespace . ':' : '') . $key;
    }

    /**
     * The store-wide key prefix (the `namespace` option); '' when none is set.
     *
     * @return string
     */
    public function prefix(): string
    {
        return $this->namespace;
    }

    /**
     * A SCAN MATCH pattern for every key under the prefix and $namespace.
     *
     * Glob characters in the prefix and namespace are escaped so they match
     * literally: a prefix of 'app*:' must not also match 'app_b:' keys.
     *
     * @param string $namespace
     *
     * @return string
     */
    public function pattern(string $namespace = ''): string
    {
        return addcslashes($this->build('', $namespace), '\\*?[]') . '*';
    }

    /**
     * @param string $tag
     *
     * @return string
     */
    public function tagKey(string $tag): string
    {
        return 'tag:' . $tag;
    }

    /**
     * @param string|int|null $ttl
     *
     * @return int|null
     */
    public function resolveTTL(string|int|null $ttl): ?int
    {
        return CacheerHelper::normalizeTtl($ttl, $this->defaultTTL);
    }
}
