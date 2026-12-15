<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\LabelResult;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\ParcelResult;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Data\TrackingEvent;
use AppForge\HuCarriers\Data\TrackingResult;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Support\ArrayCache;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class DataObjectsTest extends TestCase
{
    public function test_address_make_trims_and_normalises(): void
    {
        $address = Address::make(' Kovács Péter ', ' 1117', 'Budapest ', ' Infopark sétány 1. ', 'hu', ' ', 'peter@example.com');

        $this->assertSame('Kovács Péter', $address->name);
        $this->assertSame('1117', $address->postcode);
        $this->assertSame('HU', $address->country);
        $this->assertNull($address->phone);
        $this->assertSame('Infopark sétány 1.', $address->streetLine());
        $this->assertSame('Infopark sétány 1/A', Address::make('X', '1117', 'Budapest', 'Infopark sétány')->withHouseNumber('1/A')->streetLine());
        $this->assertNull($address->withHouseNumber('1/A')->withHouseNumber(' ')->houseNumber);
        $this->assertSame('Example Kft.', $address->withCompany('Example Kft.')->company);
        $this->assertSame('+36301234567', $address->withPhone('+36301234567')->phone);
        $this->assertNull($address->withEmail('')->email);
    }

    public function test_address_from_array_accepts_common_key_names(): void
    {
        $address = Address::fromArray(['name' => 'Example Kft.', 'zip' => '1054', 'city' => 'Budapest', 'address' => 'Szabadság tér 7.', 'country_code' => 'hu', 'house_number' => '']);

        $this->assertSame(['name' => 'Example Kft.', 'postcode' => '1054', 'city' => 'Budapest', 'street' => 'Szabadság tér 7.', 'country' => 'HU', 'phone' => null, 'email' => null, 'company' => null, 'house_number' => null], $address->toArray());
    }

    public function test_parcel_request_is_fluent(): void
    {
        $request = ParcelRequest::make()
            ->reference(' ORD-1 ')
            ->recipient(Address::make('A B', '1', 'C', 'D 1'))
            ->weightKg(1.25)
            ->dimensionsCm(30, 20, 10)
            ->parcelCount(2)
            ->cod(1990.5, 'eur')
            ->pickupPoint(' 1054-01 ')
            ->content('Book')
            ->note("  Gate\ncode 12 ")
            ->labelFormat(LabelFormat::PdfA4)
            ->withLabel()
            ->option('size', 'M')
            ->options(['fragile' => true]);

        $this->assertSame('ORD-1', $request->getReference());
        $this->assertSame(1250, $request->getWeightGrams());
        $this->assertSame(['length' => 30, 'width' => 20, 'height' => 10], $request->getDimensions());
        $this->assertSame(2, $request->getParcelCount());
        $this->assertTrue($request->isCod());
        $this->assertSame(1990.5, $request->getCodAmount());
        $this->assertSame('EUR', $request->getCodCurrency());
        $this->assertSame(1990.5, $request->getDeclaredValue(), 'The COD amount stands in for a missing declared value.');
        $this->assertSame('EUR', $request->getDeclaredValueCurrency());
        $this->assertSame('1054-01', $request->getPickupPointId());
        $this->assertTrue($request->hasPickupPoint());
        $this->assertSame('Gate code 12', $request->getNote());
        $this->assertSame(LabelFormat::PdfA4, $request->getLabelFormat());
        $this->assertTrue($request->wantsLabel());
        $this->assertSame(['size' => 'M', 'fragile' => true], $request->getOptions());
        $this->assertSame('fallback', $request->getOption('missing', 'fallback'));
        $this->assertNull(ParcelRequest::make()->getDeclaredValue());
        $this->assertFalse(ParcelRequest::make()->cod(0)->isCod());
    }

    public function test_parcel_request_refuses_impossible_values(): void
    {
        foreach ([
            static fn () => ParcelRequest::make()->weightGrams(0),
            static fn () => ParcelRequest::make()->dimensionsCm(10, 0, 10),
            static fn () => ParcelRequest::make()->parcelCount(0),
            static fn () => ParcelRequest::make()->cod(-1),
            static fn () => ParcelRequest::make()->requireRecipient('gls'),
            static fn () => ParcelRequest::make()->reference('')->requireReference('mpl'),
        ] as $case) {
            try {
                $case();
                $this->fail('Expected an InvalidRequestException.');
            } catch (InvalidRequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_tracking_result_status_ignores_unknown_events_and_sorts(): void
    {
        $event = static fn (string $at, CarrierStatus $status, string $raw): TrackingEvent => new TrackingEvent($status, $raw, $raw, new DateTimeImmutable($at));

        $result = new TrackingResult('gls', '1', [
            $event('2026-12-03', CarrierStatus::Unknown, '28'),
            $event('2026-12-01', CarrierStatus::LabelCreated, '51'),
            $event('2026-12-02', CarrierStatus::OutForDelivery, '4'),
        ]);

        $this->assertSame(CarrierStatus::OutForDelivery, $result->status);
        $this->assertSame('4', $result->rawStatus);
        $this->assertSame('28', $result->latestEvent()?->rawStatus);
        $this->assertFalse($result->isFinal());
        $this->assertSame('out_for_delivery', $result->toArray()['status']);
        $this->assertCount(3, $result->toArray()['events']);

        $this->assertSame(CarrierStatus::Pending, (new TrackingResult('gls', '1', []))->status);
        $this->assertSame(CarrierStatus::Unknown, (new TrackingResult('gls', '1', [$event('2026-12-01', CarrierStatus::Unknown, '99')]))->status);
    }

    public function test_carrier_status_helpers(): void
    {
        $this->assertTrue(CarrierStatus::Delivered->isFinal());
        $this->assertTrue(CarrierStatus::Cancelled->isFinal());
        $this->assertFalse(CarrierStatus::ReadyForPickup->isFinal());
        $this->assertSame('Ready for pickup', CarrierStatus::ReadyForPickup->label());
    }

    public function test_label_result_saves_to_disk(): void
    {
        $label = new LabelResult(LabelFormat::PdfA6, "%PDF-1.4\n%%EOF");
        $path = sys_get_temp_dir().'/hu-carriers-'.bin2hex(random_bytes(4)).'/labels/label.pdf';

        $this->assertSame($path, $label->saveTo($path));
        $this->assertSame("%PDF-1.4\n%%EOF", file_get_contents($path));
        $this->assertSame(14, $label->size());
        $this->assertSame("%PDF-1.4\n%%EOF", (string) $label);
        $this->assertSame('pdf', $label->format->extension());
        $this->assertSame('application/zpl', LabelFormat::Zpl->mimeType());

        unlink($path);
        rmdir(dirname($path));
        rmdir(dirname($path, 2));
    }

    public function test_parcel_result_and_pickup_point_serialise(): void
    {
        $result = new ParcelResult('gls', '700000000016', '4711001', ['700000000016'], ['4711001']);
        $this->assertSame(['carrier' => 'gls', 'tracking_number' => '700000000016', 'parcel_id' => '4711001', 'tracking_numbers' => ['700000000016'], 'parcel_ids' => ['4711001'], 'has_label' => false], $result->toArray());
        $this->assertNull($result->labelBase64());

        $point = new PickupPoint('gls', '1', PickupPointType::Locker, 'Locker', '1117', 'Budapest', 'Minta sétány 3.', latitude: 47.4731, longitude: 19.0458);
        $this->assertTrue($point->isLocker());
        $this->assertSame('locker', $point->toArray()['type']);
        $this->assertEqualsWithDelta(3.2, $point->distanceTo(47.5021, 19.0502), 0.3);
        $this->assertNull((new PickupPoint('gls', '2', PickupPointType::Shop, 'Shop', '', '', ''))->distanceTo(47.5, 19.0));
    }

    public function test_array_cache_expires_entries(): void
    {
        $cache = new ArrayCache;
        $cache->set('a', 'value', 60);
        $cache->set('b', 'gone', 0);
        $cache->setMultiple(['c' => 1, 'd' => 2], new DateInterval('PT1M'));

        $this->assertSame('value', $cache->get('a'));
        $this->assertFalse($cache->has('b'));
        $this->assertSame(['c' => 1, 'd' => 2, 'x' => 'default'], $cache->getMultiple(['c', 'd', 'x'], 'default'));
        $cache->deleteMultiple(['c']);
        $this->assertFalse($cache->has('c'));
        $cache->clear();
        $this->assertNull($cache->get('a'));
    }
}
