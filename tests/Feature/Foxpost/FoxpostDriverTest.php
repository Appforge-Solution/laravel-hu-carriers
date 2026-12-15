<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Feature\Foxpost;

use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\InvalidPhoneNumberException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Exceptions\UnsupportedOperationException;
use AppForge\HuCarriers\Foxpost\FoxpostDriver;
use AppForge\HuCarriers\Foxpost\FoxpostStatusMapper;
use AppForge\HuCarriers\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

final class FoxpostDriverTest extends TestCase
{
    private function driver(Response ...$responses): FoxpostDriver
    {
        return new FoxpostDriver([
            'username' => 'shop@example.com',
            'password' => 'example-password',
            'api_key' => 'example-api-key',
            'sandbox' => true,
        ], $this->http(...$responses));
    }

    private static function created(string $barcode = 'CLFOX0012345678'): Response
    {
        return self::json(['valid' => true, 'parcels' => [['clFoxId' => $barcode, 'refCode' => 'ORD-3001', 'errors' => []]]]);
    }

    private static function parcel(): ParcelRequest
    {
        return ParcelRequest::make()
            ->reference('ORD-3001')
            ->recipient(self::recipient())
            ->weightGrams(1200)
            ->dimensionsCm(30, 20, 15)
            ->content('Póló')
            ->cod(8990)
            ->pickupPoint('hu0001');
    }

    public function test_create_parcel_sends_a_locker_parcel_with_a_normalised_phone(): void
    {
        $result = $this->driver(self::created())->createParcel(self::parcel());

        $this->assertSame('CLFOX0012345678', $result->trackingNumber);
        $this->assertSame('CLFOX0012345678', $result->reference());
        $this->assertNull($result->label);

        $request = $this->request(0);
        $this->assertSame('https://webapi-test.foxpost.hu/api/parcel?isWeb=false', (string) $request->getUri());
        $this->assertSame('Basic '.base64_encode('shop@example.com:example-password'), $request->getHeaderLine('Authorization'));
        $this->assertSame('example-api-key', $request->getHeaderLine('Api-key'));

        $this->assertSame([[
            'refCode' => 'ORD-3001',
            'recipientName' => 'Kovács Péter',
            'recipientPhone' => '+36301234567',
            'recipientEmail' => 'peter@example.com',
            'size' => 'S',
            'cod' => 8990,
            'comment' => 'Póló',
            'destination' => 'hu0001',
        ]], $this->requestJson(0));
    }

    public function test_with_label_downloads_the_label_in_the_same_call(): void
    {
        $result = $this->driver(self::created(), self::pdf())->createParcel(self::parcel()->withLabel());

        $this->assertTrue($result->hasLabel());
        $this->assertSame('https://webapi-test.foxpost.hu/api/label/A6', (string) $this->request(1)->getUri());
        $this->assertSame(['CLFOX0012345678'], $this->requestJson(1));
        $this->assertSame('application/pdf', $this->request(1)->getHeaderLine('Accept'));
    }

    public function test_home_delivery_uses_the_recipient_address(): void
    {
        $this->driver(self::created())->createParcel(
            ParcelRequest::make()->reference('ORD-3002')->recipient(self::recipient())->note('Kapukód 12')->option('size', 'm')->option('fragile', true),
        );

        $payload = self::arrayAt($this->requestJson(0), 0);
        $this->assertArrayNotHasKey('destination', $payload);
        $this->assertSame('1117', $payload['recipientZip']);
        $this->assertSame('Budapest', $payload['recipientCity']);
        $this->assertSame('Infopark sétány 1.', $payload['recipientAddress']);
        $this->assertSame('HU', $payload['recipientCountry']);
        $this->assertSame('Kapukód 12', $payload['deliveryNote']);
        $this->assertSame('M', $payload['size']);
        $this->assertSame(0, $payload['cod']);
        $this->assertTrue($payload['fragile']);
    }

    public function test_a_refused_parcel_raises_the_field_errors(): void
    {
        try {
            $this->driver(self::json(['valid' => false, 'parcels' => [['clFoxId' => null, 'errors' => [['field' => 'destination', 'code' => 'INVALID_APM_ID']]]]]))
                ->createParcel(self::parcel());
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('destination INVALID_APM_ID', $exception->errorCode);
            $this->assertStringContainsString('INVALID_APM_ID', $exception->getMessage());
        }
    }

    public function test_a_landline_number_is_refused_before_any_request(): void
    {
        $recipient = Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '+36 1 234 5678', 'peter@example.com');

