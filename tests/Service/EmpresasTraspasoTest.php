<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Empresa;
use App\Exception\EmpresaDatosInvalidosException;
use App\Exception\EmpresaDeOtroSistemaException;
use App\Exception\EmpresaNoRegistradaException;
use App\Repository\EmpresaRepository;
use App\Service\ApiClientContext;
use App\Service\EmpresasService;
use App\Service\EmpresaTraspasoResponder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Un RUC que ya tiene dueño (p. ej. Tukifac) no se le quita en silencio: el ERP pregunta, pide el
 * traspaso y un administrador lo aprueba en el panel del facturador.
 */
class EmpresasTraspasoTest extends TestCase
{
    private Empresa $empresa;

    private function service(): EmpresasService
    {
        $this->empresa = (new Empresa())->setRuc('20610043098');
        $repo = $this->createMock(EmpresaRepository::class);
        $repo->method('findByRuc')->willReturnCallback(fn (string $r) => $r === '20610043098' ? $this->empresa : null);
        $repo->method('findPendingTransfers')->willReturnCallback(
            fn () => $this->empresa->getTransferRequestedBy() !== null ? [$this->empresa] : []
        );

        return new EmpresasService($repo, $this->createMock(EntityManagerInterface::class), sys_get_temp_dir());
    }

    private function responder(EmpresasService $svc, ?string $consumer): EmpresaTraspasoResponder
    {
        $stack = new RequestStack();
        $req = Request::create('/api/v1/fiscal/company-sync', 'POST');
        if ($consumer !== null) {
            $req->attributes->set(ApiClientContext::ATTR_CONSUMER, $consumer);
        }
        $stack->push($req);
        $ctx = new ApiClientContext($stack, $this->createMock(EmpresaRepository::class));

        return new EmpresaTraspasoResponder($svc, $ctx);
    }

    public function testOtroSistemaRecibeUnConflictoQueNombraAlDueno(): void
    {
        $svc = $this->service();
        try {
            $svc->assertOwnedBy('20610043098', 'zcontable');
            $this->fail('Debió avisar que el RUC es de otro sistema');
        } catch (EmpresaDeOtroSistemaException $e) {
            $this->assertSame('tukifac', $e->getCurrentConsumer());
            $res = $this->responder($svc, 'zcontable')->respond($e, false);
            $body = json_decode((string) $res->getContent(), true);

            $this->assertSame(409, $res->getStatusCode());
            $this->assertSame('ruc_assigned', $body['code']);
            $this->assertSame('tukifac', $body['current_consumer']);
            $this->assertFalse($body['transfer_requested']);
            $this->assertNull($this->empresa->getTransferRequestedBy(), 'Preguntar no debe anotar nada');
        }
    }

    public function testElErpPideElTraspasoYNoCambiaNadaHastaQueSeApruebe(): void
    {
        $svc = $this->service();
        $e = new EmpresaDeOtroSistemaException('20610043098', 'tukifac');
        $res = $this->responder($svc, 'zcontable')->respond($e, true);

        $this->assertTrue(json_decode((string) $res->getContent(), true)['transfer_requested']);
        $this->assertSame('zcontable', $this->empresa->getTransferRequestedBy());
        $this->assertSame('tukifac', $this->empresa->getConsumer());
        $this->assertCount(1, $svc->pendingTransfers());

        // Repetir la llamada sin pedir de nuevo sigue mostrando la solicitud pendiente.
        $again = $this->responder($svc, 'zcontable')->respond($e, false);
        $this->assertTrue(json_decode((string) $again->getContent(), true)['transfer_requested']);
    }

    public function testAprobarPasaLaEmpresaAlSistemaQueLaPidio(): void
    {
        $svc = $this->service();
        $svc->requestTransfer('20610043098', 'zcontable');

        $svc->approveTransfer('20610043098');

        $this->assertSame('zcontable', $this->empresa->getConsumer());
        $this->assertNull($this->empresa->getTransferRequestedBy());
        // Ahora puede operarla…
        $svc->assertOwnedBy('20610043098', 'zcontable');
        // …y Tukifac ya no.
        $this->expectException(EmpresaDeOtroSistemaException::class);
        $svc->assertOwnedBy('20610043098', 'tukifac');
    }

    public function testRechazarDejaLaEmpresaDondeEstaba(): void
    {
        $svc = $this->service();
        $svc->requestTransfer('20610043098', 'zcontable');

        $svc->rejectTransfer('20610043098');

        $this->assertSame('tukifac', $this->empresa->getConsumer());
        $this->assertNull($this->empresa->getTransferRequestedBy());
        $this->assertCount(0, $svc->pendingTransfers());
    }

    public function testNoSeApruebaLoQueNoSePidio(): void
    {
        $svc = $this->service();
        $this->expectException(EmpresaDatosInvalidosException::class);
        $svc->approveTransfer('20610043098');
    }

    public function testUnRucInexistenteNoSeTraspasa(): void
    {
        $svc = $this->service();
        $this->expectException(EmpresaNoRegistradaException::class);
        $svc->requestTransfer('20123456786', 'zcontable');
    }

    public function testPedirElPropioRucNoAnotaNada(): void
    {
        $svc = $this->service();
        $svc->requestTransfer('20610043098', 'tukifac');
        $this->assertNull($this->empresa->getTransferRequestedBy());
    }
}
