<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Feature\Gls;

use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\ConfigurationException;
use AppForge\HuCarriers\Exceptions\ConnectionException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Gls\GlsAccount;
use AppForge\HuCarriers\Gls\GlsDriver;
use AppForge\HuCarriers\Gls\GlsPrinterType;
use AppForge\HuCarriers\Gls\GlsStatusMapper;
use AppForge\HuCarriers\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

final class GlsDriverTest extends TestCase
{
    private const PDF_BYTES = [37, 80, 68, 70, 45, 49, 46, 52, 10, 37, 37, 69, 79, 70];

    private function driver(Response ...$responses): GlsDriver
    {
        return new GlsDriver([
            'username' => 'api@example.com',
            'password' => 'abc',
            'client_number' => '12345',
            'sandbox' => true,
            'retries' => 1,
        ], $this->http(...$responses));
    }

    /**
     * @return array<string, mixed>
     */
    private static function printed(string $reference = 'ORD-1001'): array
    {
        return [
            'Labels' => self::PDF_BYTES,
            'PrintLabelsErrorList' => [],
            'PrintLabelsInfoList' => [['ClientReference' => $reference, 'ParcelId' => 4711001, 'ParcelNumber' => 700000000016]],
        ];
    }

    private static function quickstart(): ParcelRequest
    {
        return ParcelRequest::make()
            ->reference('ORD-1001')
            ->sender(self::sender())
            ->recipient(self::recipient())
            ->weightGrams(1500)
            ->cod(19990, 'HUF')
            ->pickupPoint('1054-01');
    }

    public function test_create_parcel_authenticates_and_returns_the_label(): void
    {
        $result = $this->driver(self::json(self::printed()))->createParcel(self::quickstart());

        $this->assertSame('700000000016', $result->trackingNumber);
        $this->assertSame('4711001', $result->parcelId);
        $this->assertSame('4711001', $result->reference());
        $this->assertSame(['700000000016'], $result->trackingNumbers);
        $this->assertNotNull($result->label);
        $this->assertTrue($result->label->isPdf());
        $this->assertSame(LabelFormat::PdfA6, $result->label->format);
        $this->assertSame(base64_encode("%PDF-1.4\n%%EOF"), $result->labelBase64());

        $request = $this->request(0);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.test.mygls.hu/ParcelService.svc/json/PrintLabels', (string) $request->getUri());

        $body = $this->requestJson(0);
        $this->assertSame('api@example.com', $body['Username']);
        $this->assertSame([12345], $body['ClientNumberList']);
        $this->assertSame('Connect', $body['TypeOfPrinter']);
        $this->assertSame('laravel-hu-carriers', $body['WebshopEngine']);

        /* SHA-512("abc") = ddaf35a1 93617aba ... as raw bytes, never as a hex string. */
        $this->assertIsArray($body['Password']);
        $this->assertCount(64, $body['Password']);
        $this->assertSame([221, 175, 53, 161, 147, 97, 122, 186], array_slice($body['Password'], 0, 8));

        $parcel = self::arrayAt($body, 'ParcelList', 0);
        $this->assertSame(12345, $parcel['ClientNumber']);
        $this->assertSame('ORD-1001', $parcel['ClientReference']);
        $this->assertSame(1, $parcel['Count']);
        $this->assertMatchesRegularExpression('#^/Date\(\d{13}\)/$#', self::stringAt($parcel, 'PickupDate'));
        $this->assertSame([['Code' => 'PSD', 'PSDParameter' => ['StringValue' => '1054-01']]], $parcel['ServiceList']);
        $this->assertEquals(19990, $parcel['CODAmount']);
        $this->assertSame('ORD-1001', $parcel['CODReference']);
        $this->assertSame('HUF', $parcel['CODCurrency']);
        $this->assertArrayNotHasKey('ParcelPropertyList', $parcel);

        $this->assertSame([
            'Name' => 'Kovács Péter',
            'Street' => 'Infopark sétány',
            'HouseNumber' => '1',
            'City' => 'Budapest',
            'ZipCode' => '1117',
            'CountryIsoCode' => 'HU',
            'ContactName' => 'Kovács Péter',
            'ContactPhone' => '+36301234567',
            'ContactEmail' => 'peter@example.com',
        ], $parcel['DeliveryAddress']);

        $this->assertSame('Example Kft.', self::at($parcel, 'PickupAddress', 'Name'));
        $this->assertSame('Szabadság tér', self::at($parcel, 'PickupAddress', 'Street'));
        $this->assertSame('7', self::at($parcel, 'PickupAddress', 'HouseNumber'));
    }

