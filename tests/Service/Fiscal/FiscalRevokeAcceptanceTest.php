<?php

declare(strict_types=1);

namespace App\Tests\Service\Fiscal;

use App\Entity\FiscalDocument;
use App\Repository\EmpresaRepository;
use App\Service\Fiscal\FiscalCdrRecoveryService;
use App\Service\Fiscal\FiscalQueueService;
use App\Service\Fiscal\FiscalStorageService;
use App\Service\Fiscal\FiscalWebhookService;
use App\Service\Fiscal\Provider\PseAuthBuilder;
use App\Service\SeeApiFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Revocar una aceptación falsa (CDR de otro comprobante): el documento queda rechazado, sin CDR, con razón registrada, y el
 * ERP se entera con la marca `acceptance_revoked` — sin ella el ERP conserva lo aceptado ante un 1033.
 */
class FiscalRevokeAcceptanceTest extends TestCase
{
    private function service(FiscalWebhookService $webhook): FiscalCdrRecoveryService
    {
        return new FiscalCdrRecoveryService(
            $this->createMock(EmpresaRepository::class),
            $this->createMock(FiscalStorageService::class),
            $webhook,
            $this->createMock(FiscalQueueService::class),
            $this->createMock(PseAuthBuilder::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(SeeApiFactory::class)
        );
    }

    private function observedDoc(): FiscalDocument
    {
        $d = new FiscalDocument();
        $d->setDocumentType('03')->setSeries('B001')->setNumber('3')->setStatus(FiscalDocument::STATUS_OBSERVED);
        $d->setSunatCode('0')->setSunatMessage('La Boleta numero B001-00000003, ha sido aceptada')
            ->setCdrUrl('http://x/03-B001-3-cdr.zip')->setAcceptedAt(new \DateTimeImmutable('2026-12-05'));
        $d->setSnapshotJson('{}');
        $d->setDocumentUuid('uuid-b001-3')->setTenantId(929)->setTenantSlug('cruzgonzalesmar')->setSaleId(21);

        return $d;
    }

    public function testRevocaYAvisaAlErp(): void
    {
        $webhook = $this->createMock(FiscalWebhookService::class);
        $webhook->expects(self::once())->method('notifyStatus');
        $doc = $this->observedDoc();

        $r = $this->service($webhook)->revokeAcceptance($doc, 'CDR de 2024, otro comprobante', 'admin');

        $this->assertTrue($r['ok']);
        $this->assertSame(FiscalDocument::STATUS_REJECTED, $doc->getStatus());
        $this->assertSame('1033', $doc->getSunatCode());
        $this->assertNull($doc->getCdrUrl());
        $this->assertNull($doc->getAcceptedAt());
        $this->assertFalse($doc->isRetryable());
        $this->assertSame(FiscalDocument::TENANT_SYNC_SYNCED, $doc->getTenantSyncState());
        $this->assertStringStartsWith(FiscalCdrRecoveryService::REVOKED_MARK, (string) $doc->getTenantSyncReason());
        $this->assertStringContainsString('CDR de 2024', (string) $doc->getSunatMessage());
    }

    public function testNoRevocaSiNoEstaAceptadoNiSinRazon(): void
    {
        $webhook = $this->createMock(FiscalWebhookService::class);
        $webhook->expects(self::never())->method('notifyStatus');
        $svc = $this->service($webhook);

        $rejected = $this->observedDoc()->setStatus(FiscalDocument::STATUS_REJECTED);
        $this->assertFalse($svc->revokeAcceptance($rejected, 'una razón suficientemente larga')['ok']);

        $doc = $this->observedDoc();
        $this->assertFalse($svc->revokeAcceptance($doc, 'corta')['ok']);
        $this->assertSame(FiscalDocument::STATUS_OBSERVED, $doc->getStatus(), 'sin razón válida no cambia nada');
    }

    public function testElPayloadDelWebhookLlevaLaMarcaSoloSiSeRevoco(): void
    {
        $webhook = new FiscalWebhookService('http://erp.test/x', 'k', $this->createMock(LoggerInterface::class), $this->createMock(EntityManagerInterface::class));

        $plain = $this->observedDoc();
        $this->assertArrayNotHasKey('acceptance_revoked', $webhook->buildPayload($plain));

        $revoked = $this->observedDoc();
        $revoked->setTenantSyncReason(FiscalCdrRecoveryService::REVOKED_MARK . 'CDR de 2024, otro comprobante');
        $payload = $webhook->buildPayload($revoked);
        $this->assertTrue($payload['acceptance_revoked']);
        $this->assertSame('CDR de 2024, otro comprobante', $payload['revoke_reason']);
    }
}
