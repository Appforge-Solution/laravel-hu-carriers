<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use SensitiveParameter;

/**
 * One MyGLS login: the user, its password and the client number every
 * request names in ClientNumberList and every new parcel in ClientNumber.
 */
final readonly class GlsAccount
{
    public function __construct(
        public string $username,
        #[SensitiveParameter]
        public string $password,
        public int $clientNumber,
    ) {}

    /**
     * The password as MyGLS wants it: the raw SHA-512 digest serialised as a
     * JSON byte array. A hex string authenticates as "user not exists"
     * (ErrorCode 14).
     *
     * @return list<int>
     */
    public function passwordBytes(): array
    {
        return self::hashPassword($this->password);
    }

    /**
     * @return list<int>
     */
    public static function hashPassword(#[SensitiveParameter] string $password): array
    {
        return array_map('ord', str_split(hash('sha512', $password, true)));
    }

    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'password' => '***', 'clientNumber' => $this->clientNumber];
    }
}
