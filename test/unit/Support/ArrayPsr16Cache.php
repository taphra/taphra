<?php

/**
 * Minimal in-memory PSR-16 cache for tests (honours TTL in seconds).
 */
class ArrayPsr16Cache implements \Psr\SimpleCache\CacheInterface
{
    /** @var array<string, array{0: mixed, 1: int|null}> key => [value, expiry or null] */
    public array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->has($key)) {
            return $default;
        }
        return $this->items[$key][0];
    }

    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        $expires = null;
        if ($ttl instanceof \DateInterval) {
            $expires = (new \DateTimeImmutable())->add($ttl)->getTimestamp();
        } elseif (is_int($ttl)) {
            $expires = time() + $ttl;
        }
        $this->items[$key] = [$value, $expires];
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

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->get($key, $default);
        }
        return $out;
    }

    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }

    public function has(string $key): bool
    {
        if (!isset($this->items[$key])) {
            return false;
        }
        $expires = $this->items[$key][1];
        if ($expires !== null && $expires <= time()) {
            unset($this->items[$key]);
            return false;
        }
        return true;
    }
}
