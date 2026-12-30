<?php

declare(strict_types=1);

namespace App\Tests\Service\Fiscal;

use App\Entity\Empresa;
use App\Entity\FiscalDocument;
use App\Repository\EmpresaRepository;
use App\Service\Fiscal\FiscalCdrRecoveryService;
use App\Service\Fiscal\FiscalQueueService;
use App\Service\Fiscal\FiscalStorageService;
use App\Service\Fiscal\FiscalWebhookService;
use App\Service\Fiscal\Provider\PseAuthBuilder;
use App\Service\Fiscal\Provider\SunatValidityClassifier;
use App\Service\SeeApiFactory;
use Doctrine\ORM\EntityManagerInterface;
use Greenter\Api;
use Greenter\Model\Response\Error;
use Greenter\Model\Response\StatusResult;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Fase 5 (sección 14, reglas 2-4 del plan): un veredicto sin CDR real (isSuccess, texto
 * "aceptado", etc.) ya NO cambia `status` automáticamente en recover() — solo se persiste para
 * que una persona decida con la acción explícita acceptWithoutCdr().
 */
class FiscalCdrRecoveryServiceTest extends TestCase
{
    private function makeService(): FiscalCdrRecoveryService
    {
        return new FiscalCdrRecoveryService(
            $this->createMock(EmpresaRepository::class),
            $this->createMock(FiscalStorageService::class),
            $this->createMock(FiscalWebhookService::class),
            $this->createMock(FiscalQueueService::class),
            $this->createMock(PseAuthBuilder::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(SeeApiFactory::class)
        );
    }

    /** Servicio con empresa SUNAT directo en producción y un API GRE simulado que responde $status. */
    private function makeGuideService(?StatusResult $status): FiscalCdrRecoveryService
    {
        $empresa = new Empresa();
        $empresa->setRuc('20546402933');
        $empresa->setAmbiente('produccion');
        $empresa->setSendMode('sunat_direct');
        $repo = $this->createMock(EmpresaRepository::class);
        $repo->method('find')->willReturn($empresa);

        $factory = $this->createMock(SeeApiFactory::class);
        if ($status === null) {
            $factory->expects(self::never())->method('build');
        } else {
            $api = $this->createMock(Api::class);
            $api->expects(self::once())->method('getStatus')->with('TICKET-1')->willReturn($status);
            $factory->expects(self::once())->method('build')->with('20546402933')->willReturn($api);
        }
        $em = $this->createMock(EntityManagerInterface::class);

        return new FiscalCdrRecoveryService(
            $repo,
            $this->createMock(FiscalStorageService::class),
            $this->createMock(FiscalWebhookService::class),
            $this->createMock(FiscalQueueService::class),
            $this->createMock(PseAuthBuilder::class),
            $em,
            $this->createMock(LoggerInterface::class),
            $factory
        );
    }

    private function makeGuide(?string $ticket): FiscalDocument
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('99999999-9999-9999-9999-999999999999');
        $doc->setDocumentType('09');
        $doc->setSeries('T001');
        $doc->setNumber('342');
        $doc->setStatus(FiscalDocument::STATUS_REJECTED);
        $doc->setSnapshotJson((string) json_encode(['document' => ['company' => ['ruc' => '20546402933']]]));
        if ($ticket !== null) {
            $doc->setTicket($ticket);
        }

        return $doc;
    }

