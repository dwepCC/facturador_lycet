<?php

declare(strict_types=1);

namespace App\Tests\Service\Fiscal;

use App\Entity\FiscalDocument;
use App\Service\Fiscal\CdrOwnership;
use PHPUnit\Framework\TestCase;

/**
 * Un CDR traído por consulta manual debe ser del comprobante: SUNAT lo busca por serie y número, sin fecha ni monto, y
 * puede devolver el de un comprobante antiguo con el mismo número (caso RUC 10758764945, B001-2..6 de 2024).
 */
class CdrOwnershipTest extends TestCase
{
    private function doc(string $series, string $number, ?string $issue = '2026-12-07T12:00:00-05:00'): FiscalDocument
    {
        $d = new FiscalDocument();
        $d->setDocumentType('03')->setSeries($series)->setNumber($number);
        $d->setSnapshotJson(json_encode($issue === null ? [] : ['fechaEmision' => $issue]));

        return $d;
    }

    private function cdrZip(string $reference, string $responseDate): string
    {
        $xml = '<?xml version="1.0"?><ar:ApplicationResponse xmlns:ar="x" xmlns:cbc="y" xmlns:cac="z">'
            . '<cbc:ID>1</cbc:ID><cbc:ResponseDate>' . $responseDate . '</cbc:ResponseDate><cbc:ResponseTime>19:35:05</cbc:ResponseTime>'
            . '<cac:DocumentResponse><cac:Response><cbc:ReferenceID>' . $reference . '</cbc:ReferenceID>'
            . '<cbc:ResponseCode>0</cbc:ResponseCode></cac:Response></cac:DocumentResponse></ar:ApplicationResponse>';
        $tmp = tempnam(sys_get_temp_dir(), 'cdrt');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('R-10758764945-03-' . $reference . '.xml', $xml);
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    public function testCdrDeOtroAnoSeRechaza(): void
    {
        $reason = CdrOwnership::mismatch($this->doc('B001', '5'), $this->cdrZip('B001-00000005', '2024-11-14'));
        $this->assertNotNull($reason);
        $this->assertStringContainsString('2024-11-14', $reason);
        $this->assertStringContainsString('2026-12-07', $reason);
    }

    public function testCdrDelMismoDiaOPosteriorEsValido(): void
    {
        $this->assertNull(CdrOwnership::mismatch($this->doc('B001', '5'), $this->cdrZip('B001-00000005', '2026-12-07')));
        // Enviado días después de emitir: SUNAT responde con la fecha de recepción.
        $this->assertNull(CdrOwnership::mismatch($this->doc('B001', '5'), $this->cdrZip('B001-00000005', '2026-12-10')));
    }

    public function testReferenciaDeOtroComprobanteSeRechaza(): void
    {
        $this->assertNotNull(CdrOwnership::mismatch($this->doc('B001', '5'), $this->cdrZip('B001-00000006', '2026-12-07')));
        $this->assertNotNull(CdrOwnership::mismatch($this->doc('B002', '5'), $this->cdrZip('B001-00000005', '2026-12-07')));
    }

    public function testNumeroSinCerosYConCerosCoinciden(): void
    {
        $this->assertNull(CdrOwnership::mismatch($this->doc('B002', '1'), $this->cdrZip('B002-1', '2026-12-14')));
        $this->assertNull(CdrOwnership::mismatch($this->doc('b002', '00000001'), $this->cdrZip('B002-1', '2026-12-14')));
    }

    /** Caso real: SUNAT devuelve la referencia como RUC-TIPO-SERIE-NUMERO. */
    public function testReferenciaConRucYTipoDelMismoComprobanteEsValida(): void
    {
        $doc = $this->doc('B001', '784');
        $doc->setSnapshotJson(json_encode(['fechaEmision' => '2026-12-29T19:15:10-05:00', 'company' => ['ruc' => '10999999991']]));

        $this->assertNull(CdrOwnership::mismatch($doc, $this->cdrZip('10999999991-03-B001-784', '2026-12-29')));
    }

    public function testReferenciaConRucYTipoSigueRechazandoOtroComprobante(): void
    {
        $doc = $this->doc('B001', '784');
        $doc->setSnapshotJson(json_encode(['fechaEmision' => '2026-12-29T19:15:10-05:00', 'company' => ['ruc' => '10999999991']]));

        foreach (['20000000001-03-B001-784', '10999999991-01-B001-784', '10999999991-03-B002-784', '10999999991-03-B001-785'] as $ref) {
            $this->assertNotNull(CdrOwnership::mismatch($doc, $this->cdrZip($ref, '2026-12-29')), $ref);
        }
        // La protección por fecha sigue valiendo con el formato largo.
        $this->assertNotNull(CdrOwnership::mismatch($doc, $this->cdrZip('10999999991-03-B001-784', '2024-11-14')));
    }

    public function testSinFechaDeEmisionNoSePuedeValidarYPasa(): void
    {
        $this->assertNull(CdrOwnership::mismatch($this->doc('B001', '5', null), $this->cdrZip('B001-00000005', '2024-11-14')));
    }

    public function testZipIlegibleNoInventaUnRechazo(): void
    {
        $this->assertNull(CdrOwnership::mismatch($this->doc('B001', '5'), 'no es un zip'));
    }

    public function testInspectDaLasFechasYElResultadoParaMostrarEnPantalla(): void
    {
        $ok = CdrOwnership::inspect($this->doc('B002', '1', '2026-12-14T12:00:00-05:00'), $this->cdrZip('B002-1', '2026-12-14'));
        $this->assertSame('coincide', $ok['result']);
        $this->assertSame('2026-12-14', $ok['response_date']);
        $this->assertSame('2026-12-14', $ok['issue_date']);
        $this->assertSame('B002-1', $ok['reference']);

        $bad = CdrOwnership::inspect($this->doc('B001', '5'), $this->cdrZip('B001-00000005', '2024-11-14'));
        $this->assertSame('no_coincide', $bad['result']);
        $this->assertNotNull($bad['reason']);

        $noDate = CdrOwnership::inspect($this->doc('B001', '5', null), $this->cdrZip('B001-00000005', '2024-11-14'));
        $this->assertSame('no_validable', $noDate['result']);

        $this->assertNull(CdrOwnership::inspect($this->doc('B001', '5'), 'no es un zip'));
    }
}
