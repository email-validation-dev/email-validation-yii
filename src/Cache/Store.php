<?php

declare(strict_types=1);

namespace EmailValidation\Yii\Cache;

/** Where the checker keeps answers and pauses between requests: the app's cache, through one of the two adapters. */
interface Store
{
    /** The kept value, or null when there is none. */
    public function get(string $key): mixed;

    public function set(string $key, string $value, int $ttl): void;
}
