<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use LogicException;

/**
 * Refuses serialize(), unserialize() and clone for objects that hold carrier
 * credentials, so they never end up in a queue payload, a cache or a session.
 *
 * @internal
 */
trait GuardsSecrets
{
    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException(static::class.' holds carrier credentials and cannot be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException(static::class.' holds carrier credentials and cannot be unserialized.');
    }

    public function __clone(): void
    {
        throw new LogicException(static::class.' holds carrier credentials and cannot be cloned.');
    }
}
