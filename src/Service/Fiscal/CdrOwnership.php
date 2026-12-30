<?php

declare(strict_types=1);

namespace App\Service\Fiscal;

use App\Entity\FiscalDocument;

/**
 * Comprueba que un CDR recuperado por consulta MANUAL pertenece realmente al comprobante.
 *
 * Contexto (hotel/tienda con serie reutilizada, dic-2026): la consulta de CDR de SUNAT (getStatusCdr) busca por
 * RUC + tipo + serie + número, sin fecha ni monto. Si el contribuyente ya usó esa serie y número antes (otro sistema),
 * SUNAT devuelve el CDR de aquel comprobante antiguo y el facturador lo daba por bueno: marcaba «aceptada» una boleta
 * que nunca se envió con esos datos.
 *
 * El CDR trae la fecha en que SUNAT RECIBIÓ el comprobante (ResponseDate): nunca puede ser anterior a su fecha de emisión.
 * Se verifica eso y que la referencia (serie-número) coincida. Sin fecha de emisión en el snapshot no se puede validar y
 * se deja pasar (no se inventa un rechazo).
 *
 * Un CDR que SUNAT no devuelve NO se trata aquí: si SUNAT confirma que el comprobante existe, sigue siendo válido
 * («aceptado sin CDR», decisión manual).
 */
final class CdrOwnership
{
    /**
     * @return string|null motivo legible si el CDR NO corresponde al comprobante; null si es coherente o no se puede validar.
     */
    public static function mismatch(FiscalDocument $doc, string $cdrZip): ?string
    {
        $check = self::inspect($doc, $cdrZip);

        return $check === null ? null : $check['reason'];
    }

    /**
     * Datos del CDR para mostrarlos en pantalla junto con el resultado de la validación.
     *
     * @return array{reference: ?string, response_date: ?string, issue_date: ?string, result: string, reason: ?string}|null
     *         result: 'coincide' (CDR coherente con el comprobante), 'no_coincide' (es de otro comprobante) o
     *         'no_validable' (falta la fecha de emisión o la del CDR). null si el zip no se pudo leer.
     */
    public static function inspect(FiscalDocument $doc, string $cdrZip): ?array
    {
        $xml = self::readXml($cdrZip);
        if ($xml === null) {
            return null; // no se puede leer: lo decide el clasificador de siempre
        }

        $reference = self::tag($xml, 'cbc:ReferenceID');
        $responseDate = self::tag($xml, 'cbc:ResponseDate');
        $issueDate = self::issueDate($doc);
        $out = ['reference' => $reference, 'response_date' => $responseDate, 'issue_date' => $issueDate, 'result' => 'coincide', 'reason' => null];

        if ($reference !== null && !self::sameDocument($reference, $doc)) {
            $out['result'] = 'no_coincide';
            $out['reason'] = sprintf(
                'El CDR es del comprobante %s, no de %s-%s.',
                $reference,
                strtoupper($doc->getSeries()),
                $doc->getNumber()
            );

            return $out;
        }

        $dateOk = $responseDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $responseDate) === 1;
        if ($dateOk && $issueDate !== null && $responseDate < $issueDate) {
            $out['result'] = 'no_coincide';
            $out['reason'] = sprintf(
                'El CDR tiene fecha de respuesta de SUNAT %s, anterior a la emisión del comprobante (%s): corresponde a OTRO '
                . 'comprobante con el mismo número, emitido antes (por ejemplo desde otro sistema con la misma serie).',
                $responseDate,
                $issueDate
            );

            return $out;
        }

        if (!$dateOk || $issueDate === null) {
            $out['result'] = 'no_validable';
        }

        return $out;
    }

    /**
     * SUNAT escribe la referencia como «SERIE-NUMERO» o, en algunos CDR, como «RUC-TIPO-SERIE-NUMERO».
     * En el formato largo se comparan además el RUC emisor y el tipo de comprobante.
     */
    private static function sameDocument(string $reference, FiscalDocument $doc): bool
    {
        $reference = trim($reference);
        if (preg_match('/^(\d{11})-(\d{2})-([^-]+-[^-]+)$/', $reference, $m) === 1) {
            $ruc = self::issuerRuc($doc);
            if ($m[2] !== trim($doc->getDocumentType()) || ($ruc !== '' && $m[1] !== $ruc)) {
                return false;
            }
            $reference = $m[3];
        }
        $parts = explode('-', $reference, 2);
        if (count($parts) !== 2) {
            return true; // formato desconocido: no se afirma nada
        }
        if (strtoupper(trim($parts[0])) !== strtoupper(trim($doc->getSeries()))) {
            return false;
        }

        return (int) ltrim(trim($parts[1]), '0') === (int) ltrim(trim($doc->getNumber()), '0');
    }

    private static function issuerRuc(FiscalDocument $doc): string
    {
        $snapshot = json_decode($doc->getSnapshotJson(), true);
        if (!is_array($snapshot)) {
            return '';
        }
        $snapshot = is_array($snapshot['document'] ?? null) ? $snapshot['document'] : $snapshot;

        return trim((string) ($snapshot['company_ruc'] ?? ($snapshot['company']['ruc'] ?? '')));
    }

    private static function issueDate(FiscalDocument $doc): ?string
    {
        $snapshot = json_decode($doc->getSnapshotJson(), true);
        if (!is_array($snapshot)) {
            return null;
        }
        $raw = $snapshot['fechaEmision'] ?? null;
        if (!is_string($raw) || preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    private static function readXml(string $cdrZip): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cdr');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $cdrZip);
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                return null;
            }
            $xml = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.xml')) {
                    $content = $zip->getFromIndex($i);
                    $xml = $content === false ? null : $content;
                    break;
                }
            }
            $zip->close();

            return $xml;
        } finally {
            @unlink($tmp);
        }
    }

    private static function tag(string $xml, string $tag): ?string
    {
        if (preg_match('#<' . preg_quote($tag, '#') . '[^>]*>([^<]*)</' . preg_quote($tag, '#') . '>#', $xml, $m) !== 1) {
            return null;
        }
        $v = trim($m[1]);

        return $v === '' ? null : $v;
    }
}
