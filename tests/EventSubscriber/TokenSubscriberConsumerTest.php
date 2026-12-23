<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\ApiClient;
use App\Entity\FiscalDocument;
use App\EventSubscriber\TokenSubscriber;
use App\Repository\ApiClientRepository;
use App\Repository\FiscalDocumentRepository;
use App\Service\ApiClientContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Security;

/**
 * Varios sistemas sobre el mismo facturador: cada uno entra con su token y solo opera lo suyo.
 */
class TokenSubscriberConsumerTest extends TestCase
{
    private const ERP_TOKEN = 'fct_token-del-erp';

    private function client(): ApiClient
    {
        $c = new ApiClient('zcontable', 'ERP del estudio', ApiClient::hashToken(self::ERP_TOKEN));
        $ref = new \ReflectionProperty(ApiClient::class, 'id');
        $ref->setAccessible(true);
        $ref->setValue($c, 7);

        return $c;
    }

    private function subscriber(?FiscalDocument $doc = null): TokenSubscriber
    {
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturn(false);

        $clients = $this->createMock(ApiClientRepository::class);
        $erp = $this->client();
        $clients->method('findEnabledByToken')->willReturnCallback(
            static fn (string $t) => $t === self::ERP_TOKEN ? $erp : null
        );

        $docs = $this->createMock(FiscalDocumentRepository::class);
        $docs->method('findOneBy')->willReturn($doc);

        return new TokenSubscriber('token-de-tukifac', $security, $clients, $docs);
    }

