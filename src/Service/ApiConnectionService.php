<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApiClient;
use App\Repository\ApiClientRepository;

/**
 * Conexión de un sistema (ERP) con el facturador sin copiar tokens a mano:
 *
 *  1. Un administrador del panel crea la conexión y obtiene un CÓDIGO DE ENLACE (15 minutos, un solo uso).
 *  2. El sistema envía ese código a /api/v1/connect/redeem y recibe SU TOKEN (se muestra una sola vez).
 *
 * El código y el token solo se guardan como hash. Canjear siempre renueva el token: si el sistema lo
 * perdió, basta generar otro código.
 */
class ApiConnectionService
{
    public const PAIRING_TTL_MINUTES = 15;

    /** Sin 0/O/1/I/L para que se pueda dictar o leer sin errores. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 16;

    private ApiClientRepository $clients;

    public function __construct(ApiClientRepository $clients)
    {
        $this->clients = $clients;
    }

    public static function newToken(): string
    {
        return 'fct_' . bin2hex(random_bytes(24));
    }

    /** Código legible: XXXX-XXXX-XXXX-XXXX. */
    public static function newPairingCode(): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        $chars = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $chars .= self::CODE_ALPHABET[random_int(0, $max)];
        }

        return implode('-', str_split($chars, 4));
    }

    /**
     * Crea el sistema (sin token utilizable todavía) y su primer código de enlace.
     *
     * @return array{0: ApiClient, 1: string, 2: \DateTimeImmutable} sistema, código y vencimiento
     * @throws \InvalidArgumentException Si el identificador no sirve o ya existe
     */
    public function createClient(string $slug, string $name): array
    {
        $slug = ApiClient::normalizeSlug($slug);
        if ($slug === 'tukifac') {
            throw new \InvalidArgumentException('«tukifac» está reservado para el sistema histórico.');
        }
        if ($this->clients->findBySlug($slug) !== null) {
            throw new \InvalidArgumentException(sprintf('Ya existe el sistema «%s».', $slug));
        }
        $name = trim($name) !== '' ? trim($name) : $slug;
        // El hash no corresponde a ningún token: nadie puede entrar hasta canjear el código.
        $client = new ApiClient($slug, mb_substr($name, 0, 100), ApiClient::hashToken('pendiente|' . bin2hex(random_bytes(16))));
        [$code, $expires] = $this->startPairing($client);
        $this->clients->save($client);

        return [$client, $code, $expires];
    }

    /**
     * Código nuevo para un sistema ya creado (p. ej. perdió su token o se reinstaló).
     *
     * @return array{0: string, 1: \DateTimeImmutable}
     */
    public function issueCode(ApiClient $client): array
    {
        [$code, $expires] = $this->startPairing($client);
        $this->clients->save($client);

        return [$code, $expires];
    }

    /**
     * Canjea un código de enlace por el token del sistema.
     *
     * @return array{0: ApiClient, 1: string} sistema y token (solo se conoce ahora)
     * @throws \InvalidArgumentException Código inexistente, vencido o ya usado (mismo mensaje en todos los casos)
     */
    public function redeem(string $code, ?\DateTimeImmutable $now = null): array
    {
        $normalized = ApiClient::normalizePairingCode($code);
        $client = strlen($normalized) === self::CODE_LENGTH ? $this->clients->findByPairingCode($normalized) : null;
        if ($client === null || !$client->isEnabled() || !$client->hasValidPairing($now)) {
            throw new \InvalidArgumentException('El código no es válido o ya venció. Pida uno nuevo en el panel del facturador.');
        }
        $token = self::newToken();
        $client->setTokenHash(ApiClient::hashToken($token));
        $client->clearPairing();
        $this->clients->save($client);

        return [$client, $token];
    }

    /** Token nuevo sin pasar por código (se muestra una sola vez en el panel). */
    public function rotateToken(ApiClient $client): string
    {
        $token = self::newToken();
        $client->setTokenHash(ApiClient::hashToken($token));
        $client->clearPairing();
        $this->clients->save($client);

        return $token;
    }

    /** @return array{0: string, 1: \DateTimeImmutable} */
    private function startPairing(ApiClient $client): array
    {
        $code = self::newPairingCode();
        $expires = (new \DateTimeImmutable())->modify('+' . self::PAIRING_TTL_MINUTES . ' minutes');
        $client->startPairing($code, $expires);

        return [$code, $expires];
    }
}
