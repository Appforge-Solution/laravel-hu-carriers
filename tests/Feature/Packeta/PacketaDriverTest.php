<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Feature\Packeta;

use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Packeta\PacketaDriver;
use AppForge\HuCarriers\Packeta\PacketaStatusMapper;
use AppForge\HuCarriers\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use SimpleXMLElement;

final class PacketaDriverTest extends TestCase
{
    private function driver(Response ...$responses): PacketaDriver
    {
        return new PacketaDriver([
            'api_password' => 'example-api-password',
            'api_key' => 'example-api-key',
            'eshop' => 'example.com',
        ], $this->http(...$responses));
    }

    private static function ok(string $result): Response
    {
        return self::xml('<?xml version="1.0" encoding="utf-8"?><response><status>ok</status><result>'.$result.'</result></response>');
    }

    private static function fault(string $fault, string $detail = ''): Response
    {
        return self::xml('<response><status>fault</status><fault>'.$fault.'</fault><string>'.$detail.'</string></response>');
    }

    private static function parcel(): ParcelRequest
    {
        return ParcelRequest::make()
            ->reference('ORD-4001')
            ->recipient(self::recipient()->withCompany('Example Bt.'))
            ->weightGrams(1500)
            ->cod(19990, 'HUF')
            ->pickupPoint('12345');
    }

    private function sentXml(int $index): SimpleXMLElement
    {
        $xml = simplexml_load_string((string) $this->request($index)->getBody());
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);

