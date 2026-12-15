# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `CarrierDriver` interface with `createParcel`, `getLabel`, `deleteParcel`, `track` and `pickupPoints`.
- Drivers for GLS Hungary (MyGLS), MPL (Magyar Posta API v2), Foxpost and Packeta.
- Fluent `ParcelRequest` and `Address` builders, `ParcelResult`, `LabelResult`, `TrackingResult`, `TrackingEvent`, `PickupPoint` and `ManifestResult` data objects.
- Normalised `CarrierStatus` enum with per-carrier status mappers.
- `CarrierManager` with named accounts per carrier, custom drivers and a swappable Guzzle client.
- Laravel service provider, `HuCarriers` facade and publishable `config/hu-carriers.php`.
- Helpers: `WcfDate`, `GlsStreetSplitter`, `HungarianPhoneNormalizer`.
- MPL `closeShipments()`, GLS `getLabels()`, `modifyCod()` and `findByReference()`, Foxpost `getLabels()`, `deliveryNote()` and `modifyCod()`.
