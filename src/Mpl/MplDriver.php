<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Mpl;

use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\LabelResult;
use AppForge\HuCarriers\Data\ManifestResult;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Data\ParcelResult;
use AppForge\HuCarriers\Data\PickupPoint;
use AppForge\HuCarriers\Data\TrackingEvent;
use AppForge\HuCarriers\Data\TrackingResult;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Enums\LabelFormat;
use AppForge\HuCarriers\Enums\PickupPointType;
use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\ConfigurationException;
use AppForge\HuCarriers\Exceptions\InvalidRequestException;
use AppForge\HuCarriers\Exceptions\UnsupportedOperationException;
use AppForge\HuCarriers\Support\AbstractDriver;
use AppForge\HuCarriers\Support\Arr;
use AppForge\HuCarriers\Support\HungarianPhoneNormalizer;
use AppForge\HuCarriers\Support\Money;
use AppForge\HuCarriers\Support\PickupPointFilter;
use DateTimeImmutable;
use SimpleXMLElement;

/**
 * MPL (Magyar Posta) Üzleti csomag through the MPL API v2.
 *
 * createParcel() returns the label inline. Parcels are handed over after the
 * day is closed with closeShipments(), which also returns the hand-over
 * document and the per-parcel prices. PostaPont and parcel-locker
 * deliveries address the point by its exact name (`parcelPickupSite`), so
 * pass the PickupPoint object from pickupPoints() rather than a bare id.
 *
 * Settings: client_id, client_secret, accounting_code, agreement,
 * account_number (required for COD), sandbox, developer, label_type,
 * basic_service, extra_services, retention_days, base_url.
 */
class MplDriver extends AbstractDriver
{
    public const POSTAPONT_FEED = 'http://httpmegosztas.posta.hu/PartnerExtra/Out/PostInfo_PP2.xml';

    public const LOCKER_FEED = 'http://httpmegosztas.posta.hu/PartnerExtra/Out/PostInfo_CS2.xml';

    public const POINT_MAX_WEIGHT_GRAMS = 20_000;

    public const REMARK_MAX_LENGTH = 50;

    private ?MplClient $client = null;

    public function carrier(): Carrier
    {
        return Carrier::Mpl;
    }

    public function client(): MplClient
    {
        return $this->client ??= new MplClient(
            $this->transport,
            $this->cache,
            $this->config->require('client_id'),
            $this->config->require('client_secret'),
            $this->config->require('accounting_code'),
            $this->config->string('base_url', $this->config->bool('sandbox', true) ? MplClient::SANDBOX_HOST : MplClient::PRODUCTION_HOST),
        );
    }

    /**
     * The returned ParcelResult carries the package number customers track as
     * `trackingNumber` and the consignment number getLabel() and
     * deleteParcel() need as `parcelId`.
     */
    public function createParcel(ParcelRequest $request): ParcelResult
    {
        $payload = $this->shipmentPayload($request);
        $response = $this->client()->send('POST', $this->client()->apiUrl('/shipments'), ['json' => [$payload]]);
        $body = $this->client()->decode($response, 'POST /shipments');
        $created = self::first($body);

        $this->failOnErrors($created, 'POST /shipments');

        $consignment = Arr::string($created, 'trackingNumber');

        if ($consignment === '') {
            throw CarrierException::invalidResponse('mpl', 'POST /shipments (no tracking number)', $response->body);
        }

        $packages = array_values(array_filter(
            array_map(static fn (mixed $number): string => is_scalar($number) ? trim((string) $number) : '', Arr::array($created, 'packageTrackingNumbers')),
            static fn (string $number): bool => $number !== '',
        ));

        if ($packages === []) {
            $packages = [$consignment];
        }

        $label = self::decodeBase64(Arr::string($created, 'label'));

        return $this->attachLabel($request, new ParcelResult(
            carrier: 'mpl',
            trackingNumber: $packages[0],
            parcelId: $consignment,
            trackingNumbers: $packages,
            parcelIds: [$consignment],
            label: $label === null ? null : new LabelResult(LabelFormat::PdfA6, $label),
            raw: $created,
        ));
    }

