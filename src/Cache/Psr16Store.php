<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Cache;

use Psr\SimpleCache\CacheInterface;

/** A Yii 3 app's cache (any PSR-16 `Psr\SimpleCache\CacheInterface`, such as yiisoft/cache). */
final class Psr16Store implements Store
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function get(string $key): mixed
    {
        return $this->cache->get($key);
    }

    public function set(string $key, string $value, int $ttl): void
    {
        $this->cache->set($key, $value, $ttl);
    }
}
