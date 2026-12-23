<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiClient;
use App\Repository\ApiClientRepository;
use App\Service\ApiConnectionService;
use PHPUnit\Framework\TestCase;

/**
 * Conectar un ERP con un código de enlace de un solo uso (sin copiar tokens a mano).
 */
class ApiConnectionServiceTest extends TestCase
{
    /** @var ApiClient[] */
    private array $store = [];

    private function service(): ApiConnectionService
    {
        $this->store = [];
        $repo = $this->createMock(ApiClientRepository::class);
        $repo->method('save')->willReturnCallback(function (ApiClient $c): void {
            $this->store[$c->getSlug()] = $c;
        });
        $repo->method('findBySlug')->willReturnCallback(fn (string $s) => $this->store[strtolower(trim($s))] ?? null);
        $repo->method('findByPairingCode')->willReturnCallback(function (string $code) {
            foreach ($this->store as $c) {
                $hash = ApiClient::hashPairingCode($code);
                $ref = new \ReflectionProperty(ApiClient::class, 'pairingHash');
                $ref->setAccessible(true);
                if ($ref->getValue($c) === $hash) {
                    return $c;
                }
            }

            return null;
        });

        return new ApiConnectionService($repo);
    }

    public function testElCodigoTieneFormatoLegible(): void
    {
        $code = ApiConnectionService::newPairingCode();
        $this->assertMatchesRegularExpression('/^[A-HJ-KM-NP-Z2-9]{4}(-[A-HJ-KM-NP-Z2-9]{4}){3}$/', $code);
        $this->assertNotSame($code, ApiConnectionService::newPairingCode());
    }

    public function testElCodigoSeNormalizaAlCanjear(): void
    {
        $this->assertSame('ABCD1234EFGH5678', ApiClient::normalizePairingCode(' abcd-1234 efgh-5678 '));
    }

    public function testUnaConexionNuevaNoTieneTokenUtilizableHastaCanjear(): void
    {
        $svc = $this->service();
        [$client, $code, $expires] = $svc->createClient('ZContable', 'ERP del estudio');

        $this->assertSame('zcontable', $client->getSlug());
        $this->assertTrue($client->isAwaitingPairing());
        $this->assertTrue($client->hasValidPairing());
        $this->assertGreaterThan(new \DateTimeImmutable('+14 minutes'), $expires);
        // Ningún token conocido coincide con el hash provisional.
        $this->assertNotSame($client->getTokenHash(), ApiClient::hashToken($code));
        $this->assertNotSame($client->getTokenHash(), ApiClient::hashToken(''));
    }

    public function testCanjearEntregaElTokenYSoloSirveUnaVez(): void
    {
        $svc = $this->service();
        [, $code] = $svc->createClient('zcontable', 'ERP');

        [$client, $token] = $svc->redeem($code);

        $this->assertStringStartsWith('fct_', $token);
        $this->assertSame(ApiClient::hashToken($token), $client->getTokenHash());
        $this->assertFalse($client->isAwaitingPairing());

        $this->expectException(\InvalidArgumentException::class);
        $svc->redeem($code);
    }

    public function testElCodigoVencidoNoSirve(): void
    {
        $svc = $this->service();
        [, $code] = $svc->createClient('zcontable', 'ERP');

        $this->expectException(\InvalidArgumentException::class);
        $svc->redeem($code, new \DateTimeImmutable('+16 minutes'));
    }

    public function testUnCodigoEquivocadoNoRevelaNada(): void
    {
        $svc = $this->service();
        $svc->createClient('zcontable', 'ERP');

        foreach (['', 'AAAA-AAAA-AAAA-AAAA', 'corto', '1234'] as $bad) {
            try {
                $svc->redeem($bad);
                $this->fail('Debió rechazar el código: ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('no es válido o ya venció', $e->getMessage());
            }
        }
    }

    public function testUnaConexionDesactivadaNoSeEnlaza(): void
    {
        $svc = $this->service();
        [$client, $code] = $svc->createClient('zcontable', 'ERP');
        $client->setEnabled(false);

        $this->expectException(\InvalidArgumentException::class);
        $svc->redeem($code);
    }

    public function testUnCodigoNuevoRenuevaElTokenAlCanjear(): void
    {
        $svc = $this->service();
        [, $code] = $svc->createClient('zcontable', 'ERP');
        [, $first] = $svc->redeem($code);

        [$client] = [$this->store['zcontable']];
        [$code2] = $svc->issueCode($client);
        [, $second] = $svc->redeem($code2);

        $this->assertNotSame($first, $second);
        $this->assertSame(ApiClient::hashToken($second), $this->store['zcontable']->getTokenHash());
    }

    public function testNoSePuedeCrearTukifacNiRepetirUnIdentificador(): void
    {
        $svc = $this->service();
        $svc->createClient('zcontable', 'ERP');

        foreach (['tukifac', 'zcontable', 'Mal Slug!'] as $slug) {
            try {
                $svc->createClient($slug, 'x');
                $this->fail('Debió rechazar: ' . $slug);
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
