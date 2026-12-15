<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

/**
 * A postal address with its contact person.
 *
 *     Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '+36301234567', 'peter@example.com');
 *
 * The house number may stay inside the street ("Infopark sétány 1."); the
 * carriers that need it separately (GLS) split it out themselves.
 */
final readonly class Address
{
    public function __construct(
        public string $name,
        public string $postcode,
        public string $city,
        public string $street,
        public string $country = 'HU',
        public ?string $phone = null,
        public ?string $email = null,
        public ?string $company = null,
        public ?string $houseNumber = null,
    ) {}

    public static function make(
        string $name,
        string $postcode,
        string $city,
        string $street,
        string $country = 'HU',
        ?string $phone = null,
        ?string $email = null,
        ?string $company = null,
        ?string $houseNumber = null,
    ): self {
        return new self(
            name: trim($name),
            postcode: trim($postcode),
            city: trim($city),
            street: trim($street),
            country: strtoupper(trim($country)) ?: 'HU',
            phone: self::blankToNull($phone),
            email: self::blankToNull($email),
            company: self::blankToNull($company),
            houseNumber: self::blankToNull($houseNumber),
        );
    }

    /**
     * @param  array<string, mixed>  $data  keys: name, postcode (or zip), city, street, country, phone, email, company, house_number
     */
    public static function fromArray(array $data): self
    {
        $value = static fn (string ...$keys): ?string => self::firstString($data, $keys);

        return self::make(
            name: $value('name') ?? '',
            postcode: $value('postcode', 'zip', 'zip_code', 'postal_code') ?? '',
            city: $value('city') ?? '',
            street: $value('street', 'address') ?? '',
            country: $value('country', 'country_code') ?? 'HU',
            phone: $value('phone'),
            email: $value('email'),
            company: $value('company'),
            houseNumber: $value('house_number', 'houseNumber'),
        );
    }

    public function withPhone(?string $phone): self
    {
        return new self($this->name, $this->postcode, $this->city, $this->street, $this->country, self::blankToNull($phone), $this->email, $this->company, $this->houseNumber);
    }

    public function withEmail(?string $email): self
    {
        return new self($this->name, $this->postcode, $this->city, $this->street, $this->country, $this->phone, self::blankToNull($email), $this->company, $this->houseNumber);
    }

    public function withCompany(?string $company): self
    {
        return new self($this->name, $this->postcode, $this->city, $this->street, $this->country, $this->phone, $this->email, self::blankToNull($company), $this->houseNumber);
    }

    public function withHouseNumber(?string $houseNumber): self
    {
        return new self($this->name, $this->postcode, $this->city, $this->street, $this->country, $this->phone, $this->email, $this->company, self::blankToNull($houseNumber));
    }

    /**
     * Street and house number on one line, the way a label prints them.
     */
    public function streetLine(): string
    {
        return trim($this->street.' '.($this->houseNumber ?? ''));
    }

    /**
     * @return array{name: string, postcode: string, city: string, street: string, country: string, phone: ?string, email: ?string, company: ?string, house_number: ?string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'postcode' => $this->postcode,
            'city' => $this->city,
            'street' => $this->street,
            'country' => $this->country,
            'phone' => $this->phone,
            'email' => $this->email,
            'company' => $this->company,
            'house_number' => $this->houseNumber,
        ];
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<array-key, string>  $keys
     */
    private static function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) || is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
