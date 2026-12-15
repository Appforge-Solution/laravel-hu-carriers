<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Support;

use AppForge\HuCarriers\Exceptions\ConfigurationException;
use JsonSerializable;
use SensitiveParameter;

/**
 * Typed read access to one carrier's settings array. The settings, which hold
 * passwords and API keys, live in a SecretVault: dumps and json_encode() show
 * them redacted, and serialize() throws.
 */
final class Config implements JsonSerializable
{
    use GuardsSecrets;

    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public readonly string $carrier,
        #[SensitiveParameter]
        array $values,
    ) {
        SecretVault::put($this, $values);
    }

    /**
     * Whether a setting name holds a credential (password, secret, API key, token).
     */
    public static function isSecretKey(string $key): bool
    {
        return preg_match('/pass|secret|api_?key|token|auth/i', $key) === 1;
    }

    /**
     * The settings with every credential replaced by "[redacted]".
     *
     * @return array<string, mixed>
     */
    public function redacted(): array
    {
        $redacted = [];

        foreach ($this->values() as $key => $value) {
            $redacted[$key] = self::isSecretKey($key) && $value !== null && $value !== '' ? '[redacted]' : $value;
        }

        return $redacted;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['carrier' => $this->carrier, 'values' => $this->redacted()];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return SecretVault::get($this);
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->values()[$key] ?? null;

        return is_scalar($value) && ! is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : $default;
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->string($key);

        return $value === '' ? null : $value;
    }

    public function require(string $key): string
    {
        $value = $this->string($key);

        if ($value === '') {
            throw ConfigurationException::missing($this->carrier, $key);
        }

        return $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->values()[$key] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $parsed ?? $default;
        }

        return $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values()[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function float(string $key, float $default = 0.0): float
    {
        $value = $this->values()[$key] ?? null;

        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function array(string $key): array
    {
        $value = $this->values()[$key] ?? null;

        return is_array($value) ? $value : [];
    }
}
