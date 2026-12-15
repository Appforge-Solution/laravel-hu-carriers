<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Feature\Mpl;

use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\ConfigurationException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Exceptions\UnsupportedOperationException;
use AppForge\HuCarriers\Mpl\MplDriver;
use AppForge\HuCarriers\Mpl\MplStatusMapper;
use AppForge\HuCarriers\Support\ArrayCache;
use AppForge\HuCarriers\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\SimpleCache\CacheInterface;

final class MplDriverTest extends TestCase
{
    private const LABEL = 'JVBERi0xLjQKJSVFT0Y=';

    /**
     * @param  list<Response>  $responses
     * @param  array<string, mixed>  $overrides
     */
    private function driver(array $responses, array $overrides = [], ?CacheInterface $cache = null): MplDriver
    {
        return new MplDriver([
            'client_id' => 'example-client',
            'client_secret' => 'example-secret',
            'accounting_code' => '9000001',
            'account_number' => '11111111-22222222-33333333',
            'sandbox' => true,
            ...$overrides,
        ], $this->http(...$responses), $cache);
    }

    private static function token(string $value = 'token-1', int $expiresIn = 1799): Response
    {
        return self::json(['access_token' => $value, 'token_type' => 'Bearer', 'expires_in' => (string) $expiresIn]);
    }

    private static function created(): Response
    {
        return self::json([[
            'webshopId' => 'ORD-2001',
            'trackingNumber' => 'PKEXA00000001',
            'packageTrackingNumbers' => ['PKEXA000000010001000000100'],
            'label' => self::LABEL,
            'errors' => [],
        ]]);
    }

    private static function parcel(): ParcelRequest
    {
        return ParcelRequest::make()
            ->reference('ORD-2001')
            ->sender(self::sender())
            ->recipient(self::recipient())
            ->weightGrams(1500)
            ->note('Csengő nem működik, kérem hívjon fel érkezéskor a megadott számon')
            ->cod(12990);
    }

