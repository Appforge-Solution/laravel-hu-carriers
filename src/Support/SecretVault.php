<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use LogicException;
use SensitiveParameter;
use WeakMap;

/**
 * Keeps credentials outside object properties, so var_dump(), print_r(),
 * var_export(), Symfony VarDumper, json_encode() and reflection of the owner
 * never see them. Entries disappear with their owner.
 *
 * @internal
 */
final class SecretVault
{
    /** @var WeakMap<object, array<string, mixed>>|null */
    private static ?WeakMap $entries = null;

    /**
     * @param  array<string, mixed>  $secrets
     */
    public static function put(object $owner, #[SensitiveParameter] array $secrets): void
    {
        self::entries()[$owner] = $secrets;
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(object $owner): array
    {
        return self::entries()[$owner] ?? throw new LogicException(sprintf('%s has no credentials; it may have been cloned.', $owner::class));
    }

    public static function string(object $owner, string $key): string
    {
        $value = self::get($owner)[$key] ?? null;

        return is_string($value) ? $value : throw new LogicException(sprintf('%s has no "%s" credential.', $owner::class, $key));
    }

    /**
     * @return WeakMap<object, array<string, mixed>>
     */
    private static function entries(): WeakMap
    {
        return self::$entries ??= new WeakMap;
    }
}