    public function test_home_delivery_prints_the_courier_note_and_swaps_misplaced_house_numbers(): void
    {
        $recipient = Address::make('Nagy Anna', '6720', 'Szeged', '14.', 'HU', '+36 70 765 4321')
            ->withHouseNumber('Példa utca')
            ->withCompany('Example Bt.');

        $this->driver(self::json(self::printed()))->createParcel(
            ParcelRequest::make()
                ->reference('ORD-1002')
                ->sender(self::sender())
                ->recipient($recipient)
                ->content('Könyv')
                ->note("Kapukód: 12\n2. emelet")
                ->dimensionsCm(30, 20, 10)
                ->weightKg(2.5)
                ->parcelCount(2)
                ->option('services', ['SM2', ['Code' => 'FDS', 'FDSParameter' => ['Value' => 'peter@example.com']]]),
        );

        $parcel = self::arrayAt($this->requestJson(0), 'ParcelList', 0);
        $this->assertSame('Könyv | Kapukód: 12 2. emelet', $parcel['Content']);
        $this->assertSame('Példa utca', self::at($parcel, 'DeliveryAddress', 'Street'));
        $this->assertSame('14', self::at($parcel, 'DeliveryAddress', 'HouseNumber'));
        $this->assertSame('Example Bt.', self::at($parcel, 'DeliveryAddress', 'Name'));
        $this->assertSame('Nagy Anna', self::at($parcel, 'DeliveryAddress', 'ContactName'));
        $this->assertArrayNotHasKey('ContactEmail', self::arrayAt($parcel, 'DeliveryAddress'));
        $this->assertArrayNotHasKey('CODAmount', $parcel);
        $this->assertSame(2, $parcel['Count']);
        $this->assertCount(2, self::arrayAt($parcel, 'ParcelPropertyList'));
        $this->assertSame(30, self::at($parcel, 'ParcelPropertyList', 0, 'Length'));
        $this->assertEquals(1.25, self::at($parcel, 'ParcelPropertyList', 0, 'Weight'));
        $this->assertSame([['Code' => 'SM2'], ['Code' => 'FDS', 'FDSParameter' => ['Value' => 'peter@example.com']]], $parcel['ServiceList']);
    }

    public function test_a_pickup_point_object_replaces_a_recipient_address_without_house_number(): void
    {
        $point = new PickupPoint('gls', '1117-LOCKER', PickupPointType::Locker, 'Example Locker', '1117', 'Budapest', 'Minta sétány 3.');
        $recipient = Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark', 'HU', '+36301234567');

        $this->driver(self::json(self::printed()))->createParcel(
            ParcelRequest::make()->reference('ORD-1003')->sender(self::sender())->recipient($recipient)->pickupPoint($point)->note('Not for lockers'),
        );

        $parcel = self::arrayAt($this->requestJson(0), 'ParcelList', 0);
        $this->assertSame('Minta sétány', self::at($parcel, 'DeliveryAddress', 'Street'));
        $this->assertSame('3', self::at($parcel, 'DeliveryAddress', 'HouseNumber'));
        $this->assertSame('ORD-1003', $parcel['Content']);
        $this->assertSame('1117-LOCKER', self::at($parcel, 'ServiceList', 0, 'PSDParameter', 'StringValue'));
    }

    public function test_floor_and_door_details_are_sent_in_house_number_info(): void
    {
        $recipient = Address::make('Kovács Péter', '1061', 'Budapest', 'Andrássy út 60. III/12', 'HU', '+36301234567');

        $this->driver(self::json(self::printed()))->createParcel(
            ParcelRequest::make()->reference('ORD-1004')->sender(self::sender())->recipient($recipient),
        );

        $address = self::arrayAt($this->requestJson(0), 'ParcelList', 0, 'DeliveryAddress');
        $this->assertSame('Andrássy út', $address['Street']);
        $this->assertSame('60', $address['HouseNumber']);
        $this->assertSame('III/12', $address['HouseNumberInfo']);
    }

