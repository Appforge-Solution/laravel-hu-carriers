<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Enums;

enum LabelFormat: string
{
    /** One label per A6 (100x150 mm) page, the usual thermal printer roll. */
    case PdfA6 = 'pdf_a6';

    /** Labels arranged on A4 pages for office printers. */
    case PdfA4 = 'pdf_a4';

    /** Raw ZPL for Zebra-compatible thermal printers. */
    case Zpl = 'zpl';

    public function isPdf(): bool
    {
        return $this !== self::Zpl;
    }

    public function mimeType(): string
    {
        return $this->isPdf() ? 'application/pdf' : 'application/zpl';
    }

    public function extension(): string
    {
        return $this->isPdf() ? 'pdf' : 'zpl';
    }
}