    /**
     * Pass the consignment number (ParcelResult::$parcelId).
     */
    public function getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null): LabelResult
    {
        $format ??= LabelFormat::PdfA6;
        $requested = trim($parcelIdOrTracking);

        $response = $this->client()->send('GET', $this->client()->apiUrl('/shipments/label'), [
            'query' => ['trackingNumber' => $requested, 'labelType' => self::labelType($format)],
        ], true);

        $decoded = $this->client()->decode($response, 'GET /shipments/label');
        $entry = self::matchLabelEntry($decoded, $requested);

        if ($entry === null) {
            throw CarrierException::invalidResponse('mpl', 'GET /shipments/label (no matching trackingNumber)', $response->body);
        }

        $this->failOnErrors($entry, 'GET /shipments/label');

        $label = self::decodeBase64(Arr::string($entry, 'label'));

        if ($label === null) {
            throw CarrierException::invalidResponse('mpl', 'GET /shipments/label (no label)', $response->body);
        }

        return new LabelResult($format, $label);
    }

    /**
     * Pass the consignment number (ParcelResult::$parcelId). Works until the day is closed.
     */
    public function deleteParcel(string $parcelIdOrTracking): bool
    {
        $response = $this->client()->send('DELETE', $this->client()->apiUrl('/shipments/'.rawurlencode(trim($parcelIdOrTracking))));

        if (! $response->successful()) {
            $this->client()->decode($response, 'DELETE /shipments/{trackingNumber}');
        }

        return true;
    }

    public function track(string $trackingNumber): TrackingResult
    {
        $number = trim($trackingNumber);
        $response = $this->client()->send('POST', $this->client()->host().'/v2/nyomkovetes/registered', [
            'json' => ['ids' => [$number], 'state' => 'all', 'language' => $this->config->string('language', 'hu')],
        ], true);

        $body = $this->client()->decode($response, 'POST /nyomkovetes/registered');
        $events = [];

        foreach (Arr::rows(Arr::array($body, 'trackAndTrace')) as $row) {
            $parcel = Arr::string($row, 'c1');

            if ($parcel !== '' && strcasecmp($parcel, $number) !== 0) {
                continue;
            }

            $occurredAt = $this->eventTime(Arr::string($row, 'c11'), Arr::string($row, 'c12'));
            $category = Arr::string($row, 'c43');

            if ($occurredAt === null || $category === '') {
                continue;
            }

            $description = Arr::string($row, 'c9');

            $events[] = new TrackingEvent(
                status: MplStatusMapper::map($category, $description),
                rawStatus: $category,
                description: $description,
                occurredAt: $occurredAt,
                location: Arr::nullableString($row, 'c13'),
                raw: $row,
            );
        }

        return new TrackingResult('mpl', $number, $events, $body);
    }

    /**
     * PostaPont partners, post offices and parcel lockers from MPL's public
     * feeds. Filter with `type` => PickupPointType::Locker to fetch only lockers.
     */
    public function pickupPoints(array $filters = []): array
    {
        if (PickupPointFilter::country($filters) !== 'HU') {
            return [];
        }

        $type = $filters['type'] ?? null;
        $type = $type instanceof PickupPointType ? $type : (is_string($type) ? PickupPointType::tryFrom($type) : null);
        $points = [];

        if ($type !== PickupPointType::Locker) {
            $points = [...$points, ...$this->feed($this->config->string('postapont_feed_url', self::POSTAPONT_FEED), false)];
        }

        if ($type === null || $type === PickupPointType::Locker) {
            $points = [...$points, ...$this->feed($this->config->string('locker_feed_url', self::LOCKER_FEED), true)];
        }

        return PickupPointFilter::apply($points, $filters);
    }

    /**
     * Closes the day (feladójegyzék). MPL only accepts the parcels registered
     * since the last close after this call; the result carries the hand-over
     * PDF and the net price of every parcel.
     */
    public function closeShipments(bool $withPrices = true): ManifestResult
    {
        $response = $this->client()->send('POST', $this->client()->apiUrl('/shipments/close'), [
            'json' => ['checkList' => true, 'checkListWithPrice' => $withPrices],
        ]);

        $entry = self::first($this->client()->decode($response, 'POST /shipments/close'));
        $this->failOnErrors($entry, 'POST /shipments/close');
        $document = self::decodeBase64(Arr::string($entry, 'manifest'));
        $prices = [];

        foreach (Arr::rows(Arr::array($entry, 'trackingNrPrices')) as $price) {
            $number = Arr::string($price, 'trackingNumber');
            $amount = Arr::float($price, 'price');

            if ($number !== '' && $amount !== null) {
                $prices[$number] = $amount;
            }
        }

        return new ManifestResult('mpl', $document === null ? null : new LabelResult(LabelFormat::PdfA4, $document), $prices, $entry);
    }

    public static function labelType(LabelFormat $format): string
    {
        return match ($format) {
            LabelFormat::PdfA6 => 'A6',
            LabelFormat::PdfA4 => 'A5inA4',
            LabelFormat::Zpl => throw UnsupportedOperationException::make('mpl', 'ZPL labels through the API'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function shipmentPayload(ParcelRequest $request): array
    {
        $recipient = $request->requireRecipient('mpl');
        $reference = $request->requireReference('mpl');
        $sender = $this->sender($request);
        $weight = $request->getWeightGrams() ?? throw InvalidRequestException::because('mpl', 'the parcel needs a weight.');
        $point = $request->getPickupPoint();
        $mode = $this->deliveryMode($request);

        if ($mode !== 'HA' && $weight / $request->getParcelCount() > self::POINT_MAX_WEIGHT_GRAMS) {
            throw InvalidRequestException::because('mpl', 'PostaPont and parcel-locker parcels are capped at 20 kg.');
        }

        if ($request->isCod() && strtoupper($request->getCodCurrency()) !== 'HUF') {
            throw InvalidRequestException::because('mpl', 'cash-on-delivery supports HUF only.');
        }

        $cod = $request->isCod() ? (string) Money::wholeForints((float) $request->getCodAmount(), 'mpl', 'COD amount') : null;
        $extras = array_values(array_filter((array) ($request->getOption('extra_services') ?? $this->config->array('extra_services') ?: ['K_ORZ']), 'is_string'));
        $count = $request->getParcelCount();
        $items = [];

        for ($index = 0; $index < $count; $index++) {
            $services = [
                'basic' => $this->config->string('basic_service', 'A_175_UZL'),
                'extra' => $cod !== null && $index === 0 ? array_values(array_unique([...$extras, 'K_UVT'])) : $extras,
                'deliveryMode' => $mode,
            ];

            if ($cod !== null && $index === 0) {
                $services['cod'] = $cod;
                $services['value'] = $cod;
            }

            $item = [
                'customData1' => $reference,
                'weight' => ['value' => (string) max(1, intdiv($weight, $count)), 'unit' => 'g'],
                'services' => $services,
            ];

            if (is_string($size = $request->getOption('size'))) {
                $item['size'] = $size;
            }

            $items[] = $item;
        }

        $payload = [
            'sender' => [
                'agreement' => $this->config->string('agreement', $this->config->require('accounting_code')),
                'contact' => array_filter([
                    'name' => $sender->company ?? $sender->name,
                    'email' => $sender->email,
                    'phone' => HungarianPhoneNormalizer::clean($sender->phone ?? ''),
                ], static fn (?string $value): bool => $value !== null && $value !== ''),
                'address' => [
                    'postCode' => $sender->postcode,
                    'city' => $sender->city,
                    'address' => $sender->streetLine(),
                    'countryCode' => $sender->country,
                ],
            ],
            'orderId' => $reference,
            'developer' => $this->config->string('developer', 'laravel-hu-carriers'),
            'webshopId' => $reference,
            'labelType' => self::labelType($request->getLabelFormat() ?? LabelFormat::PdfA6),
            'item' => $items,
            'recipient' => [
                'contact' => array_filter([
                    'name' => $recipient->name,
                    'email' => $recipient->email,
                    'phone' => HungarianPhoneNormalizer::clean($recipient->phone ?? ''),
                    'organization' => $recipient->company,
                ], static fn (?string $value): bool => $value !== null && $value !== ''),
                'address' => $this->recipientAddress($request, $recipient, $mode, $point),
            ],
            'packageRetention' => (string) $this->config->int('retention_days', $mode === 'HA' ? 10 : 5),
        ];

        if ($cod !== null) {
            $payload['sender']['accountNo'] = $this->config->nullableString('account_number')
                ?? throw ConfigurationException::missing('mpl', 'account_number (the bank account COD is paid to)');
            $payload['paymentMode'] = 'UV_AT';
        }

        return $payload;
    }

    /**
     * HA home delivery, PP PostaPont or post office, CS parcel locker.
     */
    protected function deliveryMode(ParcelRequest $request): string
    {
        $mode = $request->getOption('delivery_mode');

        if (is_string($mode) && in_array(strtoupper($mode), ['HA', 'PP', 'CS'], true)) {
            return strtoupper($mode);
        }

        $point = $request->getPickupPoint();

        return match (true) {
            $point instanceof PickupPoint => $point->isLocker() ? 'CS' : 'PP',
            is_string($point) && $point !== '' => 'PP',
            default => 'HA',
        };
    }

    /**
     * @return array<string, string>
     */
    private function recipientAddress(ParcelRequest $request, Address $recipient, string $mode, PickupPoint|string|null $point): array
    {
        if ($mode === 'HA') {
            return array_filter([
                'postCode' => $recipient->postcode,
                'city' => $recipient->city,
                'address' => $recipient->streetLine(),
                'countryCode' => $recipient->country,
                'remark' => self::truncate($request->getNote(), self::REMARK_MAX_LENGTH),
            ], static fn (?string $value): bool => $value !== null && $value !== '');
        }

        if ($point instanceof PickupPoint) {
            return [
                'postCode' => $point->postcode,
                'city' => $point->city,
                'address' => $point->street,
                'countryCode' => $point->country,
                'parcelPickupSite' => $point->secondaryId ?? $point->name,
            ];
        }

        if (! is_string($point) || $point === '') {
            throw InvalidRequestException::because('mpl', 'PostaPont and parcel-locker delivery needs a pickup point.');
        }

        return [
            'postCode' => $recipient->postcode,
            'city' => $recipient->city,
            'address' => $recipient->streetLine(),
            'countryCode' => $recipient->country,
            'parcelPickupSite' => $point,
        ];
    }

    private function eventTime(string $date, string $time): ?DateTimeImmutable
    {
        $trimmedDate = rtrim(trim($date), '.');

        if (preg_match('/^(\d{4})[.\-]?(\d{2})[.\-]?(\d{2})$/', $trimmedDate, $match) !== 1) {
            return null;
        }

        $normalizedDate = $match[1].$match[2].$match[3];
        $digits = preg_replace('/\D/', '', $time) ?? '';
        $digits = strlen($digits) === 6 ? $digits : (strlen($digits) === 4 ? $digits.'00' : '000000');
        $parsed = DateTimeImmutable::createFromFormat('!YmdHis', $normalizedDate.$digits, $this->timezone());
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $parsed;
    }

    /**
     * @return list<PickupPoint>
     */
    private function feed(string $url, bool $lockers): array
    {
        $response = $this->transport->send('GET', $url, [], true);

        if (! $response->successful()) {
            throw CarrierException::http('mpl', 'GET '.basename($url), $response->status, '');
        }

        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $response->body) === 1) {
            throw CarrierException::invalidResponse('mpl', 'GET '.basename($url));
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            throw CarrierException::invalidResponse('mpl', 'GET '.basename($url));
        }

        $points = [];

        foreach ($xml->xpath('//post') ?: [] as $post) {
            $id = trim((string) $post->ID);
            $name = trim((string) $post->name);

            if ($id === '' || $name === '') {
                continue;
            }

            $street = trim(implode(' ', array_filter([
                trim((string) $post->street->name),
                trim((string) $post->street->type),
                trim((string) $post->street->houseNumber),
            ], static fn (string $part): bool => $part !== '')));

            $servicePointType = strtoupper(trim((string) $post->ServicePointType));
            $hours = [];

            foreach ($post->workingHours->days ?? [] as $day) {
                $hours[] = array_filter([
                    'day' => trim((string) $day->day),
                    'from1' => trim((string) $day->From1),
                    'to1' => trim((string) $day->To1),
                    'from2' => trim((string) $day->From2),
                    'to2' => trim((string) $day->To2),
                ], static fn (string $value): bool => $value !== '');
            }

            $points[] = new PickupPoint(
                carrier: 'mpl',
                id: $id,
                type: $lockers ? PickupPointType::Locker : ($servicePointType === 'PM' ? PickupPointType::PostOffice : PickupPointType::Shop),
                name: $name,
                postcode: trim((string) $post['zipCode']),
                city: trim((string) $post->city),
                street: $street,
                country: 'HU',
                latitude: self::decimal((string) $post->gpsData->WGSLat),
                longitude: self::decimal((string) $post->gpsData->WGSLon),
                secondaryId: $name,
                openingHours: $hours,
                acceptsCash: ! $lockers,
                acceptsCard: true,
                maxWeightGrams: self::POINT_MAX_WEIGHT_GRAMS,
                active: true,
                raw: ['id' => $id, 'name' => $name, 'service_point_type' => $servicePointType],
            );
        }

        return $points;
    }

    private static function decimal(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function failOnErrors(array $entry, string $operation): void
    {
        $errors = Arr::rows(Arr::array($entry, 'errors'));

        if ($errors === []) {
            return;
        }

        $first = $errors[0];
        $code = Arr::string($first, 'code', 'rejected');
        $text = Arr::string($first, 'text', Arr::string($first, 'message'));
        $parameter = Arr::string($first, 'parameter');

        throw CarrierException::withCode('mpl', $code, trim(sprintf('%s refused the request: %s %s', $operation, $parameter, $text)), ['errors' => $errors]);
    }

    /**
     * Selects the entry matching the requested tracking number from a label response.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>|null
     */
    private static function matchLabelEntry(array $body, string $requested): ?array
    {
        $entries = array_is_list($body) ? Arr::rows($body) : [$body];

        foreach ($entries as $entry) {
            $tracking = Arr::string($entry, 'trackingNumber');

            if ($tracking !== '' && strcasecmp($tracking, $requested) === 0) {
                return $entry;
            }

            foreach (Arr::array($entry, 'packageTrackingNumbers') as $packageNumber) {
                if (is_scalar($packageNumber) && strcasecmp(trim((string) $packageNumber), $requested) === 0) {
                    return $entry;
                }
            }
        }

        // Accept a single entry without an explicit trackingNumber field (or when errors are returned without one).
        if (count($entries) === 1 && Arr::string($entries[0], 'trackingNumber') === '') {
            return $entries[0];
        }

        return null;
    }

    /**
     * MPL answers shipment calls with a one-element list.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>
     */
    private static function first(array $body): array
    {
        if (array_is_list($body)) {
            return is_array($body[0] ?? null) ? $body[0] : [];
        }

        return $body;
    }

    private static function decodeBase64(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $decoded = base64_decode($value, true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }
}
