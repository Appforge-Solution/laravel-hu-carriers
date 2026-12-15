<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\Exceptions\InvalidPhoneNumberException;
use AppForge\HuCarriers\Support\HungarianPhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HungarianPhoneNormalizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mobiles(): iterable
    {
        yield 'domestic 06' => ['06 30 123 4567', '+36301234567'];
        yield 'international 0036' => ['0036-30/123-45-67', '+36301234567'];
        yield 'e164 with brackets' => ['+36 (20) 123 4567', '+36201234567'];
        yield 'without plus' => ['36701234567', '+36701234567'];
        yield 'bare nine digits' => ['301234567', '+36301234567'];
        yield 'digi 50' => ['+36 50 123 4567', '+36501234567'];
        yield 'one 31' => ['06-31-123-4567', '+36311234567'];
    }

    #[DataProvider('mobiles')]
    public function test_mobile_numbers(string $input, string $expected): void
    {
        $this->assertSame($expected, HungarianPhoneNormalizer::normalizeMobile($input));
        $this->assertSame($expected, HungarianPhoneNormalizer::normalize($input));
        $this->assertTrue(HungarianPhoneNormalizer::isMobile($input));
    }

    public function test_landlines_are_valid_but_not_mobile(): void
    {
        $this->assertSame('+3612345678', HungarianPhoneNormalizer::normalize('06 1 234 5678'));
        $this->assertSame('+3662123456', HungarianPhoneNormalizer::normalize('+36 62 123 456'));
        $this->assertTrue(HungarianPhoneNormalizer::isValid('06 1 234 5678'));
        $this->assertFalse(HungarianPhoneNormalizer::isMobile('06 1 234 5678'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'too short mobile' => ['+36 30 123 456'];
        yield 'too long' => ['+36 30 123 45678'];
        yield 'foreign' => ['+43 664 1234567'];
        yield 'letters' => ['call me'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalid')]
    public function test_invalid_numbers(string $input): void
    {
        $this->assertFalse(HungarianPhoneNormalizer::isValid($input));
        $this->expectException(InvalidPhoneNumberException::class);
        HungarianPhoneNormalizer::normalize($input);
    }

    public function test_clean_never_throws(): void
    {
        $this->assertSame('+36301234567', HungarianPhoneNormalizer::clean('06 30 123 4567'));
        $this->assertSame('+436641234567', HungarianPhoneNormalizer::clean('+43 664 123 4567'));
        $this->assertSame('+436641234567', HungarianPhoneNormalizer::clean('0043 664 123 4567'));
        $this->assertSame('', HungarianPhoneNormalizer::clean('  '));
    }
}