    /** Caso real: CDR con ReferenceID «RUC-TIPO-SERIE-NUMERO», por todo el flujo de recover(). */
    public function testRecoverAppliesCdrWhoseReferenceIncludesRucAndType(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ar:ApplicationResponse xmlns:ar="urn:oasis:names:specification:ubl:schema:xsd:ApplicationResponse-2"'
            . ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"'
            . ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
            . '<cbc:ID>1</cbc:ID><cbc:ResponseDate>2026-12-29</cbc:ResponseDate>'
            . '<cac:DocumentResponse><cac:Response><cbc:ReferenceID>10999999991-03-B001-784</cbc:ReferenceID>'
            . '<cbc:ResponseCode>0</cbc:ResponseCode><cbc:Description>La Boleta ha sido aceptada</cbc:Description>'
            . '</cac:Response></cac:DocumentResponse></ar:ApplicationResponse>';

        $empresa = new Empresa();
        $empresa->setRuc('10999999991');
        $empresa->setAmbiente('produccion');
        $empresa->setSendMode('pse');
        $empresa->setProvider('validapse');
        $empresa->setPseBaseUrl('https://pse.invalid');
        $repo = $this->createMock(EmpresaRepository::class);
        $repo->method('find')->willReturn($empresa);
        $auth = $this->createMock(PseAuthBuilder::class);
        $auth->method('buildHeaders')->willReturn([]);
        $empresa->setConnectionType('custom');
        $storage = $this->createMock(FiscalStorageService::class);
        $storage->expects(self::once())->method('storeCdr')->willReturn('cdr.zip');

        $service = new class(
            $repo,
            $storage,
            $this->createMock(FiscalWebhookService::class),
            $this->createMock(FiscalQueueService::class),
            $auth,
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(SeeApiFactory::class)
        ) extends FiscalCdrRecoveryService {
            public string $body = '';

            protected function pseHttpGet(string $endpoint, array $headers): array
            {
                return [200, $this->body];
            }
        };
        $service->body = (string) json_encode(['isSuccess' => true, 'cdr' => base64_encode($xml)]);

        $doc = new FiscalDocument();
        $doc->setDocumentUuid('77777777-7777-7777-7777-777777777777');
        $doc->setTenantSlug('tenant-demo');
        $doc->setDocumentType('03')->setSeries('B001')->setNumber('784');
        $doc->setStatus(FiscalDocument::STATUS_REJECTED);
        $doc->setSnapshotJson((string) json_encode(['fechaEmision' => '2026-12-29T19:15:10-05:00', 'company' => ['ruc' => '10999999991']]));

        $res = $service->recover($doc);

        self::assertTrue($res['accepted'], $res['message']);
        self::assertSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
        self::assertSame('0', $doc->getSunatCode());
        self::assertSame('cdr.zip', $doc->getCdrUrl());
        self::assertSame(FiscalDocument::TENANT_SYNC_PENDING, $doc->getTenantSyncState());
    }

    public function testGuideIsConsultedByTicketThroughGreApiNotTheInvoiceSoapService(): void
    {
        $error = new Error();
        $error->setCode('1033');
        $error->setMessage('El comprobante fue registrado previamente con otros datos');
        $status = new StatusResult();
        $status->setSuccess(false);
        $status->setError($error);

        $doc = $this->makeGuide('TICKET-1');
        $res = $this->makeGuideService($status)->recover($doc);

        self::assertFalse($res['applied'], 'una consulta sin CDR no cambia el estado');
        self::assertSame(FiscalDocument::STATUS_REJECTED, $doc->getStatus());
        self::assertStringContainsString('SUNAT GRE API', $res['detail']);
        self::assertStringContainsString('1033', $res['message']);
        self::assertStringNotContainsString('NO existe', $res['message'], 'nunca el veredicto "no existe" del servicio de facturas');
        $saved = json_decode((string) $doc->getPseResponseJson(), true);
        self::assertSame('sunat_gre', $saved['last_consult']['via']);
        self::assertSame(SunatValidityClassifier::UNKNOWN, $saved['last_consult']['verdict']);
    }

