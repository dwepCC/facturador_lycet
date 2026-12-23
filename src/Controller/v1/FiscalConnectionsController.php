<?php

declare(strict_types=1);

namespace App\Controller\v1;

use App\Entity\ApiClient;
use App\Entity\Empresa;
use App\Exception\EmpresaDatosInvalidosException;
use App\Exception\EmpresaNoRegistradaException;
use App\Repository\ApiClientRepository;
use App\Repository\EmpresaRepository;
use App\Service\ApiConnectionService;
use App\Service\EmpresasService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Administración de las conexiones (sistemas que usan el facturador) desde el panel: solo sesión de
 * administrador. Un sistema con token propio no llega aquí (TokenSubscriber).
 *
 * @Route("/api/v1/fiscal/connections")
 */
class FiscalConnectionsController extends AbstractController
{
    private ApiClientRepository $clients;
    private EmpresaRepository $empresas;
    private ApiConnectionService $connections;
    private EmpresasService $empresasService;

    public function __construct(
        ApiClientRepository $clients,
        EmpresaRepository $empresas,
        ApiConnectionService $connections,
        EmpresasService $empresasService
    ) {
        $this->clients = $clients;
        $this->empresas = $empresas;
        $this->connections = $connections;
        $this->empresasService = $empresasService;
    }

    /**
     * Sistemas conectados (con Tukifac al inicio como sistema histórico) y traspasos pendientes.
     *
     * @Route("", methods={"GET"})
     */
    public function list(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $items = [[
            'slug' => 'tukifac',
            'name' => 'Tukifac (sistema histórico)',
            'status' => 'conectado',
            'enabled' => true,
            'legacy' => true,
            'companies' => $this->empresas->count(['consumer' => 'tukifac']),
            'last_used_at' => null,
            'pairing_expires_at' => null,
        ]];
        foreach ($this->clients->findAllOrdered() as $client) {
            $items[] = $this->serializeClient($client);
        }

        return new JsonResponse([
            'items' => $items,
            'transfers' => array_map([$this, 'serializeTransfer'], $this->empresasService->pendingTransfers()),
        ]);
    }

    /**
     * Crea la conexión y devuelve su código de enlace (se muestra una sola vez).
     * Body: { "slug": "zcontable", "name": "ERP del estudio" }
     *
     * @Route("", methods={"POST"})
     */
    public function create(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $data = $this->body($request);
        try {
            [$client, $code, $expires] = $this->connections->createClient((string) ($data['slug'] ?? ''), (string) ($data['name'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['ok' => true, 'item' => $this->serializeClient($client), 'code' => $code, 'expires_at' => $expires->format(DATE_ATOM)]);
    }

    /**
     * Código de enlace nuevo para una conexión existente (el sistema perdió su token o se reinstaló).
     *
     * @Route("/{slug}/code", methods={"POST"}, requirements={"slug": "[a-z0-9_-]+"})
     */
    public function newCode(string $slug): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $client = $this->clients->findBySlug($slug);
        if ($client === null) {
            return new JsonResponse(['error' => 'No existe esa conexión.'], Response::HTTP_NOT_FOUND);
        }
        [$code, $expires] = $this->connections->issueCode($client);

        return new JsonResponse(['ok' => true, 'item' => $this->serializeClient($client), 'code' => $code, 'expires_at' => $expires->format(DATE_ATOM)]);
    }

    /**
     * Activa o desactiva la conexión (desactivada: su token deja de servir).
     * Body: { "enabled": true|false }
     *
     * @Route("/{slug}/enabled", methods={"POST"}, requirements={"slug": "[a-z0-9_-]+"})
     */
    public function setEnabled(string $slug, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $client = $this->clients->findBySlug($slug);
        if ($client === null) {
            return new JsonResponse(['error' => 'No existe esa conexión.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->body($request);
        $client->setEnabled(filter_var($data['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN));
        $this->clients->save($client);

        return new JsonResponse(['ok' => true, 'item' => $this->serializeClient($client)]);
    }

    /**
     * El administrador acepta que la empresa pase al sistema que la pidió.
     *
     * @Route("/transfers/{ruc}/approve", methods={"POST"}, requirements={"ruc": "\d{11}"})
     */
    public function approveTransfer(string $ruc): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->transferAction($ruc, true);
    }

    /**
     * @Route("/transfers/{ruc}/reject", methods={"POST"}, requirements={"ruc": "\d{11}"})
     */
    public function rejectTransfer(string $ruc): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        return $this->transferAction($ruc, false);
    }

    private function transferAction(string $ruc, bool $approve): JsonResponse
    {
        try {
            $empresa = $approve ? $this->empresasService->approveTransfer($ruc) : $this->empresasService->rejectTransfer($ruc);
        } catch (EmpresaNoRegistradaException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (EmpresaDatosInvalidosException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['ok' => true, 'ruc' => $empresa->getRuc(), 'consumer' => $empresa->getConsumer()]);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    /** @return array<string, mixed> */
    private function serializeClient(ApiClient $client): array
    {
        if (!$client->isEnabled()) {
            $status = 'desactivado';
        } elseif ($client->isAwaitingPairing()) {
            $status = $client->hasValidPairing() ? 'pendiente' : 'codigo_vencido';
        } else {
            $status = 'conectado';
        }

        return [
            'slug' => $client->getSlug(),
            'name' => $client->getName(),
            'status' => $status,
            'enabled' => $client->isEnabled(),
            'legacy' => false,
            'companies' => $this->empresas->count(['consumer' => $client->getSlug()]),
            'last_used_at' => $client->getLastUsedAt() ? $client->getLastUsedAt()->format(DATE_ATOM) : null,
            'pairing_expires_at' => $client->hasValidPairing() ? $client->getPairingExpiresAt()->format(DATE_ATOM) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeTransfer(Empresa $empresa): array
    {
        return [
            'ruc' => $empresa->getRuc(),
            'current_consumer' => $empresa->getConsumer(),
            'requested_by' => $empresa->getTransferRequestedBy(),
            'requested_at' => $empresa->getTransferRequestedAt() ? $empresa->getTransferRequestedAt()->format(DATE_ATOM) : null,
        ];
    }
}