        try {
            $this->driver()->createParcel(ParcelRequest::make()->recipient($recipient)->pickupPoint('hu0001'));
            $this->fail('Expected an InvalidPhoneNumberException.');
        } catch (InvalidPhoneNumberException $exception) {
            $this->assertSame('+36 1 234 5678', $exception->phone);
            $this->assertSame(0, $this->requestCount());
        }
    }

    public function test_missing_email_and_non_huf_cod_are_refused(): void
    {
        try {
            $this->driver()->createParcel(ParcelRequest::make()->recipient(self::recipient()->withEmail(null))->pickupPoint('hu0001'));
            $this->fail('Expected an InvalidRequestException for missing email.');
        } catch (InvalidRequestException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
        }

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('HUF');
        $this->driver()->createParcel(self::parcel()->cod(25, 'EUR'));
    }

    public function test_heavy_parcels_and_missing_phones_are_refused(): void
    {
        try {
            $this->driver()->createParcel(self::parcel()->weightKg(26));
            $this->fail('Expected an InvalidRequestException.');
        } catch (InvalidRequestException $exception) {
            $this->assertStringContainsString('25 kg', $exception->getMessage());
        }

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('mobile phone');
        $this->driver()->createParcel(ParcelRequest::make()->recipient(self::recipient()->withPhone(null))->pickupPoint('hu0001'));
    }

    public function test_get_label_returns_the_pdf(): void
    {
        $label = $this->driver(self::pdf())->getLabel('CLFOX0012345678');

        $this->assertSame(LabelFormat::PdfA6, $label->format);
        $this->assertTrue($label->isPdf());
    }

    public function test_get_label_rejects_a_non_pdf_answer_and_other_formats(): void
    {
        try {
            $this->driver(new Response(200, [], '<html>maintenance</html>'))->getLabel('CLFOX0012345678');
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('invalid_response', $exception->errorCode);
        }

        $this->expectException(UnsupportedOperationException::class);
        $this->driver()->getLabel('CLFOX0012345678', LabelFormat::Zpl);
    }

    public function test_delete_parcel(): void
    {
        $this->assertTrue($this->driver(new Response(204))->deleteParcel('CLFOX0012345678'));
        $this->assertSame('DELETE', $this->request(0)->getMethod());
        $this->assertSame('https://webapi-test.foxpost.hu/api/parcel/CLFOX0012345678', (string) $this->request(0)->getUri());
    }

    public function test_delete_parcel_reports_foxpost_s_error(): void
    {
        $this->expectException(CarrierException::class);
        $this->expectExceptionMessage('HTTP 400: Parcel already in locker');

        $this->driver(self::json(['error' => 'Parcel already in locker'], 400))->deleteParcel('CLFOX0012345678');
    }

    public function test_track_maps_the_traces(): void
    {
        $result = $this->driver(self::json(['clFoxId' => 'CLFOX0012345678', 'traces' => [
            ['status' => 'OPERIN', 'statusDate' => '2026-12-08T11:05:00', 'apmName' => 'Example Plaza', 'longName' => 'Automatába érkezett'],
            ['status' => 'CREATE', 'createdAt' => '2026-12-07T09:00:00', 'apmName' => null],
            ['status' => 'SORTIN', 'createdAt' => '2026-12-07T18:20:00', 'place' => 'Depó'],
        ]]))->track('CLFOX0012345678');

        $this->assertSame(CarrierStatus::ReadyForPickup, $result->status);
        $this->assertSame('OPERIN', $result->rawStatus);
        $this->assertSame(['CREATE', 'SORTIN', 'OPERIN'], array_map(static fn ($event): string => $event->rawStatus, $result->events));
        $this->assertSame('Automatába érkezett', $result->events[2]->description);
        $this->assertSame('Example Plaza', $result->events[2]->location);
        $this->assertSame('Depó', $result->events[1]->location);
        $this->assertSame('2026-12-08T11:05:00+01:00', $result->events[2]->occurredAt->format(DATE_ATOM));
        $this->assertSame('https://webapi-test.foxpost.hu/api/tracking/tracks/CLFOX0012345678', (string) $this->request(0)->getUri());
    }

    public function test_track_raises_parcel_not_found_for_404(): void
    {
        $this->expectException(ParcelNotFoundException::class);

        $this->driver(new Response(404))->track('CLFOX0000000000');
    }

    public function test_pickup_points_come_from_the_public_feed(): void
    {
        $points = $this->driver(self::json(self::fixture('foxpost-apms.json')))->pickupPoints();

        $this->assertSame('https://cdn.foxpost.hu/foxplus.json', (string) $this->request(0)->getUri());
        $this->assertSame(['hu0001', 'hu0002'], array_map(static fn ($point): string => $point->id, $points));
        $this->assertSame(PickupPointType::Locker, $points[0]->type);
        $this->assertFalse($points[0]->acceptsCash);
        $this->assertTrue($points[0]->acceptsCard);
        $this->assertSame('1001', $points[0]->secondaryId);
        $this->assertSame(19.0723, $points[0]->longitude);
        $this->assertSame('1138 Budapest, Minta út 1.', $points[0]->address());
        $this->assertNotNull($points[0]->distanceTo(47.4979, 19.0402));
        $this->assertFalse($this->request(0)->hasHeader('Authorization'), 'The public feed gets no credentials.');
        $this->assertFalse($this->request(0)->hasHeader('Api-key'));
    }

    public function test_pickup_point_search_and_limit(): void
    {
        $points = $this->driver(self::json(self::fixture('foxpost-apms.json')))->pickupPoints(['search' => 'győr', 'limit' => 5, 'active_only' => false]);

        $this->assertSame(['hu0002'], array_map(static fn ($point): string => $point->id, $points));
    }

    public function test_update_parcel_and_delivery_note(): void
    {
        $driver = $this->driver(self::json(['valid' => true]), self::pdf());

        $this->assertTrue($driver->updateParcel('CLFOX0012345678', self::parcel()->cod(10000)));
        $sent = self::arrayAt($this->requestJson(0), 0);
        $this->assertSame('CLFOX0012345678', $sent['barcode']);
        $this->assertSame(10000, $sent['cod']);
        $this->assertSame('Kovács Péter', $sent['recipientName']);
        $this->assertSame('peter@example.com', $sent['recipientEmail']);
        $this->assertSame('PUT', $this->request(0)->getMethod());
        $this->assertSame('https://webapi-test.foxpost.hu/api/parcel?isWeb=false', (string) $this->request(0)->getUri());

        $note = $driver->deliveryNote(['CLFOX0012345678']);
        $this->assertTrue($note->isPdf());
        $this->assertStringEndsWith('/label/deliveryNote', (string) $this->request(1)->getUri());
    }

    /**
     * @return iterable<string, array{?int, array{length: int, width: int, height: int}|null, ?string}>
     */
    public static function sizes(): iterable
    {
        yield 'flat and light' => [1000, ['length' => 30, 'width' => 20, 'height' => 5], 'XS'];
        yield 'small box' => [3000, ['length' => 30, 'width' => 20, 'height' => 15], 'S'];
        yield 'heavy flat parcel' => [16000, ['length' => 30, 'width' => 20, 'height' => 5], 'M'];
        yield 'large' => [5000, ['length' => 60, 'width' => 50, 'height' => 40], 'L'];
        yield 'oversize' => [5000, ['length' => 80, 'width' => 70, 'height' => 65], 'XL'];
        yield 'no dimensions' => [5000, null, null];
    }

    /**
     * @param  array{length: int, width: int, height: int}|null  $dimensions
     */
    #[DataProvider('sizes')]
    public function test_locker_size(?int $grams, ?array $dimensions, ?string $expected): void
    {
        $this->assertSame($expected, FoxpostDriver::sizeFor($grams, $dimensions));
    }

    public function test_status_mapping(): void
    {
        $this->assertSame(CarrierStatus::LabelCreated, FoxpostStatusMapper::map('create'));
        $this->assertSame(CarrierStatus::Delivered, FoxpostStatusMapper::map('RECEIVE'));
        $this->assertSame(CarrierStatus::Delivered, FoxpostStatusMapper::map('HDRECEIVE'));
        $this->assertSame(CarrierStatus::OutForDelivery, FoxpostStatusMapper::map('HDCOURIER'));
        $this->assertSame(CarrierStatus::Returned, FoxpostStatusMapper::map('OVERTIMEOUT'));
        $this->assertSame(CarrierStatus::Returned, FoxpostStatusMapper::map('BACKTOSENDER'));
        $this->assertSame(CarrierStatus::Exception, FoxpostStatusMapper::map('HDUNDELIVERABLE'));
        $this->assertSame(CarrierStatus::Unknown, FoxpostStatusMapper::map('SOMETHINGNEW'));
    }
}
