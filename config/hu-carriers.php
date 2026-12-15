<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default carrier
    |--------------------------------------------------------------------------
    |
    | The carrier HuCarriers::driver() returns when no name is given.
    | One of: gls, mpl, foxpost, packeta.
    |
    */

    'default' => env('HU_CARRIERS_DEFAULT', 'gls'),

    /*
    |--------------------------------------------------------------------------
    | Default sender
    |--------------------------------------------------------------------------
    |
    | Used for every parcel that does not call ->sender() itself. Leave the
    | name empty to require a sender on each request.
    |
    */

    'sender' => [
        'name' => env('HU_CARRIERS_SENDER_NAME'),
        'postcode' => env('HU_CARRIERS_SENDER_POSTCODE'),
        'city' => env('HU_CARRIERS_SENDER_CITY'),
        'street' => env('HU_CARRIERS_SENDER_STREET'),
        'country' => env('HU_CARRIERS_SENDER_COUNTRY', 'HU'),
        'phone' => env('HU_CARRIERS_SENDER_PHONE'),
        'email' => env('HU_CARRIERS_SENDER_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP and time
    |--------------------------------------------------------------------------
    |
    | Timeouts are in seconds. `retries` applies only to read-only calls
    | (tracking, labels, pickup points) after a connection failure; a parcel
    | is never created twice by a retry. `cache_store` holds the MPL access
    | token (null = the default Laravel cache store).
    |
    */

    'timezone' => env('HU_CARRIERS_TIMEZONE', 'Europe/Budapest'),
    'timeout' => filter_var(env('HU_CARRIERS_TIMEOUT', 15), FILTER_VALIDATE_FLOAT, ['options' => ['default' => 15.0]]),
    'connect_timeout' => filter_var(env('HU_CARRIERS_CONNECT_TIMEOUT', 5), FILTER_VALIDATE_FLOAT, ['options' => ['default' => 5.0]]),
    'retries' => filter_var(env('HU_CARRIERS_RETRIES', 1), FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 0]]),
    'cache_store' => env('HU_CARRIERS_CACHE_STORE'),

    'carriers' => [

        /*
        |----------------------------------------------------------------------
        | GLS Hungary (MyGLS)
        |----------------------------------------------------------------------
        |
        | `printer_type`: Connect (A6 roll), A4_2x2, A4_4x1, Thermo (85x85 mm),
        | ThermoZPL, ShipItThermoPdf.
        |
        | Extra MyGLS logins go under `accounts`; each one overrides only the
        | keys it sets: HuCarriers::gls('secondary').
        |
        */

        'gls' => [
            'username' => env('GLS_HU_USERNAME'),
            'password' => env('GLS_HU_PASSWORD'),
            'client_number' => env('GLS_HU_CLIENT_NUMBER'),
            'sandbox' => env('GLS_HU_SANDBOX', true),
            'printer_type' => env('GLS_HU_PRINTER_TYPE', 'Connect'),
            'webshop_engine' => env('GLS_HU_WEBSHOP_ENGINE', 'laravel-hu-carriers'),
            'language' => env('GLS_HU_LANGUAGE', 'HU'),
            'default_content' => env('GLS_HU_DEFAULT_CONTENT'),

            'accounts' => [
                // 'secondary' => [
                //     'username' => env('GLS_HU_SECONDARY_USERNAME'),
                //     'password' => env('GLS_HU_SECONDARY_PASSWORD'),
                //     'client_number' => env('GLS_HU_SECONDARY_CLIENT_NUMBER'),
                // ],
            ],
        ],

        /*
        |----------------------------------------------------------------------
        | MPL (Magyar Posta) API v2
        |----------------------------------------------------------------------
        |
        | `accounting_code` is the vevőkód sent as X-Accounting-Code;
        | `agreement` defaults to it. `account_number` is the bank account COD
        | is paid to and is required for COD parcels.
        |
        */

        'mpl' => [
            'client_id' => env('MPL_CLIENT_ID'),
            'client_secret' => env('MPL_CLIENT_SECRET'),
            'accounting_code' => env('MPL_ACCOUNTING_CODE'),
            'agreement' => env('MPL_AGREEMENT'),
            'account_number' => env('MPL_ACCOUNT_NUMBER'),
            'sandbox' => env('MPL_SANDBOX', true),
            'developer' => env('MPL_DEVELOPER', 'laravel-hu-carriers'),
            'basic_service' => env('MPL_BASIC_SERVICE', 'A_175_UZL'),
            'extra_services' => ['K_ORZ'],

            'accounts' => [],
        ],

        /*
        |----------------------------------------------------------------------
        | Foxpost
        |----------------------------------------------------------------------
        |
        | `default_size` is the locker size (XS, S, M, L, XL) used when a
        | parcel has no dimensions and no ->option('size', ...).
        |
        */

        'foxpost' => [
            'username' => env('FOXPOST_USERNAME'),
            'password' => env('FOXPOST_PASSWORD'),
            'api_key' => env('FOXPOST_API_KEY'),
            'sandbox' => env('FOXPOST_SANDBOX', true),
            'default_size' => env('FOXPOST_DEFAULT_SIZE', 'S'),

            'accounts' => [],
        ],

        /*
        |----------------------------------------------------------------------
        | Packeta
        |----------------------------------------------------------------------
        |
        | `api_password` signs the XML API, `api_key` reads the pickup point
        | feed, `eshop` is the sender indication set up in the Packeta client
        | section.
        |
        */

        'packeta' => [
            'api_password' => env('PACKETA_API_PASSWORD'),
            'api_key' => env('PACKETA_API_KEY'),
            'eshop' => env('PACKETA_ESHOP'),
            'language' => env('PACKETA_LANGUAGE', 'hu'),

            'accounts' => [],
        ],
    ],
];
