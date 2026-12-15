<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Support\Money;

/**
 * Everything a carrier needs to create a parcel, built fluently:
 *
 *     ParcelRequest::make()
 *         ->reference('ORD-1001')
 *         ->recipient(Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '+36301234567', 'peter@example.com'))
 *         ->weightGrams(1500)
 *         ->cod(19990)
 *         ->pickupPoint('1054-01');
 *
 * The sender may be left out when config/hu-carriers.php has a default one.
 */
final class ParcelRequest
{
    private ?string $reference = null;

    private ?Address $sender = null;

    private ?Address $recipient = null;

    private ?int $weightGrams = null;

    /** @var array{length: int, width: int, height: int}|null centimetres */
    private ?array $dimensions = null;

    private int $parcelCount = 1;

    private ?float $codAmount = null;

    private string $codCurrency = 'HUF';

    private ?float $declaredValue = null;

    private ?string $declaredValueCurrency = null;

    private PickupPoint|string|null $pickupPoint = null;

    private ?string $content = null;

    private ?string $note = null;

    private ?LabelFormat $labelFormat = null;

    private bool $withLabel = false;

    /** @var array<string, mixed> */
    private array $options = [];

    public static function make(): self
    {
        return new self;
    }

    /**
     * Your own id for the parcel, usually the order number. Carriers print it
     * on the label and some use it to refuse duplicates.
     */
    public function reference(string $reference): self
    {
        $this->reference = trim($reference);

        return $this;
    }

    public function sender(Address $sender): self
    {
        $this->sender = $sender;

        return $this;
    }

    public function recipient(Address $recipient): self
    {
        $this->recipient = $recipient;

        return $this;
    }

    public function weightGrams(int $grams): self
    {
        if ($grams <= 0) {
            throw new InvalidRequestException('The parcel weight must be positive.');
        }

        $this->weightGrams = $grams;

        return $this;
    }

    public function weightKg(float $kilograms): self
    {
        return $this->weightGrams((int) round($kilograms * 1000));
    }

    public function dimensionsCm(int $length, int $width, int $height): self
    {
        if (min($length, $width, $height) <= 0) {
            throw new InvalidRequestException('Parcel dimensions must be positive.');
        }

        $this->dimensions = ['length' => $length, 'width' => $width, 'height' => $height];

        return $this;
    }

    /**
     * How many boxes travel under this one shipment (GLS and MPL print one label each).
     */
    public function parcelCount(int $count): self
    {
        if ($count < 1) {
            throw new InvalidRequestException('The parcel count must be at least 1.');
        }

        $this->parcelCount = $count;

        return $this;
    }

    /**
     * Cash on delivery: the amount the courier collects from the recipient.
     * Pass a plain number (`19990`, `19.95`) or a numeric string. Forints must
     * be whole and other currencies have at most two decimals; a negative,
     * non-finite or over-precise amount throws instead of being rounded.
     */
    public function cod(int|float|string $amount, string $currency = 'HUF'): self
    {
        $currency = strtoupper(trim($currency));
        $this->codAmount = Money::amount($amount, $currency, 'COD amount');
        $this->codCurrency = $currency;

        return $this;
    }

    /**
     * The value of the goods, for insurance and for carriers that require it
     * (Packeta). Defaults to the COD amount when not set. The same rules as
     * cod() apply; without a currency, the COD currency is assumed when the
     * parcel is created.
     */
    public function declaredValue(int|float|string $amount, ?string $currency = null): self
    {
        $currency = $currency === null ? null : strtoupper(trim($currency));
        $this->declaredValue = Money::amount($amount, $currency ?? 'XXX', 'declared value', $currency === null ? 2 : null);
        $this->declaredValueCurrency = $currency;

        return $this;
    }

    /**
     * Deliver to a parcel locker, shop or post office instead of the recipient's door.
     */
    public function pickupPoint(PickupPoint|string $point): self
    {
        $this->pickupPoint = is_string($point) ? trim($point) : $point;

        return $this;
    }

    /**
     * A short description of the contents, printed on the label by most carriers.
     */
    public function content(string $content): self
    {
        $this->content = trim($content);

        return $this;
    }

    /**
     * A note for the courier (door code, floor). Ignored for pickup-point deliveries.
     */
    public function note(string $note): self
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        $this->note = $note === '' ? null : $note;

        return $this;
    }

    public function labelFormat(LabelFormat $format): self
    {
        $this->labelFormat = $format;

        return $this;
    }

    /**
     * Also download the label right after creating the parcel, for carriers
     * that do not return it in the same call (Foxpost, Packeta).
     */
    public function withLabel(bool $withLabel = true): self
    {
        $this->withLabel = $withLabel;

        return $this;
    }

    /**
     * A carrier-specific setting the common API does not cover, for example
     * `option('services', [['Code' => 'SM2']])` for GLS or
     * `option('size', 'M')` for Foxpost. See the README for each carrier's keys.
     */
    public function option(string $key, mixed $value): self
    {
        $this->options[$key] = $value;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function options(array $options): self
    {
        $this->options = [...$this->options, ...$options];

        return $this;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getSender(): ?Address
    {
        return $this->sender;
    }

    public function getRecipient(): ?Address
    {
        return $this->recipient;
    }

    public function getWeightGrams(): ?int
    {
        return $this->weightGrams;
    }

    /**
     * @return array{length: int, width: int, height: int}|null centimetres
     */
    public function getDimensions(): ?array
    {
        return $this->dimensions;
    }

    public function getParcelCount(): int
    {
        return $this->parcelCount;
    }

    public function getCodAmount(): ?float
    {
        return $this->codAmount;
    }

    public function getCodCurrency(): string
    {
        return $this->codCurrency;
    }

    public function isCod(): bool
    {
        return $this->codAmount !== null && $this->codAmount > 0;
    }

    public function getDeclaredValue(): ?float
    {
        if ($this->declaredValue === null) {
            return $this->isCod() ? $this->codAmount : null;
        }

        // Checked again here because the currency may have come from cod() later.
        return Money::amount($this->declaredValue, $this->getDeclaredValueCurrency(), 'declared value');
    }

    public function getDeclaredValueCurrency(): string
    {
        return $this->declaredValueCurrency ?? $this->codCurrency;
    }

    public function getPickupPoint(): PickupPoint|string|null
    {
        return $this->pickupPoint;
    }

    public function getPickupPointId(): ?string
    {
        $point = $this->pickupPoint;

        if ($point instanceof PickupPoint) {
            return $point->id;
        }

        return $point === null || $point === '' ? null : $point;
    }

    public function hasPickupPoint(): bool
    {
        return $this->getPickupPointId() !== null;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getLabelFormat(): ?LabelFormat
    {
        return $this->labelFormat;
    }

    public function wantsLabel(): bool
    {
        return $this->withLabel;
    }

    public function getOption(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * The sender, falling back to the given default; null when neither is set.
     */
    public function senderOr(?Address $default): ?Address
    {
        return $this->sender ?? $default;
    }

    /**
     * The recipient, or an exception naming the carrier that needs it.
     */
    public function requireRecipient(string $carrier): Address
    {
        return $this->recipient ?? throw InvalidRequestException::because($carrier, 'the parcel needs a recipient.');
    }

    public function requireReference(string $carrier): string
    {
        if ($this->reference === null || $this->reference === '') {
            throw InvalidRequestException::because($carrier, 'the parcel needs a reference (for example your order number).');
        }

        return $this->reference;
    }
}