    public function testGuideCanBeAcceptedByUserDecisionEvenWhenSunatTicketSays1033(): void
    {
        $doc = $this->makeGuide('TICKET-1');
        $doc->setSunatCode('1033');
        $doc->setSunatMessage('El comprobante fue registrado previamente con otros datos');
        $doc->setRejectedAt(new \DateTimeImmutable());

        $res = $this->makeGuideService(null)->acceptWithoutCdr($doc, 'Verificada en el portal SUNAT, el CDR no esta disponible');

        self::assertTrue($res['ok']);
        self::assertSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
        self::assertNull($doc->getSunatCode(), 'no se fabrica un codigo de aceptacion');
        self::assertNull($doc->getRejectedAt());
        self::assertNull($doc->getCdrUrl(), 'sigue sin CDR');
        self::assertSame(FiscalDocument::TENANT_SYNC_PENDING, $doc->getTenantSyncState(), 'el tenant se decide aparte (Si/No)');
        self::assertStringContainsString('Verificada en el portal SUNAT', (string) $doc->getSunatMessage());
    }

    public function testManualAcceptRequiresAReasonOfEnoughLength(): void
    {
        $doc = $this->makeGuide('TICKET-1');
        $res = $this->makeGuideService(null)->acceptWithoutCdr($doc, 'corto');

        self::assertFalse($res['ok']);
        self::assertSame(FiscalDocument::STATUS_REJECTED, $doc->getStatus());
    }

    public function testManualAcceptIsOnlyForGuidesNotInvoices(): void
    {
        $doc = $this->makeGuide('TICKET-1');
        $doc->setDocumentType('01');
        $res = $this->makeGuideService(null)->acceptWithoutCdr($doc, 'Motivo suficientemente largo');

        self::assertFalse($res['ok']);
        self::assertSame(FiscalDocument::STATUS_REJECTED, $doc->getStatus());
    }

    public function testManualAcceptDoesNotTouchAlreadyDefinitiveGuide(): void
    {
        $doc = $this->makeGuide('TICKET-1');
        $doc->setStatus(FiscalDocument::STATUS_ACCEPTED);
        $res = $this->makeGuideService(null)->acceptWithoutCdr($doc, 'Motivo suficientemente largo');

        self::assertFalse($res['ok']);
    }

    public function testGuideWithoutTicketExplainsAndDoesNotCallSunat(): void
    {
        $doc = $this->makeGuide(null);
        $res = $this->makeGuideService(null)->recover($doc);

        self::assertFalse($res['applied']);
        self::assertStringContainsString('ticket', strtolower($res['message']));
    }

    public function testGuideInProcessIsReportedAsInProcess(): void
    {
        $error = new Error();
        $error->setCode('98');
        $error->setMessage('En proceso');
        $status = new StatusResult();
        $status->setSuccess(false);
        $status->setError($error);

        $doc = $this->makeGuide('TICKET-1');
        $res = $this->makeGuideService($status)->recover($doc);

        self::assertStringContainsString('EN PROCESO', $res['message']);
    }

    private function invokePrivate(object $service, string $method, array $args)
    {
        $ref = new ReflectionMethod(FiscalCdrRecoveryService::class, $method);
        $ref->setAccessible(true);

        return $ref->invoke($service, ...$args);
    }

    public function testPersistConsultDetailNeverChangesStatusOrSunatCode(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('88888888-8888-8888-8888-888888888888');
        $doc->setStatus(FiscalDocument::STATUS_SENT);
        $doc->setSunatCode(null);

        $service = $this->makeService();
        $this->invokePrivate($service, 'persistConsultDetail', [
            $doc,
            'pse',
            ['provider_detail' => 'PSE · HTTP 200 · isSuccess=true', 'raw_response' => ['isSuccess' => true, 'estado' => 200]],
            SunatValidityClassifier::ACCEPTED,
            '200',
            'El comprobante existe y esta aceptado',
        ]);

        // Regla 2-4: persistir la respuesta cruda de una consulta NUNCA debe tocar status,
        // sunat_code ni acceptedAt — eso solo lo hace un CDR real o la decisión manual.
        self::assertSame(FiscalDocument::STATUS_SENT, $doc->getStatus(), 'persistir la consulta no debe cambiar el status');
        self::assertNull($doc->getSunatCode(), 'persistir la consulta no debe fabricar sunat_code');
        self::assertNull($doc->getAcceptedAt());
    }

