# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Security

- Carrier credentials (MyGLS password, MPL client secret, Foxpost password and API key, Packeta API password and key) are kept in a private `WeakMap` vault instead of object properties. `CarrierManager`, every driver, `Config`, `GlsAccount`, `MplClient` and `PacketaClient` redact them in `var_dump()`, `print_r()`, `var_export()`, Symfony VarDumper and `json_encode()`; `serialize()`, `unserialize()` and `clone` throw `LogicException`.
- COD and declared amounts are validated strictly: negative, non-finite and over-precise values (fractional forints, more than two decimals elsewhere) throw `InvalidRequestException`. Foxpost and MPL no longer round the COD amount, and `PacketaDriver::acceptsCod()` no longer tolerates sub-cent noise.

### Changed

- `ParcelRequest::cod()`, `ParcelRequest::declaredValue()` and `GlsDriver::modifyCod()` accept `int|float|string`; `modifyCod()` takes an optional `currency` (default `HUF`).
- `Config::$values` and `GlsAccount::$password` are no longer public properties.

### Added

- `CarrierDriver` interface with `createParcel`, `getLabel`, `deleteParcel`, `track` and `pickupPoints`.
- Drivers for GLS Hungary (MyGLS), MPL (Magyar Posta API v2), Foxpost and Packeta.
- Fluent `ParcelRequest` and `Address` builders, `ParcelResult`, `LabelResult`, `TrackingResult`, `TrackingEvent`, `PickupPoint` and `ManifestResult` data objects.
- Normalised `CarrierStatus` enum with per-carrier status mappers.
- `CarrierManager` with named accounts per carrier, custom drivers and a swappable Guzzle client.
- Laravel service provider, `HuCarriers` facade and publishable `config/hu-carriers.php`.
- Helpers: `WcfDate`, `GlsStreetSplitter`, `HungarianPhoneNormalizer`.
- MPL `closeShipments()`, GLS `getLabels()`, `modifyCod()` and `findByReference()`, Foxpost `getLabels()`, `deliveryNote()` and `updateParcel()`.
