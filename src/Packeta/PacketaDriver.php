<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Packeta;

use AppForge\HuCarriers\Data\LabelResult;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\ParcelResult;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Data\TrackingEvent;
use AppForge\HuCarriers\Data\TrackingResult;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Support\AbstractDriver;
use AppForge\HuCarriers\Support\Arr;
use AppForge\HuCarriers\Support\HungarianPhoneNormalizer;
use AppForge\HuCarriers\Support\PickupPointFilter;
use DateTimeImmutable;
use DateTimeZone;
use DOMElement;

/**
 * Packeta Z-Points and Z-BOXes (and its home-delivery partners) through the
 * Packeta XML API. The API has no sandbox; test with a test e-shop.
 *
 * createParcel() needs a pickup point id, or `option('address_id', <carrier
 * id>)` for a home-delivery carrier. A declared value is required (the COD
 * amount is used when none is set) and a COD amount must be exact in the
 * currency's cash unit (5 Ft steps for HUF): Packeta would round it.
 *
 * Settings: api_password, api_key (pickup point feed), eshop (sender
 * indication), base_url, pickup_points_url.
 */
class PacketaDriver extends AbstractDriver
{
    public const PICKUP_POINTS_URL = 'https://pickup-point.api.packeta.com/v5/%s/%s/json?lang=%s';

    private ?PacketaClient $client = null;

    public function carrier(): Carrier
    {
        return Carrier::Packeta;
    }

    public function client(): PacketaClient
    {
        return $this->client ??= new PacketaClient(
            $this->transport,
            $this->config->require('api_password'),
            $this->config->string('base_url', PacketaClient::ENDPOINT),
        );
    }

    /**
     * The returned ParcelResult carries the barcode (`Z…`) as
     * `trackingNumber` and the numeric packet id as `parcelId`; both work
     * for getLabel(), deleteParcel() and track().
     */
    public function createParcel(ParcelRequest $request): ParcelResult
    {
        $result = $this->client()->call('createPacket', ['packetAttributes' => $this->attributes($request)]);
        $id = PacketaClient::text($result, 'id');
        $barcode = PacketaClient::text($result, 'barcode');

        if (! ctype_digit($id)) {
            throw CarrierException::invalidResponse('packeta', 'createPacket (no packet id)');
        }

        $barcode = $barcode !== '' ? $barcode : 'Z'.$id;

        return $this->attachLabel($request, new ParcelResult(
            carrier: 'packeta',
            trackingNumber: $barcode,
            parcelId: $id,
            trackingNumbers: [$barcode],
            parcelIds: [$id],
            raw: ['id' => $id, 'barcode' => $barcode, 'barcodeText' => PacketaClient::text($result, 'barcodeText')],
        ));
    }

