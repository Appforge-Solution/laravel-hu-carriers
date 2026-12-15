<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Foxpost\FoxpostDriver;
use AppForge\HuCarriers\Gls\GlsDriver;
use AppForge\HuCarriers\Packeta\PacketaDriver;
use AppForge\HuCarriers\Support\Money;
use AppForge\HuCarriers\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MoneyValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{int|float|string, string}>
     */
    public static function invalidCod(): iterable
    {
        yield 'NAN' => [NAN, 'HUF'];
        yield 'INF' => [INF, 'HUF'];
        yield '-INF' => [-INF, 'EUR'];
        yield 'negative int' => [-1, 'HUF'];
        yield 'negative float' => [-19.95, 'EUR'];
        yield 'negative string' => ['-100', 'HUF'];
        yield 'fractional forints' => [19990.5, 'HUF'];
        yield 'almost whole forints' => [1.0000001, 'HUF'];
        yield 'fractional forint string' => ['19990.50', 'HUF'];
        yield 'three EUR decimals' => [19.955, 'EUR'];
        yield 'excess EUR precision' => [19.9500001, 'EUR'];
        yield 'excess EUR string' => ['19.9500001', 'EUR'];
        yield 'float noise' => [0.1 + 0.2, 'EUR'];
        yield 'not a number' => ['abc', 'HUF'];
        yield 'exponent' => ['1e3', 'HUF'];
        yield 'comma decimal' => ['19,95', 'EUR'];
        yield 'bad currency' => [100, 'FORINT'];
    }

    #[DataProvider('invalidCod')]
    public function test_invalid_cod_is_refused_not_rounded(int|float|string $amount, string $currency): void
    {
        $this->expectException(InvalidRequestException::class);

        ParcelRequest::make()->cod($amount, $currency);
    }

    #[DataProvider('invalidCod')]
    public function test_invalid_declared_value_is_refused(int|float|string $amount, string $currency): void
    {
        $this->expectException(InvalidRequestException::class);

        ParcelRequest::make()->declaredValue($amount, $currency);
    }

    public function test_natural_numbers_and_numeric_strings_are_accepted(): void
    {
        $this->assertSame(19990.0, ParcelRequest::make()->cod(19990)->getCodAmount());
        $this->assertSame(19990.0, ParcelRequest::make()->cod(19990.0)->getCodAmount());
        $this->assertSame(19990.0, ParcelRequest::make()->cod('19990')->getCodAmount());
        $this->assertSame(19990.0, ParcelRequest::make()->cod('19990.00')->getCodAmount());
        $this->assertSame(19.95, ParcelRequest::make()->cod(19.95, 'eur')->getCodAmount());
        $this->assertSame('EUR', ParcelRequest::make()->cod('19.95', 'eur')->getCodCurrency());
        $this->assertSame(0.0, ParcelRequest::make()->cod(0)->getCodAmount());
        $this->assertSame(59.85, ParcelRequest::make()->cod(round(19.95 * 3, 2), 'EUR')->getCodAmount());
        $this->assertSame(25000.0, ParcelRequest::make()->declaredValue(25000, 'HUF')->getDeclaredValue());
    }

    public function test_declared_value_without_currency_is_checked_against_the_cod_currency(): void
    {
        $request = ParcelRequest::make()->declaredValue(19.95)->cod(19990);

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('whole forints');
        $request->getDeclaredValue();
    }

    public function test_gls_modify_cod_refuses_fractional_forints(): void
    {
        $driver = new GlsDriver(['username' => 'u', 'password' => 'p', 'client_number' => 1], $this->http());

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('gls:');
        $driver->modifyCod('123456789', 19990.4);
    }

    public function test_gls_modify_cod_sends_exact_amounts(): void
    {
        $driver = new GlsDriver(['username' => 'u', 'password' => 'p', 'client_number' => 1], $this->http(self::json(['ModifyCODError' => []]), self::json(['ModifyCODError' => []])));

        $this->assertTrue($driver->modifyCod('123456789', '19990'));
        $this->assertTrue($driver->modifyCod('123456789', 19.95, null, 'EUR'));
        $this->assertEquals(19990, $this->requestJson(0)['CODAmount'] ?? null);
    }

    public function test_drivers_never_round_a_cod_amount(): void
    {
        $this->assertFalse(PacketaDriver::acceptsCod(19992.0, 'HUF'), 'HUF COD needs 5 Ft steps');
        $this->assertTrue(PacketaDriver::acceptsCod(20000.0, 'HUF'));
        $this->assertFalse(PacketaDriver::acceptsCod(5.0000001, 'HUF'));
        $this->assertFalse(PacketaDriver::acceptsCod(19.9500001, 'EUR'));
        $this->assertFalse(PacketaDriver::acceptsCod(NAN, 'EUR'));
        $this->assertTrue(PacketaDriver::acceptsCod(19.95, 'EUR'));

        $this->assertSame(19990, Money::wholeForints(19990.0, 'foxpost', 'COD amount'));
        foreach ([19990.5, 1.0000001, -1.0, NAN, INF] as $invalid) {
            try {
                Money::wholeForints($invalid, 'mpl', 'COD amount');
                $this->fail(var_export($invalid, true).' was accepted');
            } catch (InvalidRequestException $exception) {
                $this->assertStringStartsWith('mpl:', $exception->getMessage());
            }
        }
    }

    public function test_foxpost_sends_the_exact_forint_cod(): void
    {
        $parcel = ParcelRequest::make()->reference('ORD-1')->recipient(self::recipient())->weightGrams(1000)->cod('8990')->pickupPoint('hu0001');
        $foxpost = new FoxpostDriver(['username' => 'u', 'password' => 'p', 'api_key' => 'k'], $this->http(self::json(['valid' => true, 'parcels' => [['clFoxId' => 'CLFOX1', 'errors' => []]]])));
        $foxpost->createParcel($parcel);

        $first = $this->requestJson(0)[0] ?? null;
        $this->assertIsArray($first);
        $this->assertSame(8990, $first['cod'] ?? null);
    }
}
