<?php

declare(strict_types=1);

namespace App\Controller\v1;

use App\Entity\FiscalDocument;
use App\Entity\Empresa;
use App\Exception\EmpresaDeOtroSistemaException;
use App\Repository\EmpresaRepository;
use App\Repository\FiscalDocumentRepository;
use App\Service\ApiClientContext;
use App\Service\EmpresaTraspasoResponder;
use App\Service\Fiscal\CdrNormalizer;
use App\Service\Fiscal\FiscalBulkActionService;
use App\Service\Fiscal\FiscalCdrConsultProcessor;
use App\Service\Fiscal\FiscalCdrRecoveryService;
use App\Service\Fiscal\FiscalCompanySyncService;
use App\Service\Fiscal\FiscalConnectionTestService;
use App\Service\Fiscal\FiscalDocumentDetailService;
use App\Service\Fiscal\FiscalDocumentService;
use App\Service\Fiscal\FiscalDocumentPdfResolver;
use App\Service\Fiscal\FiscalFileFetcher;
use App\Service\Fiscal\FiscalPdfRenderException;
use App\Service\Fiscal\FiscalQueueService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Annotation\Route;

/**
 * API fiscal async — source of truth de documentos electrónicos SUNAT.
 *
 * @Route("/api/v1/fiscal")
 */
class FiscalController extends AbstractController
{
    /**
     * Solo se puede marcar "atendido" un documento en un status terminal que ya requiere una
     * decisión — nunca uno que sigue en curso (pending/queued/sending/retrying): no tiene
     * sentido "atender" algo que ni siquiera terminó de procesarse, y evita que alguien congele
     * sin querer un documento que el sistema todavía puede resolver solo.
     */
    private const ATTENDABLE_STATUSES = [
        FiscalDocument::STATUS_ERROR,
        FiscalDocument::STATUS_REJECTED,
        FiscalDocument::STATUS_OBSERVED,
        FiscalDocument::STATUS_CANCELLED,
    ];

    private FiscalDocumentService $documentService;
    private FiscalDocumentRepository $repo;
    private FiscalDocumentDetailService $detailService;
    private FiscalQueueService $queue;
    private FiscalFileFetcher $fileFetcher;
    private FiscalBulkActionService $bulkService;
    private EmpresaRepository $empresaRepo;
    private FiscalCompanySyncService $companySyncService;
    private FiscalConnectionTestService $connectionTestService;
    private FiscalDocumentPdfResolver $pdfResolver;
    private FiscalCdrConsultProcessor $cdrConsult;
    private FiscalCdrRecoveryService $cdrRecovery;
    private EntityManagerInterface $em;
    private ApiClientContext $clientContext;

    public function __construct(
        FiscalDocumentService $documentService,
        FiscalDocumentRepository $repo,
        FiscalDocumentDetailService $detailService,
        FiscalQueueService $queue,
        FiscalFileFetcher $fileFetcher,
        FiscalBulkActionService $bulkService,
        EmpresaRepository $empresaRepo,
        FiscalCompanySyncService $companySyncService,
        FiscalConnectionTestService $connectionTestService,
        FiscalDocumentPdfResolver $pdfResolver,
        FiscalCdrConsultProcessor $cdrConsult,
        FiscalCdrRecoveryService $cdrRecovery,
        EntityManagerInterface $em,
        ApiClientContext $clientContext
    ) {
        $this->documentService = $documentService;
        $this->repo = $repo;
        $this->detailService = $detailService;
        $this->queue = $queue;
        $this->fileFetcher = $fileFetcher;
        $this->bulkService = $bulkService;
        $this->empresaRepo = $empresaRepo;
        $this->companySyncService = $companySyncService;
        $this->connectionTestService = $connectionTestService;
        $this->pdfResolver = $pdfResolver;
        $this->cdrConsult = $cdrConsult;
        $this->cdrRecovery = $cdrRecovery;
        $this->em = $em;
        $this->clientContext = $clientContext;
    }