    public function getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null): LabelResult
    {
        $format ??= LabelFormat::PdfA6;
        $id = self::packetId($parcelIdOrTracking);

        if ($format === LabelFormat::Zpl) {
            $result = $this->client()->call('packetLabelZpl', ['packetId' => $id, 'dpi' => $this->config->string('zpl_dpi', '203')], true);
            $content = trim(html_entity_decode($result->textContent, ENT_QUOTES | ENT_XML1, 'UTF-8'));

            if (! str_starts_with($content, '^XA') || ! str_ends_with($content, '^XZ')) {
                throw CarrierException::invalidResponse('packeta', 'packetLabelZpl');
            }

            return new LabelResult($format, $content);
        }

        $result = $this->client()->call('packetLabelPdf', [
            'packetId' => $id,
            'format' => $format === LabelFormat::PdfA4 ? 'A6 on A4' : 'A6 on A6',
            'offset' => '0',
        ], true);

        $content = base64_decode(trim($result->textContent), true);

        if ($content === false || ! str_starts_with($content, '%PDF')) {
            throw CarrierException::invalidResponse('packeta', 'packetLabelPdf');
        }

        return new LabelResult($format, $content);
    }

    public function deleteParcel(string $parcelIdOrTracking): bool
    {
        $this->client()->call('cancelPacket', ['packetId' => self::packetId($parcelIdOrTracking)]);

        return true;
    }

    public function track(string $trackingNumber): TrackingResult
    {
        $id = self::packetId($trackingNumber);
        $result = $this->client()->call('packetTracking', ['packetId' => $id], true);
        $prague = new DateTimeZone('Europe/Prague');
        $events = [];

        foreach ($result->childNodes as $record) {
            if (! $record instanceof DOMElement || $record->tagName !== 'record') {
                continue;
            }

            $code = PacketaClient::text($record, 'statusCode');
            $occurredAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', substr(PacketaClient::text($record, 'dateTime'), 0, 19), $prague);

            if (! ctype_digit($code) || $occurredAt === false) {
                continue;
            }

            $text = PacketaClient::text($record, 'statusText');
            $description = strip_tags($text !== '' ? $text : PacketaClient::text($record, 'codeText'));

            $events[] = new TrackingEvent(
                status: PacketaStatusMapper::map($code),
                rawStatus: $code,
                description: mb_substr($description, 0, 1000),
                occurredAt: $occurredAt->setTimezone($this->timezone()),
                location: null,
                raw: [
                    'statusCode' => $code,
                    'codeText' => PacketaClient::text($record, 'codeText'),
                    'branchId' => PacketaClient::text($record, 'branchId'),
                    'destinationBranchId' => PacketaClient::text($record, 'destinationBranchId'),
                ],
            );
        }

        return new TrackingResult('packeta', 'Z'.$id, $events);
    }

    /**
     * Z-Points and Z-BOXes from the Packeta v5 feed (needs `api_key`).
     * Filter with `type` => PickupPointType::Locker for Z-BOXes only.
     */
    public function pickupPoints(array $filters = []): array
    {
        $type = $filters['type'] ?? null;
        $type = $type instanceof PickupPointType ? $type : (is_string($type) ? PickupPointType::tryFrom($type) : null);
        $points = [];

        if ($type !== PickupPointType::Locker) {
            $points = [...$points, ...$this->feed('branch', false)];
        }

        if ($type === null || $type === PickupPointType::Locker) {
            $points = [...$points, ...$this->feed('box', true)];
        }

        return PickupPointFilter::apply($points, $filters);
    }

    /**
     * Whether Packeta can collect this COD amount exactly.
     */
    public static function acceptsCod(float $amount, string $currency): bool
    {
        // Exact cents only: 5.0000001 is refused, never rounded to 5.
        if (! is_finite($amount) || $amount < 0 || (float) sprintf('%.2F', $amount) !== $amount) {
            return false;
        }

        $minor = (int) round($amount * 100);

        return match (strtoupper($currency)) {
            'HUF' => $minor % 500 === 0,
            'CZK' => $minor % 100 === 0,
            'EUR', 'PLN', 'RON' => true,
            default => false,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function attributes(ParcelRequest $request): array
    {
        $recipient = $request->requireRecipient('packeta');
        $reference = $request->requireReference('packeta');
        $eshop = $this->config->require('eshop');
        $weight = $request->getWeightGrams() ?? throw InvalidRequestException::because('packeta', 'the parcel needs a weight.');
        $value = $request->getDeclaredValue() ?? throw InvalidRequestException::because('packeta', 'the parcel needs a declared value: call ->declaredValue().');
        $currency = $request->isCod() ? $request->getCodCurrency() : $request->getDeclaredValueCurrency();

        if ($request->isCod() && ! self::acceptsCod((float) $request->getCodAmount(), $currency)) {
            throw InvalidRequestException::because('packeta', sprintf('a COD of %s %s cannot be collected exactly (HUF needs 5 Ft steps, CZK whole crowns).', $request->getCodAmount(), $currency));
        }

        $parts = preg_split('/\s+/u', trim($recipient->name), 2) ?: [];
        [$first, $last] = [$parts[0] ?? '', $parts[1] ?? ''];

        if ($first === '' || $last === '') {
            throw InvalidRequestException::because('packeta', 'the recipient needs a first and a last name.');
        }

        if ($recipient->email === null && $recipient->phone === null) {
            throw InvalidRequestException::because('packeta', 'the recipient needs an email address or a phone number.');
        }

        $attributes = [
            'number' => mb_substr($reference, 0, 36),
            'name' => mb_substr($first, 0, 32),
            'surname' => mb_substr($last, 0, 32),
        ];

        if ($recipient->email !== null) {
            $attributes['email'] = $recipient->email;
        }

        if ($recipient->phone !== null) {
            $attributes['phone'] = HungarianPhoneNormalizer::clean($recipient->phone);
        }

        $pointId = $request->getPickupPointId();
        $addressId = $request->getOption('address_id');

        if ($pointId !== null) {
            if (! ctype_digit($pointId)) {
                throw InvalidRequestException::because('packeta', sprintf('"%s" is not a Packeta pickup point id.', $pointId));
            }

            $attributes['addressId'] = $pointId;
        } elseif (is_scalar($addressId) && ctype_digit((string) $addressId)) {
            $attributes['addressId'] = (string) $addressId;
        } else {
            throw InvalidRequestException::because('packeta', 'the parcel needs a pickup point, or option("address_id", <carrier id>) for home delivery.');
        }

        $attributes += [
            'value' => self::amount($value),
            'currency' => $currency,
            'cod' => $request->isCod() ? self::amount((float) $request->getCodAmount()) : '0',
            'weight' => sprintf('%d.%03d', intdiv($weight, 1000), $weight % 1000),
            'eshop' => $eshop,
        ];

        if ($recipient->company !== null) {
            $attributes['company'] = mb_substr($recipient->company, 0, 32);
        }

        if ($pointId === null) {
            $attributes['street'] = $recipient->street;
            $attributes['city'] = $recipient->city;
            $attributes['zip'] = str_replace(' ', '', $recipient->postcode);

            if ($recipient->houseNumber !== null) {
                $attributes['houseNumber'] = $recipient->houseNumber;
            }
        }

        if (($note = $request->getNote()) !== null && $pointId === null) {
            $attributes['note'] = self::truncate($note, 128) ?? '';
        }

        return $attributes;
    }

    public static function packetId(string $value): string
    {
        if (preg_match('/^Z?\s*([1-9][0-9]{0,19})$/Di', trim($value), $matches) !== 1) {
            throw InvalidRequestException::because('packeta', sprintf('"%s" is not a Packeta packet id or barcode.', $value));
        }

        return $matches[1];
    }

    private static function amount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    /**
     * @return list<PickupPoint>
     */
    private function feed(string $kind, bool $boxes): array
    {
        $url = sprintf(
            $this->config->string('pickup_points_url', self::PICKUP_POINTS_URL),
            rawurlencode($this->config->require('api_key')),
            $kind,
            $this->config->string('language', 'hu'),
        );

        $response = $this->transport->send('GET', $url, ['headers' => ['Accept' => 'application/json']], true);

        if ($response->status === 409) {
            throw new CarrierException('packeta', 'The pickup point feed is being regenerated; try again in a few minutes.', '409', 409);
        }

        if (! $response->successful()) {
            throw CarrierException::http('packeta', 'GET pickup point feed', $response->status, '');
        }

        $body = $response->json();
        $items = is_array($body) ? (array_is_list($body) ? $body : Arr::array($body, 'data')) : [];
        $points = [];

        foreach (Arr::rows($items) as $item) {
            $id = Arr::string($item, 'id');

            if ($id === '') {
                continue;
            }

            $status = Arr::array($item, 'status');
            $maxWeight = Arr::float($item, 'maxWeight');
            $card = Arr::bool($item, 'creditCardPayment') ?? false;

            $points[] = new PickupPoint(
                carrier: 'packeta',
                id: $id,
                type: $boxes ? PickupPointType::Locker : PickupPointType::Shop,
                name: Arr::string($item, 'name', $id) ?: $id,
                postcode: str_replace(' ', '', Arr::string($item, 'zip')),
                city: Arr::string($item, 'city'),
                street: Arr::string($item, 'street'),
                country: strtoupper(Arr::string($item, 'country')),
                latitude: Arr::float($item, 'latitude'),
                longitude: Arr::float($item, 'longitude'),
                secondaryId: Arr::nullableString($item, 'externalId'),
                openingHours: Arr::array(Arr::array($item, 'openingHours'), 'regular'),
                acceptsCash: ! $boxes,
                acceptsCard: $card || $boxes,
                maxWeightGrams: $maxWeight === null ? null : (int) round($maxWeight * 1000),
                active: (int) Arr::string($status, 'statusId', '1') === 1,
                raw: $item,
            );
        }

        return $points;
    }
}
