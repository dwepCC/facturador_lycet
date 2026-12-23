<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiClient;
use App\Repository\EmpresaRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Quién llama a la API: qué sistema (consumer) es y qué le toca ver.
 *
 *  - Sistema histórico (Tukifac, con CLIENT_TOKEN): consumer `tukifac`.
 *  - Sistema nuevo (token propio de api_client): su slug, y el facturador le impone su tenant.
 *  - Panel de administración (sesión) o consola: sin restricción (consumer null).
 *
 * TokenSubscriber deja la identidad en la petición; aquí se lee.
 */
class ApiClientContext
{
    public const ATTR_CONSUMER = '_api_consumer';
    public const ATTR_CLIENT = '_api_client';

    private RequestStack $requests;
    private EmpresaRepository $empresas;

    public function __construct(RequestStack $requests, EmpresaRepository $empresas)
    {
        $this->requests = $requests;
        $this->empresas = $empresas;
    }

    /** Sistema que llama; null = sin restricción (panel o consola). */
    public function consumer(): ?string
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null) {
            return null;
        }
        $consumer = $request->attributes->get(self::ATTR_CONSUMER);

        return is_string($consumer) && $consumer !== '' ? $consumer : null;
    }

    /** Sistema nuevo con token propio (null para Tukifac, el panel y la consola). */
    public function client(): ?ApiClient
    {
        $request = $this->requests->getCurrentRequest();
        $client = $request !== null ? $request->attributes->get(self::ATTR_CLIENT) : null;

        return $client instanceof ApiClient ? $client : null;
    }

    /**
     * A un sistema nuevo el facturador le impone su identidad de tenant: así no puede hacerse pasar por
     * Tukifac ni chocar con sus números.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function scopePayload(array $payload): array
    {
        $client = $this->client();
        if ($client === null) {
            return $payload;
        }
        $payload['tenant_id'] = $client->getTenantId();
        $payload['tenant_slug'] = $client->getTenantSlug();
        unset($payload['tenantId'], $payload['tenantSlug']);

        return $payload;
    }

    /** ¿Puede este llamador operar la empresa? Una empresa aún no registrada no tiene dueño. */
    public function canOperate(string $ruc): bool
    {
        $consumer = $this->consumer();
        if ($consumer === null) {
            return true;
        }
        $empresa = $this->empresas->findByRuc(trim($ruc));

        return $empresa === null || $empresa->getConsumer() === $consumer;
    }

    /**
     * @throws AccessDeniedHttpException si la empresa pertenece a otro sistema
     */
    public function assertCanOperate(string $ruc): void
    {
        if (!$this->canOperate($ruc)) {
            throw new AccessDeniedHttpException('La empresa pertenece a otro sistema: este acceso no puede operarla.');
        }
    }

    /** ¿La empresa existe y este llamador puede verla? (para consultas: lo ajeno se trata como inexistente) */
    public function canSee(string $ruc): bool
    {
        $consumer = $this->consumer();
        if ($consumer === null) {
            return true;
        }
        $empresa = $this->empresas->findByRuc(trim($ruc));

        return $empresa !== null && $empresa->getConsumer() === $consumer;
    }
}