    public function test_the_default_sender_from_the_settings_is_used(): void
    {
        $driver = new GlsDriver([
            'username' => 'api@example.com',
            'password' => 'abc',
            'client_number' => 12345,
            'sender' => ['name' => 'Default Sender Kft.', 'postcode' => '1011', 'city' => 'Budapest', 'street' => 'Fő utca 1.', 'phone' => '+3612345678'],
        ], $this->http(self::json(self::printed())));

        $driver->createParcel(ParcelRequest::make()->reference('ORD-1')->recipient(self::recipient()));

        $this->assertSame('Default Sender Kft.', self::at($this->requestJson(0), 'ParcelList', 0, 'PickupAddress', 'Name'));
    }

    public function test_a_missing_sender_is_refused_before_any_request(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('sender');

        try {
            $this->driver()->createParcel(ParcelRequest::make()->reference('ORD-1')->recipient(self::recipient()));
        } finally {
            $this->assertSame(0, $this->requestCount());
        }
    }

    public function test_missing_credentials_raise_a_configuration_error(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"password"');

        (new GlsDriver(['username' => 'api@example.com', 'client_number' => 1]))->track('700000000016');
    }

    public function test_a_duplicate_request_recovers_the_parcel_printed_moments_ago(): void
    {
        $driver = $this->driver(
            self::json(['Labels' => null, 'PrintLabelsErrorList' => [['ErrorCode' => 31, 'ErrorDescription' => 'Duplicate request', 'ClientReferenceList' => ['ORD-1001'], 'ParcelIdList' => []]], 'PrintLabelsInfoList' => []]),
            self::json(['GetParcelListErrors' => [], 'PrintDataInfoList' => [
                ['ClientReference' => 'ORD-0999', 'ParcelId' => 4711000, 'ParcelNumber' => 700000000015],
                ['ClientReference' => 'ORD-1001', 'ParcelId' => 4711001, 'ParcelNumber' => 700000000016],
            ]]),
        );

        $result = $driver->createParcel(self::quickstart());

        $this->assertSame('700000000016', $result->trackingNumber);
        $this->assertSame('4711001', $result->parcelId);
        $this->assertTrue($result->raw['recovered']);
        $this->assertStringEndsWith('/GetParcelList', (string) $this->request(1)->getUri());
        $this->assertMatchesRegularExpression('#^/Date\(\d+\)/$#', self::stringAt($this->requestJson(1), 'PrintDateFrom'));
    }

    public function test_a_refused_parcel_raises_the_gls_error_code(): void
    {
        $driver = $this->driver(self::json([
            'Labels' => null,
            'PrintLabelsErrorList' => [['ErrorCode' => 13, 'ErrorDescription' => 'Parcel validation issue', 'ClientReferenceList' => ['ORD-1001'], 'ParcelIdList' => []]],
            'PrintLabelsInfoList' => [],
        ]));

        try {
            $driver->createParcel(self::quickstart());
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('gls', $exception->carrier);
            $this->assertSame('13', $exception->errorCode);
            $this->assertStringContainsString('Parcel validation issue', $exception->getMessage());
            $this->assertSame(['ORD-1001'], self::at($exception->context, 'errors', 0, 'client_references'));
        }
    }

    public function test_an_http_error_keeps_status_and_body(): void
    {
        try {
            $this->driver(new Response(500, [], 'Internal error'))->createParcel(self::quickstart());
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame(500, $exception->httpStatus);
            $this->assertSame('Internal error', $exception->responseBody);
        }
    }

    public function test_get_label_reprints_by_parcel_id_in_the_requested_format(): void
    {
        $label = $this->driver(self::json(['Labels' => base64_encode("%PDF-1.7\n%%EOF"), 'GetPrintedLabelsErrorList' => []]))
            ->getLabel('4711001', LabelFormat::PdfA4);

        $this->assertSame(LabelFormat::PdfA4, $label->format);
        $this->assertSame("%PDF-1.7\n%%EOF", $label->content);
        $this->assertSame('application/pdf', $label->mimeType());

        $body = $this->requestJson(0);
        $this->assertStringEndsWith('/GetPrintedLabels', (string) $this->request(0)->getUri());
        $this->assertSame([4711001], $body['ParcelIdList']);
        $this->assertSame('A4_2x2', $body['TypeOfPrinter']);
    }

    public function test_get_label_refuses_a_value_that_is_not_a_parcel_id(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->driver()->getLabel('ABC-1');
    }

