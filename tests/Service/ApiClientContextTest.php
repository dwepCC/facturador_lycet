<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ApiClient;
use App\Entity\Empresa;
use App\Repository\EmpresaRepository;
use App\Service\ApiClientContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ApiClientContextTest extends TestCase
{
    private function context(?string $consumer, ?ApiClient $client, array $empresas = []): ApiClientContext
    {
        $request = Request::create('/api/v1/fiscal/emit');
        if ($consumer !== null) {
            $request->attributes->set(ApiClientContext::ATTR_CONSUMER, $consumer);
        }
        if ($client !== null) {
            $request->attributes->set(ApiClientContext::ATTR_CLIENT, $client);
        }
        $stack = new RequestStack();
        $stack->push($request);

        $repo = $this->createMock(EmpresaRepository::class);
        $repo->method('findByRuc')->willReturnCallback(static fn (string $ruc) => $empresas[$ruc] ?? null);

        return new ApiClientContext($stack, $repo);
    }

    private function client(): ApiClient
    {
        $c = new ApiClient('zcontable', 'ERP', ApiClient::hashToken('x'));
        $ref = new \ReflectionProperty(ApiClient::class, 'id');
        $ref->setAccessible(true);
        $ref->setValue($c, 3);

        return $c;
    }

    private function empresa(string $ruc, string $consumer): Empresa
    {
        return (new Empresa())->setRuc($ruc)->setConsumer($consumer);
    }

    public function testNewSystemGetsItsOwnTenantImposed(): void
    {
        $ctx = $this->context('zcontable', $this->client());
        $out = $ctx->scopePayload(['tenant_id' => 5, 'tenant_slug' => 'tukifac-cliente', 'tenantSlug' => 'x', 'sale_id' => 9]);
        $this->assertSame(ApiClient::TENANT_ID_BASE + 3, $out['tenant_id']);
        $this->assertSame('zcontable', $out['tenant_slug']);
        $this->assertArrayNotHasKey('tenantSlug', $out);
        $this->assertSame(9, $out['sale_id']);
    }

    public function testTukifacAndPanelPayloadsAreLeftAlone(): void
    {
        $payload = ['tenant_id' => 5, 'tenant_slug' => 'cliente-x'];
        $this->assertSame($payload, $this->context('tukifac', null)->scopePayload($payload));
        $this->assertSame($payload, $this->context(null, null)->scopePayload($payload));
    }

    public function testASystemCannotOperateAnotherSystemsCompany(): void
    {
        $empresas = [
            '20610043098' => $this->empresa('20610043098', 'zcontable'),
            '20111111111' => $this->empresa('20111111111', 'tukifac'),
        ];
        $erp = $this->context('zcontable', $this->client(), $empresas);
        $this->assertTrue($erp->canOperate('20610043098'));
        $this->assertFalse($erp->canOperate('20111111111'));
        $this->assertTrue($erp->canOperate('20999999999'), 'una empresa nueva no tiene dueño');

        $tukifac = $this->context('tukifac', null, $empresas);
        $this->assertFalse($tukifac->canOperate('20610043098'), 'Tukifac ya no opera la empresa del estudio');
        $this->assertTrue($tukifac->canOperate('20111111111'));

        $panel = $this->context(null, null, $empresas);
        $this->assertTrue($panel->canOperate('20610043098'));
        $this->assertTrue($panel->canOperate('20111111111'));
    }

    public function testAssertCanOperateRejectsForeignCompany(): void
    {
        $ctx = $this->context('zcontable', $this->client(), ['20111111111' => $this->empresa('20111111111', 'tukifac')]);
        $this->expectException(AccessDeniedHttpException::class);
        $ctx->assertCanOperate('20111111111');
    }

    public function testForeignCompaniesAreInvisibleToQueries(): void
    {
        $empresas = ['20111111111' => $this->empresa('20111111111', 'tukifac')];
        $this->assertFalse($this->context('zcontable', $this->client(), $empresas)->canSee('20111111111'));
        $this->assertFalse($this->context('zcontable', $this->client(), $empresas)->canSee('20999999999'));
        $this->assertTrue($this->context(null, null, $empresas)->canSee('20111111111'));
    }

    public function testEveryExistingCompanyBelongsToTukifacByDefault(): void
    {
        $this->assertSame('tukifac', (new Empresa())->getConsumer());
    }

    public function testSlugAndTokenRules(): void
    {
        $this->assertSame('zcontable', ApiClient::normalizeSlug(' ZContable '));
        $this->assertSame(64, strlen(ApiClient::hashToken('abc')));
        foreach (['a', 'con espacio', '-raro', str_repeat('a', 51)] as $bad) {
            try {
                ApiClient::normalizeSlug($bad);
                $this->fail('debía rechazar: ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
