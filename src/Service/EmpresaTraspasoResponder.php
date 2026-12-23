<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\EmpresaDeOtroSistemaException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Respuesta cuando un sistema intenta dar de alta una empresa que ya tiene otro dueño.
 *
 * Es un 409 con código `ruc_assigned`: el sistema que llama le pregunta a su usuario si quiere quedarse
 * con la empresa y, si acepta, repite la llamada con `request_transfer: true`. Eso solo deja la
 * solicitud anotada: el traspaso lo aprueba un administrador en el panel del facturador.
 */
class EmpresaTraspasoResponder
{
    private EmpresasService $empresas;
    private ApiClientContext $context;

    public function __construct(EmpresasService $empresas, ApiClientContext $context)
    {
        $this->empresas = $empresas;
        $this->context = $context;
    }

    public function respond(EmpresaDeOtroSistemaException $e, bool $requestTransfer): JsonResponse
    {
        $consumer = $this->context->consumer();
        $ruc = $e->getRuc();
        $entity = $this->empresas->findEntityByRuc($ruc);

        if ($requestTransfer && $consumer !== null) {
            $entity = $this->empresas->requestTransfer($ruc, $consumer);
        }
        $requested = $consumer !== null && $entity !== null && $entity->getTransferRequestedBy() === $consumer;

        return new JsonResponse([
            'error' => sprintf('El RUC %s ya está registrado con el sistema «%s».', $ruc, $e->getCurrentConsumer()),
            'code' => 'ruc_assigned',
            'ruc' => $ruc,
            'current_consumer' => $e->getCurrentConsumer(),
            'transfer_requested' => $requested,
        ], Response::HTTP_CONFLICT);
    }
}
