<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;

/**
 * In-memory PSR-16 cache used when no cache is given. It lives as long as
 * the process, which is enough to reuse an MPL access token across calls
 * within one request or worker.
 */
final class ArrayCache implements CacheInterface
{
    /** @var array<string, array{value: mixed, expires: ?int}> */
    private array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->has($key)) {
            return $default;
        }

        return $this->items[$key]['value'];
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $seconds = match (true) {
            $ttl === null => null,
            $ttl instanceof DateInterval => (new DateTimeImmutable)->add($ttl)->getTimestamp() - time(),
            default => $ttl,
        };

        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $this->items[$key] = ['value' => $value, 'expires' => $seconds === null ? null : time() + $seconds];

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    /**
     * @param  iterable<string>  $keys
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /**
     * @param  iterable<string, mixed>  $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /**
     * @param  iterable<string>  $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        if (! array_key_exists($key, $this->items)) {
            return false;
        }

        $expires = $this->items[$key]['expires'];

        if ($expires !== null && $expires <= time()) {
            unset($this->items[$key]);

            return false;
        }

        return true;
    }
}
