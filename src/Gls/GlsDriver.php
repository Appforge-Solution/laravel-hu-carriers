<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Gls;

use AppForge\HuCarriers\Data\Address;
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
use AppForge\HuCarriers\Support\GlsStreetSplitter;
use AppForge\HuCarriers\Support\HungarianPhoneNormalizer;
use AppForge\HuCarriers\Support\Money;
use AppForge\HuCarriers\Support\PickupPointFilter;
use AppForge\HuCarriers\Support\WcfDate;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * GLS Hungary through the MyGLS API.
 *
 * createParcel() uses PrintLabels, which registers the parcel and returns its
 * label in one call. A ParcelShop or locker delivery carries the PSD service
 * with the point id while DeliveryAddress stays the recipient's own address.
 * COD travels in the parcel's own CODAmount/CODReference fields.
 *
 * Settings: username, password, client_number, sandbox, printer_type,
 * webshop_engine, language, default_content, pickup_points_url, base_url.
 */
class GlsDriver extends AbstractDriver
{
    public const MAX_LABELS_PER_CALL = 99;

    public const NOTE_MAX_LENGTH = 100;

    public const PICKUP_POINTS_URL = 'https://map.gls-hungary.com/data/deliveryPoints/%s.json';

    private ?GlsClient $client = null;

    public function carrier(): Carrier
    {
        return Carrier::Gls;
    }

    public function client(): GlsClient
    {
        return $this->client ??= new GlsClient(
            new GlsAccount(
                $this->config->require('username'),
                $this->config->require('password'),
                (int) $this->config->require('client_number'),
            ),
            $this->transport,
            $this->config->string('base_url', $this->config->bool('sandbox', true) ? GlsClient::SANDBOX_URL : GlsClient::PRODUCTION_URL),
        );
    }

    public function account(): GlsAccount
    {
        return $this->client()->account();
    }

    public function createParcel(ParcelRequest $request): ParcelResult
    {
        $recipient = $request->requireRecipient('gls');
        $printer = $this->printerType($request->getLabelFormat());
        $reference = $request->getReference();

        $body = $this->client()->call('PrintLabels', [
            'ParcelList' => [$this->parcelPayload($request, $recipient)],
            'WebshopEngine' => $this->config->string('webshop_engine', 'laravel-hu-carriers'),
            'TypeOfPrinter' => $printer->value,
            'PrintPosition' => 1,
            'ShowPrintDialog' => false,
        ]);

        $errors = $this->client()->errors($body, 'PrintLabelsErrorList');
        $duplicate = array_filter($errors, static fn (array $error): bool => $error['code'] === GlsClient::ERROR_DUPLICATE_REQUEST);

        if ($duplicate !== [] && $reference !== null && $reference !== '') {
            $recovered = $this->findByReference($reference);

            if ($recovered !== null) {
                return $this->attachLabel($request, $recovered);
            }
        }

        $this->client()->throwOnErrors($body, 'PrintLabelsErrorList', 'PrintLabels');

        [$trackingNumbers, $parcelIds] = self::numbers(Arr::array($body, 'PrintLabelsInfoList'));

        if ($trackingNumbers === []) {
            throw CarrierException::invalidResponse('gls', 'PrintLabels (no parcel number)', json_encode($body) ?: null);
        }

        $bytes = $this->client()->bytes($body);

        return new ParcelResult(
            carrier: 'gls',
            trackingNumber: $trackingNumbers[0],
            parcelId: $parcelIds[0] !== '' ? $parcelIds[0] : null,
            trackingNumbers: $trackingNumbers,
            parcelIds: array_values(array_filter($parcelIds, static fn (string $id): bool => $id !== '')),
            label: $bytes === '' ? null : new LabelResult($printer->labelFormat(), $bytes),
            raw: ['PrintLabelsInfoList' => Arr::array($body, 'PrintLabelsInfoList')],
        );
    }

