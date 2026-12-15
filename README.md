# Laravel HU Carriers — GLS, MPL, Foxpost & Packeta for PHP & Laravel

[![CI](https://github.com/Appforge-Solution/laravel-hu-carriers/actions/workflows/ci.yml/badge.svg)](https://github.com/Appforge-Solution/laravel-hu-carriers/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.2–8.5](https://img.shields.io/badge/PHP-8.2--8.5-777BB4.svg)](composer.json)
[![Laravel 11–13](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-FF2D20.svg)](composer.json)
[![PHPStan level 10](https://img.shields.io/badge/PHPStan-level%2010-2a5ea7.svg)](phpstan.neon)

One fluent API for Hungary's four big parcel carriers: **GLS Hungary (MyGLS)**, **MPL (Magyar Posta API v2)**, **Foxpost** and **Packeta**. Create parcels, download labels, cancel, track with one normalised status, and list parcel lockers and pickup points. Works in **Laravel 11, 12, and 13** (facade + publishable config) and in standalone **PHP 8.2–8.5**. See [llms.txt](llms.txt) for a concise AI-agent reference.

```php
use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Facades\HuCarriers;

$result = HuCarriers::gls()->createParcel(
    ParcelRequest::make()
        ->reference('ORD-1001')
        ->recipient(Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '+36301234567', 'peter@example.com'))
        ->weightGrams(1500)
        ->cod(19990)
        ->pickupPoint('1054-01')
);

$result->trackingNumber;          // "700000000016"
if ($result->hasLabel()) {
    $result->label->saveTo('label.pdf');
}
```

## Contents

- [Installation](#installation)
- [Configuration](#configuration)
- [Quickstart per carrier](#quickstart-per-carrier)
- [The common API](#the-common-api)
- [Building a parcel](#building-a-parcel)
- [Tracking and statuses](#tracking-and-statuses)
- [Pickup points](#pickup-points)
- [Errors](#errors)
- [Multiple accounts](#multiple-accounts)
- [Carrier notes and extras](#carrier-notes-and-extras)
- [Without Laravel](#without-laravel)
- [Testing your code](#testing-your-code)

## Installation

```bash
composer require appforge-solution/laravel-hu-carriers
php artisan vendor:publish --tag=hu-carriers-config   # optional
```

Install the companion AI Agent Skill (`skills.sh`, Codex, Claude Code):

```bash
npx skills add Appforge-Solution/laravel-hu-carriers
```

The service provider and the `HuCarriers` facade are registered automatically.

## Configuration

Put the credentials of the carriers you use into `.env`. GLS, MPL, and Foxpost start in **sandbox mode** (`*_SANDBOX=true`); set `*_SANDBOX=false` when you go live. Packeta has no separate sandbox environment.

```dotenv
# Default sender, used when a request has no ->sender()
HU_CARRIERS_SENDER_NAME="Example Kft."
HU_CARRIERS_SENDER_POSTCODE=1054
HU_CARRIERS_SENDER_CITY=Budapest
HU_CARRIERS_SENDER_STREET="Szabadság tér 7."
HU_CARRIERS_SENDER_PHONE=+3612345678
HU_CARRIERS_SENDER_EMAIL=shop@example.com

# GLS Hungary (MyGLS)
GLS_HU_USERNAME=api@example.com
GLS_HU_PASSWORD=
GLS_HU_CLIENT_NUMBER=
GLS_HU_SANDBOX=true

# MPL (Magyar Posta) API v2
MPL_CLIENT_ID=
MPL_CLIENT_SECRET=
MPL_ACCOUNTING_CODE=          # vevőkód
MPL_ACCOUNT_NUMBER=           # bank account for COD payouts
MPL_SANDBOX=true

# Foxpost
FOXPOST_USERNAME=
FOXPOST_PASSWORD=
FOXPOST_API_KEY=
FOXPOST_SANDBOX=true

# Packeta
PACKETA_API_PASSWORD=
PACKETA_API_KEY=              # pickup point feed
PACKETA_ESHOP=example.com     # sender indication
```

The published `config/hu-carriers.php` documents every other setting (label printer type, MPL services, timeouts, cache store).

## Quickstart per carrier

All four use the same request object. The sender below comes from the config.

**GLS Hungary** — the label comes back with the parcel:

```php
$parcel = HuCarriers::gls()->createParcel(
    ParcelRequest::make()->reference('ORD-1001')->recipient($recipient)->weightGrams(1500)->cod(19990)->pickupPoint('1054-01')
);
if ($parcel->hasLabel()) {
    $parcel->label->saveTo(storage_path("labels/{$parcel->trackingNumber}.pdf"));
}
```

**MPL** — label inline; close the day before the courier comes:

```php
$parcel = HuCarriers::mpl()->createParcel(
    ParcelRequest::make()->reference('ORD-1002')->recipient($recipient)->weightGrams(2300)->note('Kapukód: 12')
);
$manifest = HuCarriers::mpl()->closeShipments();   // hand-over PDF + price per parcel
```

**Foxpost** — parcel lockers; ask for the label in the same call:

```php
$parcel = HuCarriers::foxpost()->createParcel(
    ParcelRequest::make()->reference('ORD-1003')->recipient($recipient)->pickupPoint('hu0001')->cod(8990)->withLabel()
);
```

**Packeta** — Z-Points and Z-BOXes; a declared value is required:

```php
$parcel = HuCarriers::packeta()->createParcel(
    ParcelRequest::make()->reference('ORD-1004')->recipient($recipient)->weightGrams(800)->declaredValue(12990)->pickupPoint('12345')
);
```

## The common API

Every driver implements `AppForge\HuCarriers\Contracts\CarrierDriver`:

| Method | Returns |
| --- | --- |
| `createParcel(ParcelRequest $request)` | `ParcelResult`: `trackingNumber`, `parcelId`, all numbers of a multi-parcel shipment, `label` (when the carrier returns one), `raw` |
| `getLabel(string $parcelIdOrTracking, ?LabelFormat $format = null)` | `LabelResult`: `content` bytes, `format`, `mimeType()`, `base64()`, `saveTo($path)` |
| `deleteParcel(string $parcelIdOrTracking)` | `true`, or an exception when the carrier refuses |
| `track(string $trackingNumber)` | `TrackingResult`: normalised `status`, `rawStatus`, `events` (oldest first) |
| `pickupPoints(array $filters = [])` | `list<PickupPoint>` |

Pass `$result->reference()` to `getLabel()` and `deleteParcel()`: it is the id each carrier needs there (the GLS ParcelId, the MPL consignment number, the Foxpost barcode, or the Packeta numeric packet ID).

`LabelFormat` is `PdfA6` (100x150 mm, the default), `PdfA4` or `Zpl`. Not every carrier offers every format; an unsupported one throws `UnsupportedOperationException`.

| | PDF A6 | PDF A4 | ZPL |
| --- | :---: | :---: | :---: |
| GLS | ✓ | ✓ | ✓ |
| MPL | ✓ | ✓ (A5 on A4) | |
| Foxpost | ✓ | | |
| Packeta | ✓ | ✓ (A6 on A4) | ✓ |

## Building a parcel

```php
use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Enums\LabelFormat;

$request = ParcelRequest::make()
    ->reference('ORD-1001')                    // your order number
    ->sender(Address::make('Example Kft.', '1054', 'Budapest', 'Szabadság tér 7.'))  // optional with a default sender
    ->recipient(Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '06 30 123 4567', 'peter@example.com'))
    ->weightGrams(1500)                        // or ->weightKg(1.5)
    ->dimensionsCm(30, 20, 10)                 // optional; picks the Foxpost locker size
    ->parcelCount(2)                           // GLS and MPL: two boxes, two labels
    ->cod(19990, 'HUF')                        // cash on delivery: 19990, 19.95 or "19990"
    ->declaredValue(19990)                     // insurance / Packeta value; defaults to the COD amount
    ->pickupPoint('1054-01')                   // or a PickupPoint from pickupPoints()
    ->content('Könyv')                         // printed on the label
    ->note('Kapukód: 12, 2. emelet')           // courier note, home delivery only
    ->labelFormat(LabelFormat::PdfA6)
    ->withLabel()                              // fetch the label too where the carrier does not return it
    ->option('size', 'M');                     // carrier-specific extras, see below
```

`cod()` and `declaredValue()` take a plain number or a numeric string. Forint amounts must be whole and other currencies have at most two decimals; a negative, `NAN`/`INF` or over-precise amount (`19990.5` HUF, `19.955` EUR) throws `InvalidRequestException` instead of being rounded.

`Address::make(name, postcode, city, street, country = 'HU', phone, email, company, houseNumber)`. The house number may stay in the street; GLS gets it split out automatically. Phones in any common Hungarian form (`06…`, `0036…`, `+36 (30) …`) are normalised.

## Tracking and statuses

```php
$tracking = HuCarriers::foxpost()->track('CLFOX0012345678');

$tracking->status;            // CarrierStatus::ReadyForPickup
$tracking->rawStatus;         // "OPERIN"
$tracking->isDelivered();     // false
foreach ($tracking->events as $event) {
    echo $event->occurredAt->format('Y-m-d H:i'), ' ', $event->status->label(), ' ', $event->description, PHP_EOL;
}
```

`CarrierStatus` cases: `Pending`, `LabelCreated`, `InTransit`, `OutForDelivery`, `ReadyForPickup`, `Delivered`, `Returned`, `Cancelled`, `Exception`, `Unknown`. `isFinal()` is true for `Delivered`, `Returned` and `Cancelled`.

The overall status is the latest event the package recognises. Scans that do not say where the parcel is (GLS damage notes and customer-service changes, MPL COD settlement records, Packeta investigations) are kept as `Unknown` events and never overwrite it. Times are in `Europe/Budapest` (configurable).

## Pickup points

```php
use AppForge\HuCarriers\Enums\PickupPointType;

$lockers = HuCarriers::gls()->pickupPoints([
    'type' => PickupPointType::Locker,   // Locker, Shop or PostOffice
    'city' => 'Budapest',
    'postcode' => '11',                  // prefix match
    'search' => 'infopark',
    'limit' => 20,
]);

$nearest = collect(HuCarriers::foxpost()->pickupPoints())
    ->sortBy(fn ($point) => $point->distanceTo(47.4979, 19.0402))
    ->first();
```

Sources: the public GLS and Foxpost feeds, MPL's PostaPont and parcel-locker XML feeds, and the Packeta v5 feed (needs `PACKETA_API_KEY`). The feeds are large, so cache the result (for example in a nightly job) instead of calling them on every page view.

## Errors

Every exception extends `AppForge\HuCarriers\Exceptions\HuCarriersException`.

| Exception | When |
| --- | --- |
| `InvalidRequestException` | refused before sending: missing recipient, too heavy, COD the carrier cannot collect exactly |
| `InvalidPhoneNumberException` | a phone the carrier will refuse (Foxpost: Hungarian mobiles only); `->phone` has the input |
| `ConfigurationException` | a credential or required setting is missing |
| `CarrierException` | the carrier refused or answered something unusable: `->carrier`, `->errorCode` (the carrier's own code), `->httpStatus`, `->responseBody`, `->context` |
| `ParcelNotFoundException` | the carrier does not know the parcel (also what GLS answers for a label printed minutes ago) |
| `ConnectionException` | the carrier could not be reached; for createParcel the outcome is unknown |
| `UnsupportedOperationException` | the carrier does not offer that operation or label format |

Read-only calls (tracking, labels, pickup points) are retried once after a connection failure. Creating or deleting a parcel never is.

## Multiple accounts

Add named accounts under a carrier in the published `config/hu-carriers.php`; each one overrides only the keys it sets. For GLS, uncomment the `secondary` block there and fill in `.env`:

```dotenv
GLS_HU_SECONDARY_USERNAME=warehouse@example.com
GLS_HU_SECONDARY_PASSWORD=
GLS_HU_SECONDARY_CLIENT_NUMBER=67890
```

```php
HuCarriers::gls('secondary')->createParcel($request);
HuCarriers::driver('mpl', 'warehouse-2')->track($number);
```

## Carrier notes and extras

### GLS Hungary

- `createParcel()` uses MyGLS `PrintLabels`, returning the label in `$result->label` on initial creation (duplicate error 31 recovery via `GetParcelList` may return `null` unless `->withLabel()` is requested). Keep `$result->parcelId`: `getLabel()` and `deleteParcel()` need the GLS ParcelId, not the parcel number.
- If the same request reaches GLS twice within a few minutes (ErrorCode 31), the parcel already printed under your reference is returned instead of failing.
- `getLabels([$id1, $id2])` prints up to 99 parcels into one PDF; `modifyCod($parcelNumber, $amount, currency: 'EUR')` changes COD after printing (same amount rules as `cod()`, HUF by default); `findByReference('ORD-1001')` finds today's parcels by reference.
- Options: `services` (extra MyGLS services, e.g. `['SM2']` or `[['Code' => 'FDS', 'FDSParameter' => [...]]]`), `insurance` (`true` adds INS with the declared value), `cod_reference`.
- Printer types (`GLS_HU_PRINTER_TYPE`): `Connect` (A6 roll), `A4_2x2`, `A4_4x1`, `Thermo` (85x85 mm), `ThermoZPL`, `ShipItThermoPdf`.
- Helpers you can use on their own: `GlsStreetSplitter::split('Váci utca 12.')`, `WcfDate::decode('/Date(1598911199000)/')`, `GlsAccount::hashPassword()` (the SHA-512 byte array MyGLS expects).

### MPL (Magyar Posta)

- OAuth2 tokens are cached (Laravel cache in Laravel, in-memory otherwise) for as long as MPL says, and refreshed automatically on a 401.
- `closeShipments()` closes the day: MPL only accepts the parcels registered since the last close after this. It returns the hand-over PDF and `prices` per parcel number.
- `$result->trackingNumber` is the package number customers track; `$result->parcelId` is the consignment number for `getLabel()` and `deleteParcel()`.
- PostaPont and locker delivery address the point by its exact name, so pass the `PickupPoint` object from `pickupPoints()`; a locker then gets delivery mode `CS` automatically. Point parcels are capped at 20 kg.
- COD needs `MPL_ACCOUNT_NUMBER`. Options: `delivery_mode` (`HA`, `PP`, `CS`), `extra_services`, `size`.

### Foxpost

- The recipient must have a Hungarian mobile number; `06 30 123 4567` becomes `+36301234567`, a landline throws `InvalidPhoneNumberException` before anything is sent. `HungarianPhoneNormalizer` is public if you want to validate at checkout.
- The locker size is worked out from the weight and the smallest side (`FoxpostDriver::sizeFor()`), or set with `->option('size', 'M')`.
- No label in the create response; use `->withLabel()` or `getLabel()`. Extras: `getLabels([...])`, `deliveryNote([...])`, `updateParcel($barcode, $request)` (while in `CREATE` status). Option: `fragile`. Recipient email and Hungarian mobile phone are required; COD supports `HUF` only. Sandbox requests automatically pass `isWeb=false`.

### Packeta

- Needs a declared value (the COD amount is used when none is set) and a recipient with a first and last name.
- COD must be collectable exactly: whole 5 Ft steps for HUF, whole crowns for CZK (`PacketaDriver::acceptsCod()`); anything else throws instead of being rounded by Packeta.
- Home delivery through a Packeta partner: leave out `pickupPoint()` and set `->option('address_id', <carrier id>)`.
- Barcode (`Z1234567890`) and numeric packet id both work everywhere.

## Without Laravel

```php
use AppForge\HuCarriers\CarrierManager;
use AppForge\HuCarriers\Gls\GlsDriver;

// $config comes from your application's own configuration layer (secrets manager, config file, DI container).
$config = [
    'gls_username' => 'api@example.com',
    'gls_password' => 'your-gls-password',
    'gls_client_number' => 12345,
    'foxpost_username' => 'your-foxpost-username',
    'foxpost_password' => 'your-foxpost-password',
    'foxpost_api_key' => 'your-foxpost-api-key',
];

$carriers = new CarrierManager([
    'sender' => ['name' => 'Example Kft.', 'postcode' => '1054', 'city' => 'Budapest', 'street' => 'Szabadság tér 7.'],
    'carriers' => [
        'gls' => ['username' => $config['gls_username'], 'password' => $config['gls_password'], 'client_number' => $config['gls_client_number'], 'sandbox' => true],
        'foxpost' => ['username' => $config['foxpost_username'], 'password' => $config['foxpost_password'], 'api_key' => $config['foxpost_api_key']],
    ],
]);

$carriers->gls()->track('700000000016');

// or a single driver
$gls = new GlsDriver(['username' => $config['gls_username'], 'password' => $config['gls_password'], 'client_number' => $config['gls_client_number']]);
```

Both accept an optional Guzzle client and any PSR-16 cache: `new CarrierManager($settings, $guzzle, $cache)`. The package never reads environment variables itself. In Laravel apps, keep credentials in `config/hu-carriers.php` (the only place `env()` belongs) and use the `HuCarriers` facade, so `php artisan config:cache` keeps working.

## Testing your code

The package talks HTTP through Guzzle only, so a `MockHandler` replaces every carrier:

```php
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

HuCarriers::setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler([
    new Response(200, [], json_encode([
        'Labels' => [37, 80, 68, 70, 45, 49, 46, 52],
        'PrintLabelsErrorList' => [],
        'PrintLabelsInfoList' => [['ParcelId' => 1, 'ParcelNumber' => 700000000016]],
    ])),
]))]));
```

Run the package's own checks with `composer check` (Pint, PHPStan level 10, PHPUnit).

## Security

Credentials never live in object properties: `CarrierManager`, the drivers, their `Config` and the GLS, MPL and Packeta clients show them as `[redacted]` in `var_dump()`, `print_r()`, Symfony VarDumper and `json_encode()`, and `serialize()` throws `LogicException`. Please report vulnerabilities privately, see [SECURITY.md](SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

---

<sub>Maintained by [AppForge Solution Kft.](https://appforge.hu) — custom enterprise ERP, e-commerce logistics, and production AI engineering in Budapest & the EU.</sub>
