<?php

declare(strict_types=1);

namespace App\Tests\Service\Fiscal\Provider;

use App\Entity\Empresa;
use App\Entity\FiscalDocument;
use App\Service\Fiscal\Provider\SunatDirectProvider;
use App\Service\SeeFactory;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\Invoice;
use Greenter\See;
use PHPUnit\Framework\TestCase;

/**
 * El hash (DigestValue del XML firmado) debe estar guardado ANTES de hablar con SUNAT: si SUNAT no
 * responde, quien consume el facturador igual puede imprimir su representación.
 */
class SunatDirectProviderPreSignTest extends TestCase
{
    private const SIGNED = '<?xml version="1.0"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"'
        . ' xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2">'
        . '<ext:UBLExtensions><ext:UBLExtension><ext:ExtensionContent>'
        . '<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:SignedInfo><ds:Reference URI="">'
        . '<ds:DigestValue>HASHDEPRUEBA=</ds:DigestValue></ds:Reference></ds:SignedInfo></ds:Signature>'
        . '</ext:ExtensionContent></ext:UBLExtension></ext:UBLExtensions></Invoice>';

    private function provider(See $see): SunatDirectProvider
    {
        $seeFactory = $this->createMock(SeeFactory::class);
        $seeFactory->method('build')->willReturn($see);

        return new SunatDirectProvider($seeFactory, sys_get_temp_dir());
    }

    private function invoice(): Invoice
    {
        return (new Invoice())->setCompany((new Company())->setRuc('20123456789'));
    }

    public function testHashIsDeliveredBeforeSunatIsContacted(): void
    {
        $order = [];
        $see = $this->createMock(See::class);
        $see->method('getXmlSigned')->willReturnCallback(static function () use (&$order) {
            $order[] = 'sign';

            return self::SIGNED;
        });
        $see->method('send')->willReturnCallback(static function () use (&$order) {
            $order[] = 'send';
            throw new \RuntimeException('SUNAT caído');
        });

        $provider = $this->provider($see);
        $got = null;
        $provider->setOnSigned(static function (string $xml, string $hash) use (&$got, &$order): void {
            $order[] = 'hook';
            $got = [$xml, $hash];
        });

        try {
            $provider->emit(new FiscalDocument(), new Empresa(), Invoice::class, $this->invoice());
            $this->fail('el envío debía fallar');
        } catch (\RuntimeException $e) {
            $this->assertSame('SUNAT caído', $e->getMessage());
        }

        $this->assertSame(['sign', 'hook', 'send'], $order);
        $this->assertSame(self::SIGNED, $got[0]);
        $this->assertSame('HASHDEPRUEBA=', $got[1]);
    }

    public function testAFailingHookNeverBlocksTheSend(): void
    {
        $see = $this->createMock(See::class);
        $see->method('getXmlSigned')->willReturn(self::SIGNED);
        $see->expects($this->once())->method('send')->willThrowException(new \RuntimeException('llegó el envío'));

        $provider = $this->provider($see);
        $provider->setOnSigned(static function (): void {
            throw new \LogicException('falla al guardar');
        });

        $this->expectExceptionMessage('llegó el envío');
        $provider->emit(new FiscalDocument(), new Empresa(), Invoice::class, $this->invoice());
    }

    public function testWithoutHookNothingChanges(): void
    {
        $see = $this->createMock(See::class);
        $see->expects($this->never())->method('getXmlSigned');
        $see->method('send')->willThrowException(new \RuntimeException('x'));

        $this->expectException(\RuntimeException::class);
        $this->provider($see)->emit(new FiscalDocument(), new Empresa(), Invoice::class, $this->invoice());
    }
}
