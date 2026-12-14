<?php

declare(strict_types=1);

namespace App\Service\Fiscal;

use App\Entity\Empresa;
use App\Entity\FiscalDocument;
use App\Repository\EmpresaRepository;
use App\Service\Fiscal\Provider\PseAuthBuilder;
use App\Service\Fiscal\Provider\PseProviderRegistry;
use App\Service\Fiscal\Provider\PseResponseFormatter;
use App\Service\Fiscal\Provider\SunatCdrClassifier;
use App\Service\Fiscal\Provider\SunatDuplicateClassifier;
use App\Service\Fiscal\Provider\SunatValidityClassifier;
use App\Service\SeeApiFactory;
use Doctrine\ORM\EntityManagerInterface;
use Greenter\Model\Response\CdrResponse;
use Greenter\Ws\Reader\DomCdrReader;
use Greenter\Ws\Reader\XmlReader;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SunatEndpoints;
use Psr\Log\LoggerInterface;

/**
 * Consulta la validez de un comprobante ante SUNAT/PSE y, si existe el CDR,
 * lo descarga, lo almacena y actualiza el estado del documento (aceptado /
 * observado / rechazado). Sincroniza el resultado al ERP vía webhook.
 *
 * Uso principal: resolver el caso "El comprobante fue informado anteriormente"
 * (SUNAT ya aceptó pero no devolvió el CDR) sin reenviar el comprobante.
 */
class FiscalCdrRecoveryService
{
    private EmpresaRepository $empresaRepo;
    private FiscalStorageService $storage;
    private FiscalWebhookService $webhook;
    private FiscalQueueService $queue;
    /** Veredicto interno: el CDR devuelto por SUNAT es de otro comprobante (mismo número, otra fecha). No habilita aceptar. */
    private const VERDICT_FOREIGN_CDR = 'cdr_de_otro_comprobante';

    /** Marca en tenant_sync_reason de un documento cuya aceptación se revocó: el webhook la traduce a `acceptance_revoked`. */
    public const REVOKED_MARK = 'ACEPTACION_REVOCADA: ';

    private PseAuthBuilder $pseAuthBuilder;
    private EntityManagerInterface $em;
    private LoggerInterface $logger;
    private SeeApiFactory $seeApiFactory;

    public function __construct(
        EmpresaRepository $empresaRepo,
        FiscalStorageService $storage,
        FiscalWebhookService $webhook,
        FiscalQueueService $queue,
        PseAuthBuilder $pseAuthBuilder,
        EntityManagerInterface $em,
        LoggerInterface $logger,
        SeeApiFactory $seeApiFactory
    ) {
        $this->empresaRepo = $empresaRepo;
        $this->storage = $storage;
        $this->webhook = $webhook;
        $this->queue = $queue;
        $this->pseAuthBuilder = $pseAuthBuilder;
        $this->em = $em;
        $this->logger = $logger;
        $this->seeApiFactory = $seeApiFactory;
    }

