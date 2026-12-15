<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Tests\Unit;

use AppForge\HuCarriers\CarrierManager;
use AppForge\HuCarriers\Gls\GlsAccount;
use AppForge\HuCarriers\Http\Transport;
use AppForge\HuCarriers\Packeta\PacketaClient;
use AppForge\HuCarriers\Support\Config;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class SecretRedactionTest extends TestCase
{
    private const SECRETS = [
        'gls-password-must-not-leak',
        'gls-second-password-must-not-leak',
        'mpl-client-secret-must-not-leak',
        'foxpost-password-must-not-leak',
        'foxpost-api-key-must-not-leak',
        'packeta-api-password-must-not-leak',
        'packeta-api-key-must-not-leak',
    ];

    private static function manager(): CarrierManager
    {
        return new CarrierManager([
            'default' => 'gls',
            'carriers' => [
                'gls' => [
                    'username' => 'shop@example.com',
                    'password' => 'gls-password-must-not-leak',
                    'client_number' => 100,
                    'accounts' => ['secondary' => ['username' => 'second@example.com', 'password' => 'gls-second-password-must-not-leak', 'client_number' => 200]],
                ],
                'mpl' => ['client_id' => 'mpl-client', 'client_secret' => 'mpl-client-secret-must-not-leak', 'accounting_code' => '12345678'],
                'foxpost' => ['username' => 'shop@example.com', 'password' => 'foxpost-password-must-not-leak', 'api_key' => 'foxpost-api-key-must-not-leak'],
                'packeta' => ['api_password' => 'packeta-api-password-must-not-leak', 'api_key' => 'packeta-api-key-must-not-leak', 'eshop' => 'example.com'],
            ],
        ]);
    }

    /**
     * @return list<object>
     */
    private static function subjects(): array
    {
        $manager = self::manager();
        $gls = $manager->gls();
        $gls->client();
        $mpl = $manager->mpl();
        $mpl->client();
        $packeta = $manager->packeta();
        $packeta->client();

        return [
            $manager,
            $gls,
            $manager->gls('secondary'),
            $gls->account(),
            $gls->config(),
            $mpl,
            $mpl->client(),
            $manager->foxpost(),
            $packeta,
            $packeta->client(),
        ];
    }

    public function test_dumps_and_json_never_contain_credentials(): void
    {
        foreach (self::subjects() as $subject) {
            ob_start();
            var_dump($subject);
            $output = (string) ob_get_clean();
            $output .= print_r($subject, true);
            $output .= var_export((array) $subject, true);
            $output .= (string) json_encode($subject);
            $output .= (string) json_encode((array) $subject);

            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $output, $subject::class.' leaked a credential');
            }
        }

        $this->assertStringContainsString('[redacted]', print_r(self::manager()->gls()->config(), true));
        $this->assertStringContainsString('shop@example.com', (string) json_encode(self::manager()->gls()));
    }

    public function test_symfony_var_dumper_never_sees_credentials(): void
    {
        if (! class_exists(VarCloner::class)) {
            $this->markTestSkipped('symfony/var-dumper is not installed');
        }

        $output = '';
        $dumper = new CliDumper(static function (string $line) use (&$output): void {
            $output .= $line."\n";
        });
        $dumper->setColors(false);
        $dumper->dump((new VarCloner)->cloneVar(self::subjects()));

        $this->assertStringContainsString('shop@example.com', $output);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    public function test_serialize_throws_logic_exception(): void
    {
        foreach (self::subjects() as $subject) {
            try {
                $serialized = serialize($subject);
                $this->fail($subject::class.' was serialized: '.$serialized);
            } catch (LogicException $exception) {
                foreach (self::SECRETS as $secret) {
                    $this->assertStringNotContainsString($secret, $exception->getMessage());
                }
            }
        }
    }

    public function test_credentials_still_reach_the_carrier(): void
    {
        $account = new GlsAccount('shop@example.com', 'gls-password-must-not-leak', 100);
        $this->assertSame(GlsAccount::hashPassword('gls-password-must-not-leak'), $account->passwordBytes());

        $config = new Config('foxpost', ['password' => 'foxpost-password-must-not-leak', 'username' => 'shop@example.com']);
        $this->assertSame('foxpost-password-must-not-leak', $config->require('password'));
        $this->assertSame(['password' => '[redacted]', 'username' => 'shop@example.com'], $config->redacted());

        $packeta = new PacketaClient(new Transport('packeta'), 'packeta-api-password-must-not-leak');
        $this->assertStringContainsString('<apiPassword>packeta-api-password-must-not-leak</apiPassword>', $packeta->requestXml('packetStatus', ['packetId' => '1']));
    }

    public function test_secret_holders_refuse_cloning(): void
    {
        $this->expectException(LogicException::class);
        $copy = clone new Config('gls', ['password' => 'gls-password-must-not-leak']);
        $this->fail('cloned '.$copy->carrier);
    }
}