    public function test_create_parcel_fetches_a_token_and_returns_the_inline_label(): void
    {
        $result = $this->driver([self::token(), self::created()])->createParcel(self::parcel());

        $this->assertSame('PKEXA000000010001000000100', $result->trackingNumber);
        $this->assertSame('PKEXA00000001', $result->parcelId);
        $this->assertSame('PKEXA00000001', $result->reference());
        $this->assertTrue($result->label?->isPdf());

        $token = $this->request(0);
        $this->assertSame('https://sandbox.api.posta.hu/oauth2/token', (string) $token->getUri());
        $this->assertSame('Basic '.base64_encode('example-client:example-secret'), $token->getHeaderLine('Authorization'));
        $this->assertSame('grant_type=client_credentials', (string) $token->getBody());

        $create = $this->request(1);
        $this->assertSame('https://sandbox.api.posta.hu/v2/mplapi/shipments', (string) $create->getUri());
        $this->assertSame('Bearer token-1', $create->getHeaderLine('Authorization'));
        $this->assertSame('9000001', $create->getHeaderLine('X-Accounting-Code'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $create->getHeaderLine('X-Request-ID'));

        $payload = self::arrayAt($this->requestJson(1), 0);
        $this->assertSame('ORD-2001', $payload['orderId']);
        $this->assertSame('ORD-2001', $payload['webshopId']);
        $this->assertSame('A6', $payload['labelType']);
        $this->assertSame('9000001', self::at($payload, 'sender', 'agreement'));
        $this->assertSame('11111111-22222222-33333333', self::at($payload, 'sender', 'accountNo'));
        $this->assertSame('UV_AT', $payload['paymentMode']);
        $this->assertSame('Szabadság tér 7.', self::at($payload, 'sender', 'address', 'address'));
        $this->assertSame('+3612345678', self::at($payload, 'sender', 'contact', 'phone'));
        $this->assertSame(['value' => '1500', 'unit' => 'g'], self::at($payload, 'item', 0, 'weight'));
        $this->assertSame(['basic' => 'A_175_UZL', 'extra' => ['K_ORZ', 'K_UVT'], 'deliveryMode' => 'HA', 'cod' => '12990', 'value' => '12990'], self::at($payload, 'item', 0, 'services'));
        $this->assertSame('Kovács Péter', self::at($payload, 'recipient', 'contact', 'name'));
        $this->assertSame('+36301234567', self::at($payload, 'recipient', 'contact', 'phone'));
        $this->assertSame('Infopark sétány 1.', self::at($payload, 'recipient', 'address', 'address'));
        $this->assertSame(50, mb_strlen(self::stringAt($payload, 'recipient', 'address', 'remark')));
        $this->assertSame('10', $payload['packageRetention']);
    }

    public function test_cod_without_a_bank_account_is_a_configuration_error(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('account_number');

        try {
            $this->driver([], ['account_number' => null])->createParcel(self::parcel());
        } finally {
            $this->assertSame(0, $this->requestCount());
        }
    }

    public function test_the_access_token_is_cached_between_calls(): void
    {
        $cache = new ArrayCache;
        $driver = $this->driver([self::token(), self::created(), self::json([['trackingNumber' => 'PKEXA00000001', 'label' => self::LABEL]])], [], $cache);

        $driver->createParcel(self::parcel());
        $driver->getLabel('PKEXA00000001');

        $this->assertSame(3, $this->requestCount());
        $this->assertSame('Bearer token-1', $this->request(2)->getHeaderLine('Authorization'));

        /* A second driver on the same cache (another request, another worker) reuses the token too. */
        $second = $this->driver([self::json([['trackingNumber' => 'PKEXA00000001', 'label' => self::LABEL]])], [], $cache);
        $second->getLabel('PKEXA00000001');
        $this->assertSame(1, $this->requestCount());
        $this->assertSame('Bearer token-1', $this->request(0)->getHeaderLine('Authorization'));
    }

    public function test_an_expired_token_is_refreshed_once_on_401(): void
    {
        $cache = new ArrayCache;
        $cache->set('hu-carriers.mpl.token.'.substr(hash('sha256', 'https://sandbox.api.posta.hu|example-client'), 0, 16), 'stale-token');

        $result = $this->driver([new Response(401, [], '{"message":"expired"}'), self::token('token-2'), self::created()], [], $cache)
            ->createParcel(self::parcel());

        $this->assertSame('PKEXA000000010001000000100', $result->trackingNumber);
        $this->assertSame('Bearer stale-token', $this->request(0)->getHeaderLine('Authorization'));
        $this->assertStringEndsWith('/oauth2/token', (string) $this->request(1)->getUri());
        $this->assertSame('Bearer token-2', $this->request(2)->getHeaderLine('Authorization'));
    }

    public function test_a_failed_token_request_is_reported(): void
    {
        try {
            $this->driver([new Response(401, [], '{"error":"invalid_client"}')])->track('PKEXA000000010001000000100');
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame(401, $exception->httpStatus);
            $this->assertStringContainsString('OAuth2', $exception->getMessage());
        }
    }

    public function test_a_locker_pickup_point_is_addressed_by_its_exact_name(): void
    {
        $locker = new PickupPoint('mpl', '300030', PickupPointType::Locker, '12 sz. automata - Example Center', '1117', 'Budapest', 'Minta sétány 3.', secondaryId: '12 sz. automata - Example Center');

        $this->driver([self::token(), self::created()])->createParcel(
            ParcelRequest::make()->reference('ORD-2002')->sender(self::sender())->recipient(self::recipient())->weightGrams(800)->pickupPoint($locker)->note('ignored'),
        );

        $payload = self::arrayAt($this->requestJson(1), 0);
        $this->assertSame('CS', self::at($payload, 'item', 0, 'services', 'deliveryMode'));
        $this->assertSame(['K_ORZ'], self::at($payload, 'item', 0, 'services', 'extra'));
        $this->assertSame('12 sz. automata - Example Center', self::at($payload, 'recipient', 'address', 'parcelPickupSite'));
        $this->assertSame('1117', self::at($payload, 'recipient', 'address', 'postCode'));
        $this->assertArrayNotHasKey('remark', self::arrayAt($payload, 'recipient', 'address'));
        $this->assertArrayNotHasKey('paymentMode', $payload);
        $this->assertSame('5', $payload['packageRetention']);
    }

    public function test_a_postapont_by_name_and_multi_parcel_shipments(): void
    {
        $this->driver([self::token(), self::created()])->createParcel(
            ParcelRequest::make()->reference('ORD-2003')->sender(self::sender())->recipient(self::recipient())->weightGrams(3000)->parcelCount(2)->pickupPoint('Budapest 54 posta'),
        );

        $payload = self::arrayAt($this->requestJson(1), 0);
        $this->assertCount(2, self::arrayAt($payload, 'item'));
        $this->assertSame('PP', self::at($payload, 'item', 1, 'services', 'deliveryMode'));
        $this->assertSame('1500', self::at($payload, 'item', 1, 'weight', 'value'));
        $this->assertSame('Budapest 54 posta', self::at($payload, 'recipient', 'address', 'parcelPickupSite'));
    }

    public function test_point_parcels_over_20_kg_are_refused(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('20 kg');

        $this->driver([])->createParcel(ParcelRequest::make()->reference('ORD-1')->sender(self::sender())->recipient(self::recipient())->weightKg(21)->pickupPoint('Budapest 54 posta'));
    }

    public function test_a_weight_is_required(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('weight');

        $this->driver([])->createParcel(ParcelRequest::make()->reference('ORD-1')->sender(self::sender())->recipient(self::recipient()));
    }

    public function test_refusals_in_the_response_body_raise_the_mpl_error_code(): void
    {
        try {
            $this->driver([self::token(), self::json([['errors' => [['code' => 'POSTCODE_INVALID', 'parameter' => 'recipient.address.postCode', 'text' => 'Invalid post code']]]])])
                ->createParcel(self::parcel());
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('POSTCODE_INVALID', $exception->errorCode);
            $this->assertStringContainsString('recipient.address.postCode', $exception->getMessage());
        }
    }

    public function test_http_errors_carry_mpl_s_message(): void
    {
        $this->expectException(CarrierException::class);
        $this->expectExceptionMessage('HTTP 400: Missing agreement');

        $this->driver([self::token(), self::json(['message' => 'Missing agreement'], 400)])->createParcel(self::parcel());
    }

    public function test_get_label_downloads_by_consignment_number_and_matches_entry(): void
    {
        $label = $this->driver([self::token(), self::json([
            ['trackingNumber' => 'PKOTHER999', 'label' => base64_encode('%PDF-WRONG')],
            ['trackingNumber' => 'PKEXA00000001', 'label' => self::LABEL],
        ])])->getLabel('PKEXA00000001', LabelFormat::PdfA4);

        $this->assertSame(LabelFormat::PdfA4, $label->format);
        $this->assertSame("%PDF-1.4\n%%EOF", $label->content);
        $this->assertSame('https://sandbox.api.posta.hu/v2/mplapi/shipments/label?trackingNumber=PKEXA00000001&labelType=A5inA4', (string) $this->request(1)->getUri());
    }

    public function test_get_label_refuses_mismatched_tracking_number_entries(): void
    {
        $this->expectException(CarrierException::class);
        $this->expectExceptionMessage('no matching trackingNumber');

        $this->driver([self::token(), self::json([
            ['trackingNumber' => 'PKOTHER999', 'label' => self::LABEL],
        ])])->getLabel('PKEXA00000001');
    }

    public function test_non_huf_cod_is_rejected_before_any_request(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('HUF');

        try {
            $this->driver([])->createParcel(self::parcel()->cod(40, 'EUR'));
        } finally {
            $this->assertSame(0, $this->requestCount());
        }
    }

    public function test_close_shipments_raises_when_mpl_returns_carrier_errors(): void
    {
        try {
            $this->driver([self::token(), self::json([['errors' => [['code' => 'NO_OPEN_SHIPMENTS', 'text' => 'Nothing to close']]]])])
                ->closeShipments();
            $this->fail('Expected a CarrierException.');
        } catch (CarrierException $exception) {
            $this->assertSame('NO_OPEN_SHIPMENTS', $exception->errorCode);
            $this->assertStringContainsString('Nothing to close', $exception->getMessage());
        }
    }

    public function test_track_accepts_dotted_and_dashed_dates_and_rejects_impossible_dates(): void
    {
        $result = $this->driver([self::token(), self::json(['trackAndTrace' => [
            ['c1' => 'PK1', 'c9' => 'Felvéve', 'c11' => '2026.12.07.', 'c12' => '10:15:00', 'c43' => '1'],
            ['c1' => 'PK1', 'c9' => 'Feldolgozás', 'c11' => '2026-12-08', 'c12' => '11:30', 'c43' => '2'],
            ['c1' => 'PK1', 'c9' => 'Invalid calendar date', 'c11' => '20260230', 'c12' => '12:00:00', 'c43' => '5'],
        ]])])->track('PK1');

        $this->assertCount(2, $result->events);
        $this->assertSame('2026-12-07 10:15:00', $result->events[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 11:30:00', $result->events[1]->occurredAt->format('Y-m-d H:i:s'));
    }

    public function test_short_lived_token_ttl_never_exceeds_expires_in(): void
    {
        $this->assertSame(1740, \AppForge\HuCarriers\Mpl\MplClient::tokenTtl(1800));
        $this->assertSame(30, \AppForge\HuCarriers\Mpl\MplClient::tokenTtl(90));
        $this->assertSame(15, \AppForge\HuCarriers\Mpl\MplClient::tokenTtl(30));
        $this->assertSame(0, \AppForge\HuCarriers\Mpl\MplClient::tokenTtl(0));
    }

    public function test_zpl_labels_are_not_offered_by_the_api(): void
    {
        $this->expectException(UnsupportedOperationException::class);

        $this->driver([])->getLabel('PKEXA00000001', LabelFormat::Zpl);
    }

    public function test_delete_parcel(): void
    {
        $this->assertTrue($this->driver([self::token(), new Response(200, [], '')])->deleteParcel('PKEXA00000001'));
        $this->assertSame('DELETE', $this->request(1)->getMethod());
        $this->assertSame('https://sandbox.api.posta.hu/v2/mplapi/shipments/PKEXA00000001', (string) $this->request(1)->getUri());
    }

    public function test_delete_parcel_throws_after_the_day_is_closed(): void
    {
        $this->expectException(CarrierException::class);

        $this->driver([self::token(), self::json(['message' => 'Shipment already closed'], 409)])->deleteParcel('PKEXA00000001');
    }

    public function test_track_maps_categories_and_ignores_cod_settlement(): void
    {
        $result = $this->driver([self::token(), self::json(['trackAndTrace' => [
            ['c1' => 'PKEXA000000010001000000100', 'c9' => 'Felvétel a feladótól', 'c11' => '20261207', 'c12' => '10:15:00', 'c13' => 'Budapest 54', 'c43' => '1'],
            ['c1' => 'PKEXA000000010001000000100', 'c9' => 'Csomagautomatában átvehető', 'c11' => '20261208', 'c12' => '074211', 'c13' => null, 'c43' => '4'],
            ['c1' => 'PKEXA000000010001000000100', 'c9' => 'UTALT - Elszamolasi esemeny', 'c11' => '20261210', 'c12' => '01:30:59', 'c43' => '4'],
            ['c1' => 'PKOTHER', 'c9' => 'Kézbesítve', 'c11' => '20261209', 'c12' => '10:00:00', 'c43' => '5'],
        ]])])->track('PKEXA000000010001000000100');

        $this->assertSame(CarrierStatus::ReadyForPickup, $result->status);
        $this->assertSame('4', $result->rawStatus);
        $this->assertCount(3, $result->events);
        $this->assertSame(CarrierStatus::InTransit, $result->events[0]->status);
        $this->assertSame('Budapest 54', $result->events[0]->location);
        $this->assertSame('2026-12-08 07:42:11', $result->events[1]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame(CarrierStatus::Unknown, $result->events[2]->status);

        $this->assertSame('https://sandbox.api.posta.hu/v2/nyomkovetes/registered', (string) $this->request(1)->getUri());
        $this->assertSame(['ids' => ['PKEXA000000010001000000100'], 'state' => 'all', 'language' => 'hu'], $this->requestJson(1));
    }

    public function test_close_shipments_returns_the_manifest_and_prices(): void
    {
        $manifest = $this->driver([self::token(), self::json([['manifest' => self::LABEL, 'trackingNrPrices' => [
            ['trackingNumber' => 'PKEXA000000010001000000100', 'price' => 1250],
            ['trackingNumber' => 'PKEXA000000010001000000200', 'price' => '1990.5'],
        ]]])])->closeShipments();

        $this->assertTrue($manifest->hasDocument());
        $this->assertSame("%PDF-1.4\n%%EOF", $manifest->document?->content);
        $this->assertSame(['PKEXA000000010001000000100' => 1250.0, 'PKEXA000000010001000000200' => 1990.5], $manifest->prices);
        $this->assertSame(3240.5, $manifest->total());
        $this->assertSame('https://sandbox.api.posta.hu/v2/mplapi/shipments/close', (string) $this->request(1)->getUri());
        $this->assertSame(['checkList' => true, 'checkListWithPrice' => true], $this->requestJson(1));
    }

    public function test_pickup_points_read_both_public_feeds(): void
    {
        $driver = $this->driver([self::xml(self::fixture('mpl-postapont.xml')), self::xml(self::fixture('mpl-lockers.xml'))]);
        $points = $driver->pickupPoints();

        $this->assertCount(3, $points);
        $this->assertSame(PickupPointType::PostOffice, $points[0]->type);
        $this->assertSame('Példa utca 10', $points[0]->street);
        $this->assertSame(47.5021, $points[0]->latitude);
        $this->assertSame('Budapest 54 posta', $points[0]->secondaryId);
        $this->assertSame(PickupPointType::Shop, $points[1]->type);
        $this->assertSame(PickupPointType::Locker, $points[2]->type);
        $this->assertFalse($points[2]->acceptsCash);
        $this->assertSame(0, $this->countTokenRequests(), 'The public feeds need no token.');
    }

    public function test_locker_filter_reads_only_the_locker_feed(): void
    {
        $points = $this->driver([self::xml(self::fixture('mpl-lockers.xml'))])->pickupPoints(['type' => 'locker', 'city' => 'budapest']);

        $this->assertSame(1, $this->requestCount());
        $this->assertSame(['300030'], array_map(static fn (PickupPoint $point): string => $point->id, $points));
        $this->assertSame([], $this->driver([])->pickupPoints(['country' => 'SK']));
    }

    public function test_xml_with_entities_is_refused(): void
    {
        $this->expectException(CarrierException::class);

        $this->driver([self::xml('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><postInfo>&e;</postInfo>')])
            ->pickupPoints(['type' => PickupPointType::Locker]);
    }

    public function test_production_host(): void
    {
        $this->driver([self::token(), new Response(200)], ['sandbox' => false])->deleteParcel('PK1');

        $this->assertSame('https://core.api.posta.hu/oauth2/token', (string) $this->request(0)->getUri());
    }

    /**
     * @return iterable<string, array{string, string, CarrierStatus}>
     */
    public static function events(): iterable
    {
        yield 'data received' => ['1', 'Adatfeldolgozás', CarrierStatus::LabelCreated];
        yield 'handed over' => ['1', 'Felvéve', CarrierStatus::InTransit];
        yield 'sorting' => ['2', 'Feldolgozás', CarrierStatus::InTransit];
        yield 'storage' => ['3', 'Nem kézbesíthető, őrzésre', CarrierStatus::Exception];
        yield 'return' => ['3', 'Nem kézbesíthető, visszaküldve', CarrierStatus::Returned];
        yield 'out for delivery' => ['4', 'Kézbesítés alatt', CarrierStatus::OutForDelivery];
        yield 'failed attempt' => ['4', 'Sikertelen kézbesítés', CarrierStatus::Exception];
        yield 'delivered' => ['5', 'Kézbesítve', CarrierStatus::Delivered];
        yield 'returned' => ['5', 'Feladónak visszakézbesítve', CarrierStatus::Returned];
        yield 'settlement' => ['5', 'UTALT - Elszámolási esemény', CarrierStatus::Unknown];
        yield 'unknown category' => ['9', 'Valami', CarrierStatus::Unknown];
    }

    #[DataProvider('events')]
    public function test_status_mapping(string $category, string $text, CarrierStatus $expected): void
    {
        $this->assertSame($expected, MplStatusMapper::map($category, $text));
    }

    private function countTokenRequests(): int
    {
        return count(array_filter($this->requests, static fn ($request): bool => str_ends_with($request->getUri()->getPath(), '/oauth2/token')));
    }
}
