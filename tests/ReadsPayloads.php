<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests;

/**
 * Typed readers for decoded request payloads in assertions.
 */
trait ReadsPayloads
{
    /**
     * Walks a decoded payload key by key, failing the test when a step is
     * not an array or the key is missing.
     */
    protected static function at(mixed $data, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($data, sprintf('Expected an array before key "%s".', $key));
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function arrayAt(mixed $data, int|string ...$path): array
    {
        $value = self::at($data, ...$path);
        self::assertIsArray($value);

        return $value;
    }

    protected static function stringAt(mixed $data, int|string ...$path): string
    {
        $value = self::at($data, ...$path);
        self::assertIsString($value);

        return $value;
    }
}
