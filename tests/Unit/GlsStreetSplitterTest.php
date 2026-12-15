<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\Support\GlsStreetSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GlsStreetSplitterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?array{street: string, house_number: string, house_number_info: string}}>
     */
    public static function streets(): iterable
    {
        yield 'simple' => ['Váci utca 12.', ['street' => 'Váci utca', 'house_number' => '12', 'house_number_info' => '']];
        yield 'with letter' => ['Petőfi Sándor utca 3/B', ['street' => 'Petőfi Sándor utca', 'house_number' => '3/B', 'house_number_info' => '']];
        yield 'range' => ['Kossuth Lajos út 4-6', ['street' => 'Kossuth Lajos út', 'house_number' => '4-6', 'house_number_info' => '']];
        yield 'floor and door' => ['Bartók Béla út 12. 3/14.', ['street' => 'Bartók Béla út', 'house_number' => '12', 'house_number_info' => '3/14.']];
        yield 'short street with floor slash door' => ['Fő u. 5. 2/7', ['street' => 'Fő u.', 'house_number' => '5', 'house_number_info' => '2/7']];
        yield 'explicit floor word' => ['Fő utca 5. 2. em. 7.', ['street' => 'Fő utca', 'house_number' => '5', 'house_number_info' => '2. em. 7.']];
        yield 'roman floor slash door' => ['Andrássy út 60. III/12', ['street' => 'Andrássy út', 'house_number' => '60', 'house_number_info' => 'III/12']];
        yield 'ground floor' => ['Fő utca 1/A fsz. 2.', ['street' => 'Fő utca', 'house_number' => '1/A', 'house_number_info' => 'fsz. 2.']];
        yield 'roman floor' => ['Andrássy út 1-3. II. em. 4.', ['street' => 'Andrássy út', 'house_number' => '1-3', 'house_number_info' => 'II. em. 4.']];
        yield 'comma before number' => ['Infopark sétány, 1.', ['street' => 'Infopark sétány', 'house_number' => '1', 'house_number_info' => '']];
        yield 'number in the name' => ['56-osok tere', null];
        yield 'date street' => ['Október 6. tér', null];
        yield 'date street with number' => ['Október 6. utca 7.', ['street' => 'Október 6. utca', 'house_number' => '7', 'house_number_info' => '']];
        yield 'no number' => ['Infopark sétány', null];
        yield 'single token' => ['12.', null];
        yield 'only numbers' => ['12 14', null];
    }

    /**
     * @param  array{street: string, house_number: string, house_number_info: string}|null  $expected
     */
    #[DataProvider('streets')]
    public function test_split(string $street, ?array $expected): void
    {
        $this->assertSame($expected, GlsStreetSplitter::split($street));
    }

    public function test_resolve_keeps_a_real_house_number_and_separates_floor_info(): void
    {
        $this->assertSame(
            ['street' => 'Váci utca', 'house_number' => '12', 'house_number_info' => ''],
            GlsStreetSplitter::resolve(' Váci utca ', '12'),
        );
        $this->assertSame(
            ['street' => 'Fő u.', 'house_number' => '5', 'house_number_info' => '2/7'],
            GlsStreetSplitter::resolve('Fő u.', '5. 2/7'),
        );
    }

    public function test_resolve_splits_an_empty_house_number_out_of_the_street(): void
    {
        $this->assertSame(['street' => 'Váci utca', 'house_number' => '12', 'house_number_info' => ''], GlsStreetSplitter::resolve('Váci utca 12.', ''));
        $this->assertSame(['street' => 'Infopark', 'house_number' => '', 'house_number_info' => ''], GlsStreetSplitter::resolve('Infopark'));
    }

    public function test_resolve_swaps_fields_typed_the_wrong_way_round(): void
    {
        $this->assertSame(['street' => 'Mártírok útja', 'house_number' => '14', 'house_number_info' => ''], GlsStreetSplitter::resolve('14.', 'Mártírok útja'));
    }

    public function test_an_overlong_tail_stays_in_the_street(): void
    {
        $this->assertNull(GlsStreetSplitter::split('Fő utca 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17'));
    }
}
