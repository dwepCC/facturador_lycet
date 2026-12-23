<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Repository\ApiClientRepository;
use App\Repository\FiscalDocumentRepository;
use App\Service\ApiClientContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Security;

/**
 * Protege /api/* con CLIENT_TOKEN (Tukifac), con el token propio de un sistema (api_client) o con
 * sesión admin (dashboard autenticado), y deja en la petición quién llama (ver ApiClientContext).
 *
 * Un sistema con token propio solo puede usar la API fiscal asíncrona y la de empresas, y solo sobre
 * lo suyo; el resto (API antigua de Lycet, operaciones masivas, panel operativo) queda para Tukifac y
 * el panel.
 */
class TokenSubscriber implements EventSubscriberInterface
{
    /** Cuánto se espera para volver a anotar «último uso» de un token (evita escribir en cada petición). */
    private const TOUCH_EVERY_SECONDS = 300;

    private string $token;
    private Security $security;
    private ?ApiClientRepository $clients;
    private ?FiscalDocumentRepository $documents;

    public function __construct(
        string $token,
        Security $security,
        ?ApiClientRepository $clients = null,
        ?FiscalDocumentRepository $documents = null
    ) {
        $this->token = $token;
        $this->security = $security;
        $this->clients = $clients;
        $this->documents = $documents;
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (substr($path, 0, 4) !== '/api') {
            return;
        }

        if ($request->getMethod() === 'OPTIONS') {
            return;
        }

        // Canje del código de enlace: es lo único sin token (el código hace de credencial, un solo uso).
        if ($request->getMethod() === 'POST' && rtrim($path, '/') === '/api/v1/connect/redeem') {
            return;
        }

        // Dashboard autenticado: API fiscal vía cookie de sesión (sin token en URL). Sin restricción.
        if (strpos($path, '/api/v1/fiscal') === 0 && $this->security->isGranted('ROLE_ADMIN')) {
            $this->releaseSessionLock($request);

            return;
        }

        // Integraciones máquina: token en query string.
        $token = (string) $request->query->get('token', '');

        // Sistema histórico (Tukifac).
        if ($token !== '' && $this->token !== '' && hash_equals($this->token, $token)) {
            $request->attributes->set(ApiClientContext::ATTR_CONSUMER, 'tukifac');

            return;
        }

        // Sistema con token propio.
        $client = $this->clients !== null ? $this->clients->findEnabledByToken($token) : null;
        if ($client === null) {
            throw new AccessDeniedHttpException('This action needs a valid token!');
        }

        if (!self::isAllowedForClient($request->getMethod(), $path)) {
            throw new AccessDeniedHttpException('Este acceso no permite esta operación.');
        }

        // Un comprobante ajeno se trata como inexistente.
        $uuid = $request->attributes->get('uuid');
        if (is_string($uuid) && $uuid !== '' && $this->documents !== null) {
            $doc = $this->documents->findOneBy(['documentUuid' => $uuid]);
            if ($doc !== null && $doc->getTenantSlug() !== $client->getTenantSlug()) {
                throw new NotFoundHttpException('no encontrado');
            }
        }

        $request->attributes->set(ApiClientContext::ATTR_CONSUMER, $client->getSlug());
        $request->attributes->set(ApiClientContext::ATTR_CLIENT, $client);
        $this->touch($client);
    }

    /**
     * Operaciones que un sistema con token propio puede invocar. El facturador solo envía a SUNAT y
     * entrega XML firmado y CDR: el PDF y el correo del comprobante los resuelve cada sistema por su
     * cuenta, así que no se exponen (download/pdf, generate-pdf, email). Todo lo demás (reintento forzado,
     * aceptar sin CDR, estadísticas, acciones masivas, panel operativo, API antigua) no.
     */
    public static function isAllowedForClient(string $method, string $path): bool
    {
        $method = strtoupper($method);
        $path = rtrim($path, '/');
        $rules = [
            'POST' => [
                '#^/api/v1/fiscal/(emit|company-sync|test-connection)$#',
                // "bulk" es la ruta de acciones masivas (actúa sobre cualquier comprobante), no un comprobante.
                '#^/api/v1/fiscal/documents/(?!bulk/)[^/]+/(send|retry|poll|consult-cdr)$#',
                '#^/api/v1/empresas$#',
            ],
            'GET' => [
                '#^/api/v1/fiscal/(documents|companies)$#',
                '#^/api/v1/fiscal/documents/[^/]+$#',
                '#^/api/v1/fiscal/documents/[^/]+/download/(xml|signed_xml|cdr|unsigned_xml)$#',
                '#^/api/v1/empresas$#',
                '#^/api/v1/empresas/\d{11}(/status)?$#',
            ],
            'PATCH' => [
                '#^/api/v1/empresas/\d{11}/ambiente$#',
            ],
        ];
        foreach ($rules[$method] ?? [] as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private function touch(\App\Entity\ApiClient $client): void
    {
        $last = $client->getLastUsedAt();
        if ($last !== null && (time() - $last->getTimestamp()) < self::TOUCH_EVERY_SECONDS) {
            return;
        }
        try {
            $client->touch();
            $this->clients->save($client);
        } catch (\Throwable $e) {
            // anotar el uso nunca debe tumbar la petición
        }
    }

    /**
     * PHP bloquea el archivo de sesión mientras la petición lo tiene abierto, y las demás peticiones
     * del mismo usuario esperan en fila: una consulta lenta frenaba todo el panel. Ya autenticado, una
     * consulta no vuelve a necesitar la sesión, así que se cierra antes de ejecutarla.
     *
     * Solo en GET/HEAD: las acciones (reenviar, consultar CDR...) siguen yendo de una en una por usuario.
     */
    private function releaseSessionLock(Request $request): void
    {
        if ($request->isMethodSafe() && $request->hasSession()) {
            $request->getSession()->save();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'onKernelRequest',
        ];
    }
}