    public function testPersistConsultDetailAndReadLastConsultRoundTrip(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('99999999-9999-9999-9999-999999999999');

        $service = $this->makeService();
        $this->invokePrivate($service, 'persistConsultDetail', [
            $doc, 'pse',
            ['provider_detail' => 'detalle crudo', 'raw_response' => ['estado' => 200]],
            SunatValidityClassifier::ACCEPTED, '200', 'mensaje real',
        ]);

        $lastConsult = $this->invokePrivate($service, 'readLastConsult', [$doc]);

        self::assertIsArray($lastConsult);
        self::assertSame('pse', $lastConsult['via']);
        self::assertSame(SunatValidityClassifier::ACCEPTED, $lastConsult['verdict']);
        self::assertSame('200', $lastConsult['status_code']);
        self::assertSame(['estado' => 200], $lastConsult['raw_response'], 'la respuesta cruda debe quedar persistida, no solo el texto formateado');
    }

    public function testReadLastConsultReturnsNullWhenNothingPersistedYet(): void
    {
        $doc = new FiscalDocument();
        self::assertNull($this->invokePrivate($this->makeService(), 'readLastConsult', [$doc]));
    }

    public function testApplyValidWithoutCdrNeverFabricatesSunatCodeZero(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa');

        $result = $this->invokePrivate($this->makeService(), 'applyValidWithoutCdr', [$doc, '200', 'El comprobante existe y esta aceptado']);

        self::assertSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
        self::assertSame('200', $doc->getSunatCode(), 'debe conservar el status_code real de la consulta, no inventar 0');
        self::assertNotSame('0', $doc->getSunatCode());
        self::assertStringContainsString('manualmente', (string) $doc->getSunatMessage());
        self::assertTrue($result['accepted']);
    }

    public function testApplyValidWithoutCdrWithNullStatusCodeStaysNullNeverZero(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb');

        $this->invokePrivate($this->makeService(), 'applyValidWithoutCdr', [$doc, null, '']);

        self::assertNull($doc->getSunatCode());
    }

    public function testAcceptWithoutCdrFailsWithoutPriorConsult(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('cccccccc-cccc-cccc-cccc-cccccccccccc');

        $result = $this->makeService()->acceptWithoutCdr($doc);

        self::assertFalse($result['ok']);
        self::assertNotSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
    }

    public function testAcceptWithoutCdrFailsWhenLastConsultWasNotAccepted(): void
    {
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('dddddddd-dddd-dddd-dddd-dddddddddddd');

        $service = $this->makeService();
        $this->invokePrivate($service, 'persistConsultDetail', [
            $doc, 'pse', ['provider_detail' => 'x'], SunatValidityClassifier::NOT_FOUND, null, 'no existe',
        ]);

        $result = $service->acceptWithoutCdr($doc);

        self::assertFalse($result['ok']);
        self::assertNotSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
    }

    public function testAcceptWithoutCdrSucceedsAfterAcceptedVerdictPersisted(): void
    {
        // El flujo real: una consulta persiste verdict=ACCEPTED sin CDR (persistConsultDetail,
        // nunca cambia status por sí sola) — LUEGO, como acción separada, acceptWithoutCdr()
        // sí puede aplicar la aceptación, exactamente el diseño de separar consulta y decisión.
        $doc = new FiscalDocument();
        $doc->setDocumentUuid('eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee');

        $service = $this->makeService();
        $this->invokePrivate($service, 'persistConsultDetail', [
            $doc, 'sunat', ['provider_detail' => 'SUNAT dice aceptado'], SunatValidityClassifier::ACCEPTED, '0001', 'El comprobante existe y esta aceptado',
        ]);
        self::assertNotSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus(), 'la consulta sola todavía no debe haber aceptado nada');

        $result = $service->acceptWithoutCdr($doc);

        self::assertTrue($result['ok']);
        self::assertSame(FiscalDocument::STATUS_ACCEPTED, $doc->getStatus());
        self::assertSame('0001', $doc->getSunatCode());
    }
}
