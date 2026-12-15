<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Foxpost;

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
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Exceptions\UnsupportedOperationException;
use AppForge\HuCarriers\Http\HttpResponse;
use AppForge\HuCarriers\Http\Transport;
use AppForge\HuCarriers\Support\AbstractDriver;
use AppForge\HuCarriers\Support\Arr;
use AppForge\HuCarriers\Support\HungarianPhoneNormalizer;
use AppForge\HuCarriers\Support\Money;
use AppForge\HuCarriers\Support\PickupPointFilter;
use DateTimeImmutable;
use Exception;

/**
 * Foxpost parcel lockers (APM) and home delivery through the Foxpost webapi:
 * HTTP Basic auth plus the `Api-key` header on every call.
 *
 * The recipient phone is normalised to `+36…` and must be a Hungarian
 * mobile number. The locker size (XS-XL) is derived from the weight and the
 * smallest side unless `option('size', 'M')` sets it.
 *
 * Settings: username, password, api_key, sandbox, default_size, base_url,
 * pickup_points_url.
 *
 * @phpstan-import-type GuzzleOptions from Transport
 */
class FoxpostDriver extends AbstractDriver
{
    public const PRODUCTION_URL = 'https://webapi.foxpost.hu/api';

    public const SANDBOX_URL = 'https://webapi-test.foxpost.hu/api';

    public const PICKUP_POINTS_URL = 'https://cdn.foxpost.hu/foxplus.json';

    public const MAX_WEIGHT_GRAMS = 25_000;

    public function carrier(): Carrier
    {
        return Carrier::Foxpost;
    }

    public function createParcel(ParcelRequest $request): ParcelResult
    {
        $payload = $this->parcelPayload($request);
        $options = ['json' => [$payload]];

        if ($this->config->bool('sandbox', true)) {
            $options['query'] = ['isWeb' => 'false'];
        }

        $response = $this->request('POST', '/parcel', $options);
        $body = $this->decode($response, 'POST /parcel');
        $parcels = Arr::rows(array_is_list($body) ? $body : Arr::array($body, 'parcels'));
        $created = $parcels[0] ?? null;

        if ($created === null) {
            throw CarrierException::invalidResponse('foxpost', 'POST /parcel (no parcel)', $response->body);
        }

        $this->failOnParcelErrors($created, 'POST /parcel');

        $barcode = Arr::string($created, 'clFoxId');

        if ($barcode === '') {
            throw CarrierException::invalidResponse('foxpost', 'POST /parcel (no clFoxId)', $response->body);
        }

        return $this->attachLabel($request, new ParcelResult(
            carrier: 'foxpost',
            trackingNumber: $barcode,
            parcelId: null,
            trackingNumbers: [$barcode],
            parcelIds: [],
            label: null,
            raw: $created,
        ));
    }