    private function dispatch(TokenSubscriber $sub, string $method, string $uri, array $attrs = []): Request
    {
        $request = Request::create($uri, $method);
        foreach ($attrs as $k => $v) {
            $request->attributes->set($k, $v);
        }
        $sub->onKernelRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    public function testTukifacTokenKeepsWorkingAndIsMarkedAsTukifac(): void
    {
        $req = $this->dispatch($this->subscriber(), 'POST', '/api/v1/invoice/send?token=token-de-tukifac');
        $this->assertSame('tukifac', $req->attributes->get(ApiClientContext::ATTR_CONSUMER));
        $this->assertNull($req->attributes->get(ApiClientContext::ATTR_CLIENT));
    }

    public function testErpTokenIsIdentifiedAsItsOwnSystem(): void
    {
        $req = $this->dispatch($this->subscriber(), 'POST', '/api/v1/fiscal/emit?token=' . self::ERP_TOKEN);
        $this->assertSame('zcontable', $req->attributes->get(ApiClientContext::ATTR_CONSUMER));
        $this->assertInstanceOf(ApiClient::class, $req->attributes->get(ApiClientContext::ATTR_CLIENT));
    }

    public function testUnknownOrMissingTokenIsRejected(): void
    {
        foreach (['?token=otro', '', '?token='] as $q) {
            try {
                $this->dispatch($this->subscriber(), 'GET', '/api/v1/fiscal/documents' . $q);
                $this->fail('debía rechazar: ' . $q);
            } catch (AccessDeniedHttpException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEmptyLegacyTokenNeverAuthenticatesAnEmptyToken(): void
    {
        $security = $this->createMock(Security::class);
        $sub = new TokenSubscriber('', $security);
        $this->expectException(AccessDeniedHttpException::class);
        $this->dispatch($sub, 'GET', '/api/v1/fiscal/documents?token=');
    }

    public function testRedeemingAPairingCodeNeedsNoToken(): void
    {
        $req = $this->dispatch($this->subscriber(), 'POST', '/api/v1/connect/redeem');
        $this->assertNull($req->attributes->get(ApiClientContext::ATTR_CONSUMER));
    }

    public function testOnlyPostToRedeemIsPublic(): void
    {
        foreach ([['GET', '/api/v1/connect/redeem'], ['POST', '/api/v1/connect/otra'], ['GET', '/api/v1/fiscal/connections']] as [$method, $path]) {
            try {
                $this->dispatch($this->subscriber(), $method, $path);
                $this->fail("debía rechazar $method $path");
            } catch (AccessDeniedHttpException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testASystemTokenCannotManageConnectionsOrTransfers(): void
    {
        foreach ([['GET', '/api/v1/fiscal/connections'], ['POST', '/api/v1/fiscal/connections'], ['POST', '/api/v1/fiscal/connections/transfers/20610043098/approve']] as [$method, $path]) {
            $this->assertFalse(TokenSubscriber::isAllowedForClient($method, $path), "$method $path");
            try {
                $this->dispatch($this->subscriber(), $method, $path . '?token=' . self::ERP_TOKEN);
                $this->fail("debía rechazar $method $path");
            } catch (AccessDeniedHttpException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testErpCannotUseLegacyOrOperationalRoutes(): void
    {
        $denied = [
            ['POST', '/api/v1/invoice/send'],
            ['POST', '/api/v1/note/send'],
            ['GET', '/api/v1/fiscal/stats'],
            ['POST', '/api/v1/fiscal/documents/bulk/send'],
            ['POST', '/api/v1/fiscal/documents/abc/force'],
            ['POST', '/api/v1/fiscal/documents/abc/accept-without-cdr'],
            ['POST', '/api/v1/fiscal/documents/abc/attend'],
            ['GET', '/api/v1/fiscal/operations/summary'],
            // el PDF y el correo los resuelve el ERP por su cuenta, no el facturador
            ['GET', '/api/v1/fiscal/documents/abc/download/pdf'],
            ['POST', '/api/v1/fiscal/documents/abc/generate-pdf'],
            ['POST', '/api/v1/fiscal/documents/abc/email'],
            ['GET', '/api/v1/fiscal/alerts'],
        ];
        foreach ($denied as [$method, $path]) {
            $this->assertFalse(TokenSubscriber::isAllowedForClient($method, $path), "$method $path");
            try {
                $this->dispatch($this->subscriber(), $method, $path . '?token=' . self::ERP_TOKEN);
                $this->fail("debía rechazar $method $path");
            } catch (AccessDeniedHttpException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testErpCanUseTheFiscalApiItNeeds(): void
    {
        $allowed = [
            ['POST', '/api/v1/fiscal/emit'],
            ['POST', '/api/v1/fiscal/company-sync'],
            ['POST', '/api/v1/fiscal/test-connection'],
            ['GET', '/api/v1/fiscal/documents'],
            ['GET', '/api/v1/fiscal/documents/abc-123'],
            ['GET', '/api/v1/fiscal/documents/abc-123/download/signed_xml'],
            ['GET', '/api/v1/fiscal/documents/abc-123/download/cdr'],
            ['POST', '/api/v1/fiscal/documents/abc-123/poll'],
            ['POST', '/api/v1/fiscal/documents/abc-123/retry'],
            ['GET', '/api/v1/empresas'],
            ['GET', '/api/v1/empresas/20610043098'],
            ['GET', '/api/v1/empresas/20610043098/status'],
            ['POST', '/api/v1/empresas'],
            ['PATCH', '/api/v1/empresas/20610043098/ambiente'],
        ];
        foreach ($allowed as [$method, $path]) {
            $this->assertTrue(TokenSubscriber::isAllowedForClient($method, $path), "$method $path");
        }
    }

    public function testErpCannotTouchADocumentOfAnotherSystem(): void
    {
        $doc = new FiscalDocument();
        $doc->setTenantSlug('un-tenant-de-tukifac');

        $this->expectException(NotFoundHttpException::class);
        $this->dispatch(
            $this->subscriber($doc),
            'GET',
            '/api/v1/fiscal/documents/abc?token=' . self::ERP_TOKEN,
            ['uuid' => 'abc']
        );
    }

    public function testErpCanReadItsOwnDocument(): void
    {
        $doc = new FiscalDocument();
        $doc->setTenantSlug('zcontable');

        $req = $this->dispatch(
            $this->subscriber($doc),
            'GET',
            '/api/v1/fiscal/documents/abc?token=' . self::ERP_TOKEN,
            ['uuid' => 'abc']
        );
        $this->assertSame('zcontable', $req->attributes->get(ApiClientContext::ATTR_CONSUMER));
    }
}