    public function test_delete_parcel_calls_delete_labels(): void
    {
        $deleted = $this->driver(self::json(['DeleteLabelsErrorList' => [], 'SuccessfullyDeletedList' => [['ParcelId' => 4711001]]]))
            ->deleteParcel('4711001');

        $this->assertTrue($deleted);
        $this->assertStringEndsWith('/DeleteLabels', (string) $this->request(0)->getUri());
        $this->assertSame([4711001], $this->requestJson(0)['ParcelIdList']);
    }

    public function test_delete_parcel_throws_when_gls_refuses(): void
    {
        $this->expectException(CarrierException::class);
        $this->expectExceptionMessage('already scanned');

        $this->driver(self::json(['DeleteLabelsErrorList' => [['ErrorCode' => 7, 'ErrorDescription' => 'Parcel already scanned']]]))
            ->deleteParcel('4711001');
    }

    public function test_track_maps_statuses_and_decodes_wcf_dates(): void
    {
        $result = $this->driver(self::json(self::fixture('gls-parcel-statuses.json')))->track('700000000016');

        $this->assertSame(CarrierStatus::Delivered, $result->status);
        $this->assertSame('5', $result->rawStatus);
        $this->assertTrue($result->isDelivered());
        $this->assertTrue($result->isFinal());
        $this->assertCount(4, $result->events);

        /* Sorted oldest first, whatever order GLS sent. */
        $this->assertSame(['51', '1', '4', '5'], array_map(static fn ($event): string => $event->rawStatus, $result->events));
        $this->assertSame(CarrierStatus::LabelCreated, $result->events[0]->status);
        $this->assertSame(CarrierStatus::InTransit, $result->events[1]->status);
        $this->assertSame(CarrierStatus::OutForDelivery, $result->events[2]->status);
        $this->assertSame('A csomag kézbesítése a mai napon várható. (Futár: 0912)', $result->events[2]->description);
        $this->assertSame('Budapest', $result->events[2]->location);
        $this->assertSame('Europe/Budapest', $result->events[0]->occurredAt->getTimezone()->getName());
        $this->assertSame('2026-09-06T10:00:00+02:00', $result->events[0]->occurredAt->format(DATE_ATOM));

        $body = $this->requestJson(0);
        $this->assertSame(700000000016, $body['ParcelNumber']);
        $this->assertFalse($body['ReturnPOD']);
        $this->assertSame('HU', $body['LanguageIsoCode']);
    }

    public function test_an_unmapped_scan_does_not_move_the_status(): void
    {
        $result = $this->driver(self::json(['GetParcelStatusErrors' => [], 'ParcelStatusList' => [
            ['StatusCode' => '54', 'StatusDate' => '/Date(1788681600000)/', 'StatusDescription' => 'GLS automatába elhelyezve'],
            ['StatusCode' => '59', 'StatusDate' => '/Date(1788691600000)/', 'StatusDescription' => 'ParcelShop pickup'],
        ]]))->track('700000000016');

        $this->assertSame(CarrierStatus::ReadyForPickup, $result->status);
        $this->assertSame('54', $result->rawStatus);
        $this->assertSame(CarrierStatus::Unknown, $result->latestEvent()?->status);
    }

    public function test_track_raises_parcel_not_found_for_error_26(): void
    {
        $this->expectException(ParcelNotFoundException::class);

        $this->driver(self::json(['GetParcelStatusErrors' => [['ErrorCode' => 26, 'ErrorDescription' => 'Parcel not found with current settings']], 'ParcelStatusList' => []]))
            ->track('700000009999');
    }

