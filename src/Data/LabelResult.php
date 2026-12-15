<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Data;

use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Exceptions\HuCarriersException;

/**
 * A printable label document: raw PDF or ZPL bytes.
 */
final readonly class LabelResult
{
    public function __construct(
        public LabelFormat $format,
        public string $content,
    ) {}

    public function mimeType(): string
    {
        return $this->format->mimeType();
    }

    public function base64(): string
    {
        return base64_encode($this->content);
    }

    public function size(): int
    {
        return strlen($this->content);
    }

    public function isPdf(): bool
    {
        return str_starts_with($this->content, '%PDF');
    }

    /**
     * Writes the label to a file and returns the path.
     */
    public function saveTo(string $path): string
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new HuCarriersException(sprintf('Cannot create directory "%s".', $directory));
        }

        if (file_put_contents($path, $this->content) === false) {
            throw new HuCarriersException(sprintf('Cannot write label to "%s".', $path));
        }

        return $path;
    }

    public function __toString(): string
    {
        return $this->content;
    }
}
