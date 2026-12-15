<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Enums;

enum Carrier: string
{
    case Gls = 'gls';
    case Mpl = 'mpl';
    case Foxpost = 'foxpost';
    case Packeta = 'packeta';

    public function label(): string
    {
        return match ($this) {
            self::Gls => 'GLS Hungary',
            self::Mpl => 'MPL (Magyar Posta)',
            self::Foxpost => 'Foxpost',
            self::Packeta => 'Packeta',
        };
    }
}
