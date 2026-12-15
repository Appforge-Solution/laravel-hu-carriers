<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

/**
 * A day-close hand-over document (MPL feladójegyzék).
 */
final readonly class ManifestResult
{
    /**
     * @param  array<string, float>  $prices  tracking number => net price in HUF, when the carrier returns them
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $carrier,
        public ?LabelResult $document,
        public array $prices = [],
        public array $raw = [],
    ) {}

    public function hasDocument(): bool
    {
        return $this->document !== null;
    }

    public function total(): float
    {
        return array_sum($this->prices);
    }
}