    /**
     * Pass the GLS ParcelId (ParcelResult::$parcelId), not the parcel number.
     */
    public function getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null): LabelResult
    {
        return $this->getLabels([$parcelIdOrTracking], $format);
    }

    /**
     * One document with the labels of up to 99 parcels.
     *
     * @param  list<string|int>  $parcelIds
     */
    public function getLabels(array $parcelIds, ?LabelFormat $format = null): LabelResult
    {
        $ids = array_values(array_unique(array_map(fn (string|int $id): int => $this->parcelId((string) $id), $parcelIds)));

        if ($ids === [] || count($ids) > self::MAX_LABELS_PER_CALL) {
            throw InvalidRequestException::because('gls', sprintf('GetPrintedLabels takes 1 to %d parcel ids per call.', self::MAX_LABELS_PER_CALL));
        }

        $printer = $this->printerType($format);
        $body = $this->client()->call('GetPrintedLabels', [
            'ParcelIdList' => $ids,
            'TypeOfPrinter' => $printer->value,
            'PrintPosition' => 1,
            'ShowPrintDialog' => false,
        ]);

        $this->client()->throwOnErrors($body, 'GetPrintedLabelsErrorList', 'GetPrintedLabels');
        $bytes = $this->client()->bytes($body);

        if ($bytes === '') {
            throw CarrierException::invalidResponse('gls', 'GetPrintedLabels (empty label)');
        }

        return new LabelResult($printer->labelFormat(), $bytes);
    }

    /**
     * Pass the GLS ParcelId. GLS refuses a parcel its network has already scanned.
     */
    public function deleteParcel(string $parcelIdOrTracking): bool
    {
        $body = $this->client()->call('DeleteLabels', ['ParcelIdList' => [$this->parcelId($parcelIdOrTracking)]]);
        $this->client()->throwOnErrors($body, 'DeleteLabelsErrorList', 'DeleteLabels');

        return true;
    }

    public function track(string $trackingNumber): TrackingResult
    {
        $number = trim($trackingNumber);

        if (! ctype_digit($number)) {
            throw InvalidRequestException::because('gls', sprintf('"%s" is not a GLS parcel number.', $trackingNumber));
        }

        $body = $this->client()->call('GetParcelStatuses', [
            'ParcelNumber' => (int) $number,
            'ReturnPOD' => false,
            'LanguageIsoCode' => $this->config->string('language', 'HU'),
        ]);

        $this->client()->throwOnErrors($body, 'GetParcelStatusErrors', 'GetParcelStatuses');

        $events = [];

        foreach (Arr::rows(Arr::array($body, 'ParcelStatusList')) as $status) {
            $occurredAt = WcfDate::decode($status['StatusDate'] ?? null, $this->timezone());
            $code = Arr::string($status, 'StatusCode');

            if ($occurredAt === null || $code === '') {
                continue;
            }

            $description = Arr::string($status, 'StatusDescription');
            $info = Arr::string($status, 'StatusInfo');

            $events[] = new TrackingEvent(
                status: GlsStatusMapper::map($code),
                rawStatus: $code,
                description: trim($description.($info === '' ? '' : ' ('.$info.')')),
                occurredAt: $occurredAt,
                location: Arr::nullableString($status, 'DepotCity'),
                raw: $status,
            );
        }

        return new TrackingResult('gls', $number, $events, $body);
    }

    /**
     * ParcelShops and parcel lockers from the public GLS delivery-point feed.
     * The point `id` is exactly what PSD (ParcelRequest::pickupPoint()) expects.
     */
    public function pickupPoints(array $filters = []): array
    {
        $country = PickupPointFilter::country($filters);
        $url = sprintf($this->config->string('pickup_points_url', self::PICKUP_POINTS_URL), strtolower($country));
        $response = $this->transport->send('GET', $url, ['headers' => ['Accept' => 'application/json']], true);

        if (! $response->successful()) {
            throw CarrierException::http('gls', 'GET deliveryPoints', $response->status, $response->body);
        }

        $body = $response->json();
        $items = is_array($body) ? (array_is_list($body) ? $body : Arr::array($body, 'items')) : [];
        $points = [];

        foreach (Arr::rows($items) as $item) {
            $id = Arr::string($item, 'id');

            if ($id === '') {
                continue;
            }

            $contact = Arr::array($item, 'contact');
            $location = Arr::array($item, 'location');
            $features = array_values(array_filter(Arr::array($item, 'features'), 'is_string'));
            $type = Arr::string($item, 'type') === 'parcel-locker' ? PickupPointType::Locker : PickupPointType::Shop;

            $points[] = new PickupPoint(
                carrier: 'gls',
                id: $id,
                type: $type,
                name: Arr::string($item, 'name', $id) ?: $id,
                postcode: Arr::string($contact, 'postalCode'),
                city: Arr::string($contact, 'city'),
                street: Arr::string($contact, 'address'),
                country: strtoupper(Arr::string($contact, 'countryCode', $country)),
                latitude: Arr::float($location, 0),
                longitude: Arr::float($location, 1),
                secondaryId: Arr::nullableString($item, 'goldId'),
                openingHours: Arr::array($item, 'hours'),
                acceptsCash: in_array('acceptsCash', $features, true),
                acceptsCard: in_array('acceptsCard', $features, true),
                maxWeightGrams: $type === PickupPointType::Locker ? 40_000 : null,
                active: ($item['isActive'] ?? true) !== false,
                raw: $item,
            );
        }

        return PickupPointFilter::apply($points, $filters);
    }

    /**
     * Changes the COD amount of a parcel that is already registered. The
     * amount follows the same rules as ParcelRequest::cod(): whole forints by
     * default, at most two decimals when the parcel's COD is in another currency.
     */
    public function modifyCod(string $parcelNumber, int|float|string $amount, ?string $reference = null, string $currency = 'HUF'): bool
    {
        try {
            $amount = Money::amount($amount, $currency, 'COD amount');
        } catch (InvalidRequestException $exception) {
            throw InvalidRequestException::because('gls', $exception->getMessage());
        }

        $payload = ['ParcelNumber' => (int) trim($parcelNumber), 'CODAmount' => $amount];

        if ($reference !== null) {
            $payload['CODReference'] = $reference;
        }

        $body = $this->client()->call('ModifyCOD', $payload);
        $this->client()->throwOnErrors($body, 'ModifyCODError', 'ModifyCOD');

        return true;
    }

    /**
     * The parcels printed today under a ClientReference, used to recover from
     * ErrorCode 31 (the identical request was accepted a moment ago).
     */
    public function findByReference(string $reference, ?DateTimeInterface $day = null): ?ParcelResult
    {
        $day = DateTimeImmutable::createFromInterface($day ?? $this->now())->setTimezone($this->timezone());

        $body = $this->client()->call('GetParcelList', [
            'PrintDateFrom' => WcfDate::encode($day->setTime(0, 0)),
            'PrintDateTo' => WcfDate::encode($day->setTime(23, 59, 59)),
        ]);

        $this->client()->throwOnErrors($body, 'GetParcelListErrors', 'GetParcelList');

        $matching = array_values(array_filter(
            Arr::rows(Arr::array($body, 'PrintDataInfoList')),
            static fn (array $entry): bool => Arr::string($entry, 'ClientReference') === $reference,
        ));

        [$trackingNumbers, $parcelIds] = self::numbers($matching);

        if ($trackingNumbers === []) {
            return null;
        }

        return new ParcelResult(
            carrier: 'gls',
            trackingNumber: $trackingNumbers[0],
            parcelId: $parcelIds[0] !== '' ? $parcelIds[0] : null,
            trackingNumbers: $trackingNumbers,
            parcelIds: array_values(array_filter($parcelIds, static fn (string $id): bool => $id !== '')),
            raw: ['recovered' => true, 'PrintDataInfoList' => $matching],
        );
    }

    public function printerType(?LabelFormat $format = null): GlsPrinterType
    {
        if ($format !== null) {
            return GlsPrinterType::forFormat($format);
        }

        return GlsPrinterType::tryFrom($this->config->string('printer_type', GlsPrinterType::Connect->value)) ?? GlsPrinterType::Connect;
    }

    /**
     * @return array<string, mixed>
     */
    protected function parcelPayload(ParcelRequest $request, Address $recipient): array
    {
        $sender = $this->sender($request);
        $pointId = $request->getPickupPointId();
        $content = $request->getContent() ?? $this->config->string('default_content', $request->getReference() ?? '');
        $note = $pointId === null ? self::truncate($request->getNote(), self::NOTE_MAX_LENGTH) : null;

        $services = [];

        if ($pointId !== null) {
            $services[] = ['Code' => 'PSD', 'PSDParameter' => ['StringValue' => $pointId]];
        }

        $declared = $request->getDeclaredValue();

        if ($request->getOption('insurance') === true && $declared !== null) {
            if ($declared <= 0) {
                throw InvalidRequestException::because('gls', 'insurance needs a positive declared value.');
            }

            $services[] = ['Code' => 'INS', 'INSParameter' => ['Value' => $declared]];
        }

        foreach ((array) $request->getOption('services', []) as $service) {
            if (is_array($service) && is_string($service['Code'] ?? null)) {
                $services[] = $service;
            } elseif (is_string($service) && $service !== '') {
                $services[] = ['Code' => $service];
            }
        }

        $parcel = [
            'ClientNumber' => $this->account()->clientNumber,
            'ClientReference' => $request->getReference() ?? '',
            'Count' => $request->getParcelCount(),
            'Content' => $note === null ? $content : trim($content.' | '.$note, ' |'),
            'PickupDate' => WcfDate::encode($this->now()),
            'PickupAddress' => $this->address($sender),
            'DeliveryAddress' => $this->address($recipient, $request->getPickupPoint()),
            'ServiceList' => $services,
        ];

        $dimensions = $request->getDimensions();

        if ($dimensions !== null) {
            $weightKg = ($request->getWeightGrams() ?? 0) / 1000 / $request->getParcelCount();
            $parcel['ParcelPropertyList'] = array_fill(0, $request->getParcelCount(), [
                'Content' => $content,
                'PackageType' => 2,
                'Length' => $dimensions['length'],
                'Width' => $dimensions['width'],
                'Height' => $dimensions['height'],
                'Weight' => round($weightKg, 3),
            ]);
        }

        if ($request->isCod()) {
            $parcel['CODAmount'] = $request->getCodAmount();
            $codReference = $request->getOption('cod_reference');
            $parcel['CODReference'] = is_string($codReference) || is_int($codReference)
                ? (string) $codReference
                : ($request->getReference() ?? '');
            $parcel['CODCurrency'] = $request->getCodCurrency();
        }

        return $parcel;
    }

    /**
     * An address as MyGLS wants it. The house number is split out of the
     * street when it was typed there, and a phone loses its separators (GLS
     * refuses them on a ParcelShop parcel because it texts the number).
     *
     * @return array<string, string>
     */
    protected function address(Address $address, PickupPoint|string|null $point = null): array
    {
        $street = GlsStreetSplitter::resolve($address->street, $address->houseNumber);
        $location = [
            'Street' => $street['street'],
            'HouseNumber' => $street['house_number'],
            'City' => $address->city,
            'ZipCode' => $address->postcode,
            'CountryIsoCode' => $address->country,
        ];

        if ($street['house_number_info'] !== '') {
            $location['HouseNumberInfo'] = $street['house_number_info'];
        }

        /* A point parcel goes to the point named in PSD; when the recipient's own address names no number, the point's address identifies it instead. */
        if ($point instanceof PickupPoint && ! GlsStreetSplitter::holdsDigit($street['house_number'])) {
            $pointStreet = GlsStreetSplitter::resolve($point->street);

            if (GlsStreetSplitter::holdsDigit($pointStreet['house_number'])) {
                $location = [
                    'Street' => $pointStreet['street'],
                    'HouseNumber' => $pointStreet['house_number'],
                    'City' => $point->city,
                    'ZipCode' => $point->postcode,
                    'CountryIsoCode' => $point->country,
                ];

                if ($pointStreet['house_number_info'] !== '') {
                    $location['HouseNumberInfo'] = $pointStreet['house_number_info'];
                }
            }
        }

        $result = [
            'Name' => $address->company ?? $address->name,
            ...$location,
            'ContactName' => $address->name,
            'ContactPhone' => HungarianPhoneNormalizer::clean($address->phone ?? ''),
        ];

        if ($address->email !== null) {
            $result['ContactEmail'] = $address->email;
        }

        return $result;
    }

    private function parcelId(string $value): int
    {
        $value = trim($value);

        if (! ctype_digit($value) || (int) $value <= 0) {
            throw InvalidRequestException::because('gls', sprintf('"%s" is not a GLS ParcelId. Use ParcelResult::$parcelId.', $value));
        }

        return (int) $value;
    }

    /**
     * @param  array<array-key, mixed>  $list
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function numbers(array $list): array
    {
        $trackingNumbers = [];
        $parcelIds = [];

        foreach (Arr::rows($list) as $entry) {
            $number = Arr::string($entry, 'ParcelNumber');

            if ($number !== '' && ctype_digit($number)) {
                $trackingNumbers[] = $number;
                $parcelIds[] = Arr::string($entry, 'ParcelId');
            }
        }

        return [$trackingNumbers, $parcelIds];
    }
}