    public function test_read_calls_are_retried_once_after_a_connection_failure(): void
    {
        $driver = new GlsDriver(['username' => 'u', 'password' => 'p', 'client_number' => 1, 'retries' => 1], $this->http(self::connectionFailure(), self::connectionFailure()));

        try {
            $driver->track('700000000016');
            $this->fail('Expected a ConnectionException.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('api.test.mygls.hu', $exception->getMessage());
        }

        $this->assertSame(2, $this->requestCount());
    }

    public function test_write_calls_are_never_retried(): void
    {
        $driver = new GlsDriver(['username' => 'u', 'password' => 'p', 'client_number' => 1, 'retries' => 3], $this->http(self::connectionFailure(), self::json(self::printed())));

        try {
            $driver->createParcel(self::quickstart());
            $this->fail('Expected a ConnectionException.');
        } catch (ConnectionException) {
            $this->assertSame(1, $this->requestCount());
            $this->assertSame(1, $this->mock->count());
        }
    }

    public function test_production_url_is_used_when_sandbox_is_off(): void
    {
        $driver = new GlsDriver(['username' => 'u', 'password' => 'p', 'client_number' => 1, 'sandbox' => 'false'], $this->http(self::json(['DeleteLabelsErrorList' => []])));
        $driver->deleteParcel('1');

        $this->assertSame('https://api.mygls.hu/ParcelService.svc/json/DeleteLabels', (string) $this->request(0)->getUri());
    }

    public function test_pickup_points_come_from_the_public_feed(): void
    {
        $driver = $this->driver(self::json(self::fixture('gls-delivery-points.json')), self::json(self::fixture('gls-delivery-points.json')));

        $all = $driver->pickupPoints();
        $this->assertSame('https://map.gls-hungary.com/data/deliveryPoints/hu.json', (string) $this->request(0)->getUri());
        $this->assertCount(2, $all, 'Inactive points are left out by default.');
        $this->assertSame('1054-01', $all[0]->id);
        $this->assertSame(PickupPointType::Shop, $all[0]->type);
        $this->assertSame(47.5021, $all[0]->latitude);
        $this->assertTrue($all[0]->acceptsCash);
        $this->assertSame('99001', $all[0]->secondaryId);
        $this->assertSame(PickupPointType::Locker, $all[1]->type);
        $this->assertSame(40_000, $all[1]->maxWeightGrams);

        $lockers = $driver->pickupPoints(['type' => PickupPointType::Locker, 'postcode' => '11']);
        $this->assertSame(['1117-LOCKER'], array_map(static fn (PickupPoint $point): string => $point->id, $lockers));
    }

    public function test_modify_cod(): void
    {
        $this->assertTrue($this->driver(self::json(['ModifyCODError' => []]))->modifyCod('700000000016', 15000, 'ORD-1001'));
        $this->assertSame(['ParcelNumber' => 700000000016, 'CODAmount' => 15000], array_intersect_key($this->requestJson(0), ['ParcelNumber' => 1, 'CODAmount' => 1]));
    }

    public function test_zpl_labels_use_the_thermo_zpl_printer(): void
    {
        $label = $this->driver(self::json(['Labels' => array_map('ord', str_split('^XA^XZ')), 'GetPrintedLabelsErrorList' => []]))
            ->getLabel('4711001', LabelFormat::Zpl);

        $this->assertSame('^XA^XZ', $label->content);
        $this->assertSame('ThermoZPL', $this->requestJson(0)['TypeOfPrinter']);
        $this->assertSame(LabelFormat::PdfA6, GlsPrinterType::from('Thermo')->labelFormat());
    }

    public function test_password_hash_matches_sha512_bytes(): void
    {
        $this->assertSame(array_values(unpack('C*', hash('sha512', 'secret', true)) ?: []), GlsAccount::hashPassword('secret'));
        $this->assertStringNotContainsString('secret', print_r(new GlsAccount('user', 'secret', 1), true));
    }

    /**
     * @return iterable<string, array{string, CarrierStatus}>
     */
    public static function statusCodes(): iterable
    {
        yield 'data received' => ['51', CarrierStatus::LabelCreated];
        yield 'picked up' => ['1', CarrierStatus::InTransit];
        yield 'stored for new date' => ['9', CarrierStatus::InTransit];
        yield 'out for delivery' => ['4', CarrierStatus::OutForDelivery];
        yield 'in parcel box' => ['54', CarrierStatus::ReadyForPickup];
        yield 'parcelshop' => ['55', CarrierStatus::ReadyForPickup];
        yield 'delivered' => ['5', CarrierStatus::Delivered];
        yield 'neighbour' => ['58', CarrierStatus::Delivered];
        yield 'locker full' => ['401', CarrierStatus::Exception];
        yield 'refused' => ['17', CarrierStatus::Exception];
        yield 'storage time reached' => ['57', CarrierStatus::Returned];
        yield 'returned' => ['23', CarrierStatus::Returned];
        yield 'damage scan' => ['28', CarrierStatus::Unknown];
        yield 'customer service' => ['37', CarrierStatus::Unknown];
        yield 'not a number' => ['X', CarrierStatus::Unknown];
    }

    #[DataProvider('statusCodes')]
    public function test_status_mapping(string $code, CarrierStatus $expected): void
    {
        $this->assertSame($expected, GlsStatusMapper::map($code));
    }
}
