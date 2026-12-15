---
name: laravel-hu-carriers
description: Integrate Hungary's four major parcel carriers — GLS Hungary (MyGLS), MPL (Magyar Posta API v2), Foxpost, and Packeta — in Laravel 11, 12, or 13 or standalone PHP 8.2–8.5 using appforge-solution/laravel-hu-carriers. Covers parcel creation, PDF labels, cancellation, unified tracking status enum, pickup points, COD rules, and multi-account setup.
---

# Laravel HU Carriers Skill

Use this skill when adding or modifying GLS Hungary, MPL, Foxpost, or Packeta shipping integrations in Laravel 11/12/13 or PHP 8.2–8.5 projects using `appforge-solution/laravel-hu-carriers`.

## Installation & Configuration

```bash
composer require appforge-solution/laravel-hu-carriers
php artisan vendor:publish --tag=hu-carriers-config
```

GLS, MPL, and Foxpost default to sandbox mode (`*_SANDBOX=true`) until explicitly switched to `false`. Packeta has no sandbox environment.

## Core API (`AppForge\HuCarriers`)

- Facade: `HuCarriers::gls()`, `HuCarriers::mpl()`, `HuCarriers::foxpost()`, `HuCarriers::packeta()`, `HuCarriers::driver('gls')`, named multi-account `HuCarriers::gls('secondary')`.
- Standalone (no Laravel): instantiate `CarrierManager` with a settings array (e.g. `['carriers' => ['gls' => ['username' => $config['gls_username'], ...]]]`) or construct `GlsDriver`, `MplDriver`, `FoxpostDriver`, `PacketaDriver` directly with Guzzle + optional PSR-16 cache. Pass credentials explicitly; the package never reads environment variables. In Laravel apps, `env()` belongs only in `config/hu-carriers.php` so `php artisan config:cache` keeps working.
- Unified `CarrierDriver` methods:
  - `createParcel(ParcelRequest $request): ParcelResult`
  - `getLabel(string $idOrTracking, ?LabelFormat $format = null): LabelResult`
  - `deleteParcel(string $idOrTracking): bool`
  - `track(string $trackingNumber): TrackingResult` (normalized `CarrierStatus` enum + `TrackingEvent[]`)
  - `pickupPoints(array $filters = []): array` (`PickupPoint[]` with `distanceTo()`)
- Carrier-specific extras:
  - **GLS:** `getLabels()` (batch up to 99), `modifyCod()`, duplicate-request error 31 recovery, `WcfDate`, `GlsStreetSplitter`. Save `$result->label` immediately after `createParcel` because MyGLS may disallow a second print.
  - **MPL:** `closeShipments()` returning `ManifestResult` (handover PDF + per-parcel prices). OAuth2 token cached via Laravel/PSR-16 cache.
  - **Foxpost:** `deliveryNote()`, `updateParcel($barcode, $request)`, automatic locker size, `HungarianPhoneNormalizer` (`+36`), required recipient email, `HUF`-only COD, and `isWeb=false` in sandbox mode.
  - **Packeta:** Exact COD divisibility validation, home delivery via `address_id` option.

## Critical Guardrails

- Never blindly retry mutating calls (`createParcel`, `deleteParcel`) after a network timeout; persist parcel IDs and tracking numbers immediately.
- Catch `ParcelNotFoundException` on GLS tracking error 26 (brand-new labels or parcels belonging to a different GLS account).
- Cache `pickupPoints()` externally (queue/schedule) rather than fetching live during checkout.