    public function getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null): LabelResult
    {
        return $this->getLabels([$parcelIdOrTracking], $format);
    }

    /**
     * One PDF with the labels of several parcels.
     *
     * @param  array<int, string>  $barcodes
     */
    public function getLabels(array $barcodes, ?LabelFormat $format = null): LabelResult
    {
        $format ??= LabelFormat::PdfA6;

        if ($format !== LabelFormat::PdfA6) {
            throw UnsupportedOperationException::make('foxpost', $format->value.' labels (A6 PDF only)');
        }

        $pageSize = $this->config->string('label_size', 'A6');
        $response = $this->request('POST', '/label/'.rawurlencode($pageSize), [
            'json' => array_values(array_map('trim', $barcodes)),
            'headers' => ['Accept' => 'application/pdf'],
        ]);

        if (! $response->successful()) {
            $this->decode($response, 'POST /label');
        }

        if (! str_starts_with($response->body, '%PDF')) {
            throw CarrierException::invalidResponse('foxpost', 'POST /label (not a PDF)');
        }

        return new LabelResult($format, $response->body);
    }

    public function deleteParcel(string $parcelIdOrTracking): bool
    {
        $response = $this->request('DELETE', '/parcel/'.rawurlencode(trim($parcelIdOrTracking)));

        if (! $response->successful()) {
            $this->decode($response, 'DELETE /parcel');
        }

        return true;
    }

    public function track(string $trackingNumber): TrackingResult
    {
        $number = trim($trackingNumber);
        $response = $this->request('GET', '/tracking/tracks/'.rawurlencode($number), [], true);

        if ($response->status === 404) {
            throw new ParcelNotFoundException('foxpost', sprintf('Parcel %s not found', $number), '404', 404, $response->body);
        }

        $body = $this->decode($response, 'GET /tracking/tracks/{barcode}');
        $traces = array_is_list($body) ? $body : Arr::array($body, 'traces');
        $events = [];

        foreach (Arr::rows($traces) as $trace) {
            $status = strtoupper(Arr::string($trace, 'status'));
            $timestamp = Arr::string($trace, 'statusDate', Arr::string($trace, 'createdAt', Arr::string($trace, 'date')));
            $occurredAt = $this->localTime($timestamp);

            if ($status === '' || $occurredAt === null) {
                continue;
            }

            $events[] = new TrackingEvent(
                status: FoxpostStatusMapper::map($status),
                rawStatus: $status,
                description: Arr::string($trace, 'longName', Arr::string($trace, 'description', Arr::string($trace, 'shortName', $status))),
                occurredAt: $occurredAt,
                location: Arr::nullableString($trace, 'apmName') ?? Arr::nullableString($trace, 'place') ?? Arr::nullableString($trace, 'location'),
                raw: $trace,
            );
        }

        return new TrackingResult('foxpost', $number, $events, $body);
    }

    /**
     * Foxpost parcel lockers from the public feed. Pass the point `id`
     * (Foxpost's operator_id) to ParcelRequest::pickupPoint().
     */
    public function pickupPoints(array $filters = []): array
    {
        $response = $this->transport->send('GET', $this->config->string('pickup_points_url', self::PICKUP_POINTS_URL), ['headers' => ['Accept' => 'application/json']], true);

        if (! $response->successful()) {
            throw CarrierException::http('foxpost', 'GET foxplus.json', $response->status, '');
        }

        $items = $response->json();
        $points = [];

        foreach (Arr::rows(is_array($items) ? $items : []) as $item) {
            $id = Arr::string($item, 'operator_id');

            if ($id === '') {
                continue;
            }

            $allowed = strtoupper(Arr::string($item, 'allowed2', 'ALL'));

            $points[] = new PickupPoint(
                carrier: 'foxpost',
                id: $id,
                type: PickupPointType::Locker,
                name: Arr::string($item, 'name', $id) ?: $id,
                postcode: Arr::string($item, 'zip'),
                city: Arr::string($item, 'city'),
                street: Arr::string($item, 'street', Arr::string($item, 'address')),
                country: strtoupper(Arr::string($item, 'country', 'HU')) ?: 'HU',
                latitude: Arr::float($item, 'geolat'),
                longitude: Arr::float($item, 'geolng'),
                secondaryId: Arr::nullableString($item, 'place_id'),
                openingHours: Arr::array($item, 'open'),
                acceptsCash: Arr::bool($item, 'cashPayment'),
                acceptsCard: Arr::bool($item, 'cardPayment'),
                maxWeightGrams: self::MAX_WEIGHT_GRAMS,
                active: Arr::string($item, 'closeDate') === '' && $allowed !== 'C2C',
                raw: $item,
            );
        }

        return PickupPointFilter::apply($points, $filters);
    }

    /**
     * Updates a registered parcel (only permitted while in CREATE status).
     *
     * Foxpost's PUT /api/parcel requires the parcel's `barcode` alongside the full parcel fields.
     */
    public function updateParcel(string $barcode, ParcelRequest $request): bool
    {
        $barcode = trim($barcode);

        if ($barcode === '') {
            throw InvalidRequestException::because('foxpost', 'updating a parcel requires its barcode.');
        }

        $payload = ['barcode' => $barcode, ...$this->parcelPayload($request)];
        $options = ['json' => [$payload]];

        if ($this->config->bool('sandbox', true)) {
            $options['query'] = ['isWeb' => 'false'];
        }

        $response = $this->request('PUT', '/parcel', $options);
        $body = $this->decode($response, 'PUT /parcel');
        $parcels = Arr::rows(array_is_list($body) ? $body : Arr::array($body, 'parcels'));

        if (isset($parcels[0])) {
            $this->failOnParcelErrors($parcels[0], 'PUT /parcel');
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function parcelPayload(ParcelRequest $request): array
    {
        $recipient = $request->requireRecipient('foxpost');
        $weight = $request->getWeightGrams();

        if ($weight !== null && $weight > self::MAX_WEIGHT_GRAMS) {
            throw InvalidRequestException::because('foxpost', 'parcels are capped at 25 kg.');
        }

        if ($request->getParcelCount() !== 1) {
            throw InvalidRequestException::because('foxpost', 'one request registers exactly one parcel.');
        }

        if ($recipient->phone === null) {
            throw InvalidRequestException::because('foxpost', 'the recipient needs a mobile phone number.');
        }

        if ($recipient->email === null || trim($recipient->email) === '') {
            throw InvalidRequestException::because('foxpost', 'the recipient needs an email address.');
        }

        if ($request->isCod() && strtoupper($request->getCodCurrency()) !== 'HUF') {
            throw InvalidRequestException::because('foxpost', 'cash-on-delivery supports HUF only.');
        }

        $payload = array_filter([
            'refCode' => $request->getReference(),
            'recipientName' => $recipient->name,
            'recipientPhone' => HungarianPhoneNormalizer::normalizeMobile($recipient->phone),
            'recipientEmail' => trim($recipient->email),
            'size' => $this->size($request),
            'cod' => $request->isCod() ? Money::wholeForints((float) $request->getCodAmount(), 'foxpost', 'COD amount') : 0,
            'comment' => self::truncate($request->getContent(), 50),
            'fragile' => $request->getOption('fragile') === true ? true : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $point = $request->getPickupPointId();

        if ($point !== null) {
            $payload['destination'] = $point;
        } else {
            $payload['recipientZip'] = $recipient->postcode;
            $payload['recipientCity'] = $recipient->city;
            $payload['recipientAddress'] = $recipient->streetLine();
            $payload['recipientCountry'] = $recipient->country;

            if (($note = self::truncate($request->getNote(), 50)) !== null) {
                $payload['deliveryNote'] = $note;
            }
        }

        return $payload;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function failOnParcelErrors(array $entry, string $operation): void
    {
        $errors = [];

        foreach (Arr::array($entry, 'errors') as $error) {
            if (is_array($error)) {
                $errors[] = trim(Arr::string($error, 'field').' '.Arr::string($error, 'code', Arr::string($error, 'message', 'INVALID')));
            } elseif (is_string($error)) {
                $errors[] = $error;
            }
        }

        if ($errors !== []) {
            throw CarrierException::withCode('foxpost', $errors[0], $operation.' refused the parcel: '.implode(', ', $errors), ['errors' => $errors]);
        }
    }

    /**
     * The hand-over document (szállítólevél) for the given parcels.
     *
     * @param  array<int, string>  $barcodes
     */
    public function deliveryNote(array $barcodes): LabelResult
    {
        $response = $this->request('POST', '/label/deliveryNote', [
            'json' => array_values($barcodes),
            'headers' => ['Accept' => 'application/pdf'],
        ]);

        if (! $response->successful()) {
            $this->decode($response, 'POST /label/deliveryNote');
        }

        return new LabelResult(LabelFormat::PdfA4, $response->body);
    }

    /**
     * XS ≤ 5 kg and 8 cm deep, S ≤ 15 kg and 17 cm, M ≤ 36 cm, L ≤ 60 cm, XL above
     * (depth = the smallest side).
     *
     * @param  array{length: int, width: int, height: int}|null  $dimensionsCm
     */
    public static function sizeFor(?int $weightGrams, ?array $dimensionsCm): ?string
    {
        if ($dimensionsCm === null) {
            return null;
        }

        $depth = min($dimensionsCm);
        $weight = $weightGrams ?? 0;

        return match (true) {
            $weight <= 5_000 && $depth <= 8 => 'XS',
            $weight <= 15_000 && $depth <= 17 => 'S',
            $depth <= 36 => 'M',
            $depth <= 60 => 'L',
            default => 'XL',
        };
    }

    private function size(ParcelRequest $request): string
    {
        $size = $request->getOption('size');

        if (is_string($size) && in_array(strtoupper($size), ['XS', 'S', 'M', 'L', 'XL'], true)) {
            return strtoupper($size);
        }

        return self::sizeFor($request->getWeightGrams(), $request->getDimensions()) ?? strtoupper($this->config->string('default_size', 'S'));
    }

    /**
     * @param  GuzzleOptions  $options
     */
    private function request(string $method, string $path, array $options = [], bool $idempotent = false): HttpResponse
    {
        $base = $this->config->string('base_url', $this->config->bool('sandbox', true) ? self::SANDBOX_URL : self::PRODUCTION_URL);
        $headers = $options['headers'] ?? [];

        $options['auth'] = [$this->config->require('username'), $this->config->require('password')];
        $options['headers'] = ['Accept' => 'application/json', ...$headers, 'Api-key' => $this->config->require('api_key')];

        return $this->transport->send($method, rtrim($base, '/').$path, $options, $idempotent);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(HttpResponse $response, string $operation): array
    {
        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body) ? (Arr::nullableString($body, 'error') ?? Arr::nullableString($body, 'message')) : null;

            throw new CarrierException(
                'foxpost',
                sprintf('%s answered HTTP %d%s', $operation, $response->status, $message === null ? '' : ': '.$message),
                (string) $response->status,
                $response->status,
                $response->body,
            );
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw CarrierException::invalidResponse('foxpost', $operation, $response->body);
        }

        return $body;
    }

    /**
     * Foxpost timestamps carry no offset and are Hungarian local time.
     */
    private function localTime(string $timestamp): ?DateTimeImmutable
    {
        if ($timestamp === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($timestamp, $this->timezone()))->setTimezone($this->timezone());
        } catch (Exception) {
            return null;
        }
    }
}
