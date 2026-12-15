<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\Support\WcfDate;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WcfDateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dates(): iterable
    {
        yield 'plain' => ['/Date(1598911199000)/', '2020-08-31T23:59:59+02:00'];
        yield 'json escaped slashes' => ['\/Date(1598911199000)\/', '2020-08-31T23:59:59+02:00'];
        yield 'with offset suffix' => ['/Date(1598911199000+0100)/', '2020-08-31T23:59:59+02:00'];
        yield 'negative offset' => ['/Date(1598911199000-0500)/', '2020-08-31T23:59:59+02:00'];
        yield 'winter time' => ['/Date(1765800000000)/', '2025-12-15T13:00:00+01:00'];
        yield 'before epoch' => ['/Date(-1500)/', '1970-01-01T00:59:58+01:00'];
        yield 'iso fallback' => ['2026-12-15T10:00:00+00:00', '2026-12-15T11:00:00+01:00'];
    }

    #[DataProvider('dates')]
    public function test_decode(string $value, string $expected): void
    {
        $this->assertSame($expected, WcfDate::decode($value)?->format(DATE_ATOM));
    }

    public function test_decode_keeps_milliseconds_and_honours_the_timezone(): void
    {
        $date = WcfDate::decode('/Date(1598911199123)/', new DateTimeZone('UTC'));

        $this->assertNotNull($date);
        $this->assertSame('2020-08-31 21:59:59.123000', $date->format('Y-m-d H:i:s.u'));
        $this->assertSame('UTC', $date->getTimezone()->getName());
    }

    public function test_decode_rejects_rubbish(): void
    {
        $this->assertNull(WcfDate::decode(null));
        $this->assertNull(WcfDate::decode(''));
        $this->assertNull(WcfDate::decode(1598911199000));
        $this->assertNull(WcfDate::decode('/Date(abc)/'));
        $this->assertNull(WcfDate::decode('not a date at all'));
    }

    public function test_encode_round_trips(): void
    {
        $date = new DateTimeImmutable('2026-12-15 10:30:00.250', new DateTimeZone('Europe/Budapest'));
        $encoded = WcfDate::encode($date);

        $this->assertSame('/Date(1797327000250)/', $encoded);
        $this->assertTrue(WcfDate::isWcfDate($encoded));
        $this->assertSame($date->format('Y-m-d H:i:s.u'), WcfDate::decode($encoded)?->format('Y-m-d H:i:s.u'));
    }
}