        return $xml;
    }

    public function test_create_parcel_posts_packet_attributes_as_xml(): void
    {
        $result = $this->driver(self::ok('<id>1234567890</id><barcode>Z1234567890</barcode><barcodeText>Z 123 4567 890</barcodeText>'))
            ->createParcel(self::parcel());

        $this->assertSame('Z1234567890', $result->trackingNumber);
        $this->assertSame('1234567890', $result->parcelId);
        $this->assertSame('Z 123 4567 890', $result->raw['barcodeText']);

        $request = $this->request(0);
        $this->assertSame('https://www.zasilkovna.cz/api/rest', (string) $request->getUri());
        $this->assertStringStartsWith('application/xml', $request->getHeaderLine('Content-Type'));

        $xml = $this->sentXml(0);
        $this->assertSame('createPacket', $xml->getName());
        $this->assertSame('example-api-password', (string) $xml->apiPassword);
        $attributes = $xml->packetAttributes;
        $this->assertSame('ORD-4001', (string) $attributes->number);
        $this->assertSame('Kovács', (string) $attributes->name);
        $this->assertSame('Péter', (string) $attributes->surname);
        $this->assertSame('peter@example.com', (string) $attributes->email);
        $this->assertSame('+36301234567', (string) $attributes->phone);
        $this->assertSame('12345', (string) $attributes->addressId);
        $this->assertSame('19990', (string) $attributes->value);
        $this->assertSame('19990', (string) $attributes->cod);
        $this->assertSame('HUF', (string) $attributes->currency);
        $this->assertSame('1.500', (string) $attributes->weight);
        $this->assertSame('example.com', (string) $attributes->eshop);
        $this->assertSame('Example Bt.', (string) $attributes->company);
        $this->assertCount(0, $attributes->street);
    }

    public function test_home_delivery_through_a_carrier_id(): void
    {
        $this->driver(self::ok('<id>1234567891</id><barcode>Z1234567891</barcode>'))->createParcel(
            ParcelRequest::make()
                ->reference('ORD-4002')
                ->recipient(Address::make('Nagy Anna', '6720 ', 'Szeged', 'Példa utca', 'HU', null, 'anna@example.com', null, '14.'))
                ->weightGrams(250)
                ->declaredValue(5000, 'HUF')
                ->note('Hívjon érkezés előtt')
                ->option('address_id', 4159),
        );

        $attributes = $this->sentXml(0)->packetAttributes;
        $this->assertSame('4159', (string) $attributes->addressId);
        $this->assertSame('Példa utca', (string) $attributes->street);
        $this->assertSame('14.', (string) $attributes->houseNumber);
        $this->assertSame('6720', (string) $attributes->zip);
        $this->assertSame('5000', (string) $attributes->value);
        $this->assertSame('0', (string) $attributes->cod);
        $this->assertSame('0.250', (string) $attributes->weight);
        $this->assertSame('Hívjon érkezés előtt', (string) $attributes->note);
        $this->assertCount(0, $attributes->phone);
    }

    public function test_a_fault_raises_its_code(): void
    {
        try {
            $this->driver(self::fault('PacketAttributesFault', 'Invalid addressId'))->createParcel(self::parcel());
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('PacketAttributesFault', $exception->errorCode);
            $this->assertStringContainsString('Invalid addressId', $exception->getMessage());
        }
    }

    public function test_a_cod_packeta_would_round_is_refused(): void
    {
        $this->assertTrue(PacketaDriver::acceptsCod(19990, 'HUF'));
        $this->assertFalse(PacketaDriver::acceptsCod(19992, 'HUF'));
        $this->assertFalse(PacketaDriver::acceptsCod(100.5, 'CZK'));
        $this->assertTrue(PacketaDriver::acceptsCod(12.34, 'EUR'));
        $this->assertFalse(PacketaDriver::acceptsCod(10, 'USD'));

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('5 Ft steps');

        try {
            $this->driver()->createParcel(self::parcel()->cod(19992));
        } finally {
            $this->assertSame(0, $this->requestCount());
        }
    }

    public function test_requests_without_point_value_or_full_name_are_refused(): void
    {
        $cases = [
            'pickup point' => ParcelRequest::make()->reference('R')->recipient(self::recipient())->weightGrams(100)->declaredValue(1000),
            'declared value' => ParcelRequest::make()->reference('R')->recipient(self::recipient())->weightGrams(100)->pickupPoint('12345'),
            'first and a last name' => ParcelRequest::make()->reference('R')->recipient(Address::make('Cher', '1117', 'Budapest', 'Utca 1.', 'HU', '+36301234567'))->weightGrams(100)->declaredValue(1)->pickupPoint('12345'),
            'reference' => ParcelRequest::make()->recipient(self::recipient())->weightGrams(100)->declaredValue(1)->pickupPoint('12345'),
            'weight' => ParcelRequest::make()->reference('R')->recipient(self::recipient())->declaredValue(1)->pickupPoint('12345'),
        ];

        foreach ($cases as $expected => $request) {
            try {
                $this->driver()->createParcel($request);
                $this->fail('Expected a refusal mentioning '.$expected);
            } catch (InvalidRequestException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
            }
        }
    }

    public function test_pdf_and_zpl_labels(): void
    {
        $driver = $this->driver(
            self::ok(base64_encode("%PDF-1.4\n%%EOF")),
            self::ok(htmlspecialchars('^XA^FO50,50^FDZ1234567890^FS^XZ')),
            self::ok(base64_encode("%PDF-1.4\n%%EOF")),
        );

        $pdf = $driver->getLabel('Z1234567890');
        $this->assertTrue($pdf->isPdf());
        $this->assertSame('packetLabelPdf', $this->sentXml(0)->getName());
        $this->assertSame('1234567890', (string) $this->sentXml(0)->packetId);
        $this->assertSame('A6 on A6', (string) $this->sentXml(0)->format);

        $zpl = $driver->getLabel('1234567890', LabelFormat::Zpl);
        $this->assertSame('^XA^FO50,50^FDZ1234567890^FS^XZ', $zpl->content);
        $this->assertSame('203', (string) $this->sentXml(1)->dpi);

        $driver->getLabel('Z1234567890', LabelFormat::PdfA4);
        $this->assertSame('A6 on A4', (string) $this->sentXml(2)->format);
    }

    public function test_a_label_that_is_not_a_pdf_is_refused(): void
    {
        $this->expectException(CarrierException::class);

        $this->driver(self::ok(base64_encode('not a pdf')))->getLabel('Z1234567890');
    }

    public function test_delete_parcel_cancels_the_packet(): void
    {
        $this->assertTrue($this->driver(self::xml('<response><status>ok</status></response>'))->deleteParcel('Z1234567890'));
        $this->assertSame('cancelPacket', $this->sentXml(0)->getName());
        $this->assertSame('1234567890', (string) $this->sentXml(0)->packetId);
    }

    public function test_an_unknown_packet_raises_parcel_not_found(): void
    {
        $this->expectException(ParcelNotFoundException::class);

        $this->driver(self::fault('PacketIdFault'))->track('Z1234567890');
    }

    public function test_invalid_packet_ids_are_refused(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->driver()->deleteParcel('ABC');
    }

    public function test_track_reads_the_records(): void
    {
        $result = $this->driver(self::ok(
            '<record><dateTime>2026-12-07T09:00:00</dateTime><statusCode>1</statusCode><codeText>received data</codeText><statusText>Packet data received</statusText><branchId>0</branchId></record>'.
            '<record><dateTime>2026-12-07T18:00:00</dateTime><statusCode>2</statusCode><codeText>arrived</codeText><statusText>Packet arrived at depot</statusText></record>'.
            '<record><dateTime>2026-12-08T10:30:00</dateTime><statusCode>5</statusCode><codeText>ready for pickup</codeText><statusText>&lt;b&gt;Ready&lt;/b&gt; for pickup</statusText></record>'.
            '<record><dateTime>2026-12-08T11:00:00</dateTime><statusCode>26</statusCode><codeText>investigation</codeText><statusText></statusText></record>'
        ))->track('Z1234567890');

        $this->assertSame('Z1234567890', $result->trackingNumber);
        $this->assertSame(CarrierStatus::ReadyForPickup, $result->status);
        $this->assertSame('5', $result->rawStatus);
        $this->assertCount(4, $result->events);
        $this->assertSame('Ready for pickup', $result->events[2]->description);
        $this->assertSame('investigation', $result->events[3]->description);
        $this->assertSame('2026-12-08T10:30:00+01:00', $result->events[2]->occurredAt->format(DATE_ATOM));
        $this->assertSame('packetTracking', $this->sentXml(0)->getName());
    }

    public function test_an_invalid_response_is_refused(): void
    {
        try {
            $this->driver(self::xml('<html>Bad gateway</html>'))->track('Z1');
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('invalid_response', $exception->errorCode);
        }
    }

    public function test_pickup_points_read_both_feeds_and_filter_by_country(): void
    {
        $points = $this->driver(self::json(self::fixture('packeta-branch.json')), self::json(self::fixture('packeta-box.json')))->pickupPoints();

        $this->assertSame('https://pickup-point.api.packeta.com/v5/example-api-key/branch/json?lang=hu', (string) $this->request(0)->getUri());
        $this->assertSame('https://pickup-point.api.packeta.com/v5/example-api-key/box/json?lang=hu', (string) $this->request(1)->getUri());
        $this->assertSame(['12345', '67890'], array_map(static fn ($point): string => $point->id, $points));
        $this->assertSame(PickupPointType::Shop, $points[0]->type);
        $this->assertSame(10_000, $points[0]->maxWeightGrams);
        $this->assertTrue($points[0]->acceptsCard);
        $this->assertSame(PickupPointType::Locker, $points[1]->type);

        $slovak = $this->driver(self::json(self::fixture('packeta-branch.json')))->pickupPoints(['country' => 'sk', 'type' => PickupPointType::Shop]);
        $this->assertSame('81101', $slovak[0]->postcode);
        $this->assertSame(1, $this->requestCount());
    }

    public function test_a_regenerating_feed_is_reported(): void
    {
        $this->expectException(CarrierException::class);
        $this->expectExceptionMessage('regenerated');

        $this->driver(new Response(409))->pickupPoints(['type' => 'locker']);
    }

    public function test_feed_connection_failure_redacts_api_key(): void
    {
        $secret = 'packeta-super-secret-feed-key';
        $failure = new \GuzzleHttp\Exception\ConnectException(
            'cURL error 28: timeout for https://pickup-point.api.packeta.com/v5/'.$secret.'/branch/json?lang=hu',
            new \GuzzleHttp\Psr7\Request('GET', 'https://pickup-point.api.packeta.com/v5/'.$secret.'/branch/json?lang=hu'),
        );
        $driver = new PacketaDriver([
            'api_password' => 'example-api-password',
            'api_key' => $secret,
            'eshop' => 'example.com',
            'retries' => 0,
        ], $this->http($failure));

        try {
            $driver->pickupPoints(['type' => 'shop']);
            $this->fail('Expected ConnectionException.');
        } catch (\AppForge\HuCarriers\Exceptions\ConnectionException $exception) {
            $this->assertStringNotContainsString($secret, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringContainsString('pickup-point.api.packeta.com', $exception->getMessage());
        }
    }

    public function test_status_mapping(): void
    {
        $this->assertSame(CarrierStatus::LabelCreated, PacketaStatusMapper::map(1));
        $this->assertSame(CarrierStatus::InTransit, PacketaStatusMapper::map('12'));
        $this->assertSame(CarrierStatus::ReadyForPickup, PacketaStatusMapper::map(5));
        $this->assertSame(CarrierStatus::Delivered, PacketaStatusMapper::map(7));
        $this->assertSame(CarrierStatus::Returned, PacketaStatusMapper::map(10));
        $this->assertSame(CarrierStatus::Cancelled, PacketaStatusMapper::map(11));
        $this->assertSame(CarrierStatus::Exception, PacketaStatusMapper::map(17));
        $this->assertSame(CarrierStatus::Unknown, PacketaStatusMapper::map(26));
    }
}
