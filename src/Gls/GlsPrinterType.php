<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use AppForge\HuCarriers\Enums\LabelFormat;

/**
 * MyGLS `TypeOfPrinter` values. The value sets the physical label size, not
 * only the file type: `Connect` prints on a 100x150 mm roll, `Thermo` and
 * `ShipItThermoPdf` print an 85x85 mm label.
 */
enum GlsPrinterType: string
{
    case Connect = 'Connect';
    case A4_2x2 = 'A4_2x2';
    case A4_4x1 = 'A4_4x1';
    case Thermo = 'Thermo';
    case ThermoZpl = 'ThermoZPL';
    case ShipItThermoPdf = 'ShipItThermoPdf';

    public static function forFormat(LabelFormat $format): self
    {
        return match ($format) {
            LabelFormat::PdfA6 => self::Connect,
            LabelFormat::PdfA4 => self::A4_2x2,
            LabelFormat::Zpl => self::ThermoZpl,
        };
    }

    public function labelFormat(): LabelFormat
    {
        return match ($this) {
            self::A4_2x2, self::A4_4x1 => LabelFormat::PdfA4,
            self::ThermoZpl => LabelFormat::Zpl,
            default => LabelFormat::PdfA6,
        };
    }
}