    /**
     * Consulta el CDR y, si es un CDR real, actualiza el documento.
     *
     * Regla cerrada en la sección 14 del plan (reglas 2-4): SOLO un CDR real, parseado y
     * clasificado por SunatCdrClassifier, puede mover `status`. Ninguna otra señal — isSuccess
     * de PSE, el campo `estado`, o un veredicto de texto vía SunatValidityClassifier — decide
     * por sí sola, ni siquiera cuando "dice" que fue aceptado. Cuando no hay CDR real, la
     * respuesta se persiste (persistConsultDetail()) y el documento queda disponible para la
     * acción explícita acceptWithoutCdr() — nunca se aplica automáticamente desde aquí.
     *
     * @param ?string $forceMode 'pse' o 'sunat' para forzar la vía de consulta; null = según el envío del doc.
     *                           Permite validar un comprobante PSE directo en SUNAT cuando el PSE falla.
     * @return array{found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    public function recover(FiscalDocument $doc, ?string $forceMode = null): array
    {
        $ruc = $this->extractRuc($doc);
        if ($ruc === '') {
            return $this->result(false, false, false, $doc, 'No se pudo determinar el RUC emisor del comprobante.');
        }
        $empresa = $this->empresaRepo->find($ruc);
        if ($empresa === null) {
            return $this->result(false, false, false, $doc, 'Empresa no registrada para el RUC ' . $ruc . '.');
        }

        $forceMode = $forceMode !== null ? strtolower(trim($forceMode)) : null;
        $mode = in_array($forceMode, ['pse', 'sunat', 'sunat_direct'], true)
            ? ($forceMode === 'pse' ? 'pse' : 'sunat')
            : strtolower(trim((string) ($doc->getSendMode() ?? $empresa->getSendMode())));

        // Las guías de remisión (09/31) NO existen en el servicio de consulta de comprobantes de SUNAT
        // (ConsultCdrService/SOAP, solo factura/boleta/NC/ND): responde "no existe" aunque la guía esté
        // aceptada. Según cómo se emitió la guía:
        //  - API REST GRE (beta NubeFact o sunat_direct): se consulta por ticket (getStatus).
        //  - PSE en producción (sin ticket, ver GreEmitRouting): se consulta al PSE por RUC-TIPO-SERIE-NUMERO,
        //    el mismo canal que usa factura/boleta por PSE. Antes se forzaba SIEMPRE el canal por ticket y
        //    estas guías nunca consultaban a nadie.
        $isGuide = self::isGuide($doc);
        $guideViaPse = $isGuide && !GreEmitRouting::shouldUseGreRestApi($doc, $empresa);
        if ($isGuide) {
            $mode = $guideViaPse ? 'pse' : 'sunat_gre';
        }

        try {
            if ($isGuide && !$guideViaPse) {
                $consult = $this->consultGreTicket($empresa, $doc, $ruc);
            } else {
                $consult = $mode === 'pse'
                    ? $this->consultPse($empresa, $doc, $ruc)
                    : $this->consultSunatDirect($empresa, $doc, $ruc);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('fiscal_cdr_recovery_failed', [
                'uuid' => $doc->getDocumentUuid(),
                'send_mode' => $mode,
                'error' => $e->getMessage(),
            ]);
            return $this->result(false, false, false, $doc, 'Error consultando el CDR: ' . $e->getMessage());
        }

        $cdrResponse = $consult['cdr_response'] ?? null;
        $cdrZip = $consult['cdr_zip'] ?? null;
        // ¿Se llegó a preguntar al proveedor? (false = sin ticket / sin configuración / sin token).
        // El ciclo automático lo usa para no dar por "consultada" una guía que nadie consultó.
        $queried = (bool) ($consult['queried'] ?? true);
        // Respuesta CRUDA del proveedor (SUNAT/PSE) para mostrar exactamente qué respondió.
        $detail = (string) ($consult['provider_detail'] ?? ($consult['message'] ?? ''));

        // 1) CDR real → único camino que puede mover `status` (regla 2 de la sección 14).
        if ($cdrResponse instanceof CdrResponse && $cdrZip !== null && $cdrZip !== '') {
            // SUNAT busca el CDR por serie y número, sin fecha ni monto: si el contribuyente ya usó esa serie antes (otro
            // sistema), devuelve el CDR de OTRO comprobante. Ese CDR no se aplica: no es de este documento.
            $foreign = self::isGuide($doc) ? null : CdrOwnership::mismatch($doc, $cdrZip);
            if ($foreign !== null) {
                $this->logger->warning('fiscal_cdr_recovered_belongs_to_other_document', [
                    'uuid' => $doc->getDocumentUuid(),
                    'series_number' => $doc->getSeries() . '-' . $doc->getNumber(),
                    'reason' => $foreign,
                ]);
                $consult['cdr_check'] = CdrOwnership::inspect($doc, $cdrZip);
                $this->persistConsultDetail($doc, $mode, $consult, self::VERDICT_FOREIGN_CDR, null, $foreign);
                $msg = $foreign . ' NO se aplicó: el comprobante no se marca como aceptado. Verifique en SUNAT (consulta de '
                    . 'validez con fecha y monto) y use otra serie o corrija el correlativo.';

                return $this->withQueried($this->withDetail($this->result(true, false, false, $doc, $msg), $detail), true);
            }

            return $this->withQueried($this->withDetail($this->applyRecoveredCdr($doc, $cdrZip, $cdrResponse), $detail), true);
        }

        // 2) Sin CDR real: NUNCA se cambia `status` automáticamente, sea cual sea el veredicto
        //    de texto/isSuccess (reglas 2-4). Se persiste la respuesta cruda para que una
        //    persona la lea y, si corresponde, use la acción explícita "Marcar como aceptado
        //    sin CDR" (acceptWithoutCdr()) — nunca ocurre solo, como efecto de esta consulta.
        $statusCode = $consult['status_code'] ?? null;
        $statusMessage = (string) ($consult['status_message'] ?? '');
        $verdict = $consult['verdict'] ?? SunatValidityClassifier::classify($statusCode, $statusMessage);
        $this->persistConsultDetail($doc, $mode, $consult, $verdict, $statusCode, $statusMessage);

        $msg = $this->describeUnresolved($verdict, $statusMessage, (string) ($consult['message'] ?? ''));
        return $this->withQueried($this->withDetail($this->result(false, false, false, $doc, $msg), $detail), $queried);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function withQueried(array $result, bool $queried): array
    {
        $result['queried'] = $queried;

        return $result;
    }

    /**
     * Persiste la respuesta cruda de una consulta que NO trajo CDR real, para que quede
     * disponible en pantalla y como base para acceptWithoutCdr() — sin tocar `status`,
     * `sunat_code` ni ningún otro campo de veredicto (regla 2-4 de la sección 14 del plan).
     *
     * @param array<string, mixed> $consult
     */
    private function persistConsultDetail(
        FiscalDocument $doc,
        string $mode,
        array $consult,
        string $verdict,
        ?string $statusCode,
        string $statusMessage
    ): void {
        $doc->setPseResponseJson(json_encode([
            'last_consult' => [
                'via' => $mode,
                'verdict' => $verdict,
                'status_code' => $statusCode,
                'status_message' => $statusMessage,
                'provider_detail' => $consult['provider_detail'] ?? null,
                'raw_response' => $consult['raw_response'] ?? null,
                'cdr_check' => $consult['cdr_check'] ?? null,
                'consulted_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            ],
        ], JSON_UNESCAPED_UNICODE) ?: null);
        $this->em->flush();
    }

    /**
     * Acción EXPLÍCITA de una persona: marca el documento como aceptado sin CDR real,
     * basándose en la última consulta persistida por persistConsultDetail(). Nunca se llama
     * automáticamente desde recover() — solo desde una acción dedicada del dashboard que el
     * usuario dispara después de leer la respuesta cruda en pantalla (reglas 2-4 de la
     * sección 14 del plan / diseño 11.2).
     *
     * @return array{ok: bool, found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    public function acceptWithoutCdr(FiscalDocument $doc, ?string $manualReason = null): array
    {
        $manualReason = trim((string) $manualReason);
        if ($manualReason !== '') {
            return $this->acceptGuideByUserDecision($doc, $manualReason);
        }

        $lastConsult = $this->readLastConsult($doc);
        if ($lastConsult === null) {
            return array_merge(['ok' => false], $this->result(
                false,
                false,
                false,
                $doc,
                'No hay una consulta previa registrada para este documento. Use "Consultar CDR" primero.'
            ));
        }
        if (($lastConsult['verdict'] ?? null) !== SunatValidityClassifier::ACCEPTED) {
            return array_merge(['ok' => false], $this->result(
                false,
                false,
                false,
                $doc,
                'La última consulta registrada no indica un veredicto de aceptación — no se puede marcar como aceptado sin CDR.'
            ));
        }

        $result = $this->applyValidWithoutCdr(
            $doc,
            $lastConsult['status_code'] ?? null,
            (string) ($lastConsult['status_message'] ?? '')
        );

        $this->logger->info('fiscal_accept_without_cdr_manual', [
            'uuid' => $doc->getDocumentUuid(),
            'via' => $lastConsult['via'] ?? null,
        ]);

        return array_merge(['ok' => true], $result);
    }

    /**
     * Decisión EXPLÍCITA del usuario para GUÍAS de remisión: marca la guía como aceptada sin CDR cuando
     * la persona verificó en SUNAT que existe. Hace falta porque el API de guías solo consulta por ticket
     * (no por serie y número) y SUNAT puede responder 1033 al ticket de un reenvío aunque la guía ya esté
     * registrada — en ese caso ninguna consulta puede devolver el CDR ni un veredicto "aceptado".
     * Exige un motivo (queda en el mensaje del documento y en el log) y no pisa estados definitivos.
     *
     * @return array{ok: bool, found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    private function acceptGuideByUserDecision(FiscalDocument $doc, string $reason): array
    {
        $fail = function (string $message) use ($doc): array {
            return array_merge(['ok' => false], $this->result(false, false, false, $doc, $message));
        };
        if (!self::isGuide($doc)) {
            return $fail('La aceptación manual por decisión del usuario solo está disponible para guías de remisión.');
        }
        if (in_array($doc->getStatus(), [FiscalDocument::STATUS_ACCEPTED, FiscalDocument::STATUS_OBSERVED, FiscalDocument::STATUS_CANCELLED], true)) {
            return $fail('La guía ya tiene un estado definitivo (' . $doc->getStatus() . '); no se modifica.');
        }
        if (mb_strlen($reason) < 10) {
            return $fail('Indique el motivo (mínimo 10 caracteres), por ejemplo cómo verificó la guía en SUNAT.');
        }

        $previous = trim((string) $doc->getSunatCode() . ' ' . (string) $doc->getSunatMessage());
        $result = $this->applyValidWithoutCdr(
            $doc,
            null,
            'Decisión del usuario: verificó que la guía existe en SUNAT. Motivo: ' . $reason
            . ($previous !== '' ? ' · Respuesta previa del facturador: ' . $previous : '')
        );
        $doc->setRejectedAt(null);
        $this->em->flush();

        $this->logger->warning('fiscal_guide_accepted_by_user_decision', [
            'uuid' => $doc->getDocumentUuid(),
            'reason' => $reason,
            'previous' => $previous,
        ]);

        return array_merge(['ok' => true], $result);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readLastConsult(FiscalDocument $doc): ?array
    {
        $raw = $doc->getPseResponseJson();
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['last_consult']) || !is_array($decoded['last_consult'])) {
            return null;
        }

        return $decoded['last_consult'];
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function withDetail(array $result, string $detail): array
    {
        $result['detail'] = $detail;

        return $result;
    }

    private function describeUnresolved(string $verdict, string $statusMessage, string $fallback): string
    {
        switch ($verdict) {
            case SunatValidityClassifier::ACCEPTED:
                // Antes esto disparaba applyValidWithoutCdr() automáticamente (el bug de la
                // sección 2 del plan). Ahora solo informa — la persona decide con
                // acceptWithoutCdr() si corresponde confirmarlo.
                return 'SUNAT/PSE indica que el comprobante existe y fue ACEPTADO, pero todavía no se '
                    . 'recibió un CDR real. No se marca como aceptado automáticamente — revise la '
                    . 'respuesta cruda y, si corresponde, use "Marcar como aceptado sin CDR" para '
                    . 'confirmarlo manualmente. OJO: la consulta de SUNAT es por serie y número, sin fecha ni monto; si la '
                    . 'serie se usó antes en otro sistema puede referirse a otro comprobante — confirme en SUNAT con fecha y monto.'
                    . ($statusMessage !== '' ? ' Detalle: ' . $statusMessage : '');
            case SunatValidityClassifier::NOT_FOUND:
                return 'SUNAT indica que el comprobante NO existe (no fue recibido). '
                    . 'Podría requerir reenvío.' . ($statusMessage !== '' ? ' Detalle: ' . $statusMessage : '');
            case SunatValidityClassifier::REJECTED:
                return 'SUNAT indica RECHAZO. Reintente la consulta para obtener el CDR de rechazo.'
                    . ($statusMessage !== '' ? ' Detalle: ' . $statusMessage : '');
            case SunatValidityClassifier::IN_PROCESS:
                return 'SUNAT indica que el comprobante está EN PROCESO; reintente más tarde.'
                    . ($statusMessage !== '' ? ' Detalle: ' . $statusMessage : '');
            default:
                return $fallback !== '' ? $fallback : 'SUNAT aún no tiene el CDR disponible para este comprobante.';
        }
    }

    public static function isGuide(FiscalDocument $doc): bool
    {
        return in_array(strtoupper(trim($doc->getDocumentType())), ['09', '31'], true);
    }

    /**
     * Consulta de una guía de remisión por el API REST GRE (getStatus por ticket), el mismo canal
     * que usa el sondeo de estado tras el envío. No hay consulta por serie-número en ese API: sin
     * ticket guardado no se puede consultar.
     *
     * @return array{cdr_response: ?CdrResponse, cdr_zip: ?string, status_code: ?string, status_message: string, message: string, verdict?: string}
     */
    private function consultGreTicket(Empresa $empresa, FiscalDocument $doc, string $ruc): array
    {
        if (!GreEmitRouting::shouldUseGreRestApi($doc, $empresa)) {
            return $this->consultNull(
                'Esta guía no se emite por el API REST de SUNAT: no se puede consultar desde aquí.'
            );
        }
        $ticket = trim((string) $doc->getTicket());
        if ($ticket === '') {
            return $this->consultNull(
                'La guía no tiene ticket de SUNAT guardado. Las guías se consultan por ticket (no por '
                . 'serie y número); verifique el estado en el portal de SUNAT.'
            );
        }

        $see = $this->seeApiFactory->build($ruc);
        $result = $see->getStatus($ticket);

        $code = method_exists($result, 'getCode') ? trim((string) ($result->getCode() ?? '')) : '';
        $message = '';
        if (method_exists($result, 'getError') && $result->getError()) {
            $err = $result->getError();
            if ($code === '' && method_exists($err, 'getCode')) {
                $code = trim((string) $err->getCode());
            }
            if (method_exists($err, 'getMessage')) {
                $message = trim((string) $err->getMessage());
            }
        }

        $cdrResponse = method_exists($result, 'getCdrResponse') ? $result->getCdrResponse() : null;
        $cdrZip = method_exists($result, 'getCdrZip') ? $result->getCdrZip() : null;
        $hasCdr = $cdrResponse instanceof CdrResponse && $cdrZip !== null && $cdrZip !== '';
        if ($hasCdr && $message === '') {
            $message = trim((string) $cdrResponse->getDescription());
        }

        $detail = sprintf(
            'SUNAT GRE API · getStatus(ticket %s) code=%s · msg="%s"%s',
            $ticket,
            $code !== '' ? $code : '-',
            $message,
            $hasCdr ? ' · con CDR' : ' · sin CDR'
        );

        $out = [
            'cdr_response' => $hasCdr ? $cdrResponse : null,
            'cdr_zip' => $hasCdr ? $cdrZip : null,
            'status_code' => $code !== '' ? $code : null,
            'status_message' => $message,
            'provider_detail' => $detail,
            'raw_response' => null,
            'message' => '',
        ];
        if ($hasCdr) {
            return $out;
        }

        if (SunatDuplicateClassifier::isAlreadySubmitted($code, $message)) {
            // 1033: SUNAT ya tiene un documento con ese correlativo, pero con datos distintos a los de este
            // envío — el ticket de ESTE envío no entrega CDR y no prueba que ESTA guía esté aceptada.
            $out['verdict'] = SunatValidityClassifier::UNKNOWN;
            $out['message'] = 'SUNAT informa que ese correlativo ya fue registrado previamente (código '
                . ($code !== '' ? $code : '1033') . '), pero el ticket de este envío no devuelve CDR. '
                . 'Si la guía existe en SUNAT, descargue su CDR desde el portal y aplíquelo manualmente.';

            return $out;
        }
        if (in_array($code, ['98', '500'], true) || SunatValidityClassifier::classify($code, $message) === SunatValidityClassifier::IN_PROCESS) {
            $out['verdict'] = SunatValidityClassifier::IN_PROCESS;

            return $out;
        }
        $out['message'] = $message !== ''
            ? 'SUNAT (API de guías) respondió: ' . $message
            : 'SUNAT (API de guías) aún no tiene el resultado de este ticket.';

        return $out;
    }

    /**
     * @return array{cdr_response: ?CdrResponse, cdr_zip: ?string, status_code: ?string, status_message: string, message: string}
     */
    private function consultSunatDirect(Empresa $empresa, FiscalDocument $doc, string $ruc): array
    {
        if (strtolower(trim($empresa->getAmbiente())) !== 'produccion') {
            return $this->consultNull('La consulta de CDR SUNAT solo está disponible en producción.');
        }
        $solUser = trim($empresa->getSolUser());
        $solPass = trim($empresa->getSolPass());
        // 'PSE' es el marcador que usa el facturador cuando una empresa PSE no tiene SOL real.
        if ($solUser === '' || $solPass === '' || strtoupper($solUser) === 'PSE') {
            return $this->consultNull(
                'Configure el usuario y la clave SOL de la empresa para validar directamente en SUNAT '
                . '(configuración fiscal del tenant en el panel central).'
            );
        }

        $tipo = $doc->getDocumentType();
        $serie = $doc->getSeries();
        $numero = (int) $doc->getNumber();

        $ws = new SoapClient(SunatEndpoints::FE_CONSULTA_CDR . '?wsdl');
        $ws->setCredentials($solUser, $solPass);
        $service = new ConsultCdrService();
        $service->setClient($ws);

        $statusCode = '';
        $statusMessage = '';
        $soapError = null;
        $cdrResponse = null;
        $cdrZip = null;

        // 1) CONSULTA DE VALIDEZ (getStatus): devuelve el estado del comprobante (statusCode + statusMessage)
        //    aunque SUNAT no adjunte el CDR. Es la consulta que dice si el comprobante existe/es válido.
        try {
            $st = $service->getStatus($ruc, $tipo, $serie, $numero);
            $statusCode = (string) ($st->getCode() ?? '');
            $statusMessage = (string) ($st->getMessage() ?? '');
            if (!$st->isSuccess() && method_exists($st, 'getError') && $st->getError()) {
                $soapError = trim((string) $st->getError()->getMessage());
            }
        } catch (\Throwable $e) {
            $soapError = 'getStatus: ' . $e->getMessage();
        }

        // 2) RECUPERAR CDR (getStatusCdr): si SUNAT tiene el CDR, se descarga.
        try {
            $cd = $service->getStatusCdr($ruc, $tipo, $serie, $numero);
            if ($cd->isSuccess()) {
                if ($cd->getCdrResponse() !== null) {
                    $cdrResponse = $cd->getCdrResponse();
                    $cdrZip = $cd->getCdrZip();
                }
                if ($statusCode === '') {
                    $statusCode = (string) ($cd->getCode() ?? '');
                }
                if ($statusMessage === '') {
                    $statusMessage = (string) ($cd->getMessage() ?? '');
                }
            } elseif ($soapError === null && method_exists($cd, 'getError') && $cd->getError()) {
                $soapError = trim((string) $cd->getError()->getMessage());
            }
        } catch (\Throwable $e) {
            if ($soapError === null) {
                $soapError = 'getStatusCdr: ' . $e->getMessage();
            }
        }

        $detail = sprintf(
            'SUNAT · getStatus code=%s · msg="%s" · %s%s',
            $statusCode !== '' ? $statusCode : '(vacío)',
            $statusMessage !== '' ? $statusMessage : '(vacío)',
            $cdrResponse !== null ? 'CDR recuperado' : 'sin CDR',
            $soapError !== null && $soapError !== '' ? ' · fault: ' . $soapError : ''
        );
        $this->logger->info('fiscal_cdr_consult_status', [
            'uuid' => $doc->getDocumentUuid(),
            'tipo' => $tipo, 'serie' => $serie, 'numero' => $numero,
            'status_code' => $statusCode,
            'status_message' => $statusMessage,
            'soap_error' => $soapError,
            'has_cdr' => $cdrResponse !== null,
        ]);

        return [
            'cdr_response' => $cdrResponse,
            'cdr_zip' => $cdrZip,
            'status_code' => $statusCode !== '' ? $statusCode : null,
            'status_message' => $statusMessage,
            'provider_detail' => $detail,
            'message' => $statusMessage !== '' ? $statusMessage : ($soapError ?? 'SUNAT no devolvió estado del comprobante'),
        ];
    }

    /**
     * @return array{cdr_response: null, cdr_zip: null, status_code: null, status_message: string, provider_detail: string, message: string}
     */
    private function consultNull(string $message): array
    {
        return [
            'cdr_response' => null,
            'cdr_zip' => null,
            'status_code' => null,
            'status_message' => '',
            'provider_detail' => $message,
            'message' => $message,
            'queried' => false,
        ];
    }

    /**
     * @return array{cdr_response: ?CdrResponse, cdr_zip: ?string, status_code: ?string, status_message: string, message: string}
     */
    private function consultPse(Empresa $empresa, FiscalDocument $doc, string $ruc): array
    {
        $baseUrl = $empresa->resolvePseBaseUrl();
        if ($baseUrl === '') {
            $baseUrl = PseProviderRegistry::baseUrl((string) ($empresa->getProvider() ?? 'validapse'));
        }
        if ($baseUrl === '') {
            return $this->consultNull('pse_base_url no configurada.');
        }

        $filenameBase = CdrNormalizer::filenameBaseFromDocument($doc, $ruc);
        $prod = strtolower(trim((string) $doc->getSunatMode())) === 'production'
            || strtolower(trim($empresa->getAmbiente())) === 'produccion';
        $path = ($prod ? '/api/cpe/consultar/' : '/api/cpe/consultar-demo/') . rawurlencode($filenameBase);
        // Contrato oficial (openapi.json de ValidaPSE): token_acceso va como query param en la consulta; el
        // Bearer se conserva porque es lo que ya usa el resto de la integración.
        $token = $empresa->resolvePseToken();
        $endpoint = $this->buildEndpoint($baseUrl, $path) . ($token !== '' ? '?token_acceso=' . rawurlencode($token) : '');

        [$httpCode, $bodyStr] = $this->pseHttpGet($endpoint, $this->buildPseHeaders($empresa));
        $rawBody = trim(mb_substr($bodyStr, 0, 600));
        $resp = json_decode($bodyStr, true);
        if (!is_array($resp)) {
            return $this->consultNull('PSE respondió HTTP ' . $httpCode . ' sin JSON válido. Body: ' . ($rawBody !== '' ? $rawBody : '(vacío)'));
        }

        // Envelope ValidaPSE: isSuccess (bool), estado (200 ok / 400 error), mensaje | message | errors.
        $isSuccess = filter_var($resp['isSuccess'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $estado = isset($resp['estado']) ? (string) $resp['estado'] : null;
        // La consulta documentada responde codigo_sunat / descripcion_sunat (no estado / mensaje).
        if ($estado === null && isset($resp['codigo_sunat']) && $resp['codigo_sunat'] !== '') {
            $estado = (string) $resp['codigo_sunat'];
        }
        $pseMsg = PseResponseFormatter::message($resp);
        if ($pseMsg === '' && !empty($resp['descripcion_sunat']) && is_string($resp['descripcion_sunat'])) {
            $pseMsg = trim($resp['descripcion_sunat']);
        }
        $statusMessage = trim(($estado !== null && $estado !== '' ? $estado . ' ' : '') . $pseMsg);
        $pseDetail = sprintf(
            'PSE · HTTP %d · isSuccess=%s · estado=%s · body: %s',
            $httpCode,
            $isSuccess ? 'true' : 'false',
            $estado ?? '(vacío)',
            $rawBody !== '' ? $rawBody : '(vacío)'
        );
        $this->logger->info('fiscal_cdr_consult_pse', [
            'uuid' => $doc->getDocumentUuid(),
            'http' => $httpCode,
            'is_success' => $isSuccess,
            'estado' => $estado,
            'mensaje' => $pseMsg,
            'body' => $rawBody,
        ]);

        // El CDR (ApplicationResponse) puede venir en 'cdr' (base64). Algunos PSE lo devuelven en 'xml'
        // en la operación de consulta; NO se asume 'xml' salvo que su contenido sea un ApplicationResponse.
        $cdrField = '';
        foreach (['cdr', 'cdr_base64', 'contenido_cdr'] as $key) {
            if (!empty($resp[$key]) && is_string($resp[$key])) {
                $cdrField = (string) $resp[$key];
                break;
            }
        }
        if ($cdrField === '' && !empty($resp['xml']) && is_string($resp['xml'])) {
            $maybeXml = base64_decode((string) $resp['xml'], true);
            if ($maybeXml !== false && stripos($maybeXml, 'ApplicationResponse') !== false) {
                $cdrField = (string) $resp['xml'];
            }
        }

        if ($cdrField !== '') {
            $cdrXml = base64_decode($cdrField, true);
            if ($cdrXml !== false && $cdrXml !== '' && stripos($cdrXml, 'ApplicationResponse') !== false) {
                return [
                    'cdr_response' => (new DomCdrReader(new XmlReader()))->getCdrResponse($cdrXml),
                    'cdr_zip' => CdrNormalizer::toSunatZip($cdrXml, $filenameBase),
                    'status_code' => $estado,
                    'status_message' => $statusMessage,
                    'provider_detail' => $pseDetail,
                    'message' => $pseMsg,
                ];
            }
        }

        // Sin CDR adjunto: este veredicto es SOLO informativo (para el mensaje que lee la
        // persona y para acceptWithoutCdr()) — recover() ya NO lo usa para cambiar `status`
        // automáticamente (reglas 2-4 de la sección 14 del plan).
        //  - isSuccess=true  → el PSE dice que el comprobante existe y es válido → ACEPTADO,
        //    salvo que el mensaje diga explícitamente rechazado.
        //  - isSuccess=false → no válido/no encontrado: se clasifica por el mensaje para informar.
        if ($isSuccess) {
            $verdict = SunatValidityClassifier::classify($estado, $statusMessage);
            if ($verdict !== SunatValidityClassifier::REJECTED) {
                $verdict = SunatValidityClassifier::ACCEPTED;
            }
        } else {
            $verdict = SunatValidityClassifier::classify($estado, $statusMessage);
        }

        return [
            'cdr_response' => null,
            'cdr_zip' => null,
            'status_code' => $estado,
            'status_message' => $statusMessage,
            'verdict' => $verdict,
            'provider_detail' => $pseDetail,
            'raw_response' => $resp,
            'message' => $pseMsg ?: ('PSE respondió (HTTP ' . $httpCode . ') sin CDR adjunto.'),
        ];
    }

    /**
     * GET al PSE (costura para pruebas: no hay forma de simular curl sin red).
     *
     * @param string[] $headers
     * @return array{0: int, 1: string} [http, body]
     */
    protected function pseHttpGet(string $endpoint, array $headers): array
    {
        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new \RuntimeException('curl_init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$httpCode, $body === false ? '' : (string) $body];
    }

    /**
     * Marca el documento como aceptado SIN un CDR real — decisión humana explícita (nunca
     * automática, ver acceptWithoutCdr(), único llamador). `sunat_code` NUNCA se fabrica como
     * '0' (regla 3 de la sección 14 del plan): ese valor solo debe representar un código real
     * salido de un CDR procesado. Aquí se conserva el `statusCode` real de la consulta (el
     * `estado` de PSE o el código de `getStatus` de SUNAT) tal cual, para que quede claro que
     * no es un ResponseCode de CDR — el mensaje deja explícito que fue una decisión manual.
     * El CDR real, si aparece después, seguirá pudiendo reclasificar el documento normalmente.
     *
     * @return array{found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    private function applyValidWithoutCdr(FiscalDocument $doc, ?string $statusCode, string $statusMessage): array
    {
        $doc->setStatus(FiscalDocument::STATUS_ACCEPTED);
        $doc->setAcceptedAt(new \DateTimeImmutable());
        $doc->setErrorType(null);
        $doc->setRetryable(false);
        $doc->setNextRetryAt(null);
        $doc->setSunatCode($statusCode); // nunca se fabrica '0' — se deja el código real de la consulta, o null
        $msg = 'Marcado como ACEPTADO manualmente (decisión humana, sin CDR real de SUNAT disponible).';
        if ($statusMessage !== '') {
            $msg .= ' Detalle de la última consulta: ' . $statusMessage;
        }
        $doc->setSunatMessage($msg);
        if ($doc->getSentAt() === null) {
            $doc->setSentAt(new \DateTimeImmutable());
        }

        $this->markTenantSyncPending($doc);
        $this->em->flush();

        $this->logger->info('fiscal_cdr_valid_without_cdr', [
            'uuid' => $doc->getDocumentUuid(),
            'status_code' => $statusCode,
            'status_message' => $statusMessage,
        ]);

        return [
            'found' => true,
            'applied' => true,
            'accepted' => true,
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
            'message' => 'Comprobante marcado como ACEPTADO manualmente (sin CDR real disponible).',
        ];
    }

    /**
     * Pública a propósito: permite aplicar un CDR ya obtenido/verificado por otra vía (p. ej.
     * recuperación manual para guías GRE 09/31, que no usan ConsultCdrService SOAP como
     * factura/boleta y por eso no pasan por consultSunatDirect()). Misma lógica que usa
     * recover() para documentos que sí soportan la consulta SOAP.
     *
     * @return array{found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    public function applyRecoveredCdr(FiscalDocument $doc, string $cdrZip, CdrResponse $cdrResponse): array
    {
        $classified = SunatCdrClassifier::fromCdrResponse($cdrResponse);

        $cdrUrl = $this->storage->storeCdr(
            $doc->getTenantSlug(),
            $doc->getDocumentType(),
            $doc->getSeries(),
            $doc->getNumber(),
            $cdrZip
        );
        $doc->setCdrUrl($cdrUrl);
        $doc->setSunatCode($classified['code']);
        $doc->setSunatMessage($classified['message']);
        $pseExtra = [];
        if (!empty($classified['notes'])) {
            $pseExtra['cdr_notes'] = $classified['notes'];
        }
        // Fechas y resultado de la validación del CDR, para mostrarlas al confirmar (no aplica a guías).
        $cdrCheck = self::isGuide($doc) ? null : CdrOwnership::inspect($doc, $cdrZip);
        if ($cdrCheck !== null) {
            $pseExtra['cdr_check'] = $cdrCheck;
        }
        if ($pseExtra !== []) {
            $doc->setPseResponseJson(json_encode($pseExtra, JSON_UNESCAPED_UNICODE) ?: null);
        }
        if ($doc->getSentAt() === null) {
            $doc->setSentAt(new \DateTimeImmutable());
        }

        $accepted = false;
        if ($classified['observed']) {
            $doc->setStatus(FiscalDocument::STATUS_OBSERVED);
            $doc->setAcceptedAt(new \DateTimeImmutable());
            $doc->setErrorType(null);
            $doc->setRetryable(false);
            $doc->setNextRetryAt(null);
            $accepted = true;
        } elseif ($classified['success']) {
            $doc->setStatus(FiscalDocument::STATUS_ACCEPTED);
            $doc->setAcceptedAt(new \DateTimeImmutable());
            $doc->setErrorType(null);
            $doc->setRetryable(false);
            $doc->setNextRetryAt(null);
            $accepted = true;
        } else {
            $doc->setStatus(FiscalDocument::STATUS_REJECTED);
            $doc->setRejectedAt(new \DateTimeImmutable());
            $doc->setErrorType(FiscalDocument::ERROR_BUSINESS);
            $doc->setRetryable(false);
            $doc->setNextRetryAt(null);
        }

        $this->markTenantSyncPending($doc);
        $this->em->flush();

        $this->logger->info('fiscal_cdr_recovered', [
            'uuid' => $doc->getDocumentUuid(),
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
        ]);

        $message = $accepted
            ? 'CDR recuperado: comprobante ' . ($classified['observed'] ? 'aceptado con observaciones' : 'aceptado') . ' por SUNAT.'
            : 'CDR recuperado: comprobante rechazado por SUNAT (' . (string) $classified['code'] . ').';

        return [
            'found' => true,
            'applied' => true,
            'accepted' => $accepted,
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
            'message' => $message,
        ];
    }

    /**
     * @param array{found: bool, applied: bool, accepted: bool, status?: string} $_
     * @return array{found: bool, applied: bool, accepted: bool, status: string, sunat_code: ?string, sunat_message: ?string, message: string}
     */
    private function result(bool $found, bool $applied, bool $accepted, FiscalDocument $doc, string $message): array
    {
        return [
            'found' => $found,
            'applied' => $applied,
            'accepted' => $accepted,
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
            'message' => $message,
        ];
    }

    /**
     * Tras una consulta de validez, el estado en el facturador se actualiza, pero la
     * sincronización a la BD del tenant queda PENDIENTE de decisión manual del usuario.
     */
    private function markTenantSyncPending(FiscalDocument $doc): void
    {
        $doc->setTenantSyncState(FiscalDocument::TENANT_SYNC_PENDING);
        $doc->setTenantSyncReason(null);
        $doc->setTenantSyncDecidedAt(null);
    }

    /**
     * El usuario confirma (Sí): se sincroniza el estado a la BD del tenant (webhook al ERP)
     * y, si corresponde, se encola el correo al cliente.
     *
     * @return array{ok: bool, tenant_sync_state: string, message: string}
     */
    public function confirmTenantSync(FiscalDocument $doc): array
    {
        try {
            $this->webhook->notifyStatus($doc);
        } catch (\Throwable $e) {
            $this->logger->warning('fiscal_tenant_sync_webhook_failed', [
                'uuid' => $doc->getDocumentUuid(),
                'error' => $e->getMessage(),
            ]);
            try {
                $this->queue->push(FiscalQueueService::QUEUE_WEBHOOK_SYNC, [
                    'document_uuid' => $doc->getDocumentUuid(),
                    'attempt' => 1,
                ]);
            } catch (\Throwable) {
                return [
                    'ok' => false,
                    'tenant_sync_state' => (string) $doc->getTenantSyncState(),
                    'message' => 'No se pudo notificar al ERP y no hay cola de reintento: ' . $e->getMessage(),
                ];
            }
        }

        $doc->setTenantSyncState(FiscalDocument::TENANT_SYNC_SYNCED);
        $doc->setTenantSyncReason(null);
        $doc->setTenantSyncDecidedAt(new \DateTimeImmutable());
        $this->em->flush();

        // Correo al cliente solo si el comprobante quedó aceptado/observado y la empresa lo tiene activo.
        if (in_array($doc->getStatus(), [FiscalDocument::STATUS_ACCEPTED, FiscalDocument::STATUS_OBSERVED], true)) {
            $ruc = $this->extractRuc($doc);
            $empresa = $ruc !== '' ? $this->empresaRepo->find($ruc) : null;
            if ($empresa !== null && $empresa->isEmailEnabled()) {
                try {
                    $this->queue->push(FiscalQueueService::QUEUE_EMAIL, ['document_uuid' => $doc->getDocumentUuid()]);
                } catch (\Throwable) {
                    // el correo es best-effort; no bloquea la sincronización
                }
            }
        }

        $this->logger->info('fiscal_tenant_sync_confirmed', ['uuid' => $doc->getDocumentUuid(), 'status' => $doc->getStatus()]);

        return ['ok' => true, 'tenant_sync_state' => FiscalDocument::TENANT_SYNC_SYNCED, 'message' => 'Estado sincronizado a la base de datos del tenant.'];
    }

    /**
     * Acción EXPLÍCITA de una persona: REVOCA una aceptación que no es real (típicamente un CDR de otro comprobante con el
     * mismo número, aceptado antes de la validación de fechas). El documento queda RECHAZADO, sin CDR, y se avisa al ERP con
     * una marca explícita (`acceptance_revoked`) — sin ella el ERP conserva lo aceptado ante un 1033. La razón es
     * obligatoria y queda en el documento y en el log. Los archivos CDR del disco no se borran (evidencia).
     *
     * @return array{ok: bool, status: string, tenant_sync_state: ?string, message: string}
     */
    public function revokeAcceptance(FiscalDocument $doc, string $reason, string $revokedBy = ''): array
    {
        $reason = trim($reason);
        $fail = static fn (string $m): array => ['ok' => false, 'status' => $doc->getStatus(), 'tenant_sync_state' => $doc->getTenantSyncState(), 'message' => $m];
        if (!in_array($doc->getStatus(), [FiscalDocument::STATUS_ACCEPTED, FiscalDocument::STATUS_OBSERVED], true)) {
            return $fail('Solo se puede revocar un comprobante aceptado u observado; este está en estado «' . $doc->getStatus() . '».');
        }
        if (mb_strlen($reason) < 10) {
            return $fail('Indique la razón de la revocación (mínimo 10 caracteres): quedará registrada.');
        }

        $previous = trim((string) $doc->getSunatCode() . ' ' . (string) $doc->getSunatMessage());
        $now = new \DateTimeImmutable();
        $doc->setStatus(FiscalDocument::STATUS_REJECTED);
        $doc->setSunatCode('1033');
        $doc->setSunatMessage('ACEPTACIÓN REVOCADA: ' . $reason . '. El comprobante NO fue aceptado por SUNAT con estos datos.');
        $doc->setCdrUrl(null);
        $doc->setAcceptedAt(null);
        $doc->setRejectedAt($now);
        $doc->setErrorType(FiscalDocument::ERROR_BUSINESS);
        $doc->setRetryable(false);
        $doc->setNextRetryAt(null);
        $doc->setTenantSyncReason(self::REVOKED_MARK . $reason);
        $doc->setTenantSyncDecidedAt($now);
        $doc->setPseResponseJson(json_encode([
            'revoked_acceptance' => [
                'reason' => $reason,
                'by' => $revokedBy !== '' ? $revokedBy : null,
                'at' => $now->format(DATE_ATOM),
                'previous' => $previous,
            ],
        ], JSON_UNESCAPED_UNICODE) ?: null);
        $this->em->flush();

        $this->logger->warning('fiscal_acceptance_revoked', [
            'uuid' => $doc->getDocumentUuid(),
            'series_number' => $doc->getSeries() . '-' . $doc->getNumber(),
            'reason' => $reason,
            'by' => $revokedBy,
            'previous' => $previous,
        ]);

        // Aviso al ERP (el webhook agrega acceptance_revoked a partir de REVOKED_MARK; la cola de reintento también).
        $synced = true;
        try {
            $this->webhook->notifyStatus($doc);
        } catch (\Throwable $e) {
            $synced = false;
            $this->logger->warning('fiscal_revoke_webhook_failed', ['uuid' => $doc->getDocumentUuid(), 'error' => $e->getMessage()]);
            try {
                $this->queue->push(FiscalQueueService::QUEUE_WEBHOOK_SYNC, ['document_uuid' => $doc->getDocumentUuid(), 'attempt' => 1]);
            } catch (\Throwable) {
                // sin cola: queda pendiente y se puede reintentar con «Sí, actualizar tenant»
            }
        }
        $doc->setTenantSyncState($synced ? FiscalDocument::TENANT_SYNC_SYNCED : FiscalDocument::TENANT_SYNC_PENDING);
        $this->em->flush();

        return [
            'ok' => true,
            'status' => $doc->getStatus(),
            'tenant_sync_state' => $doc->getTenantSyncState(),
            'message' => $synced
                ? 'Aceptación revocada: el comprobante quedó RECHAZADO y el estado se actualizó en el ERP del tenant.'
                : 'Aceptación revocada en el facturador. No se pudo avisar al ERP ahora: quedó en cola de reintento o pendiente («Sí, actualizar tenant»).',
        ];
    }

    /**
     * El usuario decide NO sincronizar (No): se registra la razón; el tenant NO se toca.
     *
     * @return array{ok: bool, tenant_sync_state: string, message: string}
     */
    public function declineTenantSync(FiscalDocument $doc, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'tenant_sync_state' => (string) $doc->getTenantSyncState(), 'message' => 'Debe indicar la razón por la que no se actualizará el tenant.'];
        }

        $doc->setTenantSyncState(FiscalDocument::TENANT_SYNC_SKIPPED);
        $doc->setTenantSyncReason($reason);
        $doc->setTenantSyncDecidedAt(new \DateTimeImmutable());
        $this->em->flush();

        $this->logger->info('fiscal_tenant_sync_skipped', [
            'uuid' => $doc->getDocumentUuid(),
            'reason' => $reason,
        ]);

        return ['ok' => true, 'tenant_sync_state' => FiscalDocument::TENANT_SYNC_SKIPPED, 'message' => 'Registrado: el estado NO se actualizará en la base de datos del tenant.'];
    }

    private function extractRuc(FiscalDocument $doc): string
    {
        $snapshot = json_decode($doc->getSnapshotJson(), true);
        if (!is_array($snapshot)) {
            return '';
        }
        if (isset($snapshot['document']) && is_array($snapshot['document'])) {
            $snapshot = $snapshot['document'];
        }
        $ruc = $snapshot['company_ruc'] ?? ($snapshot['company']['ruc'] ?? '');

        return trim((string) $ruc);
    }

    /**
     * @return string[]
     */
    private function buildPseHeaders(Empresa $empresa): array
    {
        $type = strtolower(trim((string) ($empresa->getConnectionType() ?? '')));
        if ($type === 'custom') {
            return $this->pseAuthBuilder->buildHeaders($empresa);
        }
        $token = $empresa->resolvePseToken();
        if ($token === '') {
            throw new \RuntimeException('Token de acceso PSE no configurado para consultar el CDR.');
        }

        return [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
    }

    private function buildEndpoint(string $baseUrl, string $path): string
    {
        $base = rtrim($baseUrl, '/');
        if (substr($base, -4) === '/api') {
            $base = substr($base, 0, -4);
        }

        return $base . $path;
    }
}
