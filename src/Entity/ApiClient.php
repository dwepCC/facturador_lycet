<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Sistema (ERP) que consume el facturador con su propio token: zcontable, etc.
 *
 * El sistema histórico (Tukifac) no vive aquí: sigue entrando con CLIENT_TOKEN y es el sistema
 * `tukifac` por defecto de toda empresa (ver Empresa::DEFAULT_CONSUMER).
 *
 * El token solo se guarda como hash SHA-256; se muestra una única vez al crearlo.
 *
 * @ORM\Entity(repositoryClass="App\Repository\ApiClientRepository")
 * @ORM\Table(name="api_client", uniqueConstraints={
 *   @ORM\UniqueConstraint(name="uniq_api_client_slug", columns={"slug"}),
 *   @ORM\UniqueConstraint(name="uniq_api_client_token_hash", columns={"token_hash"})
 * })
 */
class ApiClient
{
    /**
     * Los identificadores de tenant de los sistemas nuevos arrancan aquí para no chocar con los de
     * Tukifac (huella de idempotencia = tenant_id|tipo|serie|número|sale_id).
     */
    public const TENANT_ID_BASE = 1000000000;

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /** Identificador corto del sistema (minúsculas, sin espacios): se guarda en empresa.consumer. @ORM\Column(type="string", length=50) */
    private string $slug;

    /** @ORM\Column(type="string", length=100) */
    private string $name;

    /** @ORM\Column(type="string", length=64) */
    private string $tokenHash;

    /** @ORM\Column(type="boolean", options={"default":true}) */
    private bool $enabled = true;

    /** URL donde se avisa el estado de los comprobantes de este sistema (opcional). @ORM\Column(type="string", length=500, nullable=true) */
    private ?string $webhookUrl = null;

    /** Clave con la que se firma el aviso (HMAC). @ORM\Column(type="string", length=255, nullable=true) */
    private ?string $webhookKey = null;

    /** @ORM\Column(type="datetime_immutable") */
    private \DateTimeImmutable $createdAt;

    /** @ORM\Column(type="datetime_immutable", nullable=true) */
    private ?\DateTimeImmutable $lastUsedAt = null;

    /** Hash del código de enlace vigente (un solo uso). @ORM\Column(type="string", length=64, nullable=true) */
    private ?string $pairingHash = null;

    /** Hasta cuándo sirve el código de enlace. @ORM\Column(type="datetime_immutable", nullable=true) */
    private ?\DateTimeImmutable $pairingExpiresAt = null;

    public function __construct(string $slug, string $name, string $tokenHash)
    {
        $this->slug = self::normalizeSlug($slug);
        $this->name = $name;
        $this->tokenHash = $tokenHash;
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $slug)) {
            throw new \InvalidArgumentException('El identificador debe tener 2 a 50 caracteres: minúsculas, números, guion o guion bajo.');
        }

        return $slug;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function setTokenHash(string $tokenHash): self
    {
        $this->tokenHash = $tokenHash;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getWebhookUrl(): ?string
    {
        return $this->webhookUrl;
    }

    public function setWebhookUrl(?string $webhookUrl): self
    {
        $this->webhookUrl = $webhookUrl !== null && trim($webhookUrl) !== '' ? trim($webhookUrl) : null;

        return $this;
    }

    public function getWebhookKey(): ?string
    {
        return $this->webhookKey;
    }

    public function setWebhookKey(?string $webhookKey): self
    {
        $this->webhookKey = $webhookKey !== null && $webhookKey !== '' ? $webhookKey : null;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function touch(): void
    {
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    /** El código se normaliza (mayúsculas, sin guiones ni espacios) antes de calcular el hash. */
    public static function normalizePairingCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public static function hashPairingCode(string $code): string
    {
        return hash('sha256', 'pairing|' . self::normalizePairingCode($code));
    }

    public function startPairing(string $code, \DateTimeImmutable $expiresAt): self
    {
        $this->pairingHash = self::hashPairingCode($code);
        $this->pairingExpiresAt = $expiresAt;

        return $this;
    }

    public function clearPairing(): self
    {
        $this->pairingHash = null;
        $this->pairingExpiresAt = null;

        return $this;
    }

    /** ¿Hay un código de enlace vigente? */
    public function hasValidPairing(?\DateTimeImmutable $now = null): bool
    {
        $now = $now ?? new \DateTimeImmutable();

        return $this->pairingHash !== null
            && $this->pairingExpiresAt !== null
            && $this->pairingExpiresAt > $now;
    }

    public function getPairingExpiresAt(): ?\DateTimeImmutable
    {
        return $this->pairingExpiresAt;
    }

    /** Aún no ha canjeado un código: su token es un valor inservible hasta que se enlace. */
    public function isAwaitingPairing(): bool
    {
        return $this->pairingHash !== null;
    }

    /** tenant_id que el facturador impone a los comprobantes de este sistema. */
    public function getTenantId(): int
    {
        return self::TENANT_ID_BASE + (int) $this->id;
    }

    /** tenant_slug que el facturador impone a los comprobantes de este sistema. */
    public function getTenantSlug(): string
    {
        return $this->slug;
    }
}
