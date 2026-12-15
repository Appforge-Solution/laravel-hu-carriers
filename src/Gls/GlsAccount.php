<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use AppForge\HuCarriers\Support\GuardsSecrets;
use AppForge\HuCarriers\Support\SecretVault;
use JsonSerializable;
use SensitiveParameter;

/**
 * One MyGLS login: the user, its password and the client number every
 * request names in ClientNumberList and every new parcel in ClientNumber.
 * The password lives in a SecretVault, never in a property.
 */
final class GlsAccount implements JsonSerializable
{
    use GuardsSecrets;

    public function __construct(
        public readonly string $username,
        #[SensitiveParameter]
        string $password,
        public readonly int $clientNumber,
    ) {
        SecretVault::put($this, ['password' => $password]);
    }

    /**
     * The password as MyGLS wants it: the raw SHA-512 digest serialised as a
     * JSON byte array. A hex string authenticates as "user not exists"
     * (ErrorCode 14).
     *
     * @return list<int>
     */
    public function passwordBytes(): array
    {
        return self::hashPassword(SecretVault::string($this, 'password'));
    }

    /**
     * @return list<int>
     */
    public static function hashPassword(#[SensitiveParameter] string $password): array
    {
        return array_map('ord', str_split(hash('sha512', $password, true)));
    }

    /**
     * @return array{username: string, password: string, clientNumber: int}
     */
    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'password' => '[redacted]', 'clientNumber' => $this->clientNumber];
    }

    /**
     * @return array{username: string, password: string, clientNumber: int}
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }
}
