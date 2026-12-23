<?php

declare(strict_types=1);

namespace App\Controller\v1;

use App\Service\ApiConnectionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Único punto público de la API (no lleva token): un sistema canjea su código de enlace por su token.
 * El código lo genera un administrador en el panel (Conexiones), dura 15 minutos y sirve una sola vez.
 *
 * @Route("/api/v1/connect")
 */
class ConnectController extends AbstractController
{
    /**
     * Body: { "code": "ABCD-EFGH-JKMN-PQRS" }
     * Respuesta: { "ok": true, "slug": "zcontable", "name": "...", "token": "fct_..." } (el token se entrega una sola vez).
     *
     * @Route("/redeem", methods={"POST"})
     */
    public function redeem(Request $request, ApiConnectionService $connections): JsonResponse
    {
        $data = json_decode((string) $request->getContent(), true);
        $code = is_array($data) ? trim((string) ($data['code'] ?? '')) : '';
        if ($code === '') {
            return new JsonResponse(['error' => 'Falta el código de enlace.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            [$client, $token] = $connections->redeem($code);
        } catch (\InvalidArgumentException $e) {
            // Frena un poco los intentos al azar (el código ya tiene ~80 bits, esto es un cinturón más).
            usleep(400000);

            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse([
            'ok' => true,
            'slug' => $client->getSlug(),
            'name' => $client->getName(),
            'token' => $token,
        ]);
    }
}