    /**
     * @Route("/emit", methods={"POST"})
     */
    public function emit(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'JSON inválido'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $payload = $this->clientContext->scopePayload($payload);
            $this->clientContext->assertCanOperate((string) ($payload['ruc'] ?? ''));
            $doc = $this->documentService->enqueue($payload);
            return new JsonResponse([
                'document_uuid' => $doc->getDocumentUuid(),
                'status' => $doc->getStatus(),
                'queued_at' => $doc->getQueuedAt() ? $doc->getQueuedAt()->format(DATE_ATOM) : null,
            ], Response::HTTP_ACCEPTED);
        } catch (AccessDeniedHttpException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Sincroniza configuración fiscal completa de empresa (SSOT).
     *
     * @Route("/company-sync", methods={"POST"})
     */
    public function companySync(Request $request, EmpresaTraspasoResponder $traspaso): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'JSON inválido'], Response::HTTP_BAD_REQUEST);
        }
        $requestTransfer = filter_var($payload['request_transfer'] ?? false, FILTER_VALIDATE_BOOLEAN);
        unset($payload['request_transfer']);
        try {
            $payload = $this->clientContext->scopePayload($payload);
            $status = $this->companySyncService->sync($payload, $this->clientContext->consumer());
            return new JsonResponse(['ok' => true, 'status' => $status], Response::HTTP_OK);
        } catch (EmpresaDeOtroSistemaException $e) {
            return $traspaso->respond($e, $requestTransfer);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Prueba conexión fiscal real (SUNAT directa o PSE).
     *
     * @Route("/test-connection", methods={"POST"})
     */
    public function testConnection(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'JSON inválido'], Response::HTTP_BAD_REQUEST);
        }
        try {
            $this->clientContext->assertCanOperate((string) ($payload['ruc'] ?? ''));
            $result = $this->connectionTestService->test($payload);
            return new JsonResponse($result, Response::HTTP_OK);
        } catch (AccessDeniedHttpException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Listado paginado de empresas (panel admin).
     *
     * @Route("/companies", methods={"GET"})
     */
    public function companies(Request $request): JsonResponse
    {
        $filters = $this->parseCompanyFilters($request);
        $limit = min(100, max(1, (int) $request->query->get('limit', 25)));
        $offset = max(0, (int) $request->query->get('offset', 0));
        $includeTotal = filter_var($request->query->get('include_total', true), FILTER_VALIDATE_BOOLEAN);

        $rows = $this->empresaRepo->findForAdminList($filters, $limit, $offset);
        $response = [
            'items' => array_map([$this, 'serializeCompanyAdmin'], $rows),
            'offset' => $offset,
            'limit' => $limit,
        ];
        if ($includeTotal) {
            $response['total'] = $this->empresaRepo->countForAdminList($filters);
        }

        return new JsonResponse($response);
    }

    /**
     * @Route("/stats", methods={"GET"})
     */
    public function stats(Request $request): JsonResponse
    {
        $tenantSlug = $this->q($request, 'tenant_slug');
        $companyRuc = $this->q($request, 'company_ruc');
        $fromStr = $request->query->get('from');
        $toStr = $request->query->get('to');
        $tenantId = $request->query->get('tenant_id');

        if (($tenantSlug === null || $tenantSlug === '') && $companyRuc !== null && $companyRuc !== '') {
            $ruc = (string) preg_replace('/\D/', '', $companyRuc);
            $empresa = $ruc !== '' ? $this->empresaRepo->findByRuc($ruc) : null;
            if ($empresa !== null && $empresa->getTenantSlug() !== null && $empresa->getTenantSlug() !== '') {
                $tenantSlug = $empresa->getTenantSlug();
            }
        }

        $stats = $this->detailService->globalStats(
            $tenantSlug,
            $this->parseDateFilter($fromStr, false),
            $this->parseDateFilter($toStr, true),
            $tenantId !== null && $tenantId !== '' ? (int) $tenantId : null,
            true,
            filter_var($request->query->get('exclude_demo', false), FILTER_VALIDATE_BOOLEAN)
        );
        // Conteo por pestaña respetando TODOS los filtros de la tabla (tipo, serie, cliente...).
        $viewFilters = $this->parseFilters($request);
        $viewFilters['tenant_slug'] = $tenantSlug;
        $stats['views'] = $this->repo->countViews($viewFilters);

        return new JsonResponse($stats);
    }

    /**
     * @Route("/documents", methods={"GET"})
     */
    public function list(Request $request): JsonResponse
    {
        $filters = $this->parseFilters($request);
        $limit = (int) $filters['limit'];
        $useCursor = !empty($filters['cursor']);
        $docs = $this->repo->findByFilters($filters);

        $hasMore = false;
        $nextCursor = null;
        if ($useCursor && count($docs) > $limit) {
            $hasMore = true;
            $nextCursor = $this->repo->buildNextCursor($docs, $limit);
            $docs = array_slice($docs, 0, $limit);
        }

        $includeTotal = filter_var($request->query->get('include_total', false), FILTER_VALIDATE_BOOLEAN);
        $total = null;
        if (!$useCursor && $includeTotal) {
            $total = $this->repo->countByFilters($filters);
        }

        $tenantSlugs = array_values(array_unique(array_filter(array_map(static function (FiscalDocument $doc): string {
            return $doc->getTenantSlug();
        }, $docs))));
        $empresaBySlug = $this->empresaRepo->findByTenantSlugs($tenantSlugs);

        $response = [
            'items' => array_map(function (FiscalDocument $doc) use ($empresaBySlug): array {
                $slug = $doc->getTenantSlug();
                return $this->serializeDocSummary($doc, $empresaBySlug[$slug] ?? null);
            }, $docs),
            'counts' => $this->repo->countByStatus(
                $filters['tenant_slug'],
                $filters['from'] ?? null,
                $filters['to'] ?? null,
                false,
                !empty($filters['exclude_demo'])
            ),
            // Aparte de `counts` (por status técnico) — cuántos documentos en un estado que
            // requiere decisión siguen SIN atender. No filtra por from/to a propósito: es un
            // pendiente real de trabajo, no algo que deba desaparecer por el rango de fechas
            // que se esté mirando en la tabla.
            'unattended_needing_action' => $this->repo->countUnattendedNeedingAction($filters['tenant_slug'], !empty($filters['exclude_demo'])),
        ];

        if ($useCursor) {
            $response['next_cursor'] = $nextCursor;
            $response['has_more'] = $hasMore;
            $response['limit'] = $limit;
        } else {
            $response['offset'] = (int) $filters['offset'];
            $response['limit'] = $limit;
            if ($total !== null) {
                $response['total'] = $total;
            }
        }

        return new JsonResponse($response);
    }

    /**
     * @Route("/documents/bulk/{action}", methods={"POST"}, requirements={"action": "send|retry|force|email|poll|consult"})
     */
    public function bulk(string $action, Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['error' => 'JSON inválido'], Response::HTTP_BAD_REQUEST);
        }

        $max = min(500, max(1, (int) ($body['max'] ?? 100)));
        $tenantScope = !empty($body['tenant_slug']) ? (string) $body['tenant_slug'] : null;
        try {
            if (!empty($body['document_uuids']) && is_array($body['document_uuids'])) {
                $result = $this->bulkService->byUuids($body['document_uuids'], $action, $max, $tenantScope);
            } elseif (!empty($body['filters']) && is_array($body['filters'])) {
                $filters = $this->normalizeFilterArray($body['filters']);
                $filters['electronic_only'] = true;
                $result = $this->bulkService->byFilters($filters, $action, $max);
            } else {
                return new JsonResponse(['error' => 'document_uuids o filters requerido'], Response::HTTP_BAD_REQUEST);
            }
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(array_merge(['action' => $action], $result), Response::HTTP_ACCEPTED);
    }

    /**
     * @Route("/documents/{uuid}", methods={"GET"})
     */
    public function detail(string $uuid): JsonResponse
    {
        $doc = $this->detailService->findDocument($uuid);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        return new JsonResponse($this->detailService->buildDetail($doc));
    }

    /**
     * @Route("/documents/{uuid}/send", methods={"POST"})
     */
    public function sendManual(string $uuid): JsonResponse
    {
        return $this->enqueueAction($uuid, FiscalQueueService::QUEUE_EMIT, 'queued', true);
    }

    /**
     * @Route("/documents/{uuid}/retry", methods={"POST"})
     */
    public function retry(string $uuid): JsonResponse
    {
        return $this->enqueueAction($uuid, FiscalQueueService::QUEUE_EMIT, 'retry_queued', true);
    }

    /**
     * @Route("/documents/{uuid}/force", methods={"POST"})
     */
    public function forceSend(string $uuid): JsonResponse
    {
        return $this->enqueueAction($uuid, FiscalQueueService::QUEUE_EMIT, 'force_queued', false, true);
    }

    /**
     * @Route("/documents/{uuid}/email", methods={"POST"})
     */
    public function resendEmail(string $uuid): JsonResponse
    {
        return $this->enqueueAction($uuid, FiscalQueueService::QUEUE_EMAIL, 'email_queued');
    }

    /**
     * @Route("/documents/{uuid}/poll", methods={"POST"})
     */
    public function pollTicket(string $uuid): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        // FiscalStatusPollProcessor exige un ticket SUNAT real (getTicket() no vacío) para hacer
        // algo — si el documento no lo tiene (ej. guías vía PSE con isSuccess sin CDR embebido,
        // ver FiscalEmitProcessor::handleSentPendingCdr()), este job siempre fue un no-op
        // silencioso: se encolaba, corría, y no pasaba nada, sin avisarle a nadie. Se corta acá
        // con un mensaje claro en vez de dejarlo fallar en silencio.
        if ($doc->getTicket() === null || $doc->getTicket() === '') {
            return new JsonResponse([
                'error' => 'Este documento no tiene un ticket SUNAT registrado — "Consultar ticket" no hace nada en este caso. Use "Consultar CDR" en su lugar.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->enqueueAction($uuid, FiscalQueueService::QUEUE_STATUS_POLL, 'poll_queued');
    }

    /**
     * Consulta de validez / recuperación de CDR: consulta a SUNAT/PSE si el comprobante
     * ya fue aceptado y, de existir, descarga el CDR y actualiza el estado (facturador +
     * ERP + tenant vía webhook). Se ejecuta de forma síncrona para devolver el resultado.
     *
     * @Route("/documents/{uuid}/consult-cdr", methods={"POST"})
     */
    public function consultCdr(string $uuid, Request $request): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }

        // Vía de consulta: 'pse' o 'sunat'. Para comprobantes PSE se puede forzar 'sunat'
        // (consulta de validez directa a SUNAT) cuando el PSE falla o no da respuesta.
        $via = (string) $request->query->get('via', '');
        $via = in_array($via, ['pse', 'sunat', 'sunat_direct'], true) ? $via : null;

        try {
            $result = $this->cdrConsult->processByUuid($uuid, 1, $via);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $fresh = $this->repo->findOneBy(['documentUuid' => $uuid]);
        $hasCdr = $fresh !== null && $fresh->getCdrUrl() !== null && $fresh->getCdrUrl() !== '';
        $tenantSyncState = $fresh !== null ? $fresh->getTenantSyncState() : null;
        return new JsonResponse([
            'found' => (bool) ($result['found'] ?? false),
            'accepted' => (bool) ($result['accepted'] ?? false),
            'status' => $fresh !== null ? $fresh->getStatus() : ($result['status'] ?? null),
            'sunat_code' => $fresh !== null ? $fresh->getSunatCode() : ($result['sunat_code'] ?? null),
            'sunat_message' => $fresh !== null ? $fresh->getSunatMessage() : ($result['sunat_message'] ?? null),
            'has_cdr' => $hasCdr,
            'cdr_download_url' => $hasCdr ? '/api/v1/fiscal/documents/' . $uuid . '/download/cdr' : null,
            'tenant_sync_state' => $tenantSyncState,
            // El frontend debe preguntar Sí/No cuando queda pendiente de decisión.
            'tenant_sync_pending' => $tenantSyncState === FiscalDocument::TENANT_SYNC_PENDING,
            'message' => (string) ($result['message'] ?? ''),
            // Respuesta CRUDA de SUNAT/PSE (statusCode/statusMessage o JSON) para diagnóstico.
            'provider_detail' => (string) ($result['detail'] ?? ''),
        ], Response::HTTP_OK);
    }

    /**
     * Acción EXPLÍCITA de una persona: marca el documento como ACEPTADO sin un CDR real,
     * basándose en la última consulta registrada (ver "Consultar CDR" arriba) — nunca ocurre
     * automáticamente. Pensada para usarse después de leer la respuesta cruda de esa consulta
     * en pantalla y decidir que sí corresponde aceptarlo (reglas 2-4 de la sección 14 del plan
     * / diseño 11.2). Falla si no hay una consulta previa registrada, o si esa consulta no
     * indicó un veredicto de aceptación.
     *
     * @Route("/documents/{uuid}/accept-without-cdr", methods={"POST"})
     */
    public function acceptWithoutCdr(string $uuid, Request $request): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        // `manual_reason`: decisión del usuario para guías (ver FiscalCdrRecoveryService::acceptGuideByUserDecision).
        $payload = json_decode((string) $request->getContent(), true);
        $manualReason = is_array($payload) ? (string) ($payload['manual_reason'] ?? '') : '';
        $result = $this->cdrRecovery->acceptWithoutCdr($doc, $manualReason !== '' ? $manualReason : null);

        return new JsonResponse($result, ($result['ok'] ?? false) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    /**
     * REVOCA una aceptación que no es real (p. ej. un CDR de otro comprobante con el mismo número): el documento queda
     * rechazado, sin CDR, y el ERP se actualiza por webhook con marca explícita. Razón obligatoria (queda registrada).
     *
     * @Route("/documents/{uuid}/revoke-acceptance", methods={"POST"})
     */
    public function revokeAcceptance(string $uuid, Request $request): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        $body = json_decode((string) $request->getContent(), true);
        $reason = is_array($body) ? (string) ($body['reason'] ?? '') : '';
        $by = is_array($body) ? trim((string) ($body['revoked_by'] ?? '')) : '';
        $result = $this->cdrRecovery->revokeAcceptance($doc, $reason, $by);

        return new JsonResponse($result, ($result['ok'] ?? false) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    /**
     * Decisión manual: SÍ actualizar el estado en la BD del tenant (dispara el webhook al ERP).
     *
     * @Route("/documents/{uuid}/sync-tenant", methods={"POST"})
     */
    public function syncTenant(string $uuid): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        $result = $this->cdrRecovery->confirmTenantSync($doc);

        return new JsonResponse($result, ($result['ok'] ?? false) ? Response::HTTP_OK : Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * Decisión manual: NO actualizar el tenant. Requiere una razón, que queda registrada.
     *
     * @Route("/documents/{uuid}/skip-tenant-sync", methods={"POST"})
     */
    public function skipTenantSync(string $uuid, Request $request): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        $body = json_decode($request->getContent(), true);
        $reason = is_array($body) ? trim((string) ($body['reason'] ?? '')) : '';
        if ($reason === '') {
            return new JsonResponse(['error' => 'Debe indicar la razón por la que no se actualizará el tenant.'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->cdrRecovery->declineTenantSync($doc, $reason);

        return new JsonResponse($result, ($result['ok'] ?? false) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    /**
     * Marca el documento como "atendido": un admin ya lo revisó y decide que no hace falta
     * ningún reenvío/reintento más, sin importar el status técnico. Bloquea TODAS las acciones
     * sobre este documento (send/retry/force/poll/email/consult — ver enqueueAction) y lo saca
     * de los barridos automáticos de reintento (ver FiscalDocumentRepository). Razón opcional
     * en el body (`reason`), a diferencia de skip-tenant-sync donde es obligatoria: acá puede
     * ser autoexplicativo ("ya se resolvió con el cliente por WhatsApp") sin necesitar texto.
     *
     * Solo permitido en un status terminal (self::ATTENDABLE_STATUSES) — ver comentario ahí.
     *
     * @Route("/documents/{uuid}/attend", methods={"POST"})
     */
    public function attend(string $uuid, Request $request): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array($doc->getStatus(), self::ATTENDABLE_STATUSES, true)) {
            return new JsonResponse([
                'error' => 'Solo se puede marcar atendido un documento en estado error, rechazado, '
                    . 'con observaciones o anulado — este sigue en curso.',
                'status' => $doc->getStatus(),
            ], Response::HTTP_CONFLICT);
        }

        $body = json_decode($request->getContent(), true);
        $reason = is_array($body) ? trim((string) ($body['reason'] ?? '')) : '';
        $attendedBy = is_array($body) ? trim((string) ($body['attended_by'] ?? '')) : '';

        $doc->setAttended(true);
        $doc->setAttendedReason($reason !== '' ? $reason : null);
        $doc->setAttendedBy($attendedBy !== '' ? $attendedBy : null);
        $doc->setAttendedAt(new \DateTimeImmutable());
        $this->em->flush();

        return new JsonResponse(['ok' => true, 'attended' => true]);
    }

    /**
     * Deshace "atendido" — vuelve a habilitar acciones normales y el barrido automático (si el
     * documento sigue calificando, p. ej. errorType=transient con retryable=true).
     *
     * @Route("/documents/{uuid}/unattend", methods={"POST"})
     */
    public function unattend(string $uuid): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }

        $doc->setAttended(false);
        $doc->setAttendedReason(null);
        $doc->setAttendedBy(null);
        $doc->setAttendedAt(null);
        $this->em->flush();

        return new JsonResponse(['ok' => true, 'attended' => false]);
    }

    /**
     * @Route("/documents/{uuid}/generate-pdf", methods={"POST"})
     */
    public function generatePdf(string $uuid): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->pdfResolver->canGenerate($doc)) {
            return new JsonResponse([
                'error' => 'No se puede generar PDF: falta XML firmado o el tipo de documento no lo soporta.',
            ], Response::HTTP_BAD_REQUEST);
        }
        try {
            $pdf = $this->pdfResolver->generate($doc, true);
        } catch (FiscalPdfRenderException $e) {
            return new JsonResponse([
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        if ($pdf === null || $pdf === '') {
            return new JsonResponse([
                'error' => 'No se pudo generar el PDF. Verifique WKHTMLTOPDF_PATH en .env.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse([
            'status' => 'ok',
            'pdf_url' => $doc->getPdfUrl(),
            'download_url' => '/api/v1/fiscal/documents/' . $uuid . '/download/pdf',
        ]);
    }

    /**
     * @Route("/documents/{uuid}/download/{type}", methods={"GET"}, requirements={"type": "xml|signed_xml|cdr|pdf|unsigned_xml"})
     */
    public function download(string $uuid, string $type, Request $request): Response
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new Response('Not found', 404);
        }

        if ($type === 'pdf') {
            $forceRegenerate = $request->query->getBoolean('refresh')
                || $request->query->getBoolean('regenerate');
            $pdfBytes = $this->pdfResolver->resolve($doc, true, $forceRegenerate);
            if ($pdfBytes === null || $pdfBytes === '') {
                return new Response(
                    'PDF no disponible. Compruebe WKHTMLTOPDF_PATH y que el documento tenga XML firmado almacenado.',
                    404
                );
            }
            $filename = sprintf('%s-%s-%s.pdf', $doc->getDocumentType(), $doc->getSeries(), $doc->getNumber());
            $inline = $request->query->get('view') === 'inline';
            $response = new Response($pdfBytes);
            $response->headers->set('Content-Type', 'application/pdf');
            $response->headers->set(
                'Content-Disposition',
                ($inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT)
                . '; filename="' . $filename . '"'
            );

            return $response;
        }

        $urlMap = [
            'xml' => $doc->getXmlUrl(),
            'signed_xml' => $doc->getXmlSignedUrl(),
            'unsigned_xml' => $doc->getUnsignedXmlUrl(),
            'cdr' => $doc->getCdrUrl(),
        ];
        $url = $urlMap[$type] ?? null;
        $fetched = $this->fileFetcher->fetch($url);
        if ($fetched === null) {
            return new Response('Archivo no disponible', 404);
        }
        if ($type === 'cdr' && CdrNormalizer::isXml($fetched['content'])) {
            $normalized = CdrNormalizer::toSunatZip(
                $fetched['content'],
                CdrNormalizer::filenameBaseFromDocument($doc)
            );
            if ($normalized !== null) {
                $fetched['content'] = $normalized;
                $fetched['mime'] = 'application/zip';
            }
        }
        $ext = $type === 'cdr' ? 'zip' : 'xml';
        $filename = sprintf('%s-%s-%s.%s', $doc->getDocumentType(), $doc->getSeries(), $doc->getNumber(), $ext);
        $response = new Response($fetched['content']);
        $response->headers->set('Content-Type', $fetched['mime']);
        $response->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT . '; filename="' . $filename . '"');

        return $response;
    }

    /**
     * @param bool $enforceGuard true solo para send/retry NORMALES (no force): rechaza con
     *     409 si el documento está `accepted` o en un bucket terminal para reintento normal
     *     (business/permanent/manual_only) — ver FiscalBulkActionService::isBlockedForNormalAction(),
     *     misma regla que usa la acción masiva, sin duplicarla. `force` (y poll/email/consult)
     *     nunca pasan $enforceGuard=true: siguen siendo el override administrativo explícito.
     */
    private function enqueueAction(string $uuid, string $queue, string $status, bool $enforceGuard = false, bool $force = false): JsonResponse
    {
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'no encontrado'], Response::HTTP_NOT_FOUND);
        }

        // "Atendido" bloquea TODO, incluido force (a diferencia del guard técnico de abajo, que
        // force sí puede saltarse a propósito): es una decisión humana explícita de que no hace
        // falta más acción, no un estado técnico reversible. Hay que "desatender" primero.
        if ($doc->isAttended()) {
            return new JsonResponse([
                'error' => 'Este documento ya fue marcado como atendido — no admite ninguna acción.',
                'hint' => 'Quitar "atendido" primero si de verdad hace falta actuar de nuevo.',
                'attended_reason' => $doc->getAttendedReason(),
                'attended_at' => \App\Service\Fiscal\FiscalClock::webToLimaIso($doc->getAttendedAt()),
            ], Response::HTTP_CONFLICT);
        }

        if ($enforceGuard && $this->bulkService->isBlockedForNormalAction($doc)) {
            return new JsonResponse([
                'error' => 'Este documento no admite reenvío/reintento normal en su estado actual',
                'status' => $doc->getStatus(),
                'error_type' => $doc->getErrorType(),
                'retryable' => $doc->isRetryable(),
                'hint' => 'Usar la acción "force" para forzar el reenvío de todas formas (override administrativo).',
            ], Response::HTTP_CONFLICT);
        }

        try {
            $this->queue->push($queue, $force ? ['document_uuid' => $uuid, 'force' => true] : ['document_uuid' => $uuid]);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            if ($queue === FiscalQueueService::QUEUE_EMIT
                && in_array($doc->getStatus(), [
                    FiscalDocument::STATUS_PENDING,
                    FiscalDocument::STATUS_QUEUED,
                    FiscalDocument::STATUS_RETRYING,
                ], true)
                && $doc->getProvider() === null
            ) {
                $doc->setStatus(FiscalDocument::STATUS_QUEUED);
                $doc->setQueuedAt(new \DateTimeImmutable());
                $this->em->flush();
            }
        } catch (\Throwable) {
            // El job ya está en Redis; no devolver error al cliente por fallo de persistencia auxiliar.
        }

        if ($this->queue->isEnabled()) {
            return new JsonResponse(['status' => $status], Response::HTTP_ACCEPTED);
        }

        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        return new JsonResponse([
            'status' => $doc !== null ? $doc->getStatus() : $status,
            'sync' => true,
            'sunat_code' => $doc !== null ? $doc->getSunatCode() : null,
            'sunat_message' => $doc !== null ? $doc->getSunatMessage() : null,
        ], Response::HTTP_OK);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseFilters(Request $request): array
    {
        $fromStr = $request->query->get('from');
        $toStr = $request->query->get('to');
        $tenantId = $request->query->get('tenant_id');

        // Un sistema con token propio solo ve sus comprobantes, diga lo que diga la consulta.
        $client = $this->clientContext->client();

        return [
            'tenant_slug' => $client !== null ? $client->getTenantSlug() : $this->q($request, 'tenant_slug'),
            'tenant_id' => $client !== null ? null : ($tenantId !== null && $tenantId !== '' ? (int) $tenantId : null),
            'sale_id' => $request->query->get('sale_id') !== null && $request->query->get('sale_id') !== ''
                ? (int) $request->query->get('sale_id') : null,
            'status' => $this->q($request, 'status'),
            'group' => $this->q($request, 'group'),
            'document_type' => $this->q($request, 'document_type'),
            'provider' => $this->q($request, 'provider'),
            'send_mode' => $this->q($request, 'send_mode'),
            'series' => $this->q($request, 'series'),
            'number' => $this->q($request, 'number'),
            'customer_email' => $this->q($request, 'customer_email'),
            'customer_name' => $this->q($request, 'customer_name'),
            'company_ruc' => $this->q($request, 'company_ruc'),
            'from' => $this->parseDateFilter($fromStr, false),
            'to' => $this->parseDateFilter($toStr, true),
            'limit' => min(200, max(1, (int) $request->query->get('limit', 50))),
            'offset' => max(0, (int) $request->query->get('offset', 0)),
            'cursor' => $this->q($request, 'cursor'),
            'errors_only' => filter_var($request->query->get('errors_only', false), FILTER_VALIDATE_BOOLEAN),
            'pending_only' => filter_var($request->query->get('pending_only', false), FILTER_VALIDATE_BOOLEAN),
            'retry_only' => filter_var($request->query->get('retry_only', false), FILTER_VALIDATE_BOOLEAN),
            'email_pending' => filter_var($request->query->get('email_pending', false), FILTER_VALIDATE_BOOLEAN),
            'email_sent' => $request->query->has('email_sent') ? $request->query->get('email_sent') : null,
            'electronic_only' => !filter_var($request->query->get('include_non_fiscal', false), FILTER_VALIDATE_BOOLEAN),
            // "Atendido": filtro aparte de status/group (ver comentario en createFilteredQuery).
            'view' => in_array($this->q($request, 'view'), FiscalDocumentRepository::VIEWS, true) ? $this->q($request, 'view') : null,
            'attended_only' => filter_var($request->query->get('attended_only', false), FILTER_VALIDATE_BOOLEAN),
            'unattended_only' => filter_var($request->query->get('unattended_only', false), FILTER_VALIDATE_BOOLEAN),
            // Oculta los documentos de ambiente demo (SUNAT beta). Por defecto NO se oculta: es el
            // dashboard quien lo pide, para no cambiar lo que ven otros consumidores de esta API.
            'exclude_demo' => filter_var($request->query->get('exclude_demo', false), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeFilterArray(array $raw): array
    {
        $out = [];
        foreach ([
            'tenant_slug', 'status', 'document_type', 'provider', 'send_mode',
            'series', 'number', 'customer_email', 'customer_name', 'company_ruc', 'group', 'view',
        ] as $key) {
            if (!empty($raw[$key])) {
                $out[$key] = (string) $raw[$key];
            }
        }
        if (!empty($raw['tenant_id'])) {
            $out['tenant_id'] = (int) $raw['tenant_id'];
        }
        if (!empty($raw['from'])) {
            $out['from'] = $this->parseDateFilter($raw['from'], false);
        }
        if (!empty($raw['to'])) {
            $out['to'] = $this->parseDateFilter($raw['to'], true);
        }
        foreach (['errors_only', 'pending_only', 'retry_only', 'email_pending', 'attended_only', 'unattended_only', 'exclude_demo'] as $flag) {
            if (!empty($raw[$flag])) {
                $out[$flag] = filter_var($raw[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (array_key_exists('email_sent', $raw)) {
            $out['email_sent'] = $raw['email_sent'];
        }

        return $out;
    }

    private function q(Request $request, string $key): ?string
    {
        $v = $request->query->get($key);
        if ($v === null || $v === '') {
            return null;
        }

        return (string) $v;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCompanyFilters(Request $request): array
    {
        $filters = [
            'ruc' => $this->q($request, 'ruc'),
            'tenant_slug' => $this->q($request, 'tenant_slug'),
            // Un sistema solo ve sus empresas; el panel puede filtrar por sistema.
            'consumer' => $this->clientContext->consumer() ?? $this->q($request, 'consumer'),
            'send_mode' => $this->q($request, 'send_mode'),
            'connection_status' => $this->q($request, 'connection_status'),
            'q' => $this->q($request, 'q'),
            'from' => $this->parseDateFilter($request->query->get('from'), false),
            'to' => $this->parseDateFilter($request->query->get('to'), true),
        ];
        if ($request->query->has('enabled')) {
            $filters['enabled'] = filter_var($request->query->get('enabled'), FILTER_VALIDATE_BOOLEAN);
        }

        return $filters;
    }

    private function parseDateFilter(mixed $value, bool $endOfDay): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $hasTime = str_contains((string) $value, 'T') || str_contains((string) $value, ' ');
        // Un valor "solo fecha" (del selector de fecha del dashboard) representa un día en hora
        // de Perú, no en la zona horaria por defecto del servidor (Europe/Berlin) ni en UTC.
        // Interpretarlo con el timezone del servidor desplazaba el límite hasta 7 horas antes de
        // medianoche real en Perú, colando en el filtro documentos del día anterior (bug real
        // reportado: filtrar "29/08 al 30/08" mostraba comprobantes de la noche del 28/08).
        // created_at se guarda en UTC, así que se arma en hora de Perú y se convierte a UTC.
        $dt = $hasTime
            ? new \DateTimeImmutable((string) $value)
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('America/Lima'));
        if ($endOfDay && !$hasTime) {
            $dt = $dt->setTime(23, 59, 59, 999999);
        }
        if (!$hasTime) {
            $dt = $dt->setTimezone(new \DateTimeZone('UTC'));
        }

        return $dt;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCompanyAdmin(Empresa $empresa): array
    {
        $sendMode = $empresa->getSendMode();
        $isPse = $sendMode === 'pse';

        return [
            'ruc' => $empresa->getRuc(),
            'tenant_id' => $empresa->getTenantId(),
            'tenant_slug' => $empresa->getTenantSlug(),
            'consumer' => $empresa->getConsumer(),
            'ambiente' => $empresa->getAmbiente(),
            'send_mode' => $sendMode,
            'send_mode_label' => $isPse ? 'PSE' : 'SUNAT directo',
            'provider' => $empresa->getProvider(),
            'connection_status' => $empresa->getConnectionStatus(),
            'connection_error' => $empresa->getConnectionError(),
            'last_connection_check' => $empresa->getLastConnectionCheck()
                ? $empresa->getLastConnectionCheck()->format(DATE_ATOM) : null,
            'enabled' => $empresa->isEnabled(),
            'sol_user' => $empresa->getSolUser(),
            'has_certificate' => $empresa->getCertificate() !== null && $empresa->getCertificate() !== '',
            'pse_configured' => $isPse && $empresa->resolvePseBaseUrl() !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDocSummary(FiscalDocument $doc, ?Empresa $empresa = null): array
    {
        $snapshot = json_decode($doc->getSnapshotJson(), true);
        $customerName = null;
        $companyRuc = null;
        $companyName = null;
        $total = null;
        if (is_array($snapshot)) {
            // El comprador va bajo la clave 'client' (InvoiceClient de backend_go, campo
            // 'rznSocial') — 'customer'/'razonSocial' nunca existieron en el snapshot real,
            // por eso esta columna nunca se llenaba en /documents. Se mantienen 'customer'/
            // variantes como fallback defensivo por si algún documento legado usara otra
            // forma, pero 'client'/'rznSocial' es la fuente real y va primero.
            if (isset($snapshot['client']) && is_array($snapshot['client'])) {
                $customerName = $snapshot['client']['rznSocial']
                    ?? $snapshot['client']['razonSocial']
                    ?? $snapshot['client']['nombre']
                    ?? $snapshot['client']['name']
                    ?? null;
            }
            if (($customerName === null || $customerName === '') && isset($snapshot['customer']) && is_array($snapshot['customer'])) {
                $customerName = $snapshot['customer']['razonSocial']
                    ?? $snapshot['customer']['nombre']
                    ?? $snapshot['customer']['name']
                    ?? null;
            }
            $companyRuc = $snapshot['company_ruc'] ?? ($snapshot['company']['ruc'] ?? null);
            $companyName = $snapshot['company']['razonSocial']
                ?? $snapshot['company']['nombreComercial']
                ?? $snapshot['company']['name']
                ?? null;
            $total = $snapshot['mtoImpVenta'] ?? $snapshot['total'] ?? $snapshot['importeTotal'] ?? null;
        }

        if ($empresa !== null) {
            if ($companyRuc === null) {
                $companyRuc = $empresa->getRuc();
            }
            if ($companyName === null || $companyName === '') {
                $companyName = $doc->getTenantSlug();
            }
        }

        return [
            'document_uuid' => $doc->getDocumentUuid(),
            'tenant_id' => $doc->getTenantId(),
            'tenant_slug' => $doc->getTenantSlug(),
            'sale_id' => $doc->getSaleId(),
            'document_type' => $doc->getDocumentType(),
            'series' => $doc->getSeries(),
            'number' => $doc->getNumber(),
            'status' => $doc->getStatus(),
            'send_mode' => $doc->getSendMode(),
            'provider' => $doc->getProvider(),
            'sunat_mode' => $doc->getSunatMode(),
            'original_sunat_mode' => $doc->getOriginalSunatMode(),
            // Lo que corresponde según la configuración de la empresa. Mientras el comprobante espera en cola
            // todavía no tiene modo, proveedor ni ambiente (se fijan al procesarlo): la lista muestra estos
            // valores como «previsto» para que no aparezca vacío.
            'planned_send_mode' => $empresa?->getSendMode(),
            'planned_provider' => $empresa?->getProvider(),
            'planned_sunat_mode' => $empresa === null ? null : (strtolower(trim($empresa->getAmbiente())) === 'produccion' ? 'production' : 'beta'),
            'reissue_count' => $doc->getReissueCount(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
            'has_cdr' => $doc->getCdrUrl() !== null && $doc->getCdrUrl() !== '',
            'tenant_sync_state' => $doc->getTenantSyncState(),
            // Independiente de status/error_type — ver comentario en FiscalDocument::$attended.
            'attended' => $doc->isAttended(),
            'attended_reason' => $doc->getAttendedReason(),
            'attended_by' => $doc->getAttendedBy(),
            'attended_at' => \App\Service\Fiscal\FiscalClock::webToLimaIso($doc->getAttendedAt()),
            'customer_name' => $customerName,
            'company_ruc' => $companyRuc,
            'company_name' => $companyName,
            'company_environment' => $empresa?->getAmbiente(),
            'total' => $total,
            'customer_email' => $doc->getCustomerEmail(),
            'email_status' => $doc->getEmailStatus(),
            'retry_count' => $doc->getRetryCount(),
            // Corrección de contrato (H3, Fase 2 del plan de alineación del Panel Central):
            // el listado nunca mandaba estos 3 campos aunque el detalle (FiscalDocumentDetailService::
            // serializeDocument) y la cola de operaciones (FiscalOperationsService::serializeQueueItem)
            // ya los envían — frontend_central los tenía tipados esperando recibirlos. Valores directos
            // de FiscalDocument, sin reclasificar por texto/status: la fuente de verdad sigue siendo
            // FiscalErrorBucketClassifier/FiscalEmitProcessor, este serializador solo expone lo que ya
            // está guardado.
            'error_type' => $doc->getErrorType(),
            'retryable' => $doc->isRetryable(),
            // Hora de Lima; created_at lo escribe la web y el resto el worker (ver FiscalClock).
            'next_retry_at' => \App\Service\Fiscal\FiscalClock::cliToLimaIso($doc->getNextRetryAt()),
            'created_at' => \App\Service\Fiscal\FiscalClock::webToLimaIso($doc->getCreatedAt()),
            'accepted_at' => \App\Service\Fiscal\FiscalClock::cliToLimaIso($doc->getAcceptedAt()),
        ];
    }
}
