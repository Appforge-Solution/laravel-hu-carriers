<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\CarrierManager;
use AppForge\HuCarriers\Contracts\CarrierDriver;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Exceptions\ConfigurationException;
use AppForge\HuCarriers\Foxpost\FoxpostDriver;
use AppForge\HuCarriers\Gls\GlsDriver;
use AppForge\HuCarriers\Tests\TestCase;

final class CarrierManagerTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        return [
            'default' => 'foxpost',
            'timezone' => 'Europe/Budapest',
            'timeout' => 20,
            'sender' => ['name' => 'Example Kft.', 'postcode' => '1054', 'city' => 'Budapest', 'street' => 'Szabadság tér 7.'],
            'carriers' => [
                'gls' => [
                    'username' => 'main@example.com',
                    'password' => 'main-secret',
                    'client_number' => '100',
                    'printer_type' => 'A4_2x2',
                    'accounts' => [
                        'secondary' => ['username' => 'second@example.com', 'password' => 'second-secret', 'client_number' => '200'],
                    ],
                ],
                'mpl' => ['client_id' => 'id', 'client_secret' => 'secret', 'accounting_code' => '1'],
                'foxpost' => ['username' => 'u', 'password' => 'p', 'api_key' => 'k', 'timeout' => 5],
                'packeta' => ['api_password' => 'p', 'eshop' => 'example.com', 'api_key' => null],
            ],
        ];
    }

    public function test_every_carrier_resolves_to_its_driver(): void
    {
        $manager = new CarrierManager(self::config());

        $this->assertSame(Carrier::Gls, $manager->gls()->carrier());
        $this->assertSame(Carrier::Mpl, $manager->mpl()->carrier());
        $this->assertSame(Carrier::Foxpost, $manager->foxpost()->carrier());
        $this->assertSame(Carrier::Packeta, $manager->packeta()->carrier());
        $this->assertInstanceOf(FoxpostDriver::class, $manager->driver());
        $this->assertSame(Carrier::Mpl, $manager->driver(Carrier::Mpl)->carrier());
        $this->assertSame($manager->gls(), $manager->driver('GLS'), 'Drivers are built once.');
        $this->assertSame($manager->gls(), $manager->gls('default'));
    }

    public function test_named_accounts_override_only_what_they_set(): void
    {
        $manager = new CarrierManager(self::config());

        $this->assertSame(100, $manager->gls()->account()->clientNumber);
        $this->assertSame(200, $manager->gls('secondary')->account()->clientNumber);
        $this->assertSame('second@example.com', $manager->gls('secondary')->account()->username);
        $this->assertNotSame($manager->gls(), $manager->gls('secondary'));

        $config = $manager->carrierConfig('gls', 'secondary');
        $this->assertSame('A4_2x2', $config['printer_type']);
        $this->assertSame(20, $config['timeout']);
        $this->assertSame('Example Kft.', self::at($config, 'sender', 'name'));
        $this->assertArrayNotHasKey('accounts', $config);
        $this->assertSame(5, $manager->carrierConfig('foxpost')['timeout'], 'A carrier setting wins over the shared one.');
        $this->assertArrayNotHasKey('api_key', $manager->carrierConfig('packeta'), 'Null settings are dropped.');
        $this->assertSame(['default', 'secondary'], $manager->accounts('gls'));
    }

    public function test_unknown_carriers_and_accounts_are_configuration_errors(): void
    {
        $manager = new CarrierManager(self::config());

        try {
            $manager->driver('dhl');
            $this->fail('Expected a ConfigurationException.');
        } catch (ConfigurationException $exception) {
            $this->assertStringContainsString('dhl', $exception->getMessage());
        }

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"tertiary"');
        $manager->gls('tertiary');
    }

    public function test_carriers_may_sit_at_the_top_level_of_a_plain_array(): void
    {
        $manager = new CarrierManager(['gls' => ['username' => 'u', 'password' => 'p', 'client_number' => 7]]);

        $this->assertSame(7, $manager->gls()->account()->clientNumber);
        $this->assertSame('gls', $manager->defaultCarrier());
    }

    public function test_the_http_client_reaches_every_driver(): void
    {
        $manager = new CarrierManager(self::config());
        $before = $manager->gls();
        $manager->setHttpClient($this->http(self::json(['DeleteLabelsErrorList' => []])));

        $this->assertNotSame($before, $manager->gls());
        $this->assertTrue($manager->gls()->deleteParcel('4711001'));
        $this->assertSame(1, $this->requestCount());
    }

    public function test_custom_carriers_can_be_registered(): void
    {
        $manager = new CarrierManager(['carriers' => ['custom' => ['username' => 'u', 'password' => 'p', 'client_number' => 9]]]);
        $manager->extend('custom', static fn (array $config): CarrierDriver => new GlsDriver($config));

        $driver = $manager->driver('custom');
        $this->assertInstanceOf(GlsDriver::class, $driver);
        $this->assertSame(9, $driver->account()->clientNumber);
    }
}
