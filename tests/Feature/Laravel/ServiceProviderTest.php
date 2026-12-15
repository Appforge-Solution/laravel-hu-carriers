<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Feature\Laravel;

use AppForge\HuCarriers\CarrierManager;
use AppForge\HuCarriers\Data\Address;
use AppForge\HuCarriers\Data\ParcelRequest;
use AppForge\HuCarriers\Enums\Carrier;
use AppForge\HuCarriers\Enums\CarrierStatus;
use AppForge\HuCarriers\Facades\HuCarriers;
use AppForge\HuCarriers\HuCarriersServiceProvider;
use AppForge\HuCarriers\Tests\ReadsPayloads;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\RequestInterface;

final class ServiceProviderTest extends TestCase
{
    use ReadsPayloads;

    /** @var list<RequestInterface> */
    private array $requests = [];

    protected function getPackageProviders($app): array
    {
        return [HuCarriersServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['HuCarriers' => HuCarriers::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app->make(Repository::class);
        $config->set('cache.default', 'array');
        $config->set('hu-carriers.sender', ['name' => 'Example Kft.', 'postcode' => '1054', 'city' => 'Budapest', 'street' => 'Szabadság tér 7.', 'country' => 'HU', 'phone' => '+3612345678', 'email' => 'shop@example.com']);
        $config->set('hu-carriers.carriers.gls.username', 'main@example.com');
        $config->set('hu-carriers.carriers.gls.password', 'main-secret');
        $config->set('hu-carriers.carriers.gls.client_number', '100');
        $config->set('hu-carriers.carriers.gls.accounts.secondary', ['username' => 'second@example.com', 'password' => 'second-secret', 'client_number' => '200']);
        $config->set('hu-carriers.carriers.mpl.client_id', 'example-client');
        $config->set('hu-carriers.carriers.mpl.client_secret', 'example-secret');
        $config->set('hu-carriers.carriers.mpl.accounting_code', '9000001');
    }

    /**
     * @param  list<Response>  $responses
     */
    private function fakeHttp(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));
        HuCarriers::setHttpClient(new Client(['handler' => $stack]));
    }

    public function test_the_config_is_merged_with_package_defaults(): void
    {
        $this->assertSame('gls', config('hu-carriers.default'));
        $this->assertSame('Europe/Budapest', config('hu-carriers.timezone'));
        $this->assertTrue(config('hu-carriers.carriers.gls.sandbox'));
        $this->assertSame('A_175_UZL', config('hu-carriers.carriers.mpl.basic_service'));
    }

    public function test_the_manager_is_a_singleton_behind_the_facade(): void
    {
        $manager = app(CarrierManager::class);

        $this->assertSame($manager, app('hu-carriers'));
        $this->assertSame($manager, app(CarrierManager::class));
        $this->assertSame($manager, HuCarriers::getFacadeRoot());
        $this->assertTrue(class_exists('HuCarriers'), 'The HuCarriers alias is registered.');
        $this->assertTrue(is_a('HuCarriers', HuCarriers::class, true));
        $this->assertSame(Carrier::Gls, HuCarriers::driver()->carrier());
        $this->assertSame(Carrier::Mpl, HuCarriers::mpl()->carrier());
        $this->assertSame(HuCarriers::gls(), HuCarriers::driver('gls'));
    }

    public function test_multi_account_through_the_facade(): void
    {
        $this->assertSame(100, HuCarriers::gls()->account()->clientNumber);
        $this->assertSame(200, HuCarriers::gls('secondary')->account()->clientNumber);
    }

    public function test_the_config_file_is_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(HuCarriersServiceProvider::class, 'hu-carriers-config');

        $this->assertCount(1, $paths);
        $this->assertFileExists((string) array_key_first($paths));
        $this->assertSame(config_path('hu-carriers.php'), array_values($paths)[0]);
    }

    public function test_the_readme_quickstart_works_end_to_end(): void
    {
        $this->fakeHttp([
            new Response(200, [], (string) json_encode([
                'Labels' => array_map('ord', str_split("%PDF-1.4\n%%EOF")),
                'PrintLabelsErrorList' => [],
                'PrintLabelsInfoList' => [['ClientReference' => 'ORD-1001', 'ParcelId' => 4711001, 'ParcelNumber' => 700000000016]],
            ])),
            new Response(200, [], (string) json_encode(['GetParcelStatusErrors' => [], 'ParcelStatusList' => [
                ['StatusCode' => '51', 'StatusDate' => '/Date(1788681600000)/', 'StatusDescription' => 'Adatok rögzítve'],
            ]])),
        ]);

        $result = HuCarriers::gls()->createParcel(
            ParcelRequest::make()
                ->reference('ORD-1001')
                ->recipient(Address::make('Kovács Péter', '1117', 'Budapest', 'Infopark sétány 1.', 'HU', '+36301234567', 'peter@example.com'))
                ->weightGrams(1500)
                ->cod(19990, 'HUF')
                ->pickupPoint('1054-01')
        );

        $this->assertSame('700000000016', $result->trackingNumber);
        $this->assertTrue($result->hasLabel());
        $this->assertSame(CarrierStatus::LabelCreated, HuCarriers::gls()->track($result->trackingNumber)->status);

        $sent = json_decode((string) $this->requests[0]->getBody(), true);
        $this->assertIsArray($sent);
        $this->assertSame('Example Kft.', self::at($sent, 'ParcelList', 0, 'PickupAddress', 'Name'), 'The default sender comes from the config.');
    }

    public function test_the_mpl_token_lives_in_the_laravel_cache(): void
    {
        $label = ['trackingNumber' => 'PK1', 'label' => base64_encode("%PDF-1.4\n%%EOF")];
        $this->fakeHttp([
            new Response(200, [], (string) json_encode(['access_token' => 'laravel-token', 'expires_in' => 1799])),
            new Response(200, [], (string) json_encode([$label])),
            new Response(200, [], (string) json_encode([$label])),
        ]);

        HuCarriers::mpl()->getLabel('PK1');
        app(CarrierManager::class)->forgetDrivers();
        HuCarriers::mpl()->getLabel('PK1');

        $this->assertCount(3, $this->requests, 'One token request, two label requests.');
        $this->assertSame('Bearer laravel-token', $this->requests[2]->getHeaderLine('Authorization'));
    }
}
