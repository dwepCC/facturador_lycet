<?php

declare(strict_types=1);

namespace App\Tests\Xml;

use App\Service\DespatchDateNormalizer;
use Greenter\Model\Despatch\Despatch;
use Greenter\Xml\Builder\DespatchBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Motivos de traslado (catálogo 20) de la guía remitente: el JSON que arma el backend (comprador,
 * tercero, documentos relacionados DAM/DS/MC, indicadores) llega intacto al XML de SUNAT.
 */
class DespatchMotivosXmlTest extends KernelTestCase
{
    private const NS = [
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'd' => 'urn:oasis:names:specification:ubl:schema:xsd:DespatchAdvice-2',
    ];

    /** @param array<string,mixed> $override */
    private function xml(array $override): \DOMXPath
    {
        self::bootKernel();
        $data = array_replace_recursive([
            'version' => '2022', 'tipoDoc' => '09', 'serie' => 'T001', 'correlativo' => '1',
            'fechaEmision' => '2026-12-20T10:00:00-05:00',
            'company' => ['ruc' => '20999999999', 'razonSocial' => 'EMISOR SAC', 'address' => ['ubigueo' => '150101', 'direccion' => 'AV 1']],
            'destinatario' => ['tipoDoc' => '6', 'numDoc' => '20555555555', 'rznSocial' => 'CLIENTE SAC'],
            'envio' => [
                'codTraslado' => '01', 'desTraslado' => 'Venta', 'modTraslado' => '01',
                'fecTraslado' => '2026-12-20T10:00:00-05:00', 'pesoTotal' => 5, 'undPesoTotal' => 'KGM', 'numBultos' => 1,
                'partida' => ['ubigueo' => '150101', 'codigoPais' => 'PE', 'direccion' => 'AV PARTIDA'],
                'llegada' => ['ubigueo' => '040101', 'codigoPais' => 'PE', 'direccion' => 'AV LLEGADA'],
                'transportista' => ['tipoDoc' => '6', 'numDoc' => '20123456789', 'rznSocial' => 'TRANSPORTES SAC'],
            ],
            'details' => [['codigo' => 'P1', 'descripcion' => 'CAJA', 'unidad' => 'NIU', 'cantidad' => 2]],
        ], $override);
        $data = DespatchDateNormalizer::normalize($data);
        /** @var \JMS\Serializer\SerializerInterface $ser */
        $ser = static::getContainer()->get('jms_serializer');
        $despatch = $ser->deserialize(json_encode($data), Despatch::class, 'json');
        $xml = (new DespatchBuilder(['cache' => false]))->build($despatch);
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $xp = new \DOMXPath($dom);
        foreach (self::NS as $p => $u) {
            $xp->registerNamespace($p, $u);
        }

        return $xp;
    }

    public function testVentaConEntregaATercerosLlevaBuyerCustomerParty(): void
    {
        $xp = $this->xml([
            'envio' => ['codTraslado' => '03', 'desTraslado' => 'Venta con entrega a terceros'],
            'comprador' => ['tipoDoc' => '6', 'numDoc' => '20777777777', 'rznSocial' => 'COMPRADOR SAC'],
        ]);
        $this->assertSame('03', $xp->evaluate('string(//cac:Shipment/cbc:HandlingCode)'));
        $this->assertSame('20777777777', $xp->evaluate('string(//cac:BuyerCustomerParty//cbc:ID)'));
        $this->assertSame('20555555555', $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:ID)'));
    }

    public function testImportacionLlevaDamSinEmisorYSinTercero(): void
    {
        $xp = $this->xml([
            'envio' => ['codTraslado' => '08', 'desTraslado' => 'Importación'],
            'addDocs' => [['tipo' => '50', 'tipoDesc' => 'Declaración Aduanera de Mercancías', 'nro' => '118-2026-10-123456']],
        ]);
        $this->assertSame('08', $xp->evaluate('string(//cac:Shipment/cbc:HandlingCode)'));
        $this->assertSame('118-2026-10-123456', $xp->evaluate('string(//cac:AdditionalDocumentReference/cbc:ID)'));
        $this->assertSame('50', $xp->evaluate('string(//cac:AdditionalDocumentReference/cbc:DocumentTypeCode)'));
        $this->assertSame(0, (int) $xp->evaluate('count(//cac:AdditionalDocumentReference/cac:IssuerParty)'));
        $this->assertSame(0, (int) $xp->evaluate('count(//cac:SellerSupplierParty)'));
    }

    public function testExportacionConIndicadorTotalDamYDestinatarioExtranjero(): void
    {
        $xp = $this->xml([
            'destinatario' => ['tipoDoc' => '0', 'numDoc' => 'US-998877', 'rznSocial' => 'ACME INC'],
            'envio' => ['codTraslado' => '09', 'desTraslado' => 'Exportación', 'indicadores' => ['SUNAT_Envio_IndicadorTrasladoTotalDAMoDS']],
            'addDocs' => [['tipo' => '52', 'tipoDesc' => 'Declaración Simplificada', 'nro' => '118-2026-10-654321']],
        ]);
        $this->assertSame('09', $xp->evaluate('string(//cac:Shipment/cbc:HandlingCode)'));
        $this->assertSame('0', $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:ID/@schemeID)'));
        $this->assertSame('SUNAT_Envio_IndicadorTrasladoTotalDAMoDS', $xp->evaluate('string(//cac:Shipment/cbc:SpecialInstructions)'));
        $this->assertSame('52', $xp->evaluate('string(//cac:AdditionalDocumentReference/cbc:DocumentTypeCode)'));
    }

    public function testRecojoDeBienesTransformadosLlevaProveedorComoTercero(): void
    {
        $xp = $this->xml([
            'destinatario' => ['numDoc' => '20999999999', 'rznSocial' => 'EMISOR SAC'],
            'tercero' => ['tipoDoc' => '6', 'numDoc' => '20444444444', 'rznSocial' => 'TALLER SAC'],
            'envio' => ['codTraslado' => '07', 'desTraslado' => 'Recojo de bienes transformados'],
        ]);
        $this->assertSame('07', $xp->evaluate('string(//cac:Shipment/cbc:HandlingCode)'));
        $this->assertSame('20444444444', $xp->evaluate('string(//cac:SellerSupplierParty//cbc:ID)'));
        $this->assertSame('20999999999', $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:ID)'));
    }

    public function testManifiestoDeCargaEnZonaPrimaria(): void
    {
        $xp = $this->xml([
            'envio' => ['codTraslado' => '19', 'desTraslado' => 'Traslado a zona primaria'],
            'addDocs' => [['tipo' => '80', 'tipoDesc' => 'Manifiesto de Carga', 'nro' => '118-2026-123456']],
        ]);
        $this->assertSame('19', $xp->evaluate('string(//cac:Shipment/cbc:HandlingCode)'));
        $this->assertSame('80', $xp->evaluate('string(//cac:AdditionalDocumentReference/cbc:DocumentTypeCode)'));
    }
}
