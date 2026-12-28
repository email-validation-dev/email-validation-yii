<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Cache;

use yii\caching\CacheInterface;

/** A Yii 2 app's cache component (`yii\caching\CacheInterface`; its get() answers false for a missing key). */
final class Yii2Store implements Store
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function get(string $key): mixed
    {
        $value = $this->cache->get($key);

        return $value === false ? null : $value;
    }

    public function set(string $key, string $value, int $ttl): void
    {
        $this->cache->set($key, $value, $ttl);
    }
}
